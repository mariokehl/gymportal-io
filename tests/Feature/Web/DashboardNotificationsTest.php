<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $roleId = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner'])->id;

        $owner = User::factory()->create(['role_id' => $roleId]);
        $this->gym = Gym::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $this->gym->id]);
        $this->owner = $owner->fresh();
    }

    private function storeNotification(array $data): void
    {
        $this->owner->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\MemberRegisteredNotification',
            'data' => $data,
        ]);
    }

    #[Test]
    public function dashboard_notifications_carry_the_gym_they_were_raised_for(): void
    {
        $this->storeNotification([
            'type' => 'member_registered',
            'title' => 'Neues Mitglied',
            'message' => 'Max Mustermann hat sich registriert.',
            'gym_id' => $this->gym->id,
        ]);

        $this->actingAs($this->owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('notifications.0.gym_id', $this->gym->id)
            );
    }

    #[Test]
    public function dashboard_notifications_without_a_gym_expose_null(): void
    {
        $this->storeNotification([
            'type' => 'system',
            'title' => 'Systemhinweis',
            'message' => 'Wartung am Wochenende.',
        ]);

        $this->actingAs($this->owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('notifications.0.gym_id', null)
            );
    }
}
