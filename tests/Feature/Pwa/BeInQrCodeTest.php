<?php

namespace Tests\Feature\Pwa;

use App\Models\Gym;
use App\Models\GymBeInIntegration;
use App\Models\Member;
use App\Models\MemberAccessConfig;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\BeIn\BeInQrCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BeInQrCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.be_in.base_url' => 'https://bein.test/v1']);
    }

    /**
     * @return array{0: Gym, 1: Member, 2: string}
     */
    private function memberOfBeInGym(array $memberOverrides = [], bool $withBeIn = true, float $validityMinutes = 2): array
    {
        $gym = Gym::factory()->create();

        if ($withBeIn) {
            GymBeInIntegration::create([
                'gym_id' => $gym->id,
                'enabled' => true,
                'api_key' => 'gym-key',
                'location_id' => 'loc-1',
                'validity_minutes' => $validityMinutes,
            ]);
        }

        $member = Member::factory()->create(array_merge(['gym_id' => $gym->id], $memberOverrides));
        MemberAccessConfig::factory()->create(['member_id' => $member->id, 'qr_code_enabled' => true]);
        Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => MembershipPlan::factory()->create(['gym_id' => $gym->id])->id,
            'start_date' => now()->subMonth()->toDateString(),
        ]);
        $token = $member->createToken('full', ['member-pwa', 'full'])->plainTextToken;

        return [$gym, $member, $token];
    }

    private function fakeBeIn(int $validitySeconds = 120): void
    {
        Http::fake([
            'bein.test/v1/qr-code' => Http::response([
                'request_id' => 'bein_req_1',
                'expires_at' => now()->addSeconds($validitySeconds)->toIso8601String(),
                'image_png' => base64_encode('png'),
            ]),
        ]);
    }

    #[Test]
    public function a_be_in_gym_hands_out_the_be_in_image(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym();

        $this->withToken($token)
            ->getJson('/api/pwa/member/qr-code')
            ->assertOk()
            ->assertJsonPath('data.provider', 'be_in')
            ->assertJsonPath('data.format', 'image')
            ->assertJsonPath('data.qr_code', null)
            ->assertJsonPath('data.qr_image', 'data:image/png;base64,'.base64_encode('png'))
            ->assertJsonPath('data.member.member_number', $member->member_number);

        Http::assertSent(fn ($request) => $request['metadata']['member_id'] === (string) $member->id
            && $request['metadata']['purpose'] === BeInQrCodeService::PURPOSE_MEMBERSHIP
            && $request->hasHeader('Authorization', 'Bearer gym-key'));
    }

    #[Test]
    public function a_member_with_guest_access_gets_a_guest_pass_code(): void
    {
        $this->fakeBeIn();
        [, , $token] = $this->memberOfBeInGym(['guest_access' => true]);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();

        Http::assertSent(fn ($request) => $request['metadata']['purpose'] === BeInQrCodeService::PURPOSE_GUEST_PASS);
    }

    #[Test]
    public function a_scan_echoing_the_metadata_books_the_member(): void
    {
        $this->fakeBeIn();
        [$gym, $member, $token] = $this->memberOfBeInGym();

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();

        $metadata = Http::recorded()[0][0]['metadata'];

        // be-in assigns its own request_id per entry and echoes the metadata as sent.
        $checkIn = app(BeInQrCodeService::class)->recordEntry(
            GymBeInIntegration::where('gym_id', $gym->id)->firstOrFail(),
            ['request_id' => 'entry-1', 'metadata' => $metadata],
        );

        $this->assertSame($member->id, $checkIn?->member_id);
    }

    #[Test]
    public function repeated_polls_reuse_the_cached_code(): void
    {
        $this->fakeBeIn();
        [, , $token] = $this->memberOfBeInGym();

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();
        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();

        Http::assertSentCount(1);
    }

    #[Test]
    public function a_fresh_code_refreshes_after_the_configured_validity(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->fakeBeIn(30);
        [, , $token] = $this->memberOfBeInGym(validityMinutes: 0.5);

        $this->withToken($token)
            ->getJson('/api/pwa/member/qr-code')
            ->assertOk()
            ->assertJsonPath('data.refresh_in', 30);
    }

    #[Test]
    public function a_cached_code_refreshes_when_it_expires(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->fakeBeIn(30);
        [, , $token] = $this->memberOfBeInGym(validityMinutes: 0.5);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();
        $this->travel(10)->seconds();

        $this->withToken($token)
            ->getJson('/api/pwa/member/qr-code')
            ->assertOk()
            ->assertJsonPath('data.refresh_in', 20);

        Http::assertSentCount(1);
    }

    #[Test]
    public function an_inactive_member_gets_no_code(): void
    {
        $this->fakeBeIn();
        [, , $token] = $this->memberOfBeInGym(['status' => 'paused']);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_member_without_membership_gets_no_code(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym();
        $member->memberships()->delete();

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_member_whose_membership_starts_tomorrow_gets_no_code(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym();
        $member->memberships()->update(['start_date' => now()->addDay()->toDateString()]);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_member_whose_membership_starts_today_gets_a_code(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym();
        $member->memberships()->update(['start_date' => now()->toDateString()]);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();
    }

    #[Test]
    public function a_guest_without_membership_gets_a_code(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym(['guest_access' => true]);
        $member->memberships()->delete();

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();
    }

    #[Test]
    public function an_invalidated_qr_code_gets_no_be_in_code(): void
    {
        $this->fakeBeIn();
        [, $member, $token] = $this->memberOfBeInGym();
        $member->accessConfig->update(['qr_code_invalidated_at' => now()]);

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function an_unreachable_be_in_answers_503(): void
    {
        Http::fake(['bein.test/v1/qr-code' => Http::response(['error' => 'boom'], 500)]);
        [, , $token] = $this->memberOfBeInGym();

        $this->withToken($token)->getJson('/api/pwa/member/qr-code')
            ->assertStatus(503)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function a_disabled_integration_keeps_the_own_code(): void
    {
        Http::fake();
        [$gym, , $token] = $this->memberOfBeInGym();
        $gym->beInIntegration->update(['enabled' => false]);

        $this->withToken($token)
            ->getJson('/api/pwa/member/qr-code')
            ->assertOk()
            ->assertJsonPath('data.provider', 'gymportal-io')
            ->assertJsonPath('data.format', 'string');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_gym_without_be_in_keeps_the_own_code(): void
    {
        Http::fake();
        [, , $token] = $this->memberOfBeInGym([], withBeIn: false);

        $response = $this->withToken($token)->getJson('/api/pwa/member/qr-code')->assertOk();

        $this->assertNotNull(json_decode($response->json('data.qr_code'), true)['hash'] ?? null);
        Http::assertNothingSent();
    }
}
