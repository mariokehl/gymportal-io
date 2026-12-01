<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Models\GymBeInIntegration;
use App\Services\BeIn\BeInQrCodeService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receives be-in webhook deliveries (entry.recorded) for one gym.
 *
 * be-in delivers synchronously inside the scan and does not retry, so the
 * handler must answer within 3 seconds and does its work inline.
 */
class BeInWebhookController extends Controller
{
    /**
     * Deliveries older than this are rejected as replays (docs: 5 minutes).
     */
    private const MAX_AGE_MS = 300_000;

    public function handle(Request $request, string $token, BeInQrCodeService $service): Response
    {
        $integration = GymBeInIntegration::where('webhook_token', $token)->first();

        if (! $integration || ! $integration->hasWebhook()) {
            return response()->noContent(404);
        }

        if (! $this->hasValidSignature($request, $integration->webhook_secret)) {
            Log::warning('be-in webhook signature rejected', ['gym_id' => $integration->gym_id]);

            return response()->noContent(401);
        }

        $event = json_decode($request->getContent(), true);

        Log::debug('be-in webhook event received', [
            'gym_id' => $integration->gym_id,
            'event' => $event,
        ]);

        if (! is_array($event)) {
            return response()->noContent(400);
        }

        // Only entry.recorded is subscribed; acknowledge anything else.
        if (($event['event'] ?? null) !== 'entry.recorded') {
            return response()->noContent();
        }

        $data = $event['data'] ?? null;

        $requestId = is_array($data) ? ($data['request_id'] ?? null) : null;

        if (! is_string($requestId) || $requestId === '') {
            return response()->noContent(400);
        }

        // Idempotency: data.request_id identifies the entry, one booking each.
        if (! Cache::add('bein:entry:'.hash('sha256', $requestId), true, now()->addDay())) {
            return response()->noContent();
        }

        if ($integration->enabled) {
            $service->recordEntry($integration, $data);
        }

        return response()->noContent();
    }

    private function hasValidSignature(Request $request, ?string $secret): bool
    {
        $timestamp = (string) $request->header('x-platform-timestamp', '');
        $signature = strtolower((string) $request->header('x-platform-signature', ''));

        if ($secret === null || $secret === '' || ! ctype_digit($timestamp) || $signature === '') {
            return false;
        }

        $ageMs = (int) floor(microtime(true) * 1000) - (int) $timestamp;

        if (abs($ageMs) > self::MAX_AGE_MS) {
            return false;
        }

        // Signed over the raw body bytes, never re-serialised JSON.
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }
}
