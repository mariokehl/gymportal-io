<?php

namespace Tests\Feature\Services;

use App\Exceptions\MembershipAlreadyCancelledException;
use App\Exceptions\MembershipNotResumableException;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two requests for the same contract change (a double tap, a retried agent
 * call) each load the membership before either has written. The service
 * checks again on the locked row, so the second one changes nothing.
 */
class MembershipServiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Membership $membership;

    protected function setUp(): void
    {
        parent::setUp();

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'commitment_months' => 12]);
        $member = Member::factory()->create(['gym_id' => $gym->id, 'status' => 'active']);

        $this->membership = Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->subMonths(3)->toDateString(),
            'status' => 'active',
            'notes' => 'Vertrag am Tresen abgeschlossen',
        ]);
    }

    #[Test]
    public function a_second_ordinary_cancellation_of_the_same_contract_is_refused(): void
    {
        $service = app(MembershipService::class);
        $stale = Membership::find($this->membership->id);

        $service->cancelOrdinary($this->membership, today()->addMonths(9), 'Umzug', 'Gekündigt (erste Anfrage)');
        $received = $this->membership->fresh()->cancellation_received_at->toDateTimeString();
        $this->travel(5)->minutes();

        try {
            $service->cancelOrdinary($stale, today()->addMonths(10), 'Sonstiges', 'Gekündigt (zweite Anfrage)');
            $this->fail('The second cancellation was accepted.');
        } catch (MembershipAlreadyCancelledException) {
        }

        $fresh = $this->membership->fresh();
        $this->assertSame(today()->addMonths(9)->toDateString(), substr((string) $fresh->getRawOriginal('cancellation_date'), 0, 10));
        $this->assertSame($received, $fresh->cancellation_received_at->toDateTimeString());
        $this->assertSame("Vertrag am Tresen abgeschlossen\nGekündigt (erste Anfrage)", $fresh->notes);
    }

    #[Test]
    public function a_second_resume_of_the_same_contract_is_refused(): void
    {
        $this->membership->update([
            'status' => 'paused',
            'pause_start_date' => today()->subWeek(),
            'pause_end_date' => today()->addWeeks(3),
        ]);
        $service = app(MembershipService::class);
        $stale = Membership::find($this->membership->id);

        $service->resume($this->membership);

        $this->expectException(MembershipNotResumableException::class);

        try {
            $service->resume($stale);
        } finally {
            $this->assertSame(1, substr_count((string) $this->membership->fresh()->notes, 'Wieder aufgenommen'));
        }
    }
}
