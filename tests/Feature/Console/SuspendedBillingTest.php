<?php

namespace Tests\Feature\Console;

use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Services\DunningService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym without any enabled payment method is not billed: no payments are
 * created, collected or dunned until a method is enabled again.
 */
class SuspendedBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-24 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function membershipFor(Gym $gym, array $attributes = []): Membership
    {
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_cycle' => 'monthly',
            'is_free_trial_plan' => false,
        ]);

        PaymentMethod::create([
            'member_id' => $member->id,
            'type' => 'sepa_direct_debit',
            'status' => 'active',
            'requires_mandate' => true,
            'is_default' => true,
            'iban' => 'DE02120300000000202051',
            'account_holder' => 'Test Member',
            'sepa_mandate_status' => 'active',
            'sepa_mandate_reference' => 'MANDATE-'.$member->id,
            'sepa_mandate_signed_at' => now()->subYear(),
            'sepa_mandate_acknowledged' => true,
        ]);

        return Membership::factory()->create(array_merge([
            'member_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'start_date' => '2026-09-24',
            'end_date' => null,
            'status' => 'active',
        ], $attributes));
    }

    private function duePayment(Membership $membership): Payment
    {
        return Payment::create([
            'gym_id' => $membership->member->gym_id,
            'member_id' => $membership->member_id,
            'membership_id' => $membership->id,
            'amount' => 49.99,
            'currency' => 'EUR',
            'status' => 'pending',
            'due_date' => '2026-09-24',
            'payment_method' => 'sepa_direct_debit',
            'description' => 'Mitgliedsbeitrag September',
        ]);
    }

    private function runBilling(): void
    {
        $this->artisan('memberships:process-payments', ['--days' => 0])->assertSuccessful();
    }

    #[Test]
    public function due_payments_are_only_collected_for_gyms_with_an_enabled_method(): void
    {
        $suspended = $this->duePayment($this->membershipFor(Gym::factory()->withoutEnabledPaymentMethods()->create()));
        $billed = $this->duePayment($this->membershipFor(Gym::factory()->create()));

        $this->runBilling();

        $this->assertSame('pending', $suspended->fresh()->status);
        $this->assertNotSame('pending', $billed->fresh()->status);
    }

    #[Test]
    public function upcoming_payments_are_only_created_for_gyms_with_an_enabled_method(): void
    {
        $suspended = $this->membershipFor(Gym::factory()->withoutEnabledPaymentMethods()->create());
        $billed = $this->membershipFor(Gym::factory()->create());

        $this->runBilling();

        $this->assertSame(0, $suspended->payments()->count());
        $this->assertSame(1, $billed->payments()->count());
    }

    #[Test]
    public function an_enabled_mollie_method_is_enough_to_be_billed(): void
    {
        $gym = Gym::factory()->withoutEnabledPaymentMethods()->create([
            'mollie_config' => ['api_key' => 'test_dummy', 'enabled_methods' => ['directdebit']],
        ]);
        $membership = $this->membershipFor($gym);

        $this->runBilling();

        $this->assertSame(1, $membership->payments()->count());
    }

    #[Test]
    public function contracts_are_renewed_without_creating_payments(): void
    {
        $membership = $this->membershipFor(Gym::factory()->withoutEnabledPaymentMethods()->create(), [
            'start_date' => '2025-09-25',
            'end_date' => '2026-09-24',
        ]);

        $this->runBilling();

        $this->assertNotSame('2026-09-24', $membership->fresh()->end_date?->toDateString());
        $this->assertSame(0, $membership->payments()->count());
    }

    #[Test]
    public function skipped_periods_are_billed_once_a_method_is_enabled(): void
    {
        $gym = Gym::factory()->withoutEnabledPaymentMethods()->create();
        $membership = $this->membershipFor($gym, ['start_date' => '2026-07-24']);

        $this->runBilling();
        $this->assertSame(0, $membership->payments()->count());

        $gym->updateStandardPaymentMethod('sepa_direct_debit', true);
        $this->runBilling();

        $this->assertSame(3, $membership->payments()->count());
    }

    #[Test]
    public function the_dunning_run_skips_gyms_without_an_enabled_method(): void
    {
        Gym::factory()->withoutEnabledPaymentMethods()->create();
        $billed = Gym::factory()->create();

        $this->mock(DunningService::class)
            ->shouldReceive('processGym')
            ->once()
            ->withArgs(fn (Gym $gym) => $gym->is($billed))
            ->andReturn(['escalated' => 0, 'skipped' => 0, 'reset' => 0, 'undeliverable' => 0, 'notices' => []]);

        $this->artisan('dunning:process')->assertSuccessful();
    }

    #[Test]
    public function the_daily_process_reports_gyms_with_suspended_billing(): void
    {
        $gym = Gym::factory()->withoutEnabledPaymentMethods()->create();

        $this->artisan('memberships:daily-process', ['--skip-status' => true, '--skip-payments' => true])
            ->expectsOutputToContain("#{$gym->id} {$gym->name}")
            ->assertExitCode(0);
    }
}
