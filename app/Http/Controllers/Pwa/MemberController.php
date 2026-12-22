<?php

namespace App\Http\Controllers\Pwa;

use App\Events\ContractCancelled;
use App\Exceptions\MembershipAlreadyCancelledException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\WithdrawContractRequest;
use App\Mail\CancellationConfirmationMail;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Services\BeIn\BeInAccessDeniedException;
use App\Services\BeIn\BeInException;
use App\Services\BeIn\BeInQrCodeService;
use App\Services\MembershipService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints for the logged-in member in the member PWA and the branded app.
 *
 * All endpoints need a member token. Reading endpoints also accept an
 * anonymous session (a member who linked a contract without verifying the
 * login code); changing endpoints and the QR code need a full session.
 */
class MemberController extends Controller
{
    /**
     * Get the profile of the logged-in member.
     *
     * With a full session it returns the complete profile, including phone,
     * address and birth date. With an anonymous session these fields are
     * returned masked (`*_masked`), `is_verified` is `false` and
     * `qr_code_enabled` is always `false`.
     */
    public function profile(): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();
        $token = $member->currentAccessToken();

        // A token with the 'full' ability belongs to a verified session
        $isVerified = $token && $token->can('full');

        if ($isVerified) {
            // Full session: return all data
            return response()->json([
                'success' => true,
                'data' => [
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
                    'gym' => $member->gym ? [
                        'id' => $member->gym->id,
                        'name' => $member->gym->name,
                        'slug' => $member->gym->slug,
                    ] : null,
                    'is_verified' => true,
                    'qr_code_enabled' => $member->accessConfig
                        ? $member->accessConfig->qr_code_enabled
                        : ($member->gym?->pwa_enabled ?? false),
                ],
            ]);
        }

        // Anonymous session: return masked data
        return response()->json([
            'success' => true,
            'data' => [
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
                'gym' => $member->gym ? [
                    'id' => $member->gym->id,
                    'name' => $member->gym->name,
                    'slug' => $member->gym->slug,
                ] : null,
                'is_verified' => false,
                'qr_code_enabled' => false,
            ],
        ]);
    }

    /**
     * Update the contact details of the logged-in member.
     *
     * Only phone, address, postal code and city can be changed; omitted
     * fields stay as they are. Returns the updated member. Needs a full
     * session.
     */
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $member = request()->user();
        $member->update($request->validated());

        return response()->json([
            'success' => true,
            'data' => $member,
            'message' => 'Profil erfolgreich aktualisiert',
        ]);
    }

    /**
     * Get the active membership of the logged-in member.
     *
     * Returns the membership that is active today, or `null` if there is none.
     */
    public function contract(): JsonResponse
    {
        $member = request()->user();
        $contract = $member->activeMembership();

        return response()->json([
            'success' => true,
            'data' => $contract,
        ]);
    }

    /**
     * List the memberships of the logged-in member.
     *
     * Returns the current membership and all other memberships, split into
     * free trials and paid memberships. Each membership carries its plan and
     * the withdrawal details under § 356a BGB (eligibility, deadline,
     * withdrawal date).
     */
    public function memberships(): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();
        $overview = $member->getMembershipOverview();

        return response()->json([
            'success' => true,
            'data' => [
                'current' => $overview['current'] ? $this->formatMembership($overview['current']) : null,
                'free' => $overview['free']->map(fn ($m) => $this->formatMembership($m)),
                'paid' => $overview['paid']->map(fn ($m) => $this->formatMembership($m)),
            ],
        ]);
    }

    /**
     * Format a membership for the API response.
     */
    private function formatMembership(Membership $membership): array
    {
        return [
            'id' => (int) $membership->id,
            'status' => (string) $membership->status,
            'status_text' => (string) $membership->status_text,
            'start_date' => $membership->start_date?->format('Y-m-d'),
            'end_date' => $membership->end_date?->format('Y-m-d'),
            'cancellation_date' => $membership->cancellation_date?->format('Y-m-d'),
            'is_free_trial' => (bool) $membership->is_free_trial,
            'plan' => $membership->is_free_trial ? null : $membership->membershipPlan,
            // Withdrawal details (§ 356a BGB)
            'withdrawal_eligible' => (bool) $membership->withdrawal_eligible,
            'withdrawal_deadline' => $membership->withdrawal_deadline,
            'contract_start_date' => $membership->contract_start_date,
            'withdrawn_at' => $membership->withdrawn_at?->toIso8601String(),
            'projected_end_date' => $membership->projected_end_date,
        ];
    }

    /**
     * Update the payment details of the logged-in member.
     *
     * Accepts the payment method and, for SEPA, the IBAN and account holder.
     * The member has no contract record these details could be stored on, so
     * nothing is changed and `data` is always `null`. Needs a full session.
     */
    public function updateContract(Request $request): JsonResponse
    {
        $request->validate([
            'payment_method' => 'required|in:sepa,credit_card,bank_transfer',
            'iban' => 'required_if:payment_method,sepa|nullable|string',
            'account_holder' => 'required_if:payment_method,sepa|nullable|string',
        ]);

        $member = request()->user();
        $contract = $member->contract;

        if ($contract) {
            $contract->update($request->only([
                'payment_method', 'iban', 'account_holder',
            ]));
        }

        return response()->json([
            'success' => true,
            'data' => $contract,
            'message' => 'Zahlungsdaten erfolgreich aktualisiert',
        ]);
    }

    /**
     * Cancel the membership of the logged-in member.
     *
     * Cancels the paid membership: the active one, or the paid membership
     * linked to an active free trial. The cancellation is always accepted and
     * takes effect at the next possible date; booked add-ons end with it. The
     * member gets a confirmation email. Responds with 404 if the member has
     * no active membership and with 422 if there is no paid membership to
     * cancel. Needs a full session.
     */
    public function cancelContract(MemberMailDispatcher $mailDispatcher, MembershipService $membershipService): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();
        /** @var Membership|null $activeMembership */
        $activeMembership = $member->activeMembership();

        if (! $activeMembership) {
            return response()->json([
                'success' => false,
                'message' => 'Keine aktive Mitgliedschaft gefunden',
            ], 404);
        }

        // Always cancel the paid membership: for a free trial its linked paid
        // membership, otherwise the active membership itself
        /** @var Membership|null $membership */
        $membership = $activeMembership->is_free_trial
            ? $activeMembership->linkedPaidMembership
            : $activeMembership;

        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Keine kündigbare Mitgliedschaft gefunden',
            ], 422);
        }

        // A cancellation is always accepted; it simply takes effect at the next
        // reachable date instead of being rejected when a deadline has passed.
        $effectiveDate = $membership->nextPossibleCancellationDate();

        if (! $effectiveDate) {
            return response()->json([
                'success' => false,
                'message' => 'Für diesen Vertrag lässt sich kein Kündigungstermin ermitteln',
            ], 422);
        }

        try {
            $membership = $membershipService->cancelOrdinary(
                $membership,
                $effectiveDate,
                'Sonstiges (Ordentliche Kündigung über PWA)',
                'Gekündigt am '.now()->format('d.m.Y H:i'),
            );
        } catch (MembershipAlreadyCancelledException) {
            // A double tap or a second device got there first
            return response()->json([
                'success' => false,
                'message' => 'Dein Vertrag ist bereits gekündigt',
            ], 409);
        }

        $mailDispatcher->sendToMember(
            $member,
            new CancellationConfirmationMail(
                $member,
                $membership->fresh(),
                $member->gym,
            ),
        );

        ContractCancelled::dispatch($member, $membership->fresh(), $member->gym);

        return response()->json([
            'success' => true,
            'message' => 'Vertrag erfolgreich gekündigt',
            'data' => $membership->fresh(),
        ]);
    }

    /**
     * Withdraw from a membership under § 356a BGB.
     *
     * The app shows an information dialog first and calls this endpoint only
     * after the member confirmed the withdrawal in a second dialog. The
     * withdrawal period is 14 days from the conclusion of the contract. The
     * receipt is confirmed by email, to `confirmation_email` or else to the
     * member's email address. No reason may be asked for.
     *
     * Returns the withdrawal date, the confirmation address and the refund
     * amount, if any, with the date the refund is expected. Responds with 404
     * if the membership does not belong to the member, with 422 if it can no
     * longer be withdrawn and with 500 if the withdrawal failed. Needs a full
     * session.
     */
    public function withdrawContract(
        WithdrawContractRequest $request,
        MembershipService $membershipService,
    ): JsonResponse {
        /** @var Member $member */
        $member = request()->user();

        $membership = Membership::where('id', $request->membership_id)
            ->where('member_id', $member->id)
            ->first();

        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Mitgliedschaft nicht gefunden.',
            ], 404);
        }

        // Check whether the membership can still be withdrawn
        $eligibility = $membershipService->checkWithdrawalEligibility($membership);

        if (! $eligibility['eligible']) {
            return response()->json([
                'success' => false,
                'message' => $eligibility['reason'],
            ], 422);
        }

        // Send the confirmation to the given address, or else to the profile email
        $confirmationEmail = $request->confirmation_email ?: $member->email;

        try {
            $refundAmount = $membershipService->withdraw(
                $membership,
                $confirmationEmail,
                source: 'pwa_withdrawal',
                dispatchEvent: true,
            );
        } catch (Exception $e) {
            Log::error('Contract withdrawal failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Der Widerruf konnte nicht verarbeitet werden. Bitte versuche es erneut.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Dein Widerruf wurde erfolgreich registriert.',
            'data' => [
                'withdrawal_date' => now()->toIso8601String(),
                'confirmation_sent_to' => $confirmationEmail,
                'refund_amount' => $refundAmount,
                'refund_expected_date' => $refundAmount > 0
                    ? now()->addDays(14)->toIso8601String()
                    : null,
            ],
        ]);
    }

    /**
     * Get the check-in QR code of the logged-in member.
     *
     * By default the code holds the member id and a timestamp, signed with
     * the gym's scanner key. With rolling QR codes enabled it holds a
     * TOTP-style hash that changes with the gym's interval (3 seconds unless
     * configured). The code is returned as a string to render
     * (`format: string`).
     *
     * Gyms using be-in get a be-in code instead, as a PNG data URI
     * (`format: image`) with its expiry and the seconds until the app should
     * refresh it. Responds with 403 if QR codes are disabled for the member
     * or be-in denies access, and with 503 if be-in cannot issue a code.
     * Needs a full session.
     */
    public function generateQrCode(BeInQrCodeService $beIn): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();

        // Check whether QR codes are enabled for this member
        $qrCodeEnabled = $member->accessConfig
            ? $member->accessConfig->qr_code_enabled
            : ($member->gym?->pwa_enabled ?? false);

        if (! $qrCodeEnabled) {
            return response()->json([
                'success' => false,
                'message' => 'QR-Code-Generierung ist für dieses Mitglied nicht aktiviert.',
            ], 403);
        }

        /** @var Gym $gym */
        $gym = $member->gym;

        // be-in replaces our own code: its pods cannot read gymportal.io codes.
        if ($gym->usesBeIn()) {
            return $this->beInQrCodeResponse($beIn, $member, $gym);
        }

        if ($gym->rolling_qr_enabled) {
            // Rolling QR code: TOTP-style hash with a configurable interval
            $interval = $gym->rolling_qr_interval ?: 3;
            $timeStep = (int) floor(time() / $interval);

            $message = $member->id.':'.$timeStep;
            $totpHash = hash_hmac(
                'sha256',
                $message,
                $gym->getCurrentScannerKey()
            );

            $qrData = [
                'member_id' => (string) $member->id,
                'type' => 'rolling',
                'totp_hash' => $totpHash,
            ];
        } else {
            // Static QR code: signed timestamp
            $timestamp = Carbon::now()->format('Y-m-d\TH:i:s.uP');

            $qrData = [
                'member_id' => (string) $member->id,
                'timestamp' => $timestamp,
            ];

            $message = $member->id.':'.$timestamp;
            $hashValue = hash_hmac(
                'sha256',
                $message,
                $gym->getCurrentScannerKey()
            );
            $qrData['hash'] = $hashValue;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'provider' => 'gymportal-io',
                'format' => 'string',
                'qr_code' => json_encode($qrData),
                'member' => $member->only(['first_name', 'last_name', 'member_number']),
            ],
        ]);
    }

    /**
     * Hand out a be-in code (PNG) instead of the gymportal.io code.
     */
    private function beInQrCodeResponse(BeInQrCodeService $service, Member $member, Gym $gym): JsonResponse
    {
        try {
            $code = $service->issueFor($member, $gym->beInIntegration);
        } catch (BeInAccessDeniedException) {
            return response()->json([
                'success' => false,
                'message' => 'Dein Zugang ist derzeit nicht aktiv. Bitte wende dich an dein Studio.',
            ], 403);
        } catch (BeInException $e) {
            Log::warning('be-in QR code could not be issued', [
                'gym_id' => $gym->id,
                'member_id' => $member->id,
                'status' => $e->status,
                'code' => $e->errorCode,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Dein Zugangscode kann gerade nicht geladen werden. Bitte versuche es gleich noch einmal.',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'provider' => 'be_in',
                'format' => 'image',
                'qr_code' => null,
                'qr_image' => $code->dataUri(),
                'expires_at' => $code->expiresAt->toIso8601String(),
                'valid_until' => $code->expiresAt->toIso8601String(),
                'refresh_in' => $service->refreshInSeconds($code, $gym->beInIntegration),
                'member' => $member->only(['first_name', 'last_name', 'member_number']),
            ],
        ]);
    }

    /**
     * List the gyms of the logged-in member.
     *
     * Returns all gyms of the owner of the member's gym, with address,
     * contact details, coordinates and opening hours, and the id of the
     * member's own gym as `current_gym_id`. For a chain these are all its
     * locations.
     */
    public function gyms(): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();

        /** @var Gym $gym */
        $gym = $member->gym;

        // Load all gyms of the same owner
        $gyms = Gym::where('owner_id', $gym->owner_id)
            ->get()
            ->map(function ($gym) {
                return [
                    'id' => $gym->id,
                    'slug' => $gym->slug,
                    'name' => $gym->name,
                    'address' => $gym->address,
                    'city' => $gym->city,
                    'postal_code' => $gym->postal_code,
                    'phone' => $gym->phone,
                    'email' => $gym->email,
                    'latitude' => (float) $gym->latitude,
                    'longitude' => (float) $gym->longitude,
                    'opening_hours' => $gym->opening_hours,
                    // 'logo_url' => $gym->getFirstMediaUrl('logo'),
                    // 'cover_image_url' => $gym->getFirstMediaUrl('cover'),
                    // 'is_open' => $this->isGymOpen($gym),
                    // 'current_occupancy' => $this->getCurrentOccupancy($gym),
                ];
            });

        return response()->json([
            'data' => [
                'gyms' => $gyms,
                'current_gym_id' => $member->gym_id,
            ],
        ]);
    }

    /**
     * Check whether a gym is open right now.
     */
    private function isGymOpen($gym): bool
    {
        $now = now();
        $dayName = strtolower($now->englishDayOfWeek);

        $todayHours = $gym->openingHours
            ->where('day', $dayName)
            ->where('is_closed', false)
            ->first();

        if (! $todayHours) {
            return false;
        }

        $openTime = $now->copy()->setTimeFromTimeString($todayHours->open_time);
        $closeTime = $now->copy()->setTimeFromTimeString($todayHours->close_time);

        // Closing time after midnight
        if ($closeTime->lt($openTime)) {
            $closeTime->addDay();
        }

        return $now->between($openTime, $closeTime);
    }

    /**
     * Get the current occupancy of a gym in percent, or null without a capacity.
     */
    private function getCurrentOccupancy($gym): ?int
    {
        // Count open check-ins of the last 12 hours
        $activeCheckIns = $gym->checkIns()
            ->whereNull('checked_out_at')
            ->where('checked_in_at', '>=', now()->subHours(12))
            ->count();

        if (! $gym->max_capacity) {
            return null;
        }

        return (int) round(($activeCheckIns / $gym->max_capacity) * 100);
    }
}
