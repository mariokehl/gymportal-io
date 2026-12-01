<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\GymBeInIntegration;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BeInSettingsTest extends TestCase
{
    use RefreshDatabase;

    private int $ownerRoleId;

    private int $staffRoleId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.be_in.base_url' => 'https://bein.test/v1']);

        $this->ownerRoleId = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner'])->id;
        $this->staffRoleId = Role::factory()->create(['name' => 'Staff', 'slug' => 'staff'])->id;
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

    private function fakeBeIn(int $locationsStatus = 200): void
    {
        Http::fake([
            'bein.test/v1/locations' => Http::response(
                $locationsStatus === 200 ? ['locations' => [['id' => 'loc-1', 'name' => 'Studio Mitte']]] : ['error' => 'nope'],
                $locationsStatus
            ),
            'bein.test/v1/pods' => Http::response(['pods' => []]),
            'bein.test/v1/qr-code' => function ($request) {
                return $request['location_id'] === 'manual-loc'
                    ? Http::response(['request_id' => 'r', 'expires_at' => now()->addMinute()->toIso8601String(), 'image_png' => base64_encode('png')])
                    : Http::response(['error' => 'unknown location', 'code' => 'location_not_found', 'details' => []], 400);
            },
            'bein.test/v1/webhooks/endpoints' => Http::response(['id' => 'ep_1', 'secret' => 'whsec_x', 'url' => 'x', 'events' => ['entry.recorded']], 201),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'api_key' => 'partner-key',
            'location_id' => 'loc-1',
            'validity_minutes' => 2,
        ], $overrides);
    }

    #[Test]
    public function an_owner_can_enable_be_in(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();

        $response = $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload())
            ->assertOk()
            ->assertJsonPath('beIn.configured', true)
            ->assertJsonPath('beIn.webhook_registered', true);

        $this->assertStringNotContainsString('partner-key', $response->getContent());
        $this->assertStringNotContainsString('whsec_x', $response->getContent());

        $integration = GymBeInIntegration::where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame('partner-key', $integration->api_key);
        $this->assertSame('whsec_x', $integration->webhook_secret);
        $this->assertNotSame('partner-key', $integration->getRawOriginal('api_key'));
        $this->assertTrue($gym->fresh()->usesBeIn());

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/webhooks/endpoints')
            && str_contains($request['url'], '/api/v1/public/be-in/webhook/'.$integration->webhook_token));
    }

    #[Test]
    public function an_empty_validity_is_left_to_be_in(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload(['validity_minutes' => null]))
            ->assertOk()
            ->assertJsonPath('beIn.validity_minutes', null);

        $this->assertNull($gym->fresh()->beInIntegration->validity_minutes);
    }

    #[Test]
    public function a_validity_beyond_the_be_in_range_is_rejected(): void
    {
        $this->fakeBeIn();
        [$owner] = $this->ownerWithGym();

        foreach ([0, 0.001, 61] as $minutes) {
            $this->actingAs($owner)
                ->putJson(route('access-control.be-in-settings.update'), $this->payload(['validity_minutes' => $minutes]))
                ->assertJsonValidationErrors('validity_minutes');
        }
    }

    #[Test]
    public function a_rejected_key_is_not_saved(): void
    {
        $this->fakeBeIn(401);
        [$owner, $gym] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload())
            ->assertUnprocessable();

        $this->assertNull($gym->fresh()->beInIntegration);
    }

    #[Test]
    public function a_location_missing_from_the_list_is_verified_with_a_test_code(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload(['location_id' => 'manual-loc']))
            ->assertOk()
            ->assertJsonPath('beIn.location_id', 'manual-loc');

        $this->assertTrue($gym->fresh()->usesBeIn());
    }

    #[Test]
    public function a_location_rejected_by_be_in_shows_its_error(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();

        $response = $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload(['location_id' => 'foreign']))
            ->assertUnprocessable();

        $this->assertStringContainsString('location_not_found', $response->json('message'));
        $this->assertNull($gym->fresh()->beInIntegration);
    }

    #[Test]
    public function changing_the_key_registers_a_new_webhook(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();
        $this->actingAs($owner)->putJson(route('access-control.be-in-settings.update'), $this->payload())->assertOk();
        $oldToken = $gym->fresh()->beInIntegration->webhook_token;

        $this->actingAs($owner)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload(['api_key' => 'new-key']))
            ->assertOk();

        $this->assertNotSame($oldToken, $gym->fresh()->beInIntegration->webhook_token);
    }

    #[Test]
    public function staff_cannot_change_be_in(): void
    {
        $this->fakeBeIn();
        [, $gym] = $this->ownerWithGym();
        $staff = User::factory()->create(['role_id' => $this->staffRoleId, 'current_gym_id' => $gym->id]);

        $this->actingAs($staff)
            ->putJson(route('access-control.be-in-settings.update'), $this->payload())
            ->assertForbidden();

        $this->assertNull($gym->fresh()->beInIntegration);
    }

    #[Test]
    public function an_owner_only_changes_the_own_gym(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();
        $otherGym = Gym::factory()->create();
        GymBeInIntegration::create(['gym_id' => $otherGym->id, 'enabled' => true, 'api_key' => 'other', 'location_id' => 'x']);

        $this->actingAs($owner)->deleteJson(route('access-control.be-in-settings.destroy'))->assertOk();

        $this->assertNotNull($otherGym->fresh()->beInIntegration);
    }

    #[Test]
    public function an_owner_can_remove_be_in(): void
    {
        $this->fakeBeIn();
        [$owner, $gym] = $this->ownerWithGym();
        $this->actingAs($owner)->putJson(route('access-control.be-in-settings.update'), $this->payload())->assertOk();

        $this->actingAs($owner)
            ->deleteJson(route('access-control.be-in-settings.destroy'))
            ->assertOk()
            ->assertJsonPath('beIn.configured', false);

        $this->assertFalse($gym->fresh()->usesBeIn());
    }

    #[Test]
    public function locations_can_be_loaded_with_a_new_key(): void
    {
        $this->fakeBeIn();
        [$owner] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->postJson(route('access-control.be-in-settings.locations'), ['api_key' => 'partner-key'])
            ->assertOk()
            ->assertJsonPath('locations.0.id', 'loc-1');
    }
}
