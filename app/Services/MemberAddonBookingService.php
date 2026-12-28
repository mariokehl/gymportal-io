<?php

namespace App\Services;

use App\Exceptions\AddonBookingException;
use App\Mail\AddonBookingConfirmationMail;
use App\Mail\AddonCancellationConfirmationMail;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Models\Addon;
use App\Models\GymLegalUrl;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Add-ons a member books and cancels on their own in the app.
 *
 * Only monthly billed usage services (e.g. the drinks flat rate) that are
 * assigned to the plan as optional are offered. The first booking may include
 * the free rest of the month; every further one is charged right away.
 */
class MemberAddonBookingService
{
    private const DIRECT_DEBIT_TYPES = ['sepa_direct_debit', 'mollie_directdebit'];

    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly MemberMailDispatcher $mailDispatcher,
    ) {}

    /**
     * Booked and bookable add-ons of a membership. Offers and cancellation
     * dates are only included for a verified member.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overview(Member $member, Membership $membership, bool $isVerified): array
    {
        $booked = $this->usableBookings($membership);

        $items = $booked->map(fn (Addon $addon) => [
            ...$this->formatBooked($membership, $addon),
            'cancellable_to' => $isVerified
                ? $this->cancellationDate($membership, $addon)?->toDateString()
                : null,
        ]);

        if ($isVerified) {
            $offers = $this->bookableAddons($member, $membership)
                ->map(fn (Addon $addon) => [
                    ...$this->formatAddon($addon, (float) $addon->price),
                    'status' => 'available',
                    'active_until' => null,
                    'trial_ends_at' => null,
                    'next_billing_date' => null,
                    'cancellable_to' => null,
                    'quote' => $this->quote($member, $membership, $addon),
                ]);

            $items = $items->concat($offers);
        }

        return $items->values()->all();
    }

    /**
     * Book an add-on on the terms the member confirmed and confirm it by email.
     *
     * @param  array{price: float|string, due_now: float|string, trial_granted: bool, first_billing_date: string}  $confirmed
     *
     * @throws AddonBookingException
     */
    public function book(Member $member, Membership $membership, int $addonId, array $confirmed): void
    {
        [$addon, $quote] = DB::transaction(function () use ($member, $membership, $addonId, $confirmed) {
            // Serializes bookings of the member, so a double tap cannot book
            // twice and two contracts cannot both claim the free month.
            Member::whereKey($member->id)->lockForUpdate()->first();
            /** @var Membership $membership */
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();

            /** @var Addon|null $addon */
            $addon = $this->bookableAddons($member, $membership)->firstWhere('id', $addonId);

            if (! $addon) {
                throw AddonBookingException::notBookable();
            }

            $quote = $this->quote($member, $membership, $addon);

            if (! $this->matches($quote, $confirmed)) {
                throw AddonBookingException::termsChanged();
            }

            $this->storeBooking($membership, $addon, $quote);

            if ($quote['due_now'] > 0) {
                $payment = $this->chargeNow($member, $membership, $addon, $quote);

                $membership->addons()->updateExistingPivot($addon->id, ['payment_id' => $payment->id]);
            }

            Log::info('Add-on booked by member', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'addon_id' => $addon->id,
                'quote' => $quote,
            ]);

            return [$addon, $quote];
        });

        // Sent after the commit; a failed mail is logged and must not undo or
        // hide a booking that is already binding.
        $this->mailDispatcher->sendToMember($member, new AddonBookingConfirmationMail(
            $member,
            $membership,
            $addon,
            $member->gym,
            $quote,
            now(),
            $this->maskedAccount($member),
            $member->gym->getLegalUrl(GymLegalUrl::TYPE_TERMS_AND_CONDITIONS),
            $member->gym->getLegalUrl(GymLegalUrl::TYPE_CANCELLATION_POLICY),
        ));
    }

    /**
     * Cancel a booked add-on to the date the member confirmed and confirm it
     * by email.
     *
     * Unlike a booking this needs no direct debit and no monthly plan: a
     * member can always get out of an add-on they pay for.
     *
     * @throws AddonBookingException
     */
    public function cancel(Member $member, Membership $membership, int $addonId, string $confirmedDate): void
    {
        $receivedAt = now();

        [$addon, $effectiveAt] = DB::transaction(function () use ($membership, $addonId, $confirmedDate) {
            /** @var Membership $membership */
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();

            /** @var Addon|null $addon */
            $addon = $this->usableBookings($membership)->firstWhere('id', $addonId);
            $effectiveAt = $addon ? $this->cancellationDate($membership, $addon) : null;

            if (! $effectiveAt) {
                throw AddonBookingException::notCancellable();
            }

            if ($effectiveAt->toDateString() !== $confirmedDate) {
                throw AddonBookingException::termsChanged();
            }

            $membership->addons()->updateExistingPivot($addon->id, [
                'cancelled_at' => now(),
                'cancellation_effective_at' => $effectiveAt->toDateString(),
                // Only staff users are recorded here.
                'cancelled_by' => null,
            ]);

            $this->paymentService->cancelScheduledAddonPayments($membership, $addon, $effectiveAt);

            Log::info('Add-on cancelled by member', [
                'member_id' => $membership->member_id,
                'membership_id' => $membership->id,
                'addon_id' => $addon->id,
                'effective_at' => $effectiveAt->toDateString(),
            ]);

            return [$addon, $effectiveAt];
        });

        $this->mailDispatcher->sendToMember($member, new AddonCancellationConfirmationMail(
            $member,
            $membership,
            $addon,
            $member->gym,
            $receivedAt,
            $effectiveAt,
        ));
    }

    /**
     * The direct debit the member's add-ons are collected with, or null if the
     * default payment method is no direct debit with a valid mandate.
     */
    public function directDebitMethod(Member $member): ?PaymentMethod
    {
        /** @var PaymentMethod|null $method */
        $method = $member->defaultPaymentMethod()->first();

        $isUsable = $method
            && in_array($method->type, self::DIRECT_DEBIT_TYPES, true)
            && $method->status === 'active'
            && in_array($method->sepa_mandate_status, ['signed', 'active'], true);

        return $isUsable ? $method : null;
    }

    /**
     * Account the add-ons are collected from, e.g. "DE•• 1234", or null.
     */
    public function maskedAccount(Member $member): ?string
    {
        // Older records store the IBAN in groups of four
        $iban = preg_replace('/\s+/', '', (string) $this->directDebitMethod($member)?->iban);

        return $iban !== '' ? substr($iban, 0, 2).'•• '.substr($iban, -4) : null;
    }

    /**
     * @return Collection<int, Addon>
     */
    private function bookableAddons(Member $member, Membership $membership): Collection
    {
        $paymentMethod = $this->directDebitMethod($member);

        if (! $paymentMethod || ! $this->allowsBooking($membership)) {
            return collect();
        }

        return $membership->membershipPlan->optionalAddons()
            ->active()
            ->recurring()
            ->usageServices()
            // An add-on with its own payment method is only offered when that
            // is the member's direct debit, which is what the app announces.
            ->where(fn ($query) => $query
                ->whereNull('addons.payment_method')
                ->orWhere('addons.payment_method', $paymentMethod->type))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            // Also excludes add-ons still running on another contract.
            ->reject(fn (Addon $addon) => $this->isInUse($member, $addon))
            ->values();
    }

    private function allowsBooking(Membership $membership): bool
    {
        $today = Carbon::today();
        $plan = $membership->membershipPlan;

        // A linked free period runs ahead of the contract and already counts.
        // It may have been deleted while the contract still refers to it.
        $earliestStartDate = $membership->linkedFreeMembership?->start_date ?? $membership->start_date;

        return $plan
            && ! $plan->is_free_trial_plan
            // The billing run charges add-ons once per plan period, so a
            // monthly price is only correct on monthly billed plans.
            && $plan->billing_cycle === 'monthly'
            && $membership->status === 'active'
            && ! $membership->cancellation_date
            && $earliestStartDate->lte($today)
            && (! $membership->end_date || $membership->end_date->gte($today))
            && ! $membership->isDateWithinPause($today);
    }

    /**
     * What a booking made today costs.
     *
     * @return array{price: float, trial_granted: bool, trial_ends_at: ?string, due_now: float, due_now_until: ?string, first_billing_date: string}
     */
    private function quote(Member $member, Membership $membership, Addon $addon): array
    {
        $today = Carbon::today();
        $price = (float) $addon->price;
        [$periodStart, $nextPeriodStart] = $this->currentPeriod($membership, $today);

        if ($addon->trial_rest_of_month && ! $this->wasBookedBefore($member, $addon)) {
            $trialEnd = $today->copy()->endOfMonth();

            return [
                'price' => $price,
                'trial_granted' => true,
                'trial_ends_at' => $trialEnd->toDateString(),
                'due_now' => 0.0,
                'due_now_until' => null,
                'first_billing_date' => $this->firstBillingDateAfter($membership, $trialEnd)->toDateString(),
            ];
        }

        $daysInPeriod = (int) $periodStart->diffInDays($nextPeriodStart);
        $daysLeft = (int) $today->diffInDays($nextPeriodStart);

        $dueNow = $this->isPeriodCharged($membership, $addon, $periodStart)
            ? 0.0
            : round($price * $daysLeft / $daysInPeriod, 2);

        return [
            'price' => $price,
            'trial_granted' => false,
            'trial_ends_at' => null,
            'due_now' => $dueNow,
            'due_now_until' => $dueNow > 0 ? $nextPeriodStart->copy()->subDay()->toDateString() : null,
            'first_billing_date' => $nextPeriodStart->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $confirmed
     */
    private function matches(array $quote, array $confirmed): bool
    {
        return abs($quote['price'] - (float) $confirmed['price']) < 0.005
            && abs($quote['due_now'] - (float) $confirmed['due_now']) < 0.005
            && $quote['trial_granted'] === filter_var($confirmed['trial_granted'], FILTER_VALIDATE_BOOLEAN)
            && $quote['first_billing_date'] === $confirmed['first_billing_date'];
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function storeBooking(Membership $membership, Addon $addon, array $quote): void
    {
        $attributes = [
            'mode' => 'optional',
            'price' => $quote['price'],
            'trial_granted' => $quote['trial_granted'],
        ];

        $previous = $membership->addons()->where('addons.id', $addon->id)->first()?->pivot;

        if (! $previous) {
            $membership->addons()->attach($addon->id, $attributes);

            return;
        }

        // An ended booking is reopened instead of adding a second row: every
        // other place addresses a booking by add-on and would change both.
        Log::info('Ended add-on booking replaced by a new one', [
            'membership_id' => $membership->id,
            'addon_id' => $addon->id,
            'previous' => $previous->getAttributes(),
        ]);

        $membership->addons()->updateExistingPivot($addon->id, $attributes + [
            'booked_at' => null,
            'payment_id' => null,
            'completed_at' => null,
            'completed_by' => null,
            'cancelled_at' => null,
            'cancellation_effective_at' => null,
            'cancelled_by' => null,
            'cancelled_with_membership' => false,
            'original_cancellation_effective_at' => null,
            // Billing starts at the booking date, which is created_at.
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function chargeNow(Member $member, Membership $membership, Addon $addon, array $quote): Payment
    {
        $today = Carbon::today();
        $paymentMethod = $this->directDebitMethod($member);
        [$periodStart] = $this->currentPeriod($membership, $today);

        // On the billing day itself this is the regular charge of the period,
        // which the billing run then finds and does not create again.
        if ($periodStart->equalTo($today)) {
            return $this->paymentService->createRecurringAddonPayment(
                $member, $membership, $addon, $today, $paymentMethod
            );
        }

        return $this->paymentService->createProratedAddonPayment(
            $member,
            $membership,
            $addon,
            $quote['due_now'],
            $today,
            Carbon::parse($quote['due_now_until']),
            $paymentMethod
        );
    }

    /**
     * Start of the billing period containing $date and of the one after it.
     *
     * Walks the periods exactly like ProcessMembershipPayments does, so the
     * dates match its charges even for contracts starting on the 29th to 31st.
     *
     * Before the contract starts there is no period yet. The month leading up
     * to it then sets the daily rate, and the next period is the first one of
     * the contract, however long the free period before it is.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function currentPeriod(Membership $membership, Carbon $date): array
    {
        $next = $this->firstBillingDateAfter($membership, $date);
        $start = $membership->start_date->copy()->startOfDay();

        if ($start->gt($date)) {
            return [$start->copy()->subMonthNoOverflow(), $start];
        }

        while ($start->copy()->addMonth()->lt($next)) {
            $start->addMonth();
        }

        return [$start, $next];
    }

    private function firstBillingDateAfter(Membership $membership, Carbon $date): Carbon
    {
        $billingDate = $membership->start_date->copy()->startOfDay();

        while ($billingDate->lte($date)) {
            $billingDate->addMonth();
        }

        return $billingDate;
    }

    /**
     * Whether the running period was already charged for an earlier booking.
     *
     * A charge made before the contract starts covers all days until then, so
     * its age does not matter as long as the contract has not started.
     */
    private function isPeriodCharged(Membership $membership, Addon $addon, Carbon $periodStart): bool
    {
        return $membership->payments()
            ->where('metadata->addon_id', $addon->id)
            ->when(
                $membership->start_date->lte(Carbon::today()),
                fn ($query) => $query->whereDate('due_date', '>=', $periodStart->toDateString())
            )
            ->whereDate('due_date', '<=', Carbon::today()->toDateString())
            ->whereNotIn('status', ['canceled', 'refunded', 'expired'])
            ->exists();
    }

    /**
     * Whether the member ever booked the add-on, on any of their contracts.
     * Included add-ons came with the plan and do not use up the free month.
     */
    private function wasBookedBefore(Member $member, Addon $addon): bool
    {
        return DB::table('addon_membership')
            ->join('memberships', 'memberships.id', '=', 'addon_membership.membership_id')
            ->where('memberships.member_id', $member->id)
            ->where('addon_membership.addon_id', $addon->id)
            ->where('addon_membership.mode', '!=', 'included')
            ->exists();
    }

    private function isInUse(Member $member, Addon $addon): bool
    {
        return DB::table('addon_membership')
            ->join('memberships', 'memberships.id', '=', 'addon_membership.membership_id')
            ->where('memberships.member_id', $member->id)
            ->whereNull('memberships.deleted_at')
            ->whereIn('memberships.status', ['active', 'pending', 'paused'])
            ->where('addon_membership.addon_id', $addon->id)
            ->where(fn ($query) => $query
                ->whereNull('addon_membership.cancellation_effective_at')
                ->orWhereDate('addon_membership.cancellation_effective_at', '>=', Carbon::today()->toDateString()))
            ->exists();
    }

    /**
     * Last day of a booked add-on if it is cancelled today, or null if it is
     * included in the plan or already cancelled.
     *
     * That is the end of the free month, or else of the period the member
     * already pays for. A charge for a later period that is already being
     * collected cannot be stopped any more, so the add-on then runs until the
     * end of that period instead of charging the member for nothing.
     *
     * An add-on booked in the app before the contract starts is only paid up
     * to that start, so it ends the day before. Only those bookings store
     * trial_granted.
     */
    private function cancellationDate(Membership $membership, Addon $addon): ?Carbon
    {
        if ($addon->pivot->mode === 'included' || $addon->pivot->cancelled_at !== null) {
            return null;
        }

        $today = Carbon::today();
        $trialEnd = $this->trialEnd($addon);
        $startDate = $membership->start_date->copy()->startOfDay();

        $effectiveAt = match (true) {
            (bool) $trialEnd?->gte($today) => $trialEnd->copy()->startOfDay(),
            $startDate->gt($today) && $addon->pivot->trial_granted !== null => $startDate->copy()->subDay(),
            default => $this->firstBillingDateAfter($membership, $startDate->gt($today) ? $startDate : $today)->subDay(),
        };

        $lastCollected = $membership->payments()
            ->where('metadata->addon_id', $addon->id)
            ->whereDate('due_date', '>', $effectiveAt->toDateString())
            ->whereNotIn('status', ['canceled', 'refunded', 'expired', 'failed'])
            ->where(fn ($query) => $query
                ->where('status', '!=', 'pending')
                ->orWhereNotNull('mollie_payment_id')
                ->orWhereNotNull('transaction_id'))
            ->max('due_date');

        return $lastCollected
            ? $this->firstBillingDateAfter($membership, Carbon::parse($lastCollected)->startOfDay())->subDay()
            : $effectiveAt;
    }

    /**
     * End of the free rest of the booking month, or null without a trial.
     */
    private function trialEnd(Addon $addon): ?Carbon
    {
        $pivot = $addon->pivot;

        return $pivot->mode !== 'included' && ($pivot->trial_granted ?? $addon->trial_rest_of_month)
            ? Carbon::parse($pivot->created_at)->endOfMonth()
            : null;
    }

    /**
     * @return Collection<int, Addon>
     */
    private function usableBookings(Membership $membership): Collection
    {
        if (! in_array($membership->status, ['active', 'pending', 'paused'], true)) {
            return collect();
        }

        return $membership->activeAddons()
            ->recurring()
            ->usageServices()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBooked(Membership $membership, Addon $addon): array
    {
        $pivot = $addon->pivot;
        $isIncluded = $pivot->mode === 'included';
        $endsAt = $pivot->cancellation_effective_at
            ? Carbon::parse($pivot->cancellation_effective_at)
            : null;

        $trialEnd = $this->trialEnd($addon);
        $trialIsRunning = $trialEnd && $trialEnd->gte(Carbon::today());

        $nextBilling = $isIncluded || $membership->membershipPlan?->billing_cycle !== 'monthly'
            ? null
            : $this->firstBillingDateAfter($membership, $trialIsRunning ? $trialEnd : Carbon::today());

        if ($nextBilling && $endsAt && $nextBilling->gt($endsAt)) {
            $nextBilling = null;
        }

        return [
            ...$this->formatAddon($addon, (float) $pivot->price),
            'status' => match (true) {
                $endsAt !== null => 'ending',
                $isIncluded => 'included',
                default => 'active',
            },
            'active_until' => $endsAt?->toDateString(),
            'trial_ends_at' => $trialIsRunning ? $trialEnd->toDateString() : null,
            'next_billing_date' => $nextBilling?->toDateString(),
            'quote' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAddon(Addon $addon, float $price): array
    {
        return [
            'id' => (int) $addon->id,
            'name' => (string) $addon->name,
            'description' => $addon->description,
            'price' => $price,
            'weekly_price' => round($price / Addon::WEEKS_PER_MONTH, 2),
            'shows_weekly_price' => $addon->showsWeeklyPrice(),
        ];
    }
}
