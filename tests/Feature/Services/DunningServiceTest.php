<?php

namespace Tests\Feature\Services;

use App\Models\CollectionCase;
use App\Models\DunningNotice;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Payment;
use App\Services\DunningService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DunningServiceTest extends TestCase
{
    use RefreshDatabase;

    private DunningService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(DunningService::class);
    }

    private function gym(array $settings = []): Gym
    {
        $gym = Gym::factory()->create();

        if ($settings !== []) {
            $gym->update(['inkasso_settings' => array_merge($gym->inkasso_settings, $settings)]);
            $gym->refresh();
        }

        return $gym;
    }

    private function overduePayment(
        Member $member,
        float $amount = 49.99,
        int $daysOverdue = 30,
        ?int $executedDaysAgo = null,
    ): Payment {
        return Payment::create([
            'gym_id' => $member->gym_id,
            'member_id' => $member->id,
            'amount' => $amount,
            'currency' => 'EUR',
            'description' => 'Mitgliedsbeitrag',
            'status' => 'pending',
            'due_date' => Carbon::today()->subDays($daysOverdue),
            'execution_date' => $executedDaysAgo === null ? null : Carbon::today()->subDays($executedDaysAgo),
        ]);
    }

    public function test_it_escalates_to_level_one_after_the_configured_waiting_time(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, daysOverdue: 10);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertNotNull($notice);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $notice->level);
        $this->assertEquals(0.0, (float) $notice->fee);
        $this->assertSame('overdue', $member->fresh()->status);

        // The reminder is a courtesy notice: no fee is booked against the member.
        $this->assertSame(0, Payment::where('member_id', $member->id)
            ->where('payment_method', 'dunning_fee')
            ->count());
    }

    public function test_an_execution_date_after_the_due_date_delays_the_first_level(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        // Due 20 days ago, but only executed 3 days ago: the reminder counts
        // from the execution and its 7 day waiting time has not elapsed yet.
        $this->overduePayment($member, daysOverdue: 20, executedDaysAgo: 3);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
    }

    public function test_an_execution_date_after_the_due_date_triggers_once_its_waiting_time_elapsed(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        $this->overduePayment($member, daysOverdue: 40, executedDaysAgo: 10);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertNotNull($notice);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $notice->level);
    }

    public function test_an_execution_date_before_the_due_date_keeps_the_due_date(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        // Executed before it was due, so the due date stays in charge and its
        // 7 day waiting time has not elapsed yet.
        $this->overduePayment($member, daysOverdue: 3, executedDaysAgo: 20);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
    }

    public function test_without_an_execution_date_the_due_date_is_used(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        $this->overduePayment($member, daysOverdue: 10, executedDaysAgo: null);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertNotNull($notice);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $notice->level);
    }

    public function test_the_oldest_overdue_payment_is_measured_by_the_same_reference(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        // Earlier due date, but executed late, so it started running last.
        $lateExecution = $this->overduePayment($member, daysOverdue: 60, executedDaysAgo: 8);
        // Later due date and no execution, so this one became overdue first.
        $earliest = $this->overduePayment($member, daysOverdue: 30);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertNotNull($notice);
        $this->assertSame($earliest->id, $notice->payment_id);
        $this->assertNotSame($lateExecution->id, $notice->payment_id);
    }

    public function test_it_does_not_escalate_before_the_waiting_time_elapsed(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        // Level 1 triggers after 7 days by default.
        $this->overduePayment($member, daysOverdue: 3);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
        $this->assertSame(0, $member->fresh()->current_dunning_level);
    }

    public function test_it_escalates_step_by_step_and_books_the_configured_fee(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, daysOverdue: 60);

        // Level 1 - no fee.
        $this->service->escalate($member->fresh(), $gym);

        // Level 2 triggers 14 days after the previous notice.
        DunningNotice::where('member_id', $member->id)->update(['triggered_at' => Carbon::now()->subDays(20)]);
        $second = $this->service->escalate($member->fresh(), $gym);

        $this->assertSame(DunningNotice::LEVEL_FIRST_NOTICE, $second->level);
        $this->assertEquals(5.0, (float) $second->fee);

        // The fee becomes an additional open claim.
        $feePayment = Payment::where('member_id', $member->id)
            ->where('payment_method', 'dunning_fee')
            ->first();

        $this->assertNotNull($feePayment);
        $this->assertEquals(5.0, (float) $feePayment->amount);
        $this->assertSame('pending', $feePayment->status);
        // The claim is labelled in the payment tables instead of showing the raw key.
        $this->assertSame('Mahngebühr', $feePayment->payment_method_text);
    }

    public function test_level_three_counts_from_level_two_with_the_default_levels(): void
    {
        $gym = $this->gym();

        $this->assertSame(
            [1 => '2026-12-02', 2 => '2026-12-16', 3 => '2026-12-30'],
            $this->datesOfDailyRuns($gym, dueDate: '2026-11-25'),
        );
    }

    public function test_level_three_counts_from_level_two_with_configured_levels(): void
    {
        $levels = Gym::DEFAULT_DUNNING_LEVELS;
        $levels[0]['trigger_days'] = 3;
        $levels[1]['trigger_days'] = 7;
        $levels[2]['trigger_days'] = 9;

        $gym = $this->gym(['active' => true, 'levels' => $levels]);

        $this->assertSame(
            [1 => '2026-12-10', 2 => '2026-12-17', 3 => '2026-12-26'],
            $this->datesOfDailyRuns($gym, dueDate: '2026-12-07'),
        );
    }

    /**
     * Run the dunning process once a day, like the scheduler does, and return
     * the date each level was reached on.
     *
     * @return array<int, string>
     */
    private function datesOfDailyRuns(Gym $gym, string $dueDate, int $days = 45): array
    {
        $firstRun = Carbon::parse($dueDate)->setTime(6, 0);
        $this->travelTo($firstRun);

        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, daysOverdue: 0);

        for ($day = 0; $day <= $days; $day++) {
            $this->travelTo($firstRun->copy()->addDays($day));
            $this->service->processGym($gym);
        }

        return $member->dunningNotices()
            ->get()
            ->mapWithKeys(fn (DunningNotice $notice) => [$notice->level => $notice->triggered_at->toDateString()])
            ->all();
    }

    public function test_it_never_escalates_beyond_level_three(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, daysOverdue: 90);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subDays(60),
        ]);

        // Level 4 is the handover and must only happen explicitly.
        $this->assertNull($this->service->escalate($member->fresh(), $gym));
        $this->assertSame(DunningNotice::LEVEL_SECOND_NOTICE, $member->fresh()->current_dunning_level);
    }

    public function test_it_does_not_escalate_while_the_member_is_in_collection(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, daysOverdue: 60);

        CollectionCase::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'case_number' => 'CASE-2026-0001',
            'status' => CollectionCase::STATUS_IN_PROGRESS,
            'handed_over_at' => Carbon::now()->subDay(),
        ]);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
    }

    public function test_dry_run_does_not_persist_anything(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, daysOverdue: 30);

        $this->service->escalate($member->fresh(), $gym, dryRun: true);

        $this->assertSame(0, DunningNotice::count());
        $this->assertSame(0, Payment::where('payment_method', 'dunning_fee')->count());
    }

    public function test_ready_for_collection_flags_members_below_the_minimum_amount(): void
    {
        $gym = $this->gym(['min_amount' => 10.0]);
        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($member, amount: 8.5, daysOverdue: 60);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subDays(10),
        ]);

        $rows = $this->service->readyForCollection($gym);

        $this->assertCount(1, $rows);
        $this->assertSame('Unter Mindestbetrag', $rows[0]['block']);
    }

    public function test_ready_for_collection_flags_minors_without_legal_guardian(): void
    {
        $gym = $this->gym(['include_minors' => false]);
        $member = Member::factory()->create([
            'gym_id' => $gym->id,
            'birth_date' => Carbon::today()->subYears(16),
        ]);
        $this->overduePayment($member, amount: 119.98, daysOverdue: 60);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subDays(10),
        ]);

        $rows = $this->service->readyForCollection($gym);

        $this->assertSame('Minderjährig', $rows[0]['block']);
    }

    public function test_ready_for_collection_returns_eligible_members_without_blocker(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'birth_date' => Carbon::today()->subYears(30)]);
        $this->overduePayment($member, amount: 99.98, daysOverdue: 60);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subDays(10),
        ]);

        $rows = $this->service->readyForCollection($gym);

        $this->assertNull($rows[0]['block']);
        $this->assertEquals(99.98, $rows[0]['open_amount']);
    }

    public function test_ready_for_collection_is_scoped_to_the_gym(): void
    {
        $gym = $this->gym();
        $otherGym = $this->gym();
        $foreign = Member::factory()->create(['gym_id' => $otherGym->id]);
        $this->overduePayment($foreign, amount: 99.98, daysOverdue: 60);

        DunningNotice::create([
            'gym_id' => $otherGym->id,
            'member_id' => $foreign->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subDays(10),
        ]);

        $this->assertSame([], $this->service->readyForCollection($gym));
    }

    public function test_failed_payments_are_dunned(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, daysOverdue: 10)->update([
            'status' => 'failed',
            'mollie_payment_id' => 'tr_failed',
            'mollie_status' => 'failed',
        ]);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertNotNull($notice);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $notice->level);
    }

    public function test_expired_payments_are_not_dunned(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, daysOverdue: 30)->update([
            'status' => 'expired',
            'mollie_payment_id' => 'tr_expired',
            'mollie_status' => 'expired',
        ]);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
        $this->assertCount(0, $this->service->membersWithOverduePayments($gym));
    }

    public function test_a_payment_mollie_is_still_processing_is_not_dunned(): void
    {
        $gym = $this->gym();

        foreach (['open', 'pending'] as $mollieStatus) {
            $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
            $this->overduePayment($member, daysOverdue: 30)->update([
                'mollie_payment_id' => 'tr_'.$mollieStatus,
                'mollie_status' => $mollieStatus,
            ]);

            $this->assertNull($this->service->escalate($member->fresh(), $gym));
            $this->assertCount(0, $this->service->membersWithOverduePayments($gym));
        }
    }

    public function test_an_open_payment_link_without_mollie_status_is_dunned(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        // Payment links only carry the link id; the member has to act on them.
        $this->overduePayment($member, daysOverdue: 10)->update([
            'payment_method' => 'mollie_paymentlink',
            'mollie_payment_id' => 'pl_link',
            'mollie_status' => null,
        ]);

        $this->assertNotNull($this->service->escalate($member->fresh(), $gym));
    }

    public function test_the_dunned_total_leaves_out_payments_in_processing(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, amount: 30.00, daysOverdue: 40);
        $this->overduePayment($member, amount: 20.00, daysOverdue: 10)->update([
            'mollie_payment_id' => 'tr_processing',
            'mollie_status' => 'pending',
        ]);

        $this->assertSame(30.0, (float) $member->payments()->dunnable()->sum('amount'));
    }

    public function test_the_run_resets_members_who_settled_their_claims(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $payment = $this->overduePayment($member, daysOverdue: 10);

        $this->service->escalate($member->fresh(), $gym);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $member->fresh()->current_dunning_level);
        $this->assertSame('overdue', $member->fresh()->status);

        $payment->update(['status' => 'paid', 'paid_date' => now()]);

        $result = $this->service->processGym($gym);

        $this->assertSame(1, $result['reset']);
        $this->assertSame(0, $member->fresh()->current_dunning_level);
        $this->assertSame('active', $member->fresh()->status);
    }

    public function test_a_new_arrear_after_a_reset_starts_at_the_reminder_again(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_FIRST_NOTICE,
            'fee' => 5,
            'triggered_at' => Carbon::now()->subMonths(6),
            'channel' => 'email',
        ]);

        $this->service->processGym($gym);
        $this->overduePayment($member, daysOverdue: 10);

        $notice = $this->service->escalate($member->fresh(), $gym);

        $this->assertSame(DunningNotice::LEVEL_REMINDER, $notice->level);
    }

    public function test_the_run_keeps_the_level_while_a_payment_is_still_processing(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, daysOverdue: 10);
        $this->service->escalate($member->fresh(), $gym);

        // The member pays the reminder by a new direct debit that is not settled yet.
        Payment::where('member_id', $member->id)->update([
            'mollie_payment_id' => 'tr_retry',
            'mollie_status' => 'pending',
        ]);

        $this->assertSame(0, $this->service->processGym($gym)['reset']);

        // Should the debit still fail, dunning continues at the next level.
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $member->fresh()->current_dunning_level);

        Payment::where('member_id', $member->id)->update(['status' => 'paid', 'mollie_status' => 'paid']);

        $this->assertSame(1, $this->service->processGym($gym)['reset']);
        $this->assertSame(0, $member->fresh()->current_dunning_level);
    }

    public function test_the_run_does_not_reset_members_in_collection(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'blocked']);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_SECOND_NOTICE,
            'fee' => 10,
            'triggered_at' => Carbon::now()->subMonth(),
            'channel' => 'email',
        ]);

        CollectionCase::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'case_number' => 'CASE-2026-0002',
            'status' => CollectionCase::STATUS_IN_PROGRESS,
            'handed_over_at' => Carbon::now()->subDay(),
        ]);

        $this->assertSame(0, $this->service->processGym($gym)['reset']);
        $this->assertSame(DunningNotice::LEVEL_SECOND_NOTICE, $member->fresh()->current_dunning_level);
    }

    public function test_a_dry_run_counts_resets_without_persisting_them(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id]);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_REMINDER,
            'fee' => 0,
            'triggered_at' => Carbon::now()->subWeek(),
            'channel' => 'email',
        ]);

        $this->assertSame(1, $this->service->processGym($gym, dryRun: true)['reset']);
        $this->assertSame(1, DunningNotice::count());
    }

    public function test_a_member_without_a_deliverable_address_is_not_escalated(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'email' => 'm-4711'.Member::SYNTHETIC_EMAIL_DOMAIN,
        ]);
        $this->overduePayment($member, daysOverdue: 10);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));

        $result = $this->service->processGym($gym);

        $this->assertSame(0, $result['escalated']);
        $this->assertSame(1, $result['undeliverable']);
        $this->assertSame(0, DunningNotice::count());
        $this->assertSame(0, Payment::where('payment_method', 'dunning_fee')->count());
        $this->assertSame('active', $member->fresh()->status);
    }

    public function test_an_undeliverable_member_does_not_get_a_fee_at_a_later_level(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'overdue']);
        $this->overduePayment($member, daysOverdue: 40);

        // Reached the reminder while the address was still valid.
        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_REMINDER,
            'fee' => 0,
            'triggered_at' => Carbon::now()->subDays(20),
            'channel' => 'email',
        ]);

        $member->update(['email' => '']);

        $this->assertSame(1, $this->service->processGym($gym)['undeliverable']);
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $member->fresh()->current_dunning_level);
        $this->assertSame(0, Payment::where('payment_method', 'dunning_fee')->count());
    }

    public function test_undeliverable_members_are_listed_with_their_due_level(): void
    {
        $gym = $this->gym();
        $undeliverable = Member::factory()->create([
            'gym_id' => $gym->id,
            'email' => 'm-0815'.Member::SYNTHETIC_EMAIL_DOMAIN,
        ]);
        $this->overduePayment($undeliverable, amount: 30.00, daysOverdue: 10);

        // Not due yet: nothing to report.
        $notYetDue = Member::factory()->create([
            'gym_id' => $gym->id,
            'email' => 'm-0816'.Member::SYNTHETIC_EMAIL_DOMAIN,
        ]);
        $this->overduePayment($notYetDue, daysOverdue: 2);

        // Deliverable: escalated normally, not listed.
        $deliverable = Member::factory()->create(['gym_id' => $gym->id]);
        $this->overduePayment($deliverable, daysOverdue: 10);

        $rows = $this->service->undeliverableMembers($gym);

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['member']->is($undeliverable));
        $this->assertSame(DunningNotice::LEVEL_REMINDER, $rows[0]['level']);
        $this->assertSame(30.0, $rows[0]['open_amount']);
    }

    public function test_cash_payments_are_not_dunned(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, daysOverdue: 30)->update(['payment_method' => 'cash']);

        $this->assertNull($this->service->escalate($member->fresh(), $gym));
        $this->assertCount(0, $this->service->membersWithOverduePayments($gym));
    }

    public function test_cash_payments_are_left_out_of_the_dunned_total(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);
        $this->overduePayment($member, amount: 30.00, daysOverdue: 40);
        $this->overduePayment($member, amount: 20.00, daysOverdue: 40)->update(['payment_method' => 'cash']);

        $this->assertSame(30.0, (float) $member->payments()->dunnable()->sum('amount'));
    }

    public function test_an_open_cash_payment_does_not_keep_the_dunning_level(): void
    {
        $gym = $this->gym();
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'overdue']);
        $this->overduePayment($member, daysOverdue: 30)->update(['payment_method' => 'cash']);

        DunningNotice::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'level' => DunningNotice::LEVEL_REMINDER,
            'fee' => 0,
            'triggered_at' => Carbon::now()->subWeek(),
            'channel' => 'email',
        ]);

        $this->assertSame(1, $this->service->processGym($gym)['reset']);
        $this->assertSame(0, $member->fresh()->current_dunning_level);
    }
}
