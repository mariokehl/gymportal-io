<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Auth\AbstractAuthController;
use App\Models\Gym;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Services\LoginCodeVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Login of the member PWA and the branded app.
 *
 * The login code flow (send-code, verify-code) comes from AbstractAuthController;
 * this class adds what only members have: login across the locations of an
 * owner, static login codes for App Store review accounts and the device
 * binding of the branded app. Anonymous contract linking and the upgrade to
 * a full session are member-only endpoints.
 */
class AuthController extends AbstractAuthController
{
    /**
     * First branded app version that supports login across all locations of an owner.
     */
    private const CROSS_LOCATION_MIN_APP_VERSION = '1.0.2';

    protected function tokenScope(): string
    {
        return 'member-pwa';
    }

    /**
     * Branded app with device token: 90 days, otherwise: 7 days.
     */
    protected function tokenExpiration(Request $request): \DateTimeInterface
    {
        $deviceToken = $request->header('X-Device-Token');

        if ($this->isBrandedAppRequest($request) && $deviceToken) {
            return now()->addDays(90);
        }

        return now()->addDays(7);
    }

    protected function gymFilterScope(): array
    {
        return ['pwa_enabled' => true];
    }

    protected function rateLimitPrefix(): string
    {
        return 'member';
    }

    protected function memberResponseData(Member $member, Gym $gym): array
    {
        return $this->getFullMemberData($member, $gym);
    }

    protected function gymResponseData(Gym $gym): array
    {
        return $gym->getMemberAppData();
    }

    /**
     * Active members may log in, and pending ones, e.g. during a presale
     * before their contract starts.
     */
    protected function isMemberEligible(Member $member): bool
    {
        return in_array($member->status, ['active', 'pending'], true);
    }

    /**
     * Resolve the PWA-enabled gym by slug and check if login is allowed.
     * Returns the Gym on success, or a JsonResponse with the error on failure.
     */
    protected function resolveGymOrFail(Request $request): Gym|JsonResponse
    {
        $gym = parent::resolveGymOrFail($request);
        if ($gym instanceof JsonResponse) {
            return $gym;
        }

        if ($gym->isPwaLoginDisabled() && $this->isPwaRequest($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Der Login über die PWA ist momentan deaktiviert.',
                'error_code' => 'PWA_LOGIN_DISABLED',
                'app_store_links' => $gym->getAppStoreLinks(),
            ], 403);
        }

        return $gym;
    }

    /**
     * @return Collection<int, Member>
     */
    protected function findMembers(Request $request, string $email, Gym $gym): Collection
    {
        return $this->findMembersByEmail($request, $gym, $email);
    }

    /**
     * Static-code accounts get no email; the device binding and the device
     * limit of the branded app are checked before a code is sent.
     */
    protected function beforeSendLoginCode(Request $request, Member $member, Gym $gym): ?JsonResponse
    {
        if ($this->hasStaticLoginCode($member)) {
            Log::info('Static login code requested (no email sent)', [
                'member_id' => $member->id,
                'gym_id' => $gym->id,
                'ip' => $request->ip(),
            ]);

            return $this->codeSentResponse();
        }

        if ($blocked = $this->rejectIfDeviceBoundToOtherMember($request, $member)) {
            return $blocked;
        }

        $deviceToken = $request->header('X-Device-Token');
        if ($this->isBrandedAppRequest($request) && $deviceToken) {
            // A device already registered for this member is always allowed
            $isKnownDevice = MemberDevice::where('device_token', $deviceToken)
                ->where('member_id', $member->id)
                ->exists();

            if (! $isKnownDevice && MemberDevice::hasReachedLimit($member->id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dein Account ist bereits auf einem anderen Gerät aktiv. Aus Sicherheitsgründen kann die App nur auf einem Gerät gleichzeitig genutzt werden. Wenn du das Gerät wechseln möchtest, melde dich bitte kurz bei deinem Studio.',
                    'error_code' => 'DEVICE_LIMIT_REACHED',
                ], 403);
            }
        }

        return null;
    }

    /**
     * Static-code accounts (App Store review) check the reusable static code
     * and skip the device binding; all others must not log in on a device
     * bound to another member and need the code sent by email.
     */
    protected function verifyLoginCode(Request $request, Member $member): ?JsonResponse
    {
        if ($this->hasStaticLoginCode($member)) {
            return app(LoginCodeVerifier::class)->checkStaticCode($member, $request->code)
                ? null
                : $this->invalidCodeResponse();
        }

        if ($blocked = $this->rejectIfDeviceBoundToOtherMember($request, $member)) {
            return $blocked;
        }

        return parent::verifyLoginCode($request, $member);
    }

    /**
     * Register the device of a branded app (not for static-code accounts).
     */
    protected function afterVerifyCode(Request $request, Member $member, Gym $gym): void
    {
        $deviceToken = $request->header('X-Device-Token');

        if ($this->isBrandedAppRequest($request) && $deviceToken && ! $this->hasStaticLoginCode($member)) {
            MemberDevice::registerForMember(
                $member->id,
                $deviceToken,
                $request->ip(),
                $request->userAgent()
            );
        }
    }

    /**
     * Link a contract anonymously using email and birth date.
     * Returns a limited anonymous token with masked member data.
     */
    public function linkContractAnonymous(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'birth_date' => 'required|date',
            'gym_slug' => 'required|string',
        ]);

        $email = strtolower($request->email);

        // Rate Limiting
        $key = 'link-contract:'.$request->ip().':'.$email;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'success' => false,
                'message' => 'Zu viele Versuche. Bitte warte vor dem nächsten Versuch.',
                'error_code' => 'RATE_LIMITED',
            ], 429);
        }

        $gym = $this->resolveGymOrFail($request);
        if ($gym instanceof JsonResponse) {
            return $gym;
        }

        /**
         * Find member by email and birth_date
         *
         * @var Member|null $member
         */
        $member = $this->findMembersByEmail($request, $gym, $email, $request->birth_date)->first();

        if (! $member) {
            RateLimiter::hit($key, 300);

            return response()->json([
                'message' => 'Kein Vertrag mit dieser E-Mail und Geburtsdatum gefunden.',
            ], 404);
        }

        $gym = $member->gym;

        // Block when the device is already bound to a different member account
        // (skipped for static-code accounts used by App Store reviewers)
        $hasStaticCode = $this->hasStaticLoginCode($member);
        if (! $hasStaticCode) {
            if ($blocked = $this->rejectIfDeviceBoundToOtherMember($request, $member)) {
                return $blocked;
            }
        }

        // Create anonymous token with limited abilities
        $token = $member->createToken(
            'member-pwa-anonymous', ['member-pwa', 'anonymous'], now()->addDays(365)
        )->plainTextToken;

        // Send verification code for potential upgrade
        // try {
        //    $loginCode = LoginCode::createForMember($member);
        //    Mail::to($member->email)->send(
        //        new LoginCodeMail($loginCode, $member, $gym)
        //    );
        // } catch (\Exception $e) {
        //    Log::warning('Failed to send verification code during anonymous link', [
        //        'member_id' => $member->id,
        //        'error' => $e->getMessage()
        //    ]);
        // }

        RateLimiter::clear($key);

        Log::info('Member linked contract anonymously', [
            'member_id' => $member->id,
            'gym_id' => $gym->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'token' => $token,
            'token_type' => 'anonymous',
            'member' => $this->getMaskedMemberData($member, $gym),
        ]);
    }

    /**
     * Upgrade an anonymous session to a full session using verification code.
     */
    public function upgradeSession(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string|size:6',
            'gym_slug' => 'required|string',
        ]);

        /** @var Member $member */
        $member = $request->user();

        if (! $member) {
            return response()->json([
                'success' => false,
                'message' => 'Nicht authentifiziert',
                'error_code' => 'UNAUTHENTICATED',
            ], 401);
        }

        // Rate Limiting
        $key = 'upgrade-session:'.$request->ip().':'.$member->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'success' => false,
                'message' => 'Zu viele fehlgeschlagene Versuche. Bitte warte.',
                'error_code' => 'RATE_LIMITED',
            ], 429);
        }

        $gym = Gym::where('slug', $request->gym_slug)
            ->where('pwa_enabled', true)
            ->first();

        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym nicht gefunden',
                'error_code' => 'GYM_NOT_FOUND',
            ], 404);
        }

        // Verify member belongs to this gym (cross-location capable app: any gym of the same owner)
        $belongsToGym = $member->gym_id === $gym->id
            || ($this->supportsCrossLocationLogin($request) && $member->gym?->owner_id === $gym->owner_id);

        if (! $belongsToGym) {
            return response()->json([
                'success' => false,
                'message' => 'Ungültige Gym-Zuordnung',
                'error_code' => 'INVALID_GYM',
            ], 403);
        }

        $gym = $member->gym;

        $hasStaticCode = $this->hasStaticLoginCode($member);

        // Block upgrade attempts when the device is already bound to a different member account
        // (skipped for static-code accounts used by App Store reviewers)
        if (! $hasStaticCode) {
            if ($blocked = $this->rejectIfDeviceBoundToOtherMember($request, $member)) {
                return $blocked;
            }
        }

        // Check if member has a static login code configured
        if ($hasStaticCode) {
            // Verify against static code
            if (! app(LoginCodeVerifier::class)->checkStaticCode($member, $request->code)) {
                RateLimiter::hit($key, 60);

                return response()->json([
                    'success' => false,
                    'message' => 'Ungültiger oder abgelaufener Code',
                    'error_code' => 'INVALID_CODE',
                ], 422);
            }

            // Static code is valid - no need to mark as used
            // (it can be reused for App Store review)
        } else {
            // Normal flow: check database login code
            if (! app(LoginCodeVerifier::class)->checkIssuedCode($member, $request->code)) {
                RateLimiter::hit($key, 60);

                return response()->json([
                    'success' => false,
                    'message' => 'Ungültiger oder abgelaufener Code',
                    'error_code' => 'INVALID_CODE',
                ], 422);
            }
        }

        // Delete current anonymous token
        $member->currentAccessToken()->delete();

        // Create new full session token
        $token = $member->createToken('member-pwa-full', ['member-pwa', 'full'], $this->tokenExpiration($request))->plainTextToken;

        RateLimiter::clear($key);

        Log::info('Member upgraded to full session', [
            'member_id' => $member->id,
            'gym_id' => $gym->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'token' => $token,
            'token_type' => 'full',
            'member' => $this->getFullMemberData($member, $gym),
        ]);
    }

    /**
     * Find members by email (and optionally birth date).
     *
     * The PWA and older branded apps stay scoped to the requested gym.
     * Branded apps from CROSS_LOCATION_MIN_APP_VERSION on search all
     * PWA-enabled gyms of the same owner, so members of every location can
     * log in. Order: members with an active membership first, then active
     * before pending before any other member status, then the requested gym,
     * then the most recent record.
     *
     * @return Collection<int, Member>
     */
    private function findMembersByEmail(Request $request, Gym $gym, string $email, ?string $birthDate = null): Collection
    {
        $query = Member::whereRaw('LOWER(email) = ?', [$email]);

        if ($birthDate !== null) {
            $query->whereDate('birth_date', $birthDate);
        }

        if (! $this->supportsCrossLocationLogin($request)) {
            return $query->where('gym_id', $gym->id)->limit(1)->get();
        }

        $gymIds = Gym::where('owner_id', $gym->owner_id)->pwaEnabled()->pluck('id');

        return $query->whereIn('gym_id', $gymIds)
            ->withExists(['memberships as has_active_membership' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('has_active_membership')
            ->orderByRaw("CASE members.status WHEN 'active' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")
            ->orderByRaw('CASE WHEN members.gym_id = ? THEN 0 ELSE 1 END', [$gym->id])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Check if the request comes from the PWA.
     * The PWA sends X-Client-Type: pwa. Requests without this header
     * (e.g. from the branded native app) are not considered PWA requests.
     */
    private function isPwaRequest(Request $request): bool
    {
        return $request->header('X-Client-Type') === 'pwa';
    }

    /**
     * Check if the request comes from a branded native app (not the generic PWA).
     */
    private function isBrandedAppRequest(Request $request): bool
    {
        return $request->header('X-Client-Type') === 'branded-app';
    }

    /**
     * Check if the branded app can handle a member of another location of the
     * same owner, i.e. it stores the gym slug from the login response.
     * The app sends its version in X-App-Version.
     */
    private function supportsCrossLocationLogin(Request $request): bool
    {
        $version = $request->header('X-App-Version');

        return $this->isBrandedAppRequest($request)
            && is_string($version)
            && preg_match('/^\d+(\.\d+)*$/', $version) === 1
            && version_compare($version, self::CROSS_LOCATION_MIN_APP_VERSION, '>=');
    }

    /**
     * Reject the login when the supplied device token is already bound to a different member.
     * A device must never be transferred between accounts.
     */
    private function rejectIfDeviceBoundToOtherMember(Request $request, Member $member): ?JsonResponse
    {
        if (! $this->isBrandedAppRequest($request)) {
            return null;
        }

        $deviceToken = $request->header('X-Device-Token');
        if (! $deviceToken) {
            return null;
        }

        $boundToOther = MemberDevice::where('device_token', $deviceToken)
            ->where('member_id', '!=', $member->id)
            ->exists();

        if (! $boundToOther) {
            return null;
        }

        Log::warning('Login blocked: device token already bound to another member', [
            'attempted_member_id' => $member->id,
            'device_token' => substr($deviceToken, 0, 8).'...',
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Dieses Gerät ist bereits einem anderen Konto zugeordnet. Bitte wende dich an dein Studio.',
            'error_code' => 'DEVICE_BOUND_TO_OTHER_MEMBER',
        ], 403);
    }

    private function hasStaticLoginCode(Member $member): bool
    {
        return (bool) $member->accessConfig?->hasStaticLoginCode();
    }

    /**
     * Get masked member data for anonymous sessions.
     */
    private function getMaskedMemberData(Member $member, Gym $gym): array
    {
        return [
            'id' => $member->id,
            'member_number' => $member->member_number,
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone_masked' => $member->masked_phone,
            'address_masked' => $member->masked_address,
            'postal_code_masked' => $member->masked_postal_code,
            'city_masked' => $member->masked_city,
            'birth_date_masked' => $member->masked_birth_date,
            'status' => $member->status,
            'avatar_url' => null,
            'joined_date' => $member->joined_date?->format('Y-m-d'),
            'gym' => [
                'id' => $gym->id,
                'name' => $gym->name,
                'slug' => $gym->slug,
            ],
            'is_verified' => false,
        ];
    }

    /**
     * Get full member data for verified sessions.
     */
    private function getFullMemberData(Member $member, Gym $gym): array
    {
        return [
            'id' => $member->id,
            'member_number' => $member->member_number,
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => $member->phone,
            'address' => $member->address,
            'postal_code' => $member->postal_code,
            'city' => $member->city,
            'birth_date' => $member->birth_date?->format('Y-m-d'),
            'status' => $member->status,
            'avatar_url' => null,
            'joined_date' => $member->joined_date?->format('Y-m-d'),
            'gym' => [
                'id' => $gym->id,
                'name' => $gym->name,
                'slug' => $gym->slug,
            ],
            'is_verified' => true,
        ];
    }
}
