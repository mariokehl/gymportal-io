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

class MemberController extends Controller
{
    public function profile(): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();
        $token = $member->currentAccessToken();

        // Check if token is anonymous or full
        $isVerified = $token && $token->can('full');

        if ($isVerified) {
            // Full session - return all data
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

        // Anonymous session - return masked data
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
     * Gibt eine Übersicht aller Mitgliedschaften zurück
     * (aktuelle, gratis und bezahlte Mitgliedschaften)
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
     * Formatiert eine Mitgliedschaft für die API-Antwort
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
            // Widerrufs-Informationen (gemäß § 356a BGB)
            'withdrawal_eligible' => (bool) $membership->withdrawal_eligible,
            'withdrawal_deadline' => $membership->withdrawal_deadline,
            'contract_start_date' => $membership->contract_start_date,
            'withdrawn_at' => $membership->withdrawn_at?->toIso8601String(),
            'projected_end_date' => $membership->projected_end_date,
        ];
    }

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

        // Gekündigt wird immer die bezahlte Mitgliedschaft
        // Bei Free-Trial: verlinkte bezahlte Mitgliedschaft ermitteln
        // Bei bezahlter Mitgliedschaft: direkt diese kündigen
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
     * Vertrag widerrufen gemäß § 356a BGB
     *
     * Zweistufiges Verfahren:
     * Stufe 1: Frontend zeigt Info-Dialog mit "Weiter"-Button
     * Stufe 2: Frontend zeigt Bestätigungs-Dialog, dieser Endpoint wird aufgerufen
     *
     * Gemäß § 356a BGB:
     * - Widerrufsfrist: 14 Tage ab Vertragsabschluss
     * - Eingangsbestätigung auf dauerhaftem Datenträger (E-Mail)
     * - Widerrufsgrund darf NICHT abgefragt werden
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

        // Prüfen ob Widerruf möglich ist
        $eligibility = $membershipService->checkWithdrawalEligibility($membership);

        if (! $eligibility['eligible']) {
            return response()->json([
                'success' => false,
                'message' => $eligibility['reason'],
            ], 422);
        }

        // E-Mail aus Request oder Profil für Bestätigung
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
     * QR-Code-Generierung für Mitglieder:
     * 1. Statischer QR-Code: Zeitstempel-basiert (Standard)
     * 2. Rolling QR-Code: TOTP-basiert mit konfigurierbarem Intervall
     */
    public function generateQrCode(BeInQrCodeService $beIn): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();

        // Prüfen, ob QR-Code-Generierung für dieses Mitglied erlaubt ist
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
            // Rolling QR-Code: TOTP-basiert mit konfigurierbarem Intervall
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
            // Statischer QR-Code: Zeitstempel-basiert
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
     * Alle Gyms des eingeloggten Members abrufen.
     *
     * Gibt alle Gyms zurück, zu denen der Member Zugang hat.
     * Bei Multi-Gym-Mitgliedschaften können das mehrere sein.
     */
    public function gyms(): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();

        /** @var Gym $gym */
        $gym = $member->gym;

        // Gym(s) des Members laden mit relevanten Daten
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
     * Prüfen ob Gym aktuell geöffnet ist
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

        // Falls Schließzeit nach Mitternacht
        if ($closeTime->lt($openTime)) {
            $closeTime->addDay();
        }

        return $now->between($openTime, $closeTime);
    }

    /**
     * Aktuelle Auslastung berechnen (optional)
     */
    private function getCurrentOccupancy($gym): ?int
    {
        // Aktive Check-ins zählen
        $activeCheckIns = $gym->checkIns()
            ->whereNull('checked_out_at')
            ->where('checked_in_at', '>=', now()->subHours(12))
            ->count();

        // Kapazität prüfen
        if (! $gym->max_capacity) {
            return null;
        }

        return (int) round(($activeCheckIns / $gym->max_capacity) * 100);
    }
}
