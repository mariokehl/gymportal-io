<?php

namespace Tests\Feature\Api;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymBeInIntegration;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BeInWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function integration(): GymBeInIntegration
    {
        $gym = Gym::factory()->create();

        return GymBeInIntegration::create([
            'gym_id' => $gym->id,
            'enabled' => true,
            'api_key' => 'key',
            'location_id' => 'loc',
            'validity_minutes' => 2,
            'webhook_token' => Str::random(48),
            'webhook_secret' => 'whsec_'.$gym->id,
            'webhook_endpoint_id' => 'ep_1',
        ]);
    }

    /**
     * Simulate a code issued by BeInQrCodeService.
     */
    private function issued(string $requestId, GymBeInIntegration $integration, Member $member): void
    {
        Cache::put('bein:req:'.hash('sha256', $requestId), [
            'gym_id' => $integration->gym_id,
            'member_id' => $member->id,
        ], now()->addMinutes(10));
    }

    private function deliver(GymBeInIntegration $integration, array $event, ?string $secret = null, ?int $timestampMs = null)
    {
        $body = json_encode($event);
        $timestamp = (string) ($timestampMs ?? (int) floor(microtime(true) * 1000));
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret ?? $integration->webhook_secret);

        return $this->call(
            'POST',
            route('v1.public.be-in.webhook', ['token' => $integration->webhook_token]),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PLATFORM_TIMESTAMP' => $timestamp,
                'HTTP_X_PLATFORM_SIGNATURE' => $signature,
            ],
            content: $body,
        );
    }

    private function entryEvent(string $requestId, string $eventId = 'evt-1'): array
    {
        return [
            'id' => $eventId,
            'type' => 'entry.recorded',
            'created_at' => now()->toIso8601String(),
            'data' => [
                'request_id' => $requestId,
                'pod_id' => 'pod-1',
                'scanned_at' => now()->toIso8601String(),
                'metadata' => [],
            ],
        ];
    }

    #[Test]
    public function a_signed_entry_books_a_check_in(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);
        $this->issued('req-1', $integration, $member);

        $this->deliver($integration, $this->entryEvent('req-1'))->assertNoContent();

        $this->assertDatabaseHas('check_ins', [
            'member_id' => $member->id,
            'gym_id' => $integration->gym_id,
            'check_in_method' => 'be_in',
        ]);
        $this->assertNotNull($integration->fresh()->last_entry_at);
    }

    #[Test]
    public function a_wrong_signature_is_rejected(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);
        $this->issued('req-1', $integration, $member);

        $this->deliver($integration, $this->entryEvent('req-1'), secret: 'wrong')->assertUnauthorized();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function a_stale_delivery_is_rejected(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);
        $this->issued('req-1', $integration, $member);

        $sixMinutesAgo = (int) floor(microtime(true) * 1000) - 360_000;

        $this->deliver($integration, $this->entryEvent('req-1'), timestampMs: $sixMinutesAgo)->assertUnauthorized();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function an_unknown_token_is_not_found(): void
    {
        $this->postJson(route('v1.public.be-in.webhook', ['token' => Str::random(48)]), [])->assertNotFound();
    }

    #[Test]
    public function a_duplicate_event_books_only_once(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);
        $this->issued('req-1', $integration, $member);

        $this->deliver($integration, $this->entryEvent('req-1'))->assertNoContent();
        $this->travel(2)->minutes();
        $this->deliver($integration, $this->entryEvent('req-1'))->assertNoContent();

        $this->assertSame(1, CheckIn::count());
    }

    #[Test]
    public function an_unknown_request_id_books_nothing(): void
    {
        $integration = $this->integration();

        $this->deliver($integration, $this->entryEvent('never-issued'))->assertNoContent();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function a_code_of_another_gym_never_books_across_tenants(): void
    {
        $gymA = $this->integration();
        $gymB = $this->integration();
        $memberB = Member::factory()->create(['gym_id' => $gymB->gym_id]);
        $this->issued('req-b', $gymB, $memberB);

        // Delivered to gym A's endpoint, signed with gym A's secret.
        $this->deliver($gymA, $this->entryEvent('req-b'))->assertNoContent();

        $this->assertSame(0, CheckIn::count());
    }
}
