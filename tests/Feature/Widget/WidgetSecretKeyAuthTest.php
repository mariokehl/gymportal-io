<?php

namespace Tests\Feature\Widget;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Widget\Concerns\InteractsWithWidgetApi;
use Tests\TestCase;

/**
 * Covers the secret key of the widget REST API, the rule that its writing
 * endpoints need it, and the separation from the embedded widget routes.
 */
class WidgetSecretKeyAuthTest extends TestCase
{
    use InteractsWithWidgetApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    #[Test]
    public function only_the_hash_of_the_secret_key_is_stored(): void
    {
        $gym = $this->widgetGym();

        $secretKey = $gym->generateWidgetSecretKey();

        $this->assertStringStartsWith('sk_live_', $secretKey);
        $this->assertSame(hash('sha256', $secretKey), $gym->fresh()->widget_secret_key_hash);
        $this->assertSame(substr($secretKey, -4), $gym->fresh()->widget_secret_key_last4);
        $this->assertArrayNotHasKey('widget_secret_key_hash', $gym->fresh()->toArray());
    }

    #[Test]
    public function the_secret_key_can_read(): void
    {
        $gym = $this->widgetGym();
        $secretKey = $gym->generateWidgetSecretKey();

        $this->secretGet($secretKey, '/api/v1/signup/plans')->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function the_secret_key_can_write(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $secretKey = $gym->generateWidgetSecretKey();

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0001-abc')
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function an_unknown_secret_key_is_rejected(): void
    {
        $this->widgetGym()->generateWidgetSecretKey();

        $this->secretGet('sk_live_'.str_repeat('x', 48), '/api/v1/signup/plans')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_secret_key');
    }

    #[Test]
    public function a_rotated_secret_key_stops_working(): void
    {
        $gym = $this->widgetGym();
        $oldKey = $gym->generateWidgetSecretKey();
        $newKey = $gym->generateWidgetSecretKey();

        $this->secretGet($oldKey, '/api/v1/signup/plans')->assertUnauthorized();
        $this->secretGet($newKey, '/api/v1/signup/plans')->assertOk();
    }

    #[Test]
    public function repeated_failures_block_the_ip(): void
    {
        $this->widgetGym();

        for ($i = 0; $i < 10; $i++) {
            $this->secretGet('sk_live_wrong'.$i, '/api/v1/signup/plans')->assertUnauthorized();
        }

        $this->secretGet('sk_live_wrong', '/api/v1/signup/plans')->assertStatus(429);
    }

    #[Test]
    public function the_secret_key_is_rejected_from_a_browser(): void
    {
        $gym = $this->widgetGym();
        $secretKey = $gym->generateWidgetSecretKey();

        $this->withHeaders([
            'Authorization' => 'Bearer '.$secretKey,
            'Origin' => 'https://www.studio.example',
        ])->getJson('/api/v1/signup/plans')
            ->assertForbidden()
            ->assertJsonPath('error', 'secret_key_in_browser');
    }

    #[Test]
    public function a_mismatching_studio_id_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $other = $this->widgetGym();
        $secretKey = $gym->generateWidgetSecretKey();

        $this->withHeaders([
            'Authorization' => 'Bearer '.$secretKey,
            'X-Studio-ID' => (string) $other->id,
        ])->getJson('/api/v1/signup/plans')->assertUnauthorized();
    }

    #[Test]
    public function the_public_key_works_on_the_embedded_widget_routes_as_before(): void
    {
        $gym = $this->widgetGym();
        $headers = $this->publicHeaders($gym, origin: null);

        $this->withHeaders($headers)->getJson('/api/v1/signup/plans')->assertOk();

        // Writing through the embedded widget routes needs no Origin header
        $this->withHeaders($headers)
            ->postJson('/api/widget/save-form-data', ['form_data' => ['first_name' => 'Max']])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function the_rest_api_concludes_contracts_with_the_secret_key_only(): void
    {
        $gym = $this->widgetGym(['widget_settings' => ['security' => ['allowed_origins' => ['https://www.studio.example']]]]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        // Even from an allowed browser origin the public key may not use the REST API for writing
        $this->withHeaders($this->publicHeaders($gym) + ['Idempotency-Key' => 'order-0001-abc'])
            ->postJson('/api/v1/signup/contracts', $this->contractPayload($plan))
            ->assertForbidden()
            ->assertJsonPath('error', 'secret_key_required');
    }

    #[Test]
    public function the_embedded_widget_routes_do_not_accept_the_secret_key(): void
    {
        $gym = $this->widgetGym();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $secretKey = $gym->generateWidgetSecretKey();

        $this->secretGet($secretKey, '/api/widget/markup/plans')
            ->assertForbidden()
            ->assertJsonPath('error', 'secret_key_not_accepted');

        $this->secretPost($secretKey, '/api/widget/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0001-abc')
            ->assertForbidden()
            ->assertJsonPath('error', 'secret_key_not_accepted');
    }

    #[Test]
    public function the_public_key_from_an_allowed_origin_may_write(): void
    {
        $gym = $this->widgetGym(['widget_settings' => ['security' => ['allowed_origins' => ['https://www.studio.example']]]]);

        $this->withHeaders($this->publicHeaders($gym))
            ->postJson('/api/widget/save-form-data', ['form_data' => ['first_name' => 'Max']])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function the_backend_never_returns_the_secret_key_again(): void
    {
        [$owner, $gym] = $this->ownerWithGym();

        $created = $this->actingAs($owner)
            ->postJson(route('admin.widget.regenerate-secret-key'))
            ->assertOk()
            ->assertJsonPath('has_secret_key', true);

        $secretKey = $created->json('secret_key');
        $this->assertSame(hash('sha256', $secretKey), $gym->fresh()->widget_secret_key_hash);

        $shown = $this->actingAs($owner)->getJson(route('admin.widget.api-keys'))->assertOk();

        $shown->assertJsonPath('public_key', $gym->api_key)
            ->assertJsonPath('secret_key_last4', substr($secretKey, -4))
            ->assertJsonMissingPath('secret_key')
            ->assertJsonMissingPath('private_key');
        $this->assertStringNotContainsString($secretKey, $shown->getContent());
    }

    #[Test]
    public function staff_without_gym_rights_cannot_create_a_secret_key(): void
    {
        [, $gym] = $this->ownerWithGym();
        $stranger = User::factory()->create(['current_gym_id' => $gym->id]);

        $this->actingAs($stranger)
            ->postJson(route('admin.widget.regenerate-secret-key'))
            ->assertForbidden();

        $this->assertNull($gym->fresh()->widget_secret_key_hash);
    }

    /**
     * @return array{0: User, 1: Gym}
     */
    private function ownerWithGym(): array
    {
        $role = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner']);
        $owner = User::factory()->create(['role_id' => $role->id]);
        $gym = $this->widgetGym(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $gym->id]);

        return [$owner->fresh(), $gym];
    }
}
