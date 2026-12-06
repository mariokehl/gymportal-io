<?php

namespace App\Http\Controllers\Api;

use App\Enums\MemberStatus;
use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymScanner;
use App\Models\Member;
use App\Models\MemberAccessLog;
use App\Models\Membership;
use App\Models\PendingSolariumRedemption;
use App\Models\ScannerAccessLog;
use App\Services\CrossLocationAccessService;
use App\Services\DeviceAccessService;
use App\Services\GuestEntitlementService;
use App\Services\GuestQrCodeService;
use App\Services\NfcTagService;
use App\Services\ScannerValidationService;
use App\Services\SolariumRedemptionService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ScannerController extends Controller
{
    /**
     * How long a granted add-on use suppresses another booking of the same
     * add-on. Covers the burst of scans a reader emits while the member holds
     * the code in front of it, without hiding a genuine second use.
     */
    private const ADDON_DEBOUNCE_SECONDS = 60;

    public function __construct(
        private ScannerValidationService $validationService,
        private DeviceAccessService $deviceAccessService,
        private CrossLocationAccessService $crossLocationService,
        private NfcTagService $nfcTags,
        private GuestEntitlementService $guestEntitlements,
        private GuestQrCodeService $guestQrCodes,
        private SolariumRedemptionService $solariumRedemptions
    ) {}

    /**
     * Scanner reports itself as online.
     *
     * Route: GET /api/scanner/ping
     *
     * Cache-first heartbeat: writes a timestamp to the cache on every ping,
     * but updates the DB (last_seen_at) at most once per 60 minutes.
     */
    public function ping(Request $request): JsonResponse
    {
        /** @var GymScanner $scanner */
        $scanner = $request->get('scanner');
        $cacheKey = "scanner_heartbeat:{$scanner->id}";

        // Refresh the cached timestamp on every ping (TTL 25 min → tolerates one missed 12-min ping)
        Cache::put($cacheKey, now()->toIso8601String(), now()->addMinutes(25));

        // Only touch the DB if the last DB write is more than 60 minutes ago
        $dbThrottleKey = "scanner_db_throttle:{$scanner->id}";
        if (! Cache::has($dbThrottleKey)) {
            $scanner->touch();
            Cache::put($dbThrottleKey, true, now()->addMinutes(60));
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Scanner checks whether the membership is valid.
     *
     * Route: GET /api/scanner/verify-membership
     *
     * The scanner client reads the decision from the status code, so these are
     * part of the contract: 200 carries the decision in the body, 400 marks a
     * malformed scan, 403 a deliberate denial, 404 an unknown member or card
     * (including one belonging to another gym), 500 an unexpected failure.
     */
    public function verifyMembership(Request $request): JsonResponse|Response
    {
        $validator = Validator::make($request->all(), [
            'scan_type' => 'required|string|in:qr_code,nfc_card,rolling_qr,guest_service',
            'member_id' => 'required_if:scan_type,qr_code|required_if:scan_type,rolling_qr|required_if:scan_type,guest_service|string',
            'nfc_card_id' => 'required_if:scan_type,nfc_card|string',
            // The raw guest QR code; its authenticity is checked here, not on the device.
            'guest_qr' => 'required_if:scan_type,guest_service|string|max:1000',
        ]);

        if ($validator->fails()) {
            return new Response(status: 400);
        }

        $scanner = $request->get('scanner');
        $scanType = $request->input('scan_type');
        $checkInMethod = $scanType === 'rolling_qr' ? 'qr_code' : $scanType;
        $nfcCardId = $request->input('nfc_card_id');
        $member = null;

        try {
            // Resolve the member based on the scan type. Lookups stay inside the
            // scanner's organisation — a device must never open for a member of
            // an unrelated studio, so an outside ID still reads as unknown.
            // Whether a member of a *sibling* location actually gets in is
            // decided further down by CrossLocationAccessService; being findable
            // here is not permission.
            $organizationGymIds = $this->organizationGymIds($scanner->gym_id);

            if ($scanType === 'qr_code' || $scanType === 'rolling_qr' || $scanType === 'guest_service') {
                $memberId = $request->input('member_id');
                $member = Member::whereIn('gym_id', $organizationGymIds)
                    ->whereKey($memberId)
                    ->first();
            } elseif ($scanType === 'nfc_card') {
                $accessConfig = $this->nfcTags->findConfigByUid($nfcCardId, $organizationGymIds);

                if ($accessConfig && ! $accessConfig->nfc_enabled) {
                    $this->logAccessFromVerify(
                        $scanner,
                        $accessConfig->member_id,
                        $scanType,
                        false,
                        'NFC-Zugang ist deaktiviert',
                        $nfcCardId,
                        $accessConfig->member?->gym_id
                    );

                    return new Response(status: 403);
                }

                $member = $accessConfig?->member;
            }

            // Member not found
            if (! $member) {
                $this->logAccessFromVerify(
                    $scanner,
                    $request->input('member_id', ''),
                    $scanType,
                    false,
                    $scanType === 'nfc_card' ? 'NFC-ID nicht erkannt' : 'Mitglied nicht gefunden',
                    $nfcCardId
                );

                return new Response(status: 404);
            }

            // Member is neither active nor a guest (e.g. locked, cancelled, pending)
            if (! $member->isActive() && ! $member->isExtern()) {
                $this->logAccessFromVerify(
                    $scanner,
                    $member->id,
                    $scanType,
                    false,
                    'Mitglied ist nicht aktiv (Status: '.MemberStatus::labelFor($member->status).')',
                    $nfcCardId,
                    $member->gym_id
                );

                return new Response(status: 403);
            }

            // Guest service QR code (day pass, visit card, solarium minutes).
            // Handled before the member debounce below, which would grant
            // access without checking the code.
            if ($scanType === 'guest_service') {
                return $this->verifyGuestService($scanner, $member, $request->input('guest_qr'));
            }

            // Repeated scan within the debounce window: grant access right away
            // without booking it a second time. Access devices look at the
            // check-ins, add-on devices at their own usage log — a dispenser
            // must never wave a member through on the strength of a door scan,
            // otherwise someone without a drink package would get served right
            // after checking in.
            if ($scanner->isAddonLinked()) {
                $recentAddonAccess = $this->recentAddonAccess($scanner, $member);

                if ($recentAddonAccess) {
                    return response()->json([
                        'member_id' => $member->id,
                        'active' => $member->isActive(),
                        'membership_expires' => $recentAddonAccess->accessed_at,
                        'access_allowed' => true,
                        'scan_type' => $scanType,
                        'message' => 'Zugang bereits gewährt',
                    ]);
                }
            } else {
                $recentCheckIn = CheckIn::where('member_id', $member->id)
                    ->where('check_in_time', '>=', now()->subSeconds(30))
                    ->first();

                if ($recentCheckIn) {
                    return response()->json([
                        'member_id' => $member->id,
                        'active' => $member->isActive(),
                        'membership_expires' => $recentCheckIn->check_in_time,
                        'access_allowed' => true,
                        'scan_type' => $scanType,
                        'message' => 'Zugang bereits gewährt',
                    ]);
                }
            }

            // Guest access: skip the membership check
            if ($member->hasGuestAccess()) {
                // A guest holds no contract, so nothing can cover another
                // location — check() denies any location but their own.
                if (! $this->passesCrossLocationCheck($scanner, $member, null, $scanType, $nfcCardId)) {
                    return new Response(status: 403);
                }

                // Add-ons are only sold together with a membership, so there is
                // nothing for a guest to get at a dispenser.
                [$serviceAllowed, $serviceDenial, $servedAddonId] = $this->deviceAccessService->check(
                    $scanner,
                    $member,
                    null
                );

                if (! $serviceAllowed) {
                    $this->logAccessFromVerify(
                        $scanner,
                        $member->id,
                        $scanType,
                        false,
                        $serviceDenial,
                        $nfcCardId,
                        $member->gym_id
                    );
                    $this->deviceAccessService->logUsage(
                        $scanner,
                        $member,
                        $scanType,
                        false,
                        $serviceDenial
                    );

                    return $this->deniedResponse($serviceDenial);
                }

                $this->logAccessFromVerify(
                    $scanner,
                    $member->id,
                    $scanType,
                    true,
                    null,
                    $nfcCardId,
                    $member->gym_id
                );

                // Booked against the visited location, not the member's home
                // one — the check-in happened here.
                CheckIn::create([
                    'member_id' => $member->id,
                    'gym_id' => $scanner->gym_id,
                    'check_in_time' => now(),
                    'check_in_method' => $checkInMethod,
                ]);

                return response()->json([
                    'member_id' => $member->id,
                    'active' => $member->isActive(),
                    'membership_expires' => null,
                    'access_allowed' => true,
                    'scan_type' => $scanType,
                    'message' => 'Zugang gewährt (Gastzugang)',
                ]);
            }

            // Check for an active membership
            $activeMembership = $member->activeMembership();

            if (! $activeMembership) {
                $this->logAccessFromVerify(
                    $scanner,
                    $member->id,
                    $scanType,
                    false,
                    'Keine aktive Mitgliedschaft',
                    $nfcCardId,
                    $member->gym_id
                );

                return new Response(status: 403);
            }

            // Check whether start_date lies in the past
            if ($activeMembership->start_date->isPast() || $activeMembership->start_date->isToday()) {
                // Membership is valid — but if the member belongs to another
                // location of the organisation, both the location and the
                // contract have to allow this check-in.
                if (! $this->passesCrossLocationCheck($scanner, $member, $activeMembership, $scanType, $nfcCardId)) {
                    return new Response(status: 403);
                }

                // Now check whether the device's service (e.g. drink package)
                // has been booked as well.
                [$serviceAllowed, $serviceDenial, $servedAddonId] = $this->deviceAccessService->check(
                    $scanner,
                    $member,
                    $activeMembership
                );

                if (! $serviceAllowed) {
                    $this->logAccessFromVerify(
                        $scanner,
                        $member->id,
                        $scanType,
                        false,
                        $serviceDenial,
                        $nfcCardId,
                        $member->gym_id
                    );
                    $this->deviceAccessService->logUsage(
                        $scanner,
                        $member,
                        $scanType,
                        false,
                        $serviceDenial
                    );

                    return $this->deniedResponse($serviceDenial);
                }

                $this->logAccessFromVerify(
                    $scanner,
                    $member->id,
                    $scanType,
                    true,
                    null,
                    $nfcCardId,
                    $member->gym_id
                );
                $this->deviceAccessService->logUsage($scanner, $member, $scanType, true, null, $servedAddonId);

                // A dispenser scan is not a gym visit — only access devices
                // write a check-in.
                if (! $scanner->isAddonLinked()) {
                    CheckIn::create([
                        'member_id' => $member->id,
                        'gym_id' => $scanner->gym_id,
                        'check_in_time' => now(),
                        'check_in_method' => $checkInMethod,
                    ]);
                }

                return response()->json([
                    'member_id' => $member->id,
                    'active' => $member->isActive(),
                    'membership_expires' => $activeMembership->end_date,
                    'access_allowed' => true,
                    'scan_type' => $scanType,
                    'message' => 'Zugang gewährt',
                ]);
            } else {
                // Membership has not started yet
                $this->logAccessFromVerify(
                    $scanner,
                    $member->id,
                    $scanType,
                    false,
                    'Mitgliedschaft startet am '.$activeMembership->start_date->format('d.m.Y'),
                    $nfcCardId,
                    $member->gym_id
                );

                return new Response(status: 403);
            }

        } catch (Exception $e) {
            Log::error('Membership verification error', [
                'error' => $e->getMessage(),
                'scan_type' => $scanType,
            ]);

            if ($scanner) {
                $this->logAccessFromVerify(
                    $scanner,
                    $member?->id ?? $request->input('member_id', ''),
                    $scanType,
                    false,
                    'Systemfehler',
                    $nfcCardId,
                    $member?->gym_id
                );
            }

            return new Response(status: 500);
        }
    }

    /**
     * Decide on a guest service QR code. The response keeps the contract the
     * scanner client expects for this scan type (access_allowed,
     * service_allowed, services).
     */
    private function verifyGuestService(GymScanner $scanner, Member $member, ?string $guestQr): JsonResponse|Response
    {
        if ($member->gym_id !== $scanner->gym_id) {
            $this->logAccessFromVerify(
                $scanner,
                $member->id,
                'guest_service',
                false,
                'Gastprodukte gelten nur im Studio, in dem sie gekauft wurden',
                null,
                $member->gym_id
            );

            return new Response(status: 403);
        }

        if ($scanner->isAddonLinked()) {
            $this->logAccessFromVerify($scanner, $member->id, 'guest_service', false, 'Gerät nicht für Gäste freigegeben', null, $member->gym_id);

            return new Response(status: 403);
        }

        $invalidCode = $this->guestQrCodes->verify($member, $guestQr, $scanner);

        if ($invalidCode) {
            $this->logAccessFromVerify($scanner, $member->id, 'guest_service', false, $invalidCode, null, $member->gym_id);

            return response()->json([
                'member_id' => $member->id,
                'access_allowed' => false,
                'service_allowed' => false,
                'scan_type' => 'guest_service',
                'message' => $invalidCode,
            ], 403);
        }

        // The reader repeats a code while it is held in front of it; a visit
        // card entry must only be used once per visit.
        if (! $scanner->isSolarium()) {
            $recentCheckIn = CheckIn::where('member_id', $member->id)
                ->where('check_in_time', '>=', now()->subSeconds(30))
                ->exists();

            if ($recentCheckIn) {
                return response()->json([
                    'member_id' => $member->id,
                    'access_allowed' => true,
                    'service_allowed' => true,
                    'scan_type' => 'guest_service',
                    'message' => 'Zugang bereits gewährt',
                ]);
            }
        }

        $result = $this->guestEntitlements->redeemAtScanner($scanner, $member);

        $this->logAccessFromVerify(
            $scanner,
            $member->id,
            'guest_service',
            $result['access_allowed'],
            $result['message'],
            null,
            $member->gym_id
        );

        if (! $result['access_allowed']) {
            return response()->json([
                'member_id' => $member->id,
                'access_allowed' => false,
                'service_allowed' => false,
                'scan_type' => 'guest_service',
                'message' => $result['message'],
            ], 403);
        }

        // A solarium visit is not a gym visit, so only entrance devices book
        // a check-in.
        if (! $scanner->isSolarium()) {
            CheckIn::create([
                'member_id' => $member->id,
                'gym_id' => $scanner->gym_id,
                'check_in_time' => now(),
                'check_in_method' => 'guest_service',
            ]);
        }

        return response()->json([
            'member_id' => $member->id,
            'access_allowed' => true,
            'service_allowed' => true,
            'scan_type' => 'guest_service',
            'services' => $result['entitlements'],
            'member' => $member->only(['first_name', 'last_name', 'member_number']),
            'message' => $result['message'],
        ]);
    }

    /**
     * Solarium terminal fetches the redemptions it has to switch.
     *
     * Route: GET /api/scanner/pending-solarium-redemptions
     *
     * has_recent_checkins tells the terminal to poll more frequently because
     * a guest has just scanned at a solarium of this gym.
     */
    public function pendingSolariumRedemptions(Request $request): JsonResponse
    {
        /** @var GymScanner $scanner */
        $scanner = $request->get('scanner');

        if (! $scanner->isSolarium()) {
            return response()->json(['error' => 'Dieses Gerät ist kein Solarium.'], 403);
        }

        $redemptions = $this->solariumRedemptions->pendingFor($scanner);

        return response()->json([
            'redemptions' => $redemptions->map(fn (PendingSolariumRedemption $redemption) => [
                'id' => $redemption->id,
                'member_id' => $redemption->member_id,
                'minutes' => $redemption->minutes,
                'created_at' => $redemption->created_at->toIso8601String(),
            ])->values(),
            'has_recent_checkins' => $this->solariumRedemptions->hasRecentScan($scanner),
        ]);
    }

    /**
     * Solarium terminal confirms a redemption. "failed" returns the reserved
     * minutes to the guest.
     *
     * Route: POST /api/scanner/pending-solarium-redemptions/{id}/acknowledge
     */
    public function acknowledgeSolariumRedemption(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:completed,failed',
            'reason' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed'], 422);
        }

        /** @var GymScanner $scanner */
        $scanner = $request->get('scanner');

        if (! $scanner->isSolarium()) {
            return response()->json(['error' => 'Dieses Gerät ist kein Solarium.'], 403);
        }

        $redemption = PendingSolariumRedemption::where('gym_id', $scanner->gym_id)->find($id);

        if (! $redemption) {
            return response()->json(['error' => 'Einlösung nicht gefunden'], 404);
        }

        $acknowledged = $this->solariumRedemptions->acknowledge(
            $redemption,
            $scanner,
            $request->input('status') === 'completed',
            $request->input('reason')
        );

        if (! $acknowledged) {
            return response()->json([
                'error' => 'Einlösung ist nicht mehr offen',
                'current_status' => $redemption->fresh()->status,
            ], 409);
        }

        return response()->json([
            'success' => true,
            'status' => $redemption->status,
        ]);
    }

    /**
     * Scanner asks whether a scanned code is genuine.
     *
     * Route: GET /api/scanner/verify-member
     *
     * The device holds only its own SECRET_KEY and therefore cannot verify a
     * code signed by a sibling location. This endpoint does it centrally: the
     * member is looked up across the scanner's organisation and the hash is
     * checked against the key of the member's own location.
     *
     * Answers with a bare {"valid": true|false}. Authenticity is not access —
     * whether the member may enter is still decided by verify-membership.
     * Every failure reads the same on the wire, so a caller cannot tell an
     * unknown member from a forged hash.
     */
    public function verifyMember(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'member_id' => 'required|string',
            'hash' => 'required|string',
            'timestamp' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['valid' => false]);
        }

        /** @var GymScanner $scanner */
        $scanner = $request->get('scanner');

        try {
            $valid = $this->validationService->verifyMemberHash(
                $request->input('member_id'),
                $this->organizationGymIds($scanner->gym_id),
                $request->input('hash'),
                // A rolling code carries no timestamp. An empty parameter is
                // the same thing as an absent one on a query string.
                $request->filled('timestamp') ? $request->input('timestamp') : null
            );
        } catch (Exception $e) {
            // A failure here must never read as a valid code.
            Log::error('Member verification error', [
                'error' => $e->getMessage(),
                'scanner_id' => $scanner->id,
            ]);

            $valid = false;
        }

        return response()->json(['valid' => $valid]);
    }

    /**
     * IDs of every location in the scanner's organisation, itself included.
     *
     * The organisation is implied by the owner. Cached briefly: this runs on
     * every scan, while the set of locations changes at most a few times a year.
     *
     * @return array<int>
     */
    private function organizationGymIds(int $gymId): array
    {
        return Cache::remember(
            "gym_organization_ids:{$gymId}",
            now()->addMinutes(10),
            function () use ($gymId) {
                $ownerId = Gym::whereKey($gymId)->value('owner_id');

                // Without an owner the gym stands alone — never widen the lookup
                // on a null owner_id, that would match every ownerless studio.
                if (! $ownerId) {
                    return [$gymId];
                }

                return Gym::where('owner_id', $ownerId)->pluck('id')->all();
            }
        );
    }

    /**
     * The member's last granted use of this device's add-on inside the
     * debounce window, if there is one.
     *
     * A dispenser tends to fire several scans while the member holds the code
     * in front of the reader. Only a grant for one of the device's own add-ons
     * counts — having drawn a drink says nothing about the sauna next door.
     */
    private function recentAddonAccess(GymScanner $scanner, Member $member): ?MemberAccessLog
    {
        // Without a linked add-on there is nothing to match against, and any
        // scan would collapse onto the same window. check() denies these
        // devices anyway.
        $addonIds = $scanner->linkedAddonIds();

        if ($addonIds === []) {
            return null;
        }

        return MemberAccessLog::where('member_id', $member->id)
            ->accessAttempts()
            ->successful()
            ->forService(MemberAccessLog::SERVICE_ADDON)
            ->whereIn('metadata->addon_id', $addonIds)
            ->where('accessed_at', '>=', now()->subSeconds(self::ADDON_DEBOUNCE_SECONDS))
            ->latest('accessed_at')
            ->first();
    }

    /**
     * Runs the cross-location rules and logs the denial when they reject.
     *
     * Returns true for a member of the scanner's own location, where neither
     * rule applies.
     */
    private function passesCrossLocationCheck(
        GymScanner $scanner,
        Member $member,
        ?Membership $membership,
        string $scanType,
        ?string $nfcCardId
    ): bool {
        if ($member->gym_id === $scanner->gym_id) {
            return true;
        }

        [$allowed, $reason, $kind] = $this->crossLocationService->check(
            $scanner->gym,
            $member,
            $membership
        );

        if (! $allowed) {
            $this->logAccessFromVerify(
                $scanner,
                $member->id,
                $scanType,
                false,
                $reason,
                $nfcCardId,
                $member->gym_id,
                $kind
            );
        }

        return $allowed;
    }

    /**
     * Scanner validation endpoint.
     *
     * Route: POST /api/scanner/validate (currently not registered)
     *
     * Answers in the plain-text "code=NNNN" format the old scanner firmware
     * expected, always with status 200.
     *
     * @deprecated The scanner client validates the scan on the device itself
     *             (qr-scanner-server.py) and only calls verify-membership.
     *             No route points here anymore, see routes/api.php. Note that
     *             this path is broken as written: it hands a Gym model to
     *             handleQrCode(), whose service expects a gym ID string.
     */
    public function validateAccess(Request $request): Response
    {
        // The scanner has already been authenticated by the middleware
        $scanner = $request->input('scanner');
        $gym = $scanner->gym;

        // Parse the scanner payload
        $scanData = $request->input('vgdecoderesult', '');

        if (empty($scanData)) {
            $this->logAccess($scanner, null, 'empty_data', false);

            return response('code=9001', 200)
                ->header('Content-Type', 'text/plain');
        }

        try {
            // QR code or NFC?
            if ($this->isJsonQrCode($scanData)) {
                $result = $this->handleQrCode($scanData, $gym);
            } else {
                $result = $this->handleNfcCard($scanData, $gym);
            }

            // Access Log
            $this->logAccess(
                $scanner,
                $result['member_id'] ?? null,
                $result['scan_type'],
                $result['valid'],
                $result['message'] ?? null
            );

            // Determine the response code
            $responseCode = $this->determineResponseCode($result);

            return response("code={$responseCode}", 200)
                ->header('Content-Type', 'text/plain');

        } catch (Exception $e) {
            Log::error('Scanner validation error', [
                'scanner_id' => $scanner->id,
                'error' => $e->getMessage(),
            ]);

            $this->logAccess($scanner, null, 'error', false, $e->getMessage());

            return response('code=9999', 200)
                ->header('Content-Type', 'text/plain');
        }
    }

    /**
     * QR code validation.
     *
     * @param  Gym|string  $gym  Declared loosely on purpose: the only caller
     *                           passes a model, the service wants an ID.
     * @return array{valid: bool, scan_type: string, member_id: string|null, message?: string}
     *
     * @deprecated Only used by validateAccess().
     */
    private function handleQrCode(string $scanData, Gym|string $gym): array
    {
        $qrData = json_decode($scanData, true);

        if (! $qrData) {
            return [
                'valid' => false,
                'scan_type' => 'qr_code',
                'message' => 'Invalid JSON format',
            ];
        }

        // A guest service QR code must never pass as a regular access code
        if (($qrData['type'] ?? null) === 'guest_service') {
            return [
                'valid' => false,
                'scan_type' => 'guest_service',
                'member_id' => $qrData['mid'] ?? null,
                'message' => 'Guest-Service QR-Code ist kein Zugangs-QR',
            ];
        }

        // Validate the hash against the gym secret key
        $validationResult = $this->validationService->validateQrCode(
            $qrData,
            $gym
        );

        return array_merge($validationResult, [
            'scan_type' => 'qr_code',
            'member_id' => $qrData['member_id'] ?? null,
        ]);
    }

    /**
     * NFC card validation.
     *
     * @return array{valid: bool, scan_type: string, member_id: string|null, message?: string}
     *
     * @deprecated Only used by validateAccess().
     */
    private function handleNfcCard(string $cardId, Gym $gym): array
    {
        return $this->validationService->validateNfcCard($cardId, $gym->id);
    }

    /**
     * Log an access attempt (for validateAccess).
     *
     * @deprecated Only used by validateAccess(); see logAccessFromVerify().
     */
    private function logAccess(
        GymScanner $scanner,
        string|int|null $memberId,
        string $scanType,
        bool $granted,
        ?string $message = null
    ): void {
        ScannerAccessLog::create([
            'gym_id' => $scanner->gym_id,
            'device_number' => $scanner->device_number,
            'member_id' => $memberId,
            'scan_type' => $scanType,
            'access_granted' => $granted,
            'denial_reason' => $granted ? null : $message,
            'metadata' => [
                'ip' => request()->ip(),
                'scanner_id' => $scanner->id,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Denial including a reason.
     *
     * Other denials answer with a bare 403. Here the reason matters to the
     * operator standing at the device ("service not booked" instead of "access
     * denied"), so it is carried in the body. Devices that ignore the body
     * still only see the status.
     */
    private function deniedResponse(?string $reason): JsonResponse
    {
        return response()->json([
            'access_allowed' => false,
            'message' => $reason ?? 'Zugang verweigert',
        ], 403);
    }

    /**
     * Log an access attempt (for verifyMembership).
     * Includes the NFC card ID in the metadata for unknown cards.
     *
     * @param  string|int  $memberId  Empty string when the scan could not be
     *                                resolved to a member at all.
     * @param  int|null  $homeGymId  Home location of the member, so the live log
     *                               can tell a visitor from an own member.
     * @param  string|null  $denialKind  One of ScannerAccessLog::DENIAL_KIND_*
     *                                   when the operator can resolve the denial.
     */
    private function logAccessFromVerify(
        ?GymScanner $scanner,
        string|int $memberId,
        string $scanType,
        bool $granted,
        ?string $message = null,
        ?string $nfcCardId = null,
        ?int $homeGymId = null,
        ?string $denialKind = null
    ): void {
        if (! $scanner) {
            return;
        }

        $metadata = [
            'ip' => request()->ip(),
            'scanner_id' => $scanner->id,
            'timestamp' => now()->toIso8601String(),
        ];

        // Store the NFC card ID for unknown cards (important for the live log)
        if ($nfcCardId && ! $granted) {
            $metadata['nfc_card_id'] = $nfcCardId;
        }

        if ($denialKind) {
            $metadata['denial_kind'] = $denialKind;
        }

        ScannerAccessLog::create([
            'gym_id' => $scanner->gym_id,
            'device_number' => $scanner->device_number,
            'member_id' => $memberId,
            'home_gym_id' => $homeGymId,
            'scan_type' => $scanType,
            'access_granted' => $granted,
            'denial_reason' => $granted ? null : $message,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Determine the response code.
     *
     * @param  array{valid: bool, message?: string}  $result
     *
     * @deprecated Only used by validateAccess().
     */
    private function determineResponseCode(array $result): string
    {
        if ($result['valid']) {
            return '0000'; // Access granted
        }

        $message = strtolower($result['message'] ?? '');

        if (str_contains($message, 'expired') || str_contains($message, 'abgelaufen')) {
            return '9004'; // Expired
        }

        if (str_contains($message, 'hash') || str_contains($message, 'gefälscht')) {
            return '9005'; // Invalid hash
        }

        if (str_contains($message, 'membership') || str_contains($message, 'mitglied')) {
            return '9003'; // No active membership
        }

        return '9002'; // Generic error
    }

    /**
     * Checks whether the payload is JSON (QR code).
     *
     * @deprecated Only used by validateAccess().
     */
    private function isJsonQrCode(mixed $data): bool
    {
        return is_string($data) &&
               (str_starts_with(trim($data), '{') || str_starts_with(trim($data), '['));
    }
}
