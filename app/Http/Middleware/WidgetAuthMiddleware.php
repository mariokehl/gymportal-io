<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use App\Services\WidgetOriginService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Authenticates widget API requests with one of two keys:
 *
 * - Public key (X-API-Key, "pk_live_…"): used by the embedded browser widget.
 *   The request origin is checked against the gym's allowed origins.
 * - Secret key (Authorization: Bearer "sk_live_…"): used by server-to-server
 *   REST integrations. It must never be sent from a browser.
 *
 * The gym and the key type ("public" | "secret") are attached to the request.
 * Whether a key may write is decided by EnsureWidgetWriteAccess.
 */
class WidgetAuthMiddleware
{
    public const KEY_TYPE_PUBLIC = 'public';

    public const KEY_TYPE_SECRET = 'secret';

    private const MAX_SECRET_FAILURES_PER_IP = 10;

    private const SECRET_FAILURE_DECAY_SECONDS = 900;

    /**
     * Route parameter: only the public key is accepted (embedded widget).
     */
    public const ONLY_PUBLIC = 'public';

    public function __construct(private readonly WidgetOriginService $originService) {}

    /**
     * Handle an incoming request.
     *
     * CORS headers and preflight requests are handled globally by Laravel's
     * HandleCors (config/cors.php); which origins may use the widget is
     * enforced below via WidgetOriginService.
     *
     * @param  Request  $request  The incoming widget request
     * @param  Closure  $next  The next middleware
     * @param  string|null  $accepted  "public" to accept the public key only (embedded widget routes); null accepts both keys
     * @return mixed The response of the next middleware, or a JSON error (401, 403, 429)
     */
    public function handle(Request $request, Closure $next, ?string $accepted = null)
    {
        $bearerToken = $request->bearerToken();
        $hasBearerToken = $bearerToken !== null && $bearerToken !== '';

        // The secret key belongs to the versioned REST API (/api/v1/signup)
        if ($hasBearerToken && $accepted === self::ONLY_PUBLIC) {
            return response()->json([
                'error' => 'secret_key_not_accepted',
                'message' => 'Der Secret Key gilt nur für die REST API unter /api/v1/signup.',
            ], 403);
        }

        if ($hasBearerToken) {
            $result = $this->authenticateSecretKey($request, $bearerToken);
        } else {
            $result = $this->authenticatePublicKey($request);
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        [$gym, $keyType] = $result;

        // The widget must be enabled in the settings
        if (! $gym->widget_enabled) {
            return response()->json([
                'error' => 'Widget deaktiviert',
                'message' => 'Das Widget ist auf deiner Website nicht verfügbar',
            ], 403);
        }

        // Make the gym and the key type available to the request
        $request->attributes->add([
            'gym' => $gym,
            'widget_key_type' => $keyType,
        ]);

        // Rate limit per gym
        $maxRequests = 100; // per minute
        $cacheKey = 'widget_requests:'.$gym->id;

        if (cache()->has($cacheKey)) {
            $requests = cache()->get($cacheKey);
            if ($requests >= $maxRequests) {
                return response()->json([
                    'error' => 'Rate limit exceeded',
                    'message' => 'Zu viele Anfragen. Bitte versuche es später erneut.',
                ], 429);
            }
            cache()->put($cacheKey, $requests + 1, 60);
        } else {
            cache()->put($cacheKey, 1, 60);
        }

        return $next($request);
    }

    /**
     * Authenticates the embedded widget with the public key (X-API-Key) and
     * checks the request origin against the gym's allowed origins.
     *
     * @param  Request  $request  The incoming widget request
     * @return array{0: Gym, 1: string}|JsonResponse The gym and key type, or a JSON error
     */
    private function authenticatePublicKey(Request $request): array|JsonResponse
    {
        $apiKey = $request->header('X-API-Key');
        $studioId = $request->header('X-Studio-ID');

        // The public key is required
        if (! $apiKey) {
            return response()->json([
                'error' => 'API Key fehlt',
                'message' => 'X-API-Key Header ist erforderlich',
            ], 401);
        }

        // Resolve the gym from the public key
        $gym = Gym::where('api_key', $apiKey)->first();

        if (! $gym) {
            return response()->json([
                'error' => 'Ungültiger API Key',
                'message' => 'Der angegebene API Key ist nicht gültig',
            ], 401);
        }

        // X-Studio-ID, if sent, must match the key
        if ($studioId && $gym->id != $studioId) {
            return response()->json([
                'error' => 'Studio ID stimmt nicht überein',
                'message' => 'X-Studio-ID stimmt nicht mit API Key überein',
            ], 401);
        }

        // Reject foreign origins before the request is processed. CORS headers
        // are set globally by Laravel's HandleCors (config cors: '*'), and they
        // would only hide the response anyway while side effects still happen.
        if (! $this->originService->isAllowed($gym, $request->headers->get('Origin'))) {
            return response()->json([
                'error' => 'Origin nicht erlaubt',
                'message' => 'Diese Website ist für das Widget nicht freigegeben',
            ], 403);
        }

        return [$gym, self::KEY_TYPE_PUBLIC];
    }

    /**
     * Authenticates a server-to-server request with the secret key. Failed
     * attempts are throttled per IP; a request with an Origin header is
     * rejected, because the key must never be used in a browser.
     *
     * @param  Request  $request  The incoming widget request
     * @param  string  $secretKey  The bearer token
     * @return array{0: Gym, 1: string}|JsonResponse The gym and key type, or a JSON error
     */
    private function authenticateSecretKey(Request $request, string $secretKey): array|JsonResponse
    {
        $throttleKey = 'widget-secret-auth:'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_SECRET_FAILURES_PER_IP)) {
            return response()->json([
                'error' => 'too_many_failed_attempts',
                'message' => 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte versuchen Sie es später erneut.',
            ], 429);
        }

        $gym = Gym::findByWidgetSecretKey($secretKey);

        if (! $gym) {
            RateLimiter::hit($throttleKey, self::SECRET_FAILURE_DECAY_SECONDS);

            return response()->json([
                'error' => 'invalid_secret_key',
                'message' => 'Der angegebene Secret Key ist nicht gültig.',
            ], 401);
        }

        RateLimiter::clear($throttleKey);

        $studioId = $request->header('X-Studio-ID');

        if ($studioId && $gym->id != $studioId) {
            return response()->json([
                'error' => 'studio_id_mismatch',
                'message' => 'X-Studio-ID stimmt nicht mit dem Secret Key überein.',
            ], 401);
        }

        // Browsers always send an Origin header on cross-origin requests. A
        // secret key arriving with one has been exposed in a frontend.
        $origin = $request->headers->get('Origin');

        if ($origin !== null && $origin !== '') {
            return response()->json([
                'error' => 'secret_key_in_browser',
                'message' => 'Der Secret Key darf nur serverseitig verwendet werden. Bitte erneuern Sie den Schlüssel, falls er in einer Website eingebunden war.',
            ], 403);
        }

        return [$gym, self::KEY_TYPE_SECRET];
    }
}
