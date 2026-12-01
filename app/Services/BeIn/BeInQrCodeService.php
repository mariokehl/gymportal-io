<?php

namespace App\Services\BeIn;

use App\Models\CheckIn;
use App\Models\GymBeInIntegration;
use App\Models\Member;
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
     * How long after expiry a scan of an issued code is still accepted.
     */
    private const REQUEST_MAPPING_GRACE_MINUTES = 10;

    /**
     * Same debounce as the gymportal.io scanners.
     */
    private const DEBOUNCE_SECONDS = 30;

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
            ],
        );

        // Only scans of codes we issued ourselves are booked, see recordEntry().
        Cache::put(
            $this->requestKey($code->requestId),
            ['gym_id' => $integration->gym_id, 'member_id' => $member->id],
            $code->expiresAt->addMinutes(self::REQUEST_MAPPING_GRACE_MINUTES)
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
     * Returns the check-in, or null when the event does not belong to a code
     * this gym issued.
     */
    public function recordEntry(GymBeInIntegration $integration, array $data): ?CheckIn
    {
        $requestId = $data['request_id'] ?? null;
        $mapping = is_string($requestId) ? Cache::get($this->requestKey($requestId)) : null;

        // Tenant boundary: a code issued for another gym never books here.
        if (! is_array($mapping) || (int) $mapping['gym_id'] !== (int) $integration->gym_id) {
            Log::warning('be-in entry for unknown request ignored', [
                'gym_id' => $integration->gym_id,
                'request_id' => is_string($requestId) ? $requestId : null,
            ]);

            return null;
        }

        $member = Member::where('gym_id', $integration->gym_id)->find($mapping['member_id']);

        if (! $member) {
            return null;
        }

        $integration->forceFill(['last_entry_at' => now()])->save();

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

    private function ensureMayEnter(Member $member): void
    {
        if (! $member->isActive() && ! $member->isExtern()) {
            throw new BeInAccessDeniedException('Member is not active.');
        }

        $config = $member->accessConfig;

        if ($config && ! $config->hasValidQrCode()) {
            throw new BeInAccessDeniedException('QR code is disabled or invalidated.');
        }
    }

    private function requestKey(string $requestId): string
    {
        return 'bein:req:'.hash('sha256', $requestId);
    }
}
