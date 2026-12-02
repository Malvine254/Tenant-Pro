<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $tenant;
    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['deployment.mobile_api_key' => 'test-mobile-key']);

        $tenantRole = Role::create(['name' => 'TENANT', 'description' => 'Tenant']);
        $this->tenant = User::factory()->create(['role_id' => $tenantRole->id, 'is_active' => true]);

        $landlordRole = Role::create(['name' => 'LANDLORD', 'description' => 'Landlord']);
        $landlord = User::factory()->create(['role_id' => $landlordRole->id, 'is_active' => true]);

        $property = Property::create([
            'name' => 'Sunrise Court',
            'landlord_id' => $landlord->id,
            'address_line' => 'Kilimani, Nairobi',
            'city' => 'Nairobi',
            'water_monthly_fee' => 0,
            'garbage_monthly_fee' => 0,
            'electricity_billing_mode' => 'PREPAID',
            'is_publicly_listed' => true,
        ]);

        $unit = Unit::create([
            'property_id' => $property->id,
            'unit_number' => 'A101',
            'rent_amount' => 25000,
            'status' => 'OCCUPIED',
        ]);

        $invoice = Invoice::create([
            'unit_id' => $unit->id,
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->tenant->id,
            'billing_type' => 'RENT',
            'amount' => 25000,
            'total_amount' => 25000,
            'paid_amount' => 0,
            'status' => 'PENDING',
            'period_month' => 9,
            'period_year' => 2026,
            'issue_date' => '2026-09-01',
            'due_date' => '2026-09-05',
        ]);

        $this->payment = Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 25000,
            'method' => 'MPESA',
            'payment_phone' => '254712345678',
            'status' => 'PENDING',
            'paid_at' => null,
        ]);
    }

    public function test_tenant_can_poll_pending_payment_status(): void
    {
        $this->actingAs($this->tenant)
            ->withHeader('X-Mobile-App-Key', 'test-mobile-key')
            ->getJson("/api/payments/{$this->payment->id}/status")
            ->assertOk()
            ->assertJson([
                'paymentId' => $this->payment->id,
                'status' => 'PENDING',
                'mpesaReceipt' => null,
            ]);
    }

    public function test_status_reflects_settled_payment(): void
    {
        $this->payment->update([
            'status' => 'SUCCESSFUL',
            'mpesa_receipt' => 'QA12BC34DE',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->tenant)
            ->withHeader('X-Mobile-App-Key', 'test-mobile-key')
            ->getJson("/api/payments/{$this->payment->id}/status")
            ->assertOk()
            ->assertJson([
                'status' => 'SUCCESSFUL',
                'mpesaReceipt' => 'QA12BC34DE',
            ]);
    }

    public function test_other_tenant_cannot_view_payment_status(): void
    {
        $other = User::factory()->create(['role_id' => $this->tenant->role_id, 'is_active' => true]);

        $this->actingAs($other)
            ->withHeader('X-Mobile-App-Key', 'test-mobile-key')
            ->getJson("/api/payments/{$this->payment->id}/status")
            ->assertForbidden();
    }
}
