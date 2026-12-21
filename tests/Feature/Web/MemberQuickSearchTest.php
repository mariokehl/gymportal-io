<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\GymUser;
use App\Models\Member;
use App\Models\Role;
use App\Models\User;
use App\Services\MemberQuickSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberQuickSearchTest extends TestCase
{
    use RefreshDatabase;

    private int $ownerRoleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerRoleId = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner'])->id;
    }

    /**
     * @return array{0: User, 1: Gym}
     */
    private function ownerWithGym(): array
    {
        $owner = User::factory()->create(['role_id' => $this->ownerRoleId]);
        $gym = Gym::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $gym->id]);

        return [$owner->fresh(), $gym];
    }

    #[Test]
    public function it_finds_members_by_name_email_and_member_number_regardless_of_status(): void
    {
        [$owner, $gym] = $this->ownerWithGym();

        $member = Member::factory()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Lea',
            'last_name' => 'Hoffmann',
            'email' => 'lea.hoffmann@example.com',
            'member_number' => 'M024260198',
            'status' => 'overdue',
        ]);
        Member::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Tim', 'last_name' => 'Wagner']);

        foreach (['hoff', 'LEA.HOFFMANN@', '260198', 'lea hoffmann'] as $query) {
            $this->actingAs($owner)
                ->getJson(route('members.quick-search', ['q' => $query]))
                ->assertOk()
                ->assertJsonCount(1, 'members')
                ->assertJsonPath('members.0.id', $member->id)
                ->assertJsonPath('members.0.name', 'Lea Hoffmann')
                ->assertJsonPath('members.0.status', 'overdue');
        }
    }

    #[Test]
    public function it_never_returns_members_of_another_gym(): void
    {
        [$owner, $gym] = $this->ownerWithGym();
        [, $foreignGym] = $this->ownerWithGym();

        $foreign = Member::factory()->create(['gym_id' => $foreignGym->id, 'last_name' => 'Fremdling']);

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['q' => 'Fremdling']))
            ->assertOk()
            ->assertJsonCount(0, 'members');

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['ids' => [$foreign->id]]))
            ->assertOk()
            ->assertJsonCount(0, 'members');
    }

    #[Test]
    public function it_resolves_recently_viewed_members_in_the_given_order(): void
    {
        [$owner, $gym] = $this->ownerWithGym();

        $first = Member::factory()->create(['gym_id' => $gym->id]);
        $second = Member::factory()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['ids' => [$second->id, 999999, $first->id]]))
            ->assertOk()
            ->assertJsonCount(2, 'members')
            ->assertJsonPath('members.0.id', $second->id)
            ->assertJsonPath('members.1.id', $first->id);
    }

    #[Test]
    public function it_treats_like_wildcards_in_the_query_literally(): void
    {
        [$owner, $gym] = $this->ownerWithGym();

        Member::factory()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['q' => '%']))
            ->assertOk()
            ->assertJsonCount(0, 'members');
    }

    #[Test]
    public function it_groups_matches_of_owned_and_joined_gyms_after_the_current_gym(): void
    {
        [$owner, $gym] = $this->ownerWithGym();
        $owned = Gym::factory()->create(['owner_id' => $owner->id, 'name' => 'Zeta GmbH', 'display_name' => 'alpha Studio']);
        $joined = Gym::factory()->create(['name' => 'Beta Studio', 'display_name' => null]);
        GymUser::create(['gym_id' => $joined->id, 'user_id' => $owner->id, 'role' => 'staff']);
        $withoutMatch = Gym::factory()->create(['owner_id' => $owner->id]);
        $gym->update(['name' => 'Current GmbH', 'display_name' => 'Current Studio']);

        $current = Member::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Lea', 'last_name' => 'Suchfall']);
        $ownedMember = Member::factory()->create(['gym_id' => $owned->id, 'first_name' => 'Tim', 'last_name' => 'Suchfall']);
        $joinedMember = Member::factory()->create(['gym_id' => $joined->id, 'first_name' => 'Ute', 'last_name' => 'Suchfall']);
        Member::factory()->create(['gym_id' => $withoutMatch->id, 'first_name' => 'Max', 'last_name' => 'Anders']);

        $this->quickSearch($owner, 'suchfall')
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.id', $current->id)
            ->assertJsonPath('gym', ['id' => $gym->id, 'name' => 'Current Studio'])
            ->assertJsonCount(2, 'other_gyms')
            ->assertJsonPath('other_gyms.0.gym', ['id' => $owned->id, 'name' => 'alpha Studio'])
            ->assertJsonPath('other_gyms.0.members.0.id', $ownedMember->id)
            ->assertJsonPath('other_gyms.1.gym', ['id' => $joined->id, 'name' => 'Beta Studio'])
            ->assertJsonPath('other_gyms.1.members.0.id', $joinedMember->id);

        // Several terms and wildcards behave the same across gyms.
        $this->quickSearch($owner, 'ute such')
            ->assertJsonCount(0, 'members')
            ->assertJsonCount(1, 'other_gyms')
            ->assertJsonPath('other_gyms.0.members.0.id', $joinedMember->id);

        $this->quickSearch($owner, '%')
            ->assertJsonCount(0, 'members')
            ->assertJsonCount(0, 'other_gyms');
    }

    #[Test]
    public function it_never_searches_gyms_the_user_cannot_switch_into(): void
    {
        [$owner] = $this->ownerWithGym();
        [, $foreignGym] = $this->ownerWithGym();
        Member::factory()->create(['gym_id' => $foreignGym->id, 'last_name' => 'Fremdling']);

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['q' => 'Fremdling', 'gym_id' => $foreignGym->id]))
            ->assertOk()
            ->assertJsonCount(0, 'members')
            ->assertJsonCount(0, 'other_gyms');
    }

    #[Test]
    public function it_skips_other_gyms_without_active_access(): void
    {
        [$owner] = $this->ownerWithGym();
        $expired = Gym::factory()->withoutActiveSubscription()->create(['owner_id' => $owner->id]);
        Member::factory()->create(['gym_id' => $expired->id, 'last_name' => 'Suchfall']);

        $this->quickSearch($owner, 'suchfall')->assertJsonCount(0, 'other_gyms');
    }

    #[Test]
    public function it_limits_the_matches_per_gym_in_name_order(): void
    {
        [$owner, $gym] = $this->ownerWithGym();
        $others = Gym::factory()->count(2)->create(['owner_id' => $owner->id]);

        foreach ([$gym, ...$others] as $searched) {
            foreach (range('J', 'A') as $firstName) {
                Member::factory()->create(['gym_id' => $searched->id, 'first_name' => $firstName, 'last_name' => 'Suchfall']);
            }
        }

        $response = $this->quickSearch($owner, 'suchfall')
            ->assertJsonCount(MemberQuickSearchService::MAX_RESULTS, 'members')
            ->assertJsonCount(2, 'other_gyms');

        foreach ([0, 1] as $index) {
            $this->assertSame(
                ['A Suchfall', 'B Suchfall', 'C Suchfall', 'D Suchfall', 'E Suchfall'],
                array_column($response->json("other_gyms.{$index}.members"), 'name')
            );
        }
    }

    #[Test]
    public function recently_viewed_members_stay_limited_to_the_current_gym(): void
    {
        [$owner] = $this->ownerWithGym();
        $other = Gym::factory()->create(['owner_id' => $owner->id]);
        $member = Member::factory()->create(['gym_id' => $other->id]);

        $this->actingAs($owner)
            ->getJson(route('members.quick-search', ['ids' => [$member->id]]))
            ->assertOk()
            ->assertExactJson(['members' => []]);
    }

    private function quickSearch(User $user, string $query): TestResponse
    {
        return $this->actingAs($user)
            ->getJson(route('members.quick-search', ['q' => $query]))
            ->assertOk();
    }

    #[Test]
    public function it_requires_authentication(): void
    {
        $this->getJson(route('members.quick-search', ['q' => 'test']))
            ->assertUnauthorized();
    }
}
