<?php

namespace Tests\Feature\Pwa;

use App\Mail\AddonBookingConfirmationMail;
use App\Mail\AddonCancellationConfirmationMail;
use App\Models\Addon;
use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Add-ons booked by the member in the app: who may book, what the first and
 * every further booking costs, and that nobody is charged on stale terms.
 */
class MemberAddonControllerTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private MembershipPlan $plan;

    private Membership $membership;

    private Addon $addon;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-20 10:00:00');
        Mail::fake();

        $gym = Gym::factory()->create();
        $this->member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $this->membership = Membership::factory()->create([
            'member_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => '2026-02-01',
        ]);
        $this->addon = Addon::factory()->usageFlatRate()->create([
            'gym_id' => $gym->id,
            'name' => 'Getränke-Flat',
            'price' => 8.62,
            'trial_rest_of_month' => true,
        ]);
        $this->plan->addons()->attach($this->addon->id, ['mode' => 'optional']);

        PaymentMethod::create([
            'member_id' => $this->member->id,
            'type' => 'sepa_direct_debit',
            'status' => 'active',
            'is_default' => true,
            'requires_mandate' => true,
            'sepa_mandate_status' => 'active',
            'iban' => 'DE89370400440532011234',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function url(?Membership $membership = null): string
    {
        return '/api/pwa/member/memberships/'.($membership ?? $this->membership)->id.'/addons';
    }

    private function asMember(string $ability = 'full'): static
    {
        $token = $this->member->createToken('test', ['member-pwa', $ability])->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * Book on the terms the API currently offers.
     */
    private function book(array $overrides = []): TestResponse
    {
        $offer = $this->asMember()->getJson($this->url())->assertOk()->json('data.addons.0');

        return $this->postBooking(array_merge($offer['quote'] ?? [], $overrides));
    }

    private function postBooking(array $terms): TestResponse
    {
        return $this->asMember()->postJson($this->url(), array_merge([
            'addon_id' => $this->addon->id,
            'price' => 8.62,
            'due_now' => 0,
            'trial_granted' => true,
            'first_billing_date' => '2026-11-01',
        ], $terms));
    }

    /**
     * An earlier booking that already ended.
     */
    private function endedBooking(?Membership $membership = null, array $pivot = []): void
    {
        ($membership ?? $this->membership)->addons()->attach($this->addon->id, array_merge([
            'mode' => 'optional',
            'price' => 8.62,
            'created_at' => '2026-05-10 09:00:00',
            'cancelled_at' => '2026-06-05 09:00:00',
            'cancellation_effective_at' => '2026-06-30',
        ], $pivot));
    }

    private function runBilling(): void
    {
        $this->artisan('memberships:process-payments', ['--days' => 14])->assertSuccessful();
    }

    private function addonPayments()
    {
        return Payment::where('metadata->addon_id', $this->addon->id)->orderBy('due_date')->get();
    }

    #[Test]
    public function the_first_booking_is_offered_with_a_free_rest_of_the_month(): void
    {
        GymLegalUrl::create([
            'gym_id' => $this->member->gym_id,
            'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS,
            'url' => 'https://example.com/agb',
        ]);

        $this->asMember()->getJson($this->url())
            ->assertOk()
            ->assertJsonCount(1, 'data.addons')
            ->assertJsonPath('data.addons.0.status', 'available')
            ->assertJsonPath('data.addons.0.weekly_price', 1.99)
            ->assertJsonPath('data.addons.0.quote.trial_granted', true)
            ->assertJsonPath('data.addons.0.quote.trial_ends_at', '2026-10-31')
            ->assertJsonPath('data.addons.0.quote.first_billing_date', '2026-11-01')
            ->assertJsonPath('data.payment_account', 'DE•• 1234')
            ->assertJsonPath('data.terms_url', 'https://example.com/agb')
            ->assertJsonPath('data.withdrawal_url', null);

        $this->assertEquals(0, $this->asMember()->getJson($this->url())->json('data.addons.0.quote.due_now'));
    }

    #[Test]
    public function an_iban_stored_with_spaces_is_masked_correctly(): void
    {
        DB::table('payment_methods')->update(['iban' => 'DE75 6535 3435 7664 86']);

        $this->asMember()->getJson($this->url())->assertJsonPath('data.payment_account', 'DE•• 6486');
    }

    #[Test]
    public function the_first_booking_is_free_until_the_end_of_the_month(): void
    {
        $this->book()
            ->assertCreated()
            ->assertJsonCount(1, 'data.addons')
            ->assertJsonPath('data.addons.0.status', 'active')
            ->assertJsonPath('data.addons.0.trial_ends_at', '2026-10-31')
            ->assertJsonPath('data.addons.0.next_billing_date', '2026-11-01');

        $this->assertCount(0, $this->addonPayments());
        $this->assertTrue($this->member->hasActiveAddon($this->addon->id));

        $this->runBilling();

        $payments = $this->addonPayments();
        $this->assertCount(1, $payments);
        $this->assertSame('2026-11-01', $payments[0]->due_date->toDateString());
        $this->assertEquals(8.62, (float) $payments[0]->amount);
    }

    #[Test]
    public function a_further_booking_is_charged_pro_rata_at_once(): void
    {
        $this->endedBooking();

        $this->book()->assertCreated()->assertJsonPath('data.addons.0.trial_ends_at', null);

        // 20.10. to 31.10. are 12 of 31 days.
        $payments = $this->addonPayments();
        $this->assertCount(1, $payments);
        $this->assertEquals(3.34, (float) $payments[0]->amount);
        $this->assertSame('2026-10-20', $payments[0]->due_date->toDateString());
        $this->assertSame('sepa_direct_debit', $payments[0]->payment_method);

        // The ended booking is reopened, not duplicated.
        $booking = $this->membership->addons()->get();
        $this->assertCount(1, $booking);
        $this->assertNull($booking[0]->pivot->cancelled_at);
        $this->assertSame($payments[0]->id, $booking[0]->pivot->payment_id);

        $this->runBilling();

        $this->assertSame(
            ['2026-10-20', '2026-11-01'],
            $this->addonPayments()->map(fn ($p) => $p->due_date->toDateString())->all()
        );
    }

    #[Test]
    public function a_booking_on_an_earlier_contract_uses_up_the_free_month(): void
    {
        $old = Membership::factory()->create([
            'member_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'status' => 'expired',
        ]);
        $this->endedBooking($old, ['cancellation_effective_at' => null, 'cancelled_at' => null]);

        $this->asMember()->getJson($this->url())
            ->assertJsonPath('data.addons.0.quote.trial_granted', false)
            ->assertJsonPath('data.addons.0.quote.due_now', 3.34)
            ->assertJsonPath('data.addons.0.quote.due_now_until', '2026-10-31');
    }

    #[Test]
    public function an_addon_without_trial_is_charged_from_the_first_booking(): void
    {
        $this->addon->update(['trial_rest_of_month' => false]);

        $this->book()->assertCreated();

        $this->assertEquals(3.34, (float) $this->addonPayments()[0]->amount);
    }

    #[Test]
    public function a_booking_on_the_billing_day_is_charged_once_in_full(): void
    {
        $this->endedBooking();
        Carbon::setTestNow('2026-11-01 10:00:00');

        $this->book()->assertCreated();
        $this->runBilling();

        $payments = $this->addonPayments();
        $this->assertCount(1, $payments);
        $this->assertEquals(8.62, (float) $payments[0]->amount);
        $this->assertSame('2026-11-01', $payments[0]->due_date->toDateString());
    }

    #[Test]
    public function a_period_that_was_already_charged_is_not_charged_again(): void
    {
        $this->endedBooking(pivot: ['cancellation_effective_at' => '2026-10-10']);
        Payment::create([
            'gym_id' => $this->member->gym_id,
            'membership_id' => $this->membership->id,
            'member_id' => $this->member->id,
            'amount' => 8.62,
            'currency' => 'EUR',
            'description' => 'Add-on',
            'status' => 'paid',
            'due_date' => '2026-10-01',
            'metadata' => ['payment_type' => 'addon_recurring', 'addon_id' => $this->addon->id],
        ]);

        $this->book()->assertCreated();

        $this->assertCount(1, $this->addonPayments());
    }

    #[Test]
    public function a_charge_voided_by_the_cancellation_is_created_again_after_rebooking(): void
    {
        $this->endedBooking(pivot: ['cancellation_effective_at' => '2026-10-19']);
        $voided = Payment::create([
            'gym_id' => $this->member->gym_id,
            'membership_id' => $this->membership->id,
            'member_id' => $this->member->id,
            'amount' => 8.62,
            'currency' => 'EUR',
            'description' => 'Add-on',
            'status' => 'canceled',
            'due_date' => '2026-11-01',
            'metadata' => ['addon_id' => $this->addon->id, 'canceled_reason' => 'addon_cancelled'],
        ]);
        $voided->forceFill(['created_at' => '2026-10-18 06:00:00'])->save();

        $this->book()->assertCreated();
        $this->runBilling();
        $this->runBilling();

        $this->assertSame(1, $this->addonPayments()
            ->filter(fn ($p) => $p->due_date->toDateString() === '2026-11-01' && $p->status !== 'canceled')
            ->count());
    }

    #[Test]
    public function billing_dates_follow_the_contract_start_day(): void
    {
        $this->membership->update(['start_date' => '2026-02-15']);

        // The 15.10. period is running, the next charge after October is 15.11.
        $this->asMember()->getJson($this->url())
            ->assertJsonPath('data.addons.0.quote.first_billing_date', '2026-11-15');
    }

    #[Test]
    public function it_cannot_be_booked_twice(): void
    {
        $this->book()->assertCreated();

        $this->postBooking([])->assertStatus(422);
        $this->assertCount(1, $this->membership->addons()->get());
    }

    #[Test]
    public function changed_terms_have_to_be_confirmed_again(): void
    {
        $this->book(['price' => 7.50])->assertStatus(409);
        $this->book(['first_billing_date' => '2026-12-01'])->assertStatus(409);

        // The member saw the free month but is not entitled to it.
        $this->endedBooking();
        $this->postBooking([])->assertStatus(409);

        $this->assertCount(0, $this->addonPayments());
    }

    #[Test]
    public function a_cancelled_addon_is_shown_until_it_ends_and_not_offered(): void
    {
        $this->endedBooking(pivot: ['cancellation_effective_at' => '2026-10-31']);

        $this->asMember()->getJson($this->url())
            ->assertJsonCount(1, 'data.addons')
            ->assertJsonPath('data.addons.0.status', 'ending')
            ->assertJsonPath('data.addons.0.active_until', '2026-10-31')
            ->assertJsonPath('data.addons.0.next_billing_date', null);
    }

    #[Test]
    public function an_included_addon_is_shown_as_included(): void
    {
        $this->membership->addons()->attach($this->addon->id, ['mode' => 'included', 'price' => 0]);

        $this->asMember()->getJson($this->url())
            ->assertJsonCount(1, 'data.addons')
            ->assertJsonPath('data.addons.0.status', 'included')
            ->assertJsonPath('data.addons.0.next_billing_date', null);
    }

    public static function exclusions(): array
    {
        return [
            'not assigned to the plan' => [fn (self $t) => $t->plan->addons()->detach()],
            'included in the plan' => [fn (self $t) => $t->plan->addons()->updateExistingPivot($t->addon->id, ['mode' => 'included'])],
            'inactive add-on' => [fn (self $t) => $t->addon->update(['is_active' => false])],
            'one-time add-on' => [fn (self $t) => $t->addon->update(['billing_type' => 'one_time'])],
            'no usage service' => [fn (self $t) => $t->addon->update(['service_type' => 'additional'])],
            'other payment method on the add-on' => [fn (self $t) => $t->addon->update(['payment_method' => 'cash'])],
            'yearly plan' => [fn (self $t) => $t->plan->update(['billing_cycle' => 'yearly'])],
            'cancelled contract' => [fn (self $t) => $t->membership->update(['cancellation_date' => '2026-12-31'])],
            'paused contract' => [fn (self $t) => $t->membership->update(['status' => 'paused'])],
            'contract not started' => [fn (self $t) => $t->membership->update(['start_date' => '2026-11-01'])],
            'cash payer' => [fn (self $t) => $t->member->paymentMethods()->update(['type' => 'cash'])],
            'pending mandate' => [fn (self $t) => $t->member->paymentMethods()->update(['sepa_mandate_status' => 'pending'])],
            'inactive payment method' => [fn (self $t) => $t->member->paymentMethods()->update(['status' => 'failed'])],
        ];
    }

    #[Test]
    #[DataProvider('exclusions')]
    public function it_is_neither_offered_nor_booked(\Closure $change): void
    {
        $change($this);

        $this->asMember()->getJson($this->url())->assertOk()->assertJsonCount(0, 'data.addons');
        $this->postBooking([])->assertStatus(422);
        $this->assertCount(0, $this->membership->addons()->get());
    }

    /**
     * Let the contract start next month, with a free period running until then.
     */
    private function precedeWithFreePeriod(): Membership
    {
        $freePeriod = Membership::factory()->create([
            'member_id' => $this->member->id,
            'membership_plan_id' => MembershipPlan::factory()->create([
                'gym_id' => $this->member->gym_id,
                'is_free_trial_plan' => true,
            ])->id,
            'start_date' => '2026-10-15',
            'end_date' => '2026-10-31',
        ]);
        $this->membership->update([
            'start_date' => '2026-11-01',
            'linked_free_membership_id' => $freePeriod->id,
        ]);

        return $freePeriod;
    }

    #[Test]
    public function an_addon_can_be_booked_during_the_free_period_before_the_contract(): void
    {
        $this->precedeWithFreePeriod();

        $this->book()
            ->assertCreated()
            ->assertJsonPath('data.addons.0.status', 'active')
            ->assertJsonPath('data.addons.0.trial_ends_at', '2026-10-31')
            ->assertJsonPath('data.addons.0.next_billing_date', '2026-11-01');

        $this->runBilling();
        $this->assertCount(0, $this->addonPayments());

        // The billing run only covers contracts that have started.
        Carbon::setTestNow('2026-11-01 10:00:00');
        $this->runBilling();

        $payments = $this->addonPayments();
        $this->assertCount(1, $payments);
        $this->assertSame('2026-11-01', $payments[0]->due_date->toDateString());
        $this->assertEquals(8.62, (float) $payments[0]->amount);
    }

    #[Test]
    public function without_a_free_month_the_days_until_the_contract_starts_are_charged_at_once(): void
    {
        $this->precedeWithFreePeriod();
        $this->addon->update(['trial_rest_of_month' => false]);

        $this->asMember()->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('data.addons.0.quote.trial_granted', false)
            ->assertJsonPath('data.addons.0.quote.due_now', 3.34)
            ->assertJsonPath('data.addons.0.quote.due_now_until', '2026-10-31')
            ->assertJsonPath('data.addons.0.quote.first_billing_date', '2026-11-01');

        $this->book()->assertCreated();

        // 20.10. to 31.10. are 12 of 31 days.
        $payments = $this->addonPayments();
        $this->assertCount(1, $payments);
        $this->assertEquals(3.34, (float) $payments[0]->amount);
        $this->assertSame('2026-10-20', $payments[0]->due_date->toDateString());

        Carbon::setTestNow('2026-11-01 10:00:00');
        $this->runBilling();

        $payments = $this->addonPayments();
        $this->assertCount(2, $payments);
        $this->assertSame('2026-11-01', $payments[1]->due_date->toDateString());
        $this->assertEquals(8.62, (float) $payments[1]->amount);
    }

    #[Test]
    public function an_addon_charged_until_the_contract_starts_can_be_cancelled_to_that_date(): void
    {
        $this->precedeWithFreePeriod();
        $this->addon->update(['trial_rest_of_month' => false]);

        $this->book()->assertCreated()->assertJsonPath('data.addons.0.cancellable_to', '2026-10-31');
        $this->cancel('2026-10-31')->assertOk();

        Carbon::setTestNow('2026-11-01 10:00:00');
        $this->runBilling();

        $this->assertCount(1, $this->addonPayments());
    }

    #[Test]
    public function a_free_period_longer_than_a_month_is_charged_once_until_the_contract_starts(): void
    {
        $this->precedeWithFreePeriod()->update(['end_date' => '2026-12-31']);
        $this->membership->update(['start_date' => '2027-01-01']);
        $this->addon->update(['trial_rest_of_month' => false]);

        // 73 days until 31.12. at the daily rate of December (31 days).
        $this->book()->assertCreated();
        $this->assertEquals(20.30, (float) $this->addonPayments()[0]->amount);

        // Booked again after it was ended early: those days are already paid.
        $this->membership->addons()->updateExistingPivot($this->addon->id, [
            'cancelled_at' => '2026-10-25 09:00:00',
            'cancellation_effective_at' => '2026-10-31',
        ]);
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->book()->assertCreated();
        $this->assertCount(1, $this->addonPayments());
    }

    #[Test]
    public function a_free_period_that_has_not_started_allows_no_booking(): void
    {
        $this->precedeWithFreePeriod()->update(['start_date' => '2026-10-21']);

        $this->asMember()->getJson($this->url())->assertOk()->assertJsonCount(0, 'data.addons');
        $this->postBooking([])->assertStatus(422);
    }

    #[Test]
    public function a_deleted_free_period_falls_back_to_the_contract_start(): void
    {
        $this->precedeWithFreePeriod()->delete();

        $this->asMember()->getJson($this->url())->assertOk()->assertJsonCount(0, 'data.addons');
        $this->postBooking([])->assertStatus(422);

        Carbon::setTestNow('2026-11-01 10:00:00');

        $this->asMember()->getJson($this->url())->assertOk()->assertJsonCount(1, 'data.addons');
    }

    #[Test]
    public function an_anonymous_session_sees_no_offers_and_cannot_book(): void
    {
        $this->asMember('anonymous')->getJson($this->url())
            ->assertOk()
            ->assertJsonCount(0, 'data.addons')
            ->assertJsonPath('data.payment_account', null);

        $this->asMember('anonymous')->postJson($this->url(), ['addon_id' => $this->addon->id])->assertStatus(403);
    }

    #[Test]
    public function a_membership_of_another_member_is_not_found(): void
    {
        $foreign = Membership::factory()->create(['membership_plan_id' => $this->plan->id]);

        $this->asMember()->getJson($this->url($foreign))->assertNotFound();
        $this->asMember()->postJson($this->url($foreign), [
            'addon_id' => $this->addon->id,
            'price' => 8.62,
            'due_now' => 0,
            'trial_granted' => true,
            'first_billing_date' => '2026-11-01',
        ])->assertNotFound();
    }

    private function cancel(string $effectiveAt): TestResponse
    {
        return $this->asMember()->deleteJson($this->url().'/'.$this->addon->id, ['effective_at' => $effectiveAt]);
    }

    private function runningBooking(array $pivot = []): void
    {
        $this->membership->addons()->attach($this->addon->id, array_merge([
            'mode' => 'optional',
            'price' => 8.62,
            'trial_granted' => false,
            'created_at' => '2026-05-10 09:00:00',
        ], $pivot));
    }

    #[Test]
    public function a_cancellation_in_the_free_month_costs_nothing(): void
    {
        $this->book()->assertCreated()->assertJsonPath('data.addons.0.cancellable_to', '2026-10-31');
        $this->runBilling();

        $this->cancel('2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.addons.0.status', 'ending')
            ->assertJsonPath('data.addons.0.active_until', '2026-10-31')
            ->assertJsonPath('data.addons.0.cancellable_to', null);

        $this->runBilling();
        $this->assertSame(['canceled'], $this->addonPayments()->pluck('status')->all());
        $this->assertTrue($this->member->hasActiveAddon($this->addon->id));

        Carbon::setTestNow('2026-11-01 10:00:00');
        $this->assertFalse($this->member->hasActiveAddon($this->addon->id));

        // Booking again is possible, but no longer free.
        $this->asMember()->getJson($this->url())
            ->assertJsonPath('data.addons.0.status', 'available')
            ->assertJsonPath('data.addons.0.quote.trial_granted', false);
    }

    #[Test]
    public function a_cancellation_takes_effect_at_the_end_of_the_billing_period(): void
    {
        $this->membership->update(['start_date' => '2026-02-15']);
        $this->runningBooking();

        // Paid from 15.10. to 14.11., so the member keeps the add-on until then.
        $this->cancel('2026-10-31')->assertStatus(409);
        $this->cancel('2026-11-14')->assertOk();
    }

    #[Test]
    public function a_charge_already_being_collected_extends_the_addon_by_its_period(): void
    {
        $this->runningBooking();
        Carbon::setTestNow('2026-10-30 10:00:00');
        Payment::create([
            'gym_id' => $this->member->gym_id,
            'membership_id' => $this->membership->id,
            'member_id' => $this->member->id,
            'amount' => 8.62,
            'currency' => 'EUR',
            'description' => 'Add-on',
            'status' => 'pending',
            'mollie_payment_id' => 'tr_test',
            'due_date' => '2026-11-01',
            'metadata' => ['payment_type' => 'addon_recurring', 'addon_id' => $this->addon->id],
        ]);

        $this->cancel('2026-11-30')->assertOk()->assertJsonPath('data.addons.0.active_until', '2026-11-30');
        $this->assertSame('pending', $this->addonPayments()[0]->status);
    }

    #[Test]
    public function cancelling_does_not_depend_on_the_rules_for_booking(): void
    {
        $this->runningBooking();
        $this->member->paymentMethods()->update(['type' => 'cash']);
        $this->plan->addons()->detach();

        $this->cancel('2026-10-31')->assertOk();
    }

    #[Test]
    public function it_cannot_be_cancelled_twice_or_when_included_or_not_booked(): void
    {
        $this->cancel('2026-10-31')->assertStatus(422);

        $this->runningBooking();
        $this->cancel('2026-10-31')->assertOk();
        $this->cancel('2026-10-31')->assertStatus(422);

        $this->membership->addons()->detach();
        $this->runningBooking(['mode' => 'included', 'price' => 0]);
        $this->cancel('2026-10-31')->assertStatus(422);
    }

    #[Test]
    public function only_the_verified_member_can_cancel(): void
    {
        $this->runningBooking();

        $this->asMember('anonymous')->getJson($this->url())->assertJsonPath('data.addons.0.cancellable_to', null);
        $this->asMember('anonymous')
            ->deleteJson($this->url().'/'.$this->addon->id, ['effective_at' => '2026-10-31'])
            ->assertStatus(403);
        $this->assertNull($this->membership->addons()->first()->pivot->cancelled_at);
    }

    #[Test]
    public function an_addon_of_another_member_cannot_be_cancelled(): void
    {
        $foreign = Membership::factory()->create(['membership_plan_id' => $this->plan->id]);
        $foreign->addons()->attach($this->addon->id, ['mode' => 'optional', 'price' => 8.62]);

        $this->asMember()
            ->deleteJson($this->url($foreign).'/'.$this->addon->id, ['effective_at' => '2026-10-31'])
            ->assertNotFound();
    }

    #[Test]
    public function the_first_booking_is_confirmed_by_email(): void
    {
        foreach ([GymLegalUrl::TYPE_TERMS_AND_CONDITIONS => 'agb', GymLegalUrl::TYPE_CANCELLATION_POLICY => 'widerruf'] as $type => $path) {
            GymLegalUrl::create(['gym_id' => $this->member->gym_id, 'type' => $type, 'url' => 'https://example.com/'.$path]);
        }

        $this->book()->assertCreated();

        Mail::assertSent(AddonBookingConfirmationMail::class, 1);
        Mail::assertSent(AddonBookingConfirmationMail::class, function ($mail) {
            $mail->assertTo($this->member->email);
            $mail->assertSeeInOrderInHtml([
                'Getränke-Flat', '20.10.2026, 10:00 Uhr', '8,62 €', 'Gratis bis', '31.10.2026',
                'Erste Abbuchung zum', '01.11.2026', 'DE•• 1234',
                'https://example.com/agb', 'https://example.com/widerruf',
            ]);
            $mail->assertDontSeeInHtml('Heute fällig');

            return true;
        });
    }

    #[Test]
    public function a_further_booking_is_confirmed_with_the_amount_due_now(): void
    {
        $this->endedBooking();

        $this->book()->assertCreated();

        Mail::assertSent(AddonBookingConfirmationMail::class, function ($mail) {
            $mail->assertSeeInOrderInHtml(['Heute fällig', '3,34 €', '31.10.2026', 'Nächste Abbuchung zum', '01.11.2026']);
            $mail->assertDontSeeInHtml('Gratis bis');

            return true;
        });
    }

    #[Test]
    public function a_cancellation_is_confirmed_by_email(): void
    {
        $this->runningBooking();

        $this->cancel('2026-10-31')->assertOk();

        Mail::assertSent(AddonCancellationConfirmationMail::class, 1);
        Mail::assertSent(AddonCancellationConfirmationMail::class, function ($mail) {
            $mail->assertTo($this->member->email);
            $mail->assertSeeInOrderInHtml(['Getränke-Flat', '20.10.2026, 10:00 Uhr', 'Endet am', '31.10.2026']);

            return true;
        });
    }

    #[Test]
    public function a_rejected_request_sends_no_email(): void
    {
        $this->book(['price' => 1])->assertStatus(409);
        $this->cancel('2026-10-31')->assertStatus(422);

        Mail::assertNothingSent();
    }

    #[Test]
    public function a_failed_email_does_not_undo_the_booking(): void
    {
        Mail::shouldReceive('to->send')->once()->andThrow(new \RuntimeException('SMTP down'));

        $this->book()->assertCreated();

        $this->assertTrue($this->member->hasActiveAddon($this->addon->id));
    }
}
