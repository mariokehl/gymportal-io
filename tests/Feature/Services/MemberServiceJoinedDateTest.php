<?php

namespace Tests\Feature\Services;

use App\Models\Gym;
use App\Models\Member;
use App\Services\MemberService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * New members are counted by joined_date, not by created_at: after an import
 * from another system every member is created in the import month, while
 * joined_date holds the real start (MemberArchiveImportService).
 */
class MemberServiceJoinedDateTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->gym = Gym::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $joined, ?Gym $gym = null): Member
    {
        return Member::factory()->create(['gym_id' => ($gym ?? $this->gym)->id, 'status' => 'active', 'joined_date' => $joined]);
    }

    private function newContractsCard(array $stats): array
    {
        return collect($stats['main_stats'])->firstWhere('title', 'Neue Verträge');
    }

    #[Test]
    public function imported_members_count_in_their_joining_month_not_in_the_import_month(): void
    {
        $this->member('2019-03-01');            // imported today, joined 2019
        $this->member('2026-11-15');            // imported today, joined last month
        $this->member('2026-12-01');            // joined this month
        $this->member('2026-12-02', Gym::factory()->create()); // other gym

        $stats = app(MemberService::class)->getGymStatistics($this->gym->id);

        $this->assertSame(1, $stats['detailed_stats']['new_members_this_month']);
        $this->assertSame(1, $this->newContractsCard($stats)['value']);
    }

    #[Test]
    public function the_trend_shows_imported_members_from_their_joining_month(): void
    {
        $this->member('2026-08-10');
        $this->member('2026-11-20');

        $trends = app(MemberService::class)->getDashboardStats($this->gym->id)['trends'];

        // Jul to Dec 2026; both members were created today.
        $this->assertSame([0, 1, 1, 1, 2, 2], array_column($trends, 'active_members'));
        $this->assertSame([0, 1, 0, 0, 1, 0], array_column($trends, 'new_members'));
    }

    #[Test]
    public function the_report_counts_new_members_by_joining_date(): void
    {
        $this->member('2019-03-01');            // imported today, joined 2019
        $this->member('2026-11-30');            // joined last month
        $this->member('2026-12-01');            // first day of the period
        $this->member('2026-12-31');            // last day of the period
        $this->member('2026-12-02', Gym::factory()->create()); // other gym

        $service = app(MemberService::class);

        $this->assertSame(2, $service->getExportableStats($this->gym->id)['summary']['new_members']);
        $this->assertSame(1, $service->getExportableStats(
            $this->gym->id,
            Carbon::parse('2026-11-01')->startOfMonth(),
            Carbon::parse('2026-11-01')->endOfMonth(),
        )['summary']['new_members']);
    }
}
