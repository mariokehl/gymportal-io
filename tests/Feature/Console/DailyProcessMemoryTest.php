<?php

namespace Tests\Feature\Console;

use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The daily run ran out of memory in production because it loaded all records
 * at once. It now works in chunks and must still reach every record.
 */
class DailyProcessMemoryTest extends TestCase
{
    use RefreshDatabase;

    /** One more than a chunk of the commands. */
    private const MORE_THAN_ONE_CHUNK = 201;

    private function membershipFor(Gym $gym): Membership
    {
        return Membership::factory()->create([
            'member_id' => Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active'])->id,
            'membership_plan_id' => MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'price' => 49.99,
                'billing_cycle' => 'monthly',
                'is_free_trial_plan' => false,
            ])->id,
            'start_date' => today()->toDateString(),
            'end_date' => null,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function due_payments_beyond_the_first_chunk_are_processed(): void
    {
        $membership = $this->membershipFor(Gym::factory()->create());

        for ($i = 0; $i < self::MORE_THAN_ONE_CHUNK; $i++) {
            Payment::create([
                'gym_id' => $membership->member->gym_id,
                'member_id' => $membership->member_id,
                'membership_id' => $membership->id,
                'amount' => 0,
                'status' => 'pending',
                'due_date' => today()->toDateString(),
                'description' => 'Zero amount',
            ]);
        }

        $this->artisan('memberships:process-payments', ['--days' => 0])
            ->expectsOutputToContain('Found '.self::MORE_THAN_ONE_CHUNK.' due payments')
            ->assertSuccessful();

        $this->assertSame(self::MORE_THAN_ONE_CHUNK, Payment::where('amount', 0)->where('status', 'paid')->count());
    }

    #[Test]
    public function members_beyond_the_first_chunk_are_deactivated(): void
    {
        $gym = Gym::factory()->create();
        Member::factory()->count(self::MORE_THAN_ONE_CHUNK)->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'guest_access' => false,
        ]);

        $this->artisan('memberships:update-statuses')->assertSuccessful();

        $this->assertSame(0, Member::where('status', 'active')->count());
    }

    #[Test]
    public function suspended_gyms_are_filtered_before_creating_payments(): void
    {
        $suspended = $this->membershipFor(Gym::factory()->withoutEnabledPaymentMethods()->create());
        $billed = $this->membershipFor(Gym::factory()->create());

        Artisan::call('memberships:process-payments', ['--days' => 0, '--verbose-log' => true]);

        $this->assertStringNotContainsString("membership #{$suspended->id}:", Artisan::output());
        $this->assertSame(0, $suspended->payments()->count());
        $this->assertSame(1, $billed->payments()->count());
    }

    #[Test]
    public function the_payment_history_is_not_loaded_for_all_memberships(): void
    {
        $this->membershipFor(Gym::factory()->create());

        $eagerLoads = 0;
        DB::listen(function ($query) use (&$eagerLoads) {
            if (preg_match('/from .payments. where .payments.\..membership_id. in/', $query->sql)) {
                $eagerLoads++;
            }
        });

        $this->artisan('memberships:process-payments', ['--days' => 0])->assertSuccessful();

        $this->assertSame(0, $eagerLoads);
    }

    #[Test]
    public function the_lock_of_a_killed_run_expires_before_the_next_daily_run(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'memberships:daily-process'));

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(180, $event->expiresAt);
    }
}
