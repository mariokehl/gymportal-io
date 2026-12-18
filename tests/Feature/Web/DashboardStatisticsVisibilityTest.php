<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\GymUser;
use App\Models\Member;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardStatisticsVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerRoleId = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner'])->id;
        $staffRoleId = Role::factory()->create(['name' => 'Staff', 'slug' => 'staff'])->id;

        $owner = User::factory()->create(['role_id' => $ownerRoleId]);
        $this->gym = Gym::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $this->gym->id]);
        $this->owner = $owner->fresh();

        $staff = User::factory()->create(['role_id' => $staffRoleId]);
        $staff->update(['current_gym_id' => $this->gym->id]);
        $this->staff = $staff->fresh();

        Member::factory()->count(3)->create(['gym_id' => $this->gym->id, 'status' => 'active']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tile(array $props, string $key): ?array
    {
        return collect($props['stats']['main_stats'])->firstWhere('key', $key);
    }

    #[Test]
    public function an_owner_sees_statistics_on_the_dashboard(): void
    {
        $this->actingAs($this->owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];

                $this->assertTrue($props['canViewStatistics']);
                $this->assertSame(3, $props['totalMembers']);
                $this->assertSame(3, $this->tile($props, 'active_members')['value']);
                $this->assertNotNull($this->tile($props, 'monthly_revenue')['value']);
                $this->assertArrayHasKey('detailed_stats', $props['stats']);
            });
    }

    #[Test]
    public function staff_does_not_receive_statistics_on_the_dashboard(): void
    {
        $this->actingAs($this->staff)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];

                $this->assertFalse($props['canViewStatistics']);
                $this->assertNull($props['totalMembers']);

                foreach (['active_members', 'monthly_revenue'] as $key) {
                    $tile = $this->tile($props, $key);
                    $this->assertNotEmpty($tile['title']);
                    $this->assertNull($tile['value']);
                    $this->assertNull($tile['change']);
                }

                foreach (['detailed_stats', 'status_distribution', 'plan_stats', 'financial_stats', 'trends'] as $key) {
                    $this->assertArrayNotHasKey($key, $props['stats']);
                }
            });
    }

    #[Test]
    public function the_member_list_flags_whether_the_total_may_be_shown(): void
    {
        $this->actingAs($this->owner)
            ->get(route('members.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canViewStatistics', true));

        $this->actingAs($this->staff)
            ->get(route('members.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canViewStatistics', false));
    }

    /**
     * Invited admins get the "member" role on sign-up, so the decision must
     * follow the role in the active gym, not the global role_id.
     */
    #[Test]
    public function an_invited_admin_sees_statistics_and_may_export(): void
    {
        $memberRole = Role::factory()->create(['name' => 'Member', 'slug' => 'member']);

        $admin = User::factory()->create(['role_id' => $memberRole->id, 'current_gym_id' => $this->gym->id]);
        GymUser::create(['gym_id' => $this->gym->id, 'user_id' => $admin->id, 'role' => 'admin']);

        $this->actingAs($admin->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];

                $this->assertTrue($props['canViewStatistics']);
                $this->assertSame(3, $props['totalMembers']);
                $this->assertSame(3, $this->tile($props, 'active_members')['value']);
            });

        $this->actingAs($admin->fresh())
            ->get(route('members.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewStatistics', true)
                ->where('canExport', true));
    }

    #[Test]
    public function owning_another_gym_does_not_reveal_statistics_in_this_one(): void
    {
        $ownerRole = Role::where('slug', 'owner')->first();

        $user = User::factory()->create(['role_id' => $ownerRole->id]);
        Gym::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_gym_id' => $this->gym->id]);
        GymUser::create(['gym_id' => $this->gym->id, 'user_id' => $user->id, 'role' => 'staff']);

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];

                $this->assertFalse($props['canViewStatistics']);
                $this->assertNull($props['totalMembers']);
            });

        $this->actingAs($user->fresh())
            ->get(route('members.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewStatistics', false)
                ->where('canExport', false));
    }
}
