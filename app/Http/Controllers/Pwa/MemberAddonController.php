<?php

namespace App\Http\Controllers\Pwa;

use App\Exceptions\AddonBookingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\BookMemberAddonRequest;
use App\Models\GymLegalUrl;
use App\Models\Member;
use App\Models\Membership;
use App\Services\MemberAddonBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Add-ons of a membership, seen, booked and cancelled by the logged-in member.
 */
class MemberAddonController extends Controller
{
    public function __construct(
        private readonly MemberAddonBookingService $bookingService,
    ) {}

    /**
     * List the booked and bookable add-ons of a membership.
     *
     * Covers monthly billed usage services such as a drinks flat rate. Add-ons
     * with the status `available` can be booked and carry a `quote` with the
     * terms of a booking made today. Booked add-ons the member can cancel carry
     * the last day after a cancellation made today as `cancellable_to`. With an anonymous session only booked
     * add-ons are returned, without that date. Responds with 404 if the membership does not
     * belong to the member.
     */
    public function index(int $membershipId): JsonResponse
    {
        /** @var Member $member */
        $member = request()->user();
        $membership = $this->findMembership($member, $membershipId);

        if (! $membership) {
            return $this->membershipNotFound();
        }

        return response()->json([
            'success' => true,
            'data' => $this->payload($member, $membership),
        ]);
    }

    /**
     * Book an add-on for a membership, with obligation to pay.
     *
     * The first booking of an add-on is free for the rest of the month if the
     * add-on has this trial; every further booking is charged pro rata right
     * away. The request repeats the terms from the `quote`. Responds with 409
     * if they changed meanwhile, with 422 if the add-on cannot be booked and
     * with 404 if the membership does not belong to the member. Returns the
     * updated list. Needs a full session.
     */
    public function store(BookMemberAddonRequest $request, int $membershipId): JsonResponse
    {
        /** @var Member $member */
        $member = $request->user();
        $membership = $this->findMembership($member, $membershipId);

        if (! $membership) {
            return $this->membershipNotFound();
        }

        try {
            $this->bookingService->book(
                $member,
                $membership,
                $request->integer('addon_id'),
                $request->validated()
            );
        } catch (AddonBookingException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Leistung erfolgreich gebucht',
            'data' => $this->payload($member, $membership->refresh()),
        ], 201);
    }

    /**
     * Cancel a booked add-on.
     *
     * The add-on stays usable until its last day and is not charged for later
     * periods. The request repeats the date from `cancellable_to`. Responds
     * with 409 if it changed meanwhile, with 422 if the add-on is not booked,
     * already cancelled or included in the plan, and with 404 if the
     * membership does not belong to the member. Returns the updated list.
     * Needs a full session.
     */
    public function destroy(Request $request, int $membershipId, int $addonId): JsonResponse
    {
        $validated = $request->validate([
            'effective_at' => 'required|date_format:Y-m-d',
        ]);

        /** @var Member $member */
        $member = $request->user();
        $membership = $this->findMembership($member, $membershipId);

        if (! $membership) {
            return $this->membershipNotFound();
        }

        try {
            $this->bookingService->cancel($membership, $addonId, $validated['effective_at']);
        } catch (AddonBookingException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Leistung erfolgreich gekündigt',
            'data' => $this->payload($member, $membership->refresh()),
        ]);
    }

    private function findMembership(Member $member, int $membershipId): ?Membership
    {
        return $member->memberships()->with('membershipPlan')->find($membershipId);
    }

    private function membershipNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Mitgliedschaft nicht gefunden.',
        ], 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Member $member, Membership $membership): array
    {
        $isVerified = (bool) $member->currentAccessToken()?->can('full');
        $iban = $isVerified ? $this->bookingService->directDebitMethod($member)?->iban : null;

        // Older records store the IBAN in groups of four
        $iban = preg_replace('/\s+/', '', (string) $iban);

        return [
            'addons' => $this->bookingService->overview($member, $membership, $isVerified),
            'payment_account' => $iban !== '' ? substr($iban, 0, 2).'•• '.substr($iban, -4) : null,
            'terms_url' => $member->gym?->getLegalUrl(GymLegalUrl::TYPE_TERMS_AND_CONDITIONS),
            'withdrawal_url' => $member->gym?->getLegalUrl(GymLegalUrl::TYPE_CANCELLATION_POLICY),
        ];
    }
}
