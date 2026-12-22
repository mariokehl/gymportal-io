<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Mail\LoginCodeMail;
use App\Models\Gym;
use App\Models\LoginCode;
use App\Models\Member;
use App\Services\LoginCodeVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

abstract class AbstractAuthController extends Controller
{
    /**
     * Token scope prefix, e.g. 'member-pwa' or 'guest-pwa'.
     */
    abstract protected function tokenScope(): string;

    /**
     * Token expiration for full sessions.
     */
    abstract protected function tokenExpiration(Request $request): \DateTimeInterface;

    /**
     * Gym filter scope, e.g. ['pwa_enabled' => true] or ['guest_enabled' => true].
     */
    abstract protected function gymFilterScope(): array;

    /**
     * Build the member data array returned after successful login.
     */
    abstract protected function memberResponseData(Member $member, Gym $gym): array;

    /**
     * Build the gym data array returned after successful login.
     */
    abstract protected function gymResponseData(Gym $gym): array;

    /**
     * Rate limit key prefix to avoid collisions between member and guest flows.
     */
    abstract protected function rateLimitPrefix(): string;

    /**
     * Request a one-time login code for a member of the given gym.
     *
     * Validates the email address and gym slug, resolves the gym within the
     * subclass's gym filter scope and looks up the member via findMembers()
     * (in that gym only, unless a subclass widens the search). Requests are
     * rate limited per IP and email address (3 attempts per
     * minute). To prevent account enumeration, unknown and ineligible
     * accounts receive the same response as a successfully sent code.
     * Subclasses can intercept the flow via beforeSendLoginCode() before
     * the code is created and mailed; a JSON response from that hook is
     * returned as is.
     *
     * @return JsonResponse 200 with the generic "code sent" answer and the
     *                      code lifetime in seconds; 404 if the gym is not
     *                      found or access is disabled; 422 if the member
     *                      has no email address; 429 if rate limited;
     *                      500 if the email could not be sent; or any
     *                      response returned by resolveGymOrFail() or
     *                      beforeSendLoginCode()
     */
    public function sendLoginCode(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'gym_slug' => 'required|string',
        ]);

        $email = strtolower($request->email);

        $key = $this->rateLimitPrefix().'-login:'.$request->ip().':'.$email;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return $this->rateLimitedResponse();
        }

        $gym = $this->resolveGymOrFail($request);
        if ($gym instanceof JsonResponse) {
            return $gym;
        }

        $member = $this->findMembers($request, $email, $gym)->first();

        // Unknown and ineligible accounts get the same answer as a sent code,
        // so the endpoint cannot be used to find out who has an account.
        if (! $member || ! $this->isMemberEligible($member)) {
            RateLimiter::hit($key, 60);

            return $this->codeSentResponse();
        }

        // The member may belong to another location of the same owner.
        $gym = $member->gym;

        // Hook for subclass-specific pre-send checks (e.g. static codes, device limits)
        $preCheck = $this->beforeSendLoginCode($request, $member, $gym);
        if ($preCheck instanceof JsonResponse) {
            return $preCheck;
        }

        return $this->createAndSendCode($member, $gym, $key, $request);
    }

    /**
     * Verify a login code and issue a full-session API token.
     *
     * Validates the email address, the six-character code and the gym slug,
     * resolves the gym within the subclass's gym filter scope and looks up
     * the member via findMembers(); when several accounts match, the one
     * with the most recently issued code is checked. Failed attempts are rate limited per IP
     * and email address (5 attempts per minute); the limit is cleared after
     * a successful login. An unknown email address gets the same answer as
     * a wrong code, so the endpoint cannot be used to find out who has an
     * account. The code check runs through verifyLoginCode(), which
     * subclasses can override (e.g. for static codes).
     *
     * On success, a Sanctum token with the abilities [tokenScope(), 'full']
     * and the expiration from tokenExpiration() is created, then the
     * afterVerifyCode() hook runs (e.g. for device registration).
     *
     * @return JsonResponse 200 with the plain-text token, token type and the
     *                      member and gym data; 404 if the gym is not found
     *                      or access is disabled; 422 if the code is invalid
     *                      or expired or the member is unknown; 429 if rate
     *                      limited; or any error response returned by
     *                      resolveGymOrFail() or verifyLoginCode()
     */
    public function verifyCode(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|size:6',
            'gym_slug' => 'required|string',
        ]);

        $email = strtolower($request->email);

        $key = $this->rateLimitPrefix().'-verify:'.$request->ip().':'.$email;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'success' => false,
                'message' => 'Zu viele fehlgeschlagene Versuche. Bitte warte.',
                'error_code' => 'RATE_LIMITED',
            ], 429);
        }

        $gym = $this->resolveGymOrFail($request);
        if ($gym instanceof JsonResponse) {
            return $gym;
        }

        /** @var Member|null $member */
        $member = app(LoginCodeVerifier::class)->accountWithPendingCode(
            $this->findMembers($request, $email, $gym)
        );

        // Same answer as a wrong code, so an unknown address is not revealed.
        if (! $member) {
            RateLimiter::hit($key, 60);

            return $this->invalidCodeResponse();
        }

        // The member may belong to another location of the same owner.
        $gym = $member->gym;

        // Verify the code (subclass can override for static codes etc.)
        $codeResult = $this->verifyLoginCode($request, $member);
        if ($codeResult instanceof JsonResponse) {
            RateLimiter::hit($key, 60);

            return $codeResult;
        }

        $tokenName = $this->tokenScope().'-full';
        $token = $member->createToken(
            $tokenName,
            [$this->tokenScope(), 'full'],
            $this->tokenExpiration($request)
        )->plainTextToken;

        // Hook for subclass-specific post-verify actions (e.g. device registration)
        $this->afterVerifyCode($request, $member, $gym);

        RateLimiter::clear($key);

        Log::info('Member logged in successfully', [
            'member_id' => $member->id,
            'gym_id' => $gym->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Anmeldung erfolgreich',
            'token' => $token,
            'token_type' => 'full',
            'member' => $this->memberResponseData($member, $gym),
            'gym' => $this->gymResponseData($gym),
        ]);
    }

    /**
     * Log the member out by revoking the access token of the current request.
     *
     * Only the token that authenticated this request is deleted, so sessions
     * on other devices stay valid. The routes are protected by the Sanctum
     * guard and the subclass's token ability (e.g. 'member-pwa' or
     * 'guest-pwa'), so unauthenticated calls are rejected before they get
     * here; the null-safe call only guards against a missing user and then
     * answers with success without revoking anything.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logout erfolgreich',
        ]);
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    protected function resolveGymOrFail(Request $request): Gym|JsonResponse
    {
        $gym = Gym::where('slug', $request->gym_slug)
            ->where($this->gymFilterScope())
            ->first();

        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Studio nicht gefunden oder Zugang nicht aktiviert',
                'error_code' => 'GYM_NOT_FOUND',
            ], 404);
        }

        return $gym;
    }

    /**
     * Accounts that may log in with this email address, best match first.
     * Searches the requested gym only; a subclass may widen the search to
     * other gyms of the same owner, never beyond.
     *
     * @return Collection<int, Member>
     */
    protected function findMembers(Request $request, string $email, Gym $gym): Collection
    {
        return Member::whereRaw('LOWER(email) = ?', [$email])
            ->where('gym_id', $gym->id)
            ->limit(1)
            ->get();
    }

    protected function findMember(string $email, Gym $gym): ?Member
    {
        return Member::whereRaw('LOWER(email) = ?', [$email])
            ->where('gym_id', $gym->id)
            ->first();
    }

    /**
     * Check if the member is eligible to authenticate.
     * Override in subclass if different status requirements apply.
     */
    protected function isMemberEligible(Member $member): bool
    {
        return in_array($member->status, ['active', 'extern']);
    }

    /**
     * Hook called before sending a login code.
     * Return a JsonResponse to short-circuit, or null to continue.
     */
    protected function beforeSendLoginCode(Request $request, Member $member, Gym $gym): ?JsonResponse
    {
        return null;
    }

    /**
     * Verify the login code. Return null on success, or a JsonResponse on failure.
     * Override in subclass for static login code support.
     */
    protected function verifyLoginCode(Request $request, Member $member): ?JsonResponse
    {
        if (! app(LoginCodeVerifier::class)->checkIssuedCode($member, $request->code)) {
            return $this->invalidCodeResponse();
        }

        return null;
    }

    /**
     * Hook called after successful code verification (before response).
     */
    protected function afterVerifyCode(Request $request, Member $member, Gym $gym): void
    {
        // no-op by default
    }

    protected function createAndSendCode(Member $member, Gym $gym, string $rateLimitKey, Request $request): JsonResponse
    {
        // Per-account cap, independent of the client IP. Answered like a sent
        // code: a distinct error would reveal that the account exists.
        if (! app(LoginCodeVerifier::class)->mayIssueCode($member)) {
            Log::warning('Login code not sent: hourly limit reached', [
                'member_id' => $member->id,
                'ip' => $request->ip(),
            ]);

            return $this->codeSentResponse();
        }

        $loginCode = LoginCode::createForMember($member);
        app(LoginCodeVerifier::class)->recordIssuedCode($member);
        $result = app(MemberMailDispatcher::class)->sendToMember($member, new LoginCodeMail($loginCode, $member, $gym));

        if ($result->wasSkipped()) {
            return response()->json([
                'success' => false,
                'message' => 'Für dieses Konto ist keine E-Mail-Adresse hinterlegt. Bitte wende dich an dein Studio.',
                'error_code' => $result->errorCode ?? 'MEMBER_NO_EMAIL',
            ], 422);
        }

        if ($result->hasFailed()) {
            return response()->json([
                'success' => false,
                'message' => 'Fehler beim Versenden der E-Mail. Bitte versuche es später erneut.',
                'error_code' => 'EMAIL_SEND_FAILED',
            ], 500);
        }

        RateLimiter::hit($rateLimitKey, 60);

        return $this->codeSentResponse();
    }

    /**
     * The one answer to every login code request, whether or not an account
     * exists for the address.
     */
    protected function codeSentResponse(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Falls ein Konto zu dieser E-Mail-Adresse besteht, haben wir dir einen Anmeldecode geschickt.',
            'expires_in' => LoginCode::EXPIRY_MINUTES * 60,
        ]);
    }

    protected function invalidCodeResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Ungültiger oder abgelaufener Code',
            'error_code' => 'INVALID_CODE',
        ], 422);
    }

    protected function rateLimitedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Zu viele Versuche. Bitte warte vor dem nächsten Versuch.',
            'error_code' => 'RATE_LIMITED',
        ], 429);
    }
}
