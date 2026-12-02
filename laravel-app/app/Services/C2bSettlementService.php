<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Settles invoices from Safaricom C2B confirmations (customer paid the till/paybill directly).
 * Only a confident match is settled: the shortcode must be the landlord's own number and the
 * account reference must identify exactly one unit with an active tenant and unpaid invoices.
 */
class C2bSettlementService
{
    public function settle(array $payload): ?Payment
    {
        $transId = trim((string) ($payload['TransID'] ?? ''));
        $amount = round((float) ($payload['TransAmount'] ?? 0), 2);
        $shortCode = trim((string) ($payload['BusinessShortCode'] ?? ''));
        $reference = $this->normalize((string) ($payload['BillRefNumber'] ?? ''));

        if ($transId === '' || $amount <= 0 || $shortCode === '' || $reference === '') {
            Log::channel('single')->info('C2B payment not auto-settled: missing data', ['TransID' => $transId, 'BillRefNumber' => $reference]);

            return null;
        }

        $unit = $this->matchUnit($shortCode, $reference);
        if (! $unit) {
            Log::channel('single')->warning('C2B payment unmatched', ['TransID' => $transId, 'BusinessShortCode' => $shortCode, 'BillRefNumber' => $reference, 'amount' => $amount]);

            return null;
        }

        $payment = DB::transaction(function () use ($unit, $transId, $amount, $payload) {
            if (Payment::where('mpesa_receipt', $transId)->lockForUpdate()->exists()) {
                return null;
            }

            $invoices = Invoice::where('unit_id', $unit->id)
                ->where('tenant_id', $unit->tenant->user_id)
                ->where('status', '!=', 'PAID')
                ->orderBy('due_date')
                ->lockForUpdate()
                ->get();

            $remaining = $amount;
            $allocations = [];
            foreach ($invoices as $invoice) {
                $balance = max(0, (float) $invoice->total_amount - (float) $invoice->paid_amount);
                $allocated = min($remaining, $balance);
                if ($allocated > 0) {
                    $allocations[] = ['invoice_id' => $invoice->id, 'amount' => round($allocated, 2)];
                    $remaining = round($remaining - $allocated, 2);
                }
                if ($remaining <= 0) {
                    break;
                }
            }
            if ($allocations === []) {
                return null;
            }

            $payment = Payment::create([
                'invoice_id' => $allocations[0]['invoice_id'],
                'amount' => $amount,
                'method' => 'MPESA',
                'payment_phone' => substr((string) ($payload['MSISDN'] ?? ''), 0, 20) ?: null,
                'status' => 'SUCCESSFUL',
                'mpesa_receipt' => $transId,
                'reference' => $transId,
                'paid_at' => now(),
                'metadata' => ['invoice_allocations' => $allocations, 'source' => 'C2B', 'unallocated' => $remaining],
            ]);
            $payment->transactions()->create([
                'amount' => $amount,
                'type' => 'MPESA_C2B',
                'description' => 'C2B receipt '.$transId,
                'external_reference' => $transId,
                'processed_at' => now(),
                'raw_payload' => $payload,
            ]);

            foreach ($allocations as $allocation) {
                $invoice = $invoices->firstWhere('id', $allocation['invoice_id']);
                $invoice->paid_amount = min((float) $invoice->total_amount, (float) $invoice->paid_amount + $allocation['amount']);
                $invoice->status = (float) $invoice->paid_amount >= (float) $invoice->total_amount ? 'PAID' : 'PARTIAL';
                $invoice->paid_at = $invoice->status === 'PAID' ? now() : null;
                $invoice->save();
            }

            return $payment;
        });

        if ($payment) {
            try {
                $payment->load('invoice.tenant', 'invoice.unit.property');
                app(TenantEmailService::class)->paymentReceived($payment);
                app(TenantAppNotificationService::class)->paymentReceived($payment);
            } catch (\Throwable $error) {
                Log::error('C2B payment notification failed', ['payment_id' => $payment->id, 'error' => $error->getMessage()]);
            }
        }

        return $payment;
    }

    private function matchUnit(string $shortCode, string $reference): ?Unit
    {
        $units = Unit::with(['property.landlord', 'tenant'])
            ->whereHas('tenant', fn ($q) => $q->where('is_active', true))
            ->whereHas('invoices', fn ($q) => $q->where('status', '!=', 'PAID'))
            ->get()
            ->filter(function (Unit $unit) use ($shortCode, $reference) {
                $settings = $unit->property?->landlord?->app_settings['paymentSettings'] ?? [];
                $numbers = array_filter([
                    trim((string) ($settings['till_number'] ?? '')),
                    trim((string) ($settings['paybill_number'] ?? '')),
                ]);
                if (! in_array($shortCode, $numbers, true)) {
                    return false;
                }

                $unitRef = $this->normalize((string) $unit->unit_number);
                $prefix = $this->normalize((string) ($settings['account_reference'] ?? ''));

                return $unitRef !== '' && ($reference === $unitRef || ($prefix !== '' && $reference === $prefix.$unitRef));
            });

        return $units->count() === 1 ? $units->first() : null;
    }

    private function normalize(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value));
    }
}
