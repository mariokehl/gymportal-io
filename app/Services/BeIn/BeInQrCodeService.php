<?php

namespace App\Services\BeIn;

use App\Models\CheckIn;
use App\Models\GymBeInIntegration;
use App\Models\Member;
use App\Models\ScannerAccessLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Issues be-in codes to members and books be-in scans as check-ins.
 *
 * be-in pods never ask gymportal.io whether a member may enter, so the
 * access decision is taken here, when the code is issued.
 */
class BeInQrCodeService
{
    /**
     * Reissue a code this long before it expires, so a member never shows
     * one that runs out while walking up to the pod. Short-lived codes use
     * a share of their lifetime instead, see refreshMarginSeconds().
     */
    private const REFRESH_MARGIN_SECONDS = 30;

    private const REFRESH_MARGIN_SHARE = 0.2;

    /**
     * Lower bound for the app's refresh timer, so very short codes do not
     * turn into a request storm.
     */
    private const MIN_REFRESH_SECONDS = 2;

    /**
     * Same debounce as the gymportal.io scanners.
     */
    private const DEBOUNCE_SECONDS = 30;

    /**
     * Values of metadata.purpose sent with each code.
     */
    public const PURPOSE_MEMBERSHIP = 'membership';

    public const PURPOSE_GUEST_PASS = 'guest-pass';

    public function __construct(private readonly BeInClient $client) {}

    /**
     * Get a valid be-in code for the member, reusing a cached one while it is fresh.
     *
     * @throws BeInAccessDeniedException when the member may not enter
     * @throws BeInException when be-in fails
     */
    public function issueFor(Member $member, GymBeInIntegration $integration): BeInQrCode
    {
        $this->ensureMayEnter($member);

        $cacheKey = "bein:qr:{$integration->gym_id}:{$member->id}";
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $code = BeInQrCode::fromArray($cached);

            if ($code->expiresAt->subSeconds($this->refreshMarginSeconds($integration))->isFuture()) {
                return $code;
            }
        }

        $code = $this->client->generateQrCode(
            $integration->api_key,
            $integration->location_id,
            $integration->pod_id,
            $integration->validity_minutes,
            [
                'gym_id' => (string) $integration->gym_id,
                'member_id' => (string) $member->id,
                'purpose' => $this->purposeFor($member),
            ],
        );

        $ttl = $code->expiresAt->subSeconds($this->refreshMarginSeconds($integration));
        if ($ttl->isFuture()) {
            Cache::put($cacheKey, $code->toArray(), $ttl);
        }

        return $code;
    }

    /**
     * Seconds until the member app should fetch a new code: the remaining
     * lifetime of the code, so a fresh code reports the configured validity.
     * The refresh margin only decides when a cached code is reissued.
     */
    public function refreshInSeconds(BeInQrCode $code, GymBeInIntegration $integration): int
    {
        $lifetime = (int) ceil($integration->effectiveValidityMinutes() * 60);
        $remaining = (int) ceil(now()->diffInSeconds($code->expiresAt, false));

        // be-in's clock may run slightly ahead or behind ours.
        return max(self::MIN_REFRESH_SECONDS, min($lifetime, $remaining));
    }

    /**
     * 30 seconds, or a fifth of the lifetime for codes shorter than 2.5 minutes.
     */
    private function refreshMarginSeconds(GymBeInIntegration $integration): int
    {
        $lifetime = $integration->effectiveValidityMinutes() * 60;

        return (int) min(self::REFRESH_MARGIN_SECONDS, floor($lifetime * self::REFRESH_MARGIN_SHARE));
    }

    /**
     * Forget the cached code, e.g. after the member was locked.
     */
    public function forget(Member $member): void
    {
        Cache::forget("bein:qr:{$member->gym_id}:{$member->id}");
    }

    /**
     * Register the webhook endpoint at be-in and store its secret.
     */
    public function registerWebhook(GymBeInIntegration $integration): void
    {
        $token = $integration->webhook_token ?: Str::random(48);

        $endpoint = $this->client->createWebhookEndpoint(
            $integration->api_key,
            route('v1.public.be-in.webhook', ['token' => $token])
        );

        $integration->update([
            'webhook_token' => $token,
            'webhook_endpoint_id' => $endpoint['id'],
            'webhook_secret' => $endpoint['secret'],
        ]);
    }

    /**
     * Book an entry.recorded event as check-in.
     *
     * The member comes from data.metadata, which be-in echoes exactly as sent
     * in issueFor(); data.request_id identifies the entry, not the code.
     *
     * Returns the check-in, or null when the event does not belong to a
     * member of this gym.
     */
    public function recordEntry(GymBeInIntegration $integration, array $data): ?CheckIn
    {
        $requestId = $data['request_id'] ?? null;
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $gymId = $metadata['gym_id'] ?? null;
        $memberId = $metadata['member_id'] ?? null;

        // Tenant boundary: a code issued for another gym never books here.
        $member = is_string($gymId) && is_string($memberId) && ctype_digit($memberId)
            && $gymId === (string) $integration->gym_id
                ? Member::where('gym_id', $integration->gym_id)->find((int) $memberId)
                : null;

        if (! $member) {
            Log::warning('be-in entry for unknown member ignored', [
                'gym_id' => $integration->gym_id,
                'request_id' => is_string($requestId) ? $requestId : null,
            ]);

            return null;
        }

        $integration->forceFill(['last_entry_at' => now()])->save();

        $this->logAccess($integration, $member, $data);

        $recent = CheckIn::where('member_id', $member->id)
            ->where('check_in_time', '>=', now()->subSeconds(self::DEBOUNCE_SECONDS))
            ->first();

        if ($recent) {
            return $recent;
        }

        return CheckIn::create([
            'member_id' => $member->id,
            'gym_id' => $integration->gym_id,
            'check_in_time' => now(),
            'check_in_method' => CheckIn::METHOD_BE_IN,
        ]);
    }

    /**
     * Write to the scanner access log, so be-in entries show up in the live
     * log. Logged as a QR code scan; metadata.source marks the provider.
     */
    private function logAccess(GymBeInIntegration $integration, Member $member, array $data): void
    {
        ScannerAccessLog::create([
            'gym_id' => $integration->gym_id,
            'device_number' => null,
            'member_id' => $member->id,
            'home_gym_id' => $member->gym_id,
            'scan_type' => ScannerAccessLog::SCAN_TYPE_QR,
            'access_granted' => true,
            'denial_reason' => null,
            'metadata' => [
                'source' => ScannerAccessLog::SOURCE_BE_IN,
                'bein_request_id' => is_string($data['request_id'] ?? null) ? $data['request_id'] : null,
                'bein_pod_id' => is_string($data['pod_id'] ?? null) ? $data['pod_id'] : null,
                'purpose' => is_string($data['metadata']['purpose'] ?? null) ? $data['metadata']['purpose'] : null,
            ],
        ]);
    }

    /**
     * Guest access wins over a membership, as on the gymportal.io scanners.
     */
    private function purposeFor(Member $member): string
    {
        return $member->hasGuestAccess() ? self::PURPOSE_GUEST_PASS : self::PURPOSE_MEMBERSHIP;
    }

    private function ensureMayEnter(Member $member): void
    {
        if (! $member->isActive() && ! $member->isExtern()) {
            throw new BeInAccessDeniedException('Member is not active.');
        }

        // Guests (status extern or guest access) enter without a contract.
        if (! $member->isExtern() && ! $member->hasGuestAccess() && ! $this->hasStartedMembership($member)) {
            throw new BeInAccessDeniedException('Member has no membership that has started.');
        }

        $config = $member->accessConfig;

        if ($config && ! $config->hasValidQrCode()) {
            throw new BeInAccessDeniedException('QR code is disabled or invalidated.');
        }
    }

    /**
     * activeMembership() falls back to a membership that has not started
     * yet, so the start date is checked here as well.
     */
    private function hasStartedMembership(Member $member): bool
    {
        $membership = $member->activeMembership();

        return $membership !== null
            && $membership->start_date !== null
            && $membership->start_date->lte(today());
    }
}
