<?php

namespace Tests\Feature;

use App\Mail\TenantProUpdateMail;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\RentReminderService;
use App\Services\TenantBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BillingEmailConsolidationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_move_in_bills_are_sent_as_one_threaded_statement(): void
    {
        Carbon::setTestNow('2026-09-01 09:00:00');
        Mail::fake();
        [$tenantUser, $unit] = $this->tenancy(['water_monthly_fee' => 500, 'garbage_monthly_fee' => 200]);

        app(TenantBillingService::class)->syncMonthlyRentForTenantUnit($tenantUser->id, $unit->id);

        $this->assertSame(4, Invoice::where('tenant_id', $tenantUser->id)->count());
        Mail::assertSent(TenantProUpdateMail::class, 1);
        Mail::assertSent(TenantProUpdateMail::class, function (TenantProUpdateMail $mail) use ($tenantUser) {
            $descriptions = array_column($mail->document['lineItems'], 'description');
            sort($descriptions);
            $headers = $mail->headers();

            return $mail->hasTo($tenantUser->email)
                && $mail->subjectLine === 'Rent & bills · September 2026'
                && $descriptions === ['Garbage', 'Rent', 'Security deposit', 'Water']
                && $mail->document['balance'] === 'KSh 30,700.00'
                && $headers->references === [$mail->threadId]
                && $headers->text['In-Reply-To'] === '<'.$mail->threadId.'>';
        });
    }

    public function test_daily_reminders_send_one_email_per_tenant_for_all_due_bills(): void
    {
        Carbon::setTestNow('2026-09-01 09:00:00');
        [$tenantUser, $unit] = $this->tenancy(['water_monthly_fee' => 500]);
        foreach (['RENT' => 15000, 'WATER' => 500, 'GARBAGE' => 0] as $type => $amount) {
            Invoice::create([
                'tenant_id' => $tenantUser->id,
                'user_id' => $tenantUser->id,
                'unit_id' => $unit->id,
                'billing_type' => $type,
                'period_month' => 9,
                'period_year' => 2026,
                'issue_date' => '2026-09-01',
                'due_date' => '2026-09-08',
                'amount' => $amount,
                'penalty_amount' => 0,
                'total_amount' => $amount,
                'paid_amount' => 0,
                'status' => $amount > 0 ? 'PENDING' : 'PAID',
            ]);
        }

        Carbon::setTestNow('2026-09-05 09:00:00');
        Mail::fake();
        app(RentReminderService::class)->runDailyReminders();

        Mail::assertSent(TenantProUpdateMail::class, 1);
        Mail::assertSent(TenantProUpdateMail::class, fn (TenantProUpdateMail $mail) => $mail->hasTo($tenantUser->email)
            && $mail->title === 'Bills due in 3 days'
            && count($mail->document['lineItems']) === 2
            && $mail->document['balance'] === 'KSh 15,500.00'
            && $mail->subjectLine === 'Rent & bills · September 2026');
    }

    /**
     * @return array{0: User, 1: Unit}
     */
    private function tenancy(array $billingSettings): array
    {
        $landlord = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'LANDLORD'])->id]);
        $tenantUser = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'TENANT'])->id]);
        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Statement Apartments',
            'address_line' => '1 Test Road',
            'city' => 'Nairobi',
            'billing_settings' => $billingSettings,
        ]);
        $unit = Unit::create([
            'property_id' => $property->id,
            'unit_number' => 'B2',
            'rent_amount' => 15000,
            'status' => 'OCCUPIED',
        ]);
        Tenant::create([
            'user_id' => $tenantUser->id,
            'unit_id' => $unit->id,
            'move_in_date' => '2026-09-01',
            'is_active' => true,
        ]);

        return [$tenantUser, $unit];
    }
}
