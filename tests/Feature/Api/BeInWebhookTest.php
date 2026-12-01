<?php

namespace Tests\Feature\Api;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymBeInIntegration;
use App\Models\Member;
use App\Models\ScannerAccessLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /**
     * An entry for a code issued to the member; be-in echoes the metadata as sent.
     */
    private function entryEvent(Member $member, string $requestId = 'entry-1'): array
    {
        return [
            'event' => 'entry.recorded',
            'data' => [
                'request_id' => $requestId,
                'pod_id' => 'pod-1',
                'scanned_at' => now()->toIso8601String(),
                'metadata' => [
                    'gym_id' => (string) $member->gym_id,
                    'member_id' => (string) $member->id,
                ],
            ],
            'timestamp' => now()->toIso8601String(),
        ];
    }

    #[Test]
    public function a_signed_entry_books_a_check_in(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $this->deliver($integration, $this->entryEvent($member))->assertNoContent();

        $this->assertDatabaseHas('check_ins', [
            'member_id' => $member->id,
            'gym_id' => $integration->gym_id,
            'check_in_method' => 'be_in',
        ]);
        $this->assertNotNull($integration->fresh()->last_entry_at);

        // Shows up in the live log as a granted QR code scan from be-in.
        $log = ScannerAccessLog::sole();
        $this->assertEquals($member->id, $log->member_id);
        $this->assertEquals($integration->gym_id, $log->gym_id);
        $this->assertSame(ScannerAccessLog::SCAN_TYPE_QR, $log->scan_type);
        $this->assertTrue($log->access_granted);
        $this->assertSame(ScannerAccessLog::SOURCE_BE_IN, $log->metadata['source']);
        $this->assertSame('entry-1', $log->metadata['bein_request_id']);
    }

    #[Test]
    public function a_wrong_signature_is_rejected(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $this->deliver($integration, $this->entryEvent($member), secret: 'wrong')->assertUnauthorized();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function a_stale_delivery_is_rejected(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $sixMinutesAgo = (int) floor(microtime(true) * 1000) - 360_000;

        $this->deliver($integration, $this->entryEvent($member), timestampMs: $sixMinutesAgo)->assertUnauthorized();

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

        $this->deliver($integration, $this->entryEvent($member))->assertNoContent();
        $this->travel(2)->minutes();
        $this->deliver($integration, $this->entryEvent($member))->assertNoContent();

        $this->assertSame(1, CheckIn::count());
    }

    #[Test]
    public function a_new_entry_with_the_same_code_is_booked_again(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $this->deliver($integration, $this->entryEvent($member, 'entry-1'))->assertNoContent();
        $this->travel(2)->minutes();
        $this->deliver($integration, $this->entryEvent($member, 'entry-2'))->assertNoContent();

        $this->assertSame(2, CheckIn::count());
    }

    #[Test]
    public function an_entry_without_metadata_books_nothing(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $event = $this->entryEvent($member);
        $event['data']['metadata'] = [];

        $this->deliver($integration, $event)->assertNoContent();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function an_entry_without_request_id_is_rejected(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $event = $this->entryEvent($member);
        unset($event['data']['request_id']);

        $this->deliver($integration, $event)->assertStatus(400);

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function other_events_are_acknowledged_without_booking(): void
    {
        $integration = $this->integration();
        $member = Member::factory()->create(['gym_id' => $integration->gym_id]);

        $event = $this->entryEvent($member);
        $event['event'] = 'something.else';

        $this->deliver($integration, $event)->assertNoContent();

        $this->assertSame(0, CheckIn::count());
    }

    #[Test]
    public function a_code_of_another_gym_never_books_across_tenants(): void
    {
        $gymA = $this->integration();
        $gymB = $this->integration();
        $memberB = Member::factory()->create(['gym_id' => $gymB->gym_id]);

        // Delivered to gym A's endpoint, signed with gym A's secret.
        $this->deliver($gymA, $this->entryEvent($memberB))->assertNoContent();

        $this->assertSame(0, CheckIn::count());
        $this->assertSame(0, ScannerAccessLog::count());
    }

    #[Test]
    public function a_member_of_another_gym_never_books_under_the_own_gym_id(): void
    {
        $gymA = $this->integration();
        $gymB = $this->integration();
        $memberB = Member::factory()->create(['gym_id' => $gymB->gym_id]);

        $event = $this->entryEvent($memberB);
        $event['data']['metadata']['gym_id'] = (string) $gymA->gym_id;

        $this->deliver($gymA, $event)->assertNoContent();

        $this->assertSame(0, CheckIn::count());
    }
}
