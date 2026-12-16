<?php

namespace App\Services;

use App\Events\ContractWithdrawn;
use App\Exceptions\MembershipAlreadyCancelledException;
use App\Exceptions\MembershipNotPausableException;
use App\Exceptions\MembershipNotResumableException;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Mail\WithdrawalConfirmationMail;
use App\Models\Addon;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Membership lifecycle operations that are shared between the admin area and
 * the member-facing PWA.
 */
class MembershipService
{
    /**
     * Withdrawal period under § 356a BGB, in days.
     */
    public const WITHDRAWAL_PERIOD_DAYS = 14;

    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly MemberMailDispatcher $mailDispatcher,
    ) {}

    /**
     * Checks whether a membership can still be withdrawn under § 356a BGB.
     *
     * @return array{eligible: bool, reason: string|null}
     */
    public function checkWithdrawalEligibility(Membership $membership): array
    {
        // Only paid memberships can be withdrawn
        if ($membership->is_free_trial) {
            return $this->ineligible('Kostenlose Mitgliedschaften können nicht widerrufen werden.');
        }

        // Already withdrawn?
        if ($membership->withdrawn_at) {
            return $this->ineligible('Diese Mitgliedschaft wurde bereits widerrufen.');
        }

        // Already cancelled?
        if ($membership->status === 'cancelled') {
            return $this->ineligible('Gekündigte Verträge können nicht widerrufen werden.');
        }

        // Only active or pending memberships
        if (! in_array($membership->status, ['active', 'pending'])) {
            return $this->ineligible('Diese Mitgliedschaft kann nicht widerrufen werden.');
        }

        $deadline = $this->withdrawalDeadline($membership);

        if (! $deadline) {
            return $this->ineligible('Vertragsstartdatum konnte nicht ermittelt werden.');
        }

        if (now()->isAfter($deadline)) {
            return $this->ineligible(
                'Die 14-tägige Widerrufsfrist ist bereits abgelaufen (Fristende: '.
                $deadline->format('d.m.Y H:i').').'
            );
        }

        return [
            'eligible' => true,
            'reason' => null,
        ];
    }

    /**
     * End of the 14-day withdrawal period, or null when the contract start
     * date cannot be determined.
     */
    public function withdrawalDeadline(Membership $membership): ?Carbon
    {
        $contractStartDate = $membership->contract_start_date;

        if (! $contractStartDate) {
            return null;
        }

        return Carbon::parse($contractStartDate)
            ->addDays(self::WITHDRAWAL_PERIOD_DAYS)
            ->endOfDay();
    }

    /**
     * Withdraws a membership under § 356a BGB.
     *
     * Voids pending payments, starts a refund where money was already
     * collected, ends a linked free trial period and sends the acknowledgement
     * of receipt. Eligibility is expected to have been checked by the caller —
     * the admin area can force a withdrawal past the deadline.
     *
     * @param  string  $source  Origin of the withdrawal, used for logging and
     *                          the free trial's expiry metadata.
     * @param  string|null  $note  Optional note appended to the membership.
     * @param  bool  $dispatchEvent  Whether to notify gym staff.
     * @return float The refunded amount.
     */
    public function withdraw(
        Membership $membership,
        ?string $confirmationEmail,
        string $source,
        ?string $note = null,
        bool $dispatchEvent = false,
    ): float {
        $member = $membership->member;

        $refundAmount = DB::transaction(function () use (
            $membership,
            $confirmationEmail,
            $source,
            $note,
            $member,
        ): float {
            // Void pending payments and start a refund if needed
            $refundAmount = $this->paymentService->handleWithdrawalPayments($membership);

            $attributes = [
                'status' => 'withdrawn',
                'withdrawn_at' => now(),
                'withdrawal_confirmation_sent_to' => $confirmationEmail,
                'withdrawal_refund_amount' => $refundAmount,
            ];

            if ($note !== null) {
                $attributes['notes'] = $this->appendNote($membership->notes, $note);
            }

            $membership->update($attributes);

            $this->expireLinkedFreeTrial($membership, $source);

            $this->endBookedAddons($membership);

            // Send the acknowledgement of receipt by mail (§ 356a BGB).
            // IMPORTANT: it may only confirm receipt, never that the
            // withdrawal is "effective".
            $this->mailDispatcher->sendToAddress(
                $member,
                new WithdrawalConfirmationMail(
                    $member,
                    $membership->fresh(),
                    $member->gym,
                    [
                        'withdrawal_date' => now()->format('d.m.Y'),
                        'withdrawal_time' => now()->format('H:i'),
                        'refund_amount' => $refundAmount,
                    ]
                ),
                $confirmationEmail,
            );

            return $refundAmount;
        });

        // Notify gym staff outside the transaction
        if ($dispatchEvent) {
            ContractWithdrawn::dispatch($member, $membership->fresh(), $member->gym, $refundAmount);
        }

        Log::info('Contract withdrawn', [
            'member_id' => $membership->member_id,
            'membership_id' => $membership->id,
            'source' => $source,
            'refund_amount' => $refundAmount,
        ]);

        return $refundAmount;
    }

    /**
     * Checks whether a membership can be paused.
     *
     * @return array{eligible: bool, reason: string|null}
     */
    public function checkPauseEligibility(Membership $membership): array
    {
        if ($membership->status !== 'active') {
            return $this->ineligible('Nur aktive Mitgliedschaften können pausiert werden.');
        }

        // A second pause would replace the scheduled one and extend the end
        // date a second time.
        if ($membership->hasOpenPause()) {
            return $this->ineligible('Für diese Mitgliedschaft ist bereits eine Pausierung eingeplant.');
        }

        // Extending the end date would leave the cancellation date behind it.
        if ($membership->cancellation_date) {
            return $this->ineligible('Gekündigte Mitgliedschaften können nicht pausiert werden.');
        }

        return [
            'eligible' => true,
            'reason' => null,
        ];
    }

    /**
     * Checks whether a paused membership can be resumed.
     *
     * @return array{eligible: bool, reason: string|null}
     */
    public function checkResumeEligibility(Membership $membership): array
    {
        if ($membership->status !== 'paused') {
            return $this->ineligible('Nur pausierte Mitgliedschaften können wieder aufgenommen werden.');
        }

        return [
            'eligible' => true,
            'reason' => null,
        ];
    }

    /**
     * Schedules a pause period for a membership.
     *
     * The status only switches to 'paused' when the pause starts today. A pause
     * scheduled for a later date leaves the membership active until
     * memberships:update-statuses picks it up on the start date.
     *
     * The contract end date is pushed back by the pause duration so the member
     * keeps the full contract term. Callers check eligibility first to answer
     * with a proper message; it is checked again here on the locked row, so two
     * concurrent requests cannot both extend the end date.
     *
     * @param  string|null  $reason  Optional reason appended to the notes.
     *
     * @throws MembershipNotPausableException
     */
    public function pause(
        Membership $membership,
        Carbon|string $pauseStartDate,
        Carbon|string $pauseEndDate,
        ?string $reason = null,
    ): Membership {
        $pauseStart = Carbon::parse($pauseStartDate)->startOfDay();
        $pauseEnd = Carbon::parse($pauseEndDate)->startOfDay();

        return DB::transaction(function () use ($membership, $pauseStart, $pauseEnd, $reason): Membership {
            Membership::whereKey($membership->getKey())->lockForUpdate()->first();
            $membership->refresh();

            $eligibility = $this->checkPauseEligibility($membership);

            if (! $eligibility['eligible']) {
                throw new MembershipNotPausableException($eligibility['reason']);
            }

            $startsToday = $pauseStart->isToday();

            $attributes = [
                'pause_start_date' => $pauseStart,
                'pause_end_date' => $pauseEnd,
            ];

            // A pause that starts later leaves the membership active for now
            if ($startsToday) {
                $attributes['status'] = 'paused';
            }

            if ($reason) {
                $attributes['notes'] = $this->appendNote(
                    $membership->notes,
                    ($startsToday
                        ? 'Pausiert am '.now()->format('d.m.Y')
                        : 'Pausierung ab '.$pauseStart->format('d.m.Y').' eingeplant am '.now()->format('d.m.Y')
                    ).': '.$reason,
                );
            }

            // Extend the contract end date by the pause duration
            if ($membership->end_date) {
                $attributes['end_date'] = $this->endDateAfterPause($membership, $pauseStart, $pauseEnd);
            }

            $membership->update($attributes);

            Log::info($startsToday ? 'Membership paused' : 'Membership pause scheduled', [
                'member_id' => $membership->member_id,
                'membership_id' => $membership->id,
                'pause_start_date' => $pauseStart->toDateString(),
                'pause_end_date' => $pauseEnd->toDateString(),
            ]);

            return $membership;
        });
    }

    /**
     * The contract end date a pause would lead to, without storing anything,
     * so a caller can show it before the pause is confirmed. Null for a
     * membership without an end date.
     */
    public function endDateAfterPause(
        Membership $membership,
        Carbon|string $pauseStartDate,
        Carbon|string $pauseEndDate,
    ): ?Carbon {
        if (! $membership->end_date) {
            return null;
        }

        return $this->extendEndDate(
            $membership,
            $this->pauseMonths(
                Carbon::parse($pauseStartDate)->startOfDay(),
                Carbon::parse($pauseEndDate)->startOfDay(),
            ),
        );
    }

    /**
     * Ordinary cancellation to the given date, as the member app and the
     * Agent API make it: reason, time of receipt and a note are stored and the
     * booked add-ons end together with the contract.
     *
     * The row is locked and checked again, so two concurrent requests (a
     * double tap, a retried agent call) cannot both cancel it, overwrite the
     * time of receipt and send the confirmation twice. Mail and event are up
     * to the caller, after the commit.
     *
     * @param  string  $reason  Stored as cancellation_reason.
     * @param  string  $note  Appended to the notes of the membership.
     *
     * @throws MembershipAlreadyCancelledException
     */
    public function cancelOrdinary(
        Membership $membership,
        Carbon|string $effectiveDate,
        string $reason,
        string $note,
    ): Membership {
        $effectiveAt = Carbon::parse($effectiveDate)->startOfDay();

        return DB::transaction(function () use ($membership, $effectiveAt, $reason, $note): Membership {
            Membership::whereKey($membership->getKey())->lockForUpdate()->first();
            $membership->refresh();

            if ($membership->cancellation_date) {
                throw new MembershipAlreadyCancelledException('Diese Mitgliedschaft wurde bereits gekündigt.');
            }

            $membership->update([
                'cancellation_date' => $effectiveAt->toDateString(),
                'cancellation_reason' => $reason,
                'cancellation_received_at' => now(),
                'notes' => $this->appendNote($membership->notes, $note),
            ]);

            $this->cancelBookedAddons($membership, $effectiveAt);

            Log::info('Membership cancelled', [
                'member_id' => $membership->member_id,
                'membership_id' => $membership->id,
                'cancellation_date' => $effectiveAt->toDateString(),
            ]);

            return $membership;
        });
    }

    /**
     * Resumes a paused membership as of today.
     *
     * The pause period is cleared, so a membership resumed early keeps the
     * months that were credited to its end date when the pause started.
     * Callers check eligibility first to answer with a proper message; it is
     * checked again here on the locked row, so two concurrent requests cannot
     * both resume it.
     *
     * @throws MembershipNotResumableException
     */
    public function resume(Membership $membership): Membership
    {
        return DB::transaction(function () use ($membership): Membership {
            Membership::whereKey($membership->getKey())->lockForUpdate()->first();
            $membership->refresh();

            $eligibility = $this->checkResumeEligibility($membership);

            if (! $eligibility['eligible']) {
                throw new MembershipNotResumableException($eligibility['reason']);
            }

            $membership->update([
                'status' => 'active',
                'pause_start_date' => null,
                'pause_end_date' => null,
                'notes' => $this->appendNote(
                    $membership->notes,
                    'Wieder aufgenommen am '.now()->format('d.m.Y'),
                ),
            ]);

            Log::info('Membership resumed', [
                'member_id' => $membership->member_id,
                'membership_id' => $membership->id,
                'resumed_at' => now()->toDateString(),
            ]);

            return $membership;
        });
    }

    /**
     * Pause duration in full months, always rounded up.
     *
     * A contract term is measured in months, so any started month counts as a
     * whole one: 4 weeks extend the contract by one month, 6 weeks by two.
     */
    private function pauseMonths(Carbon $pauseStart, Carbon $pauseEnd): int
    {
        $months = $pauseStart->diffInMonths($pauseEnd);

        // Anything beyond the full months started another one
        if ($pauseStart->copy()->addMonths($months)->lt($pauseEnd)) {
            $months++;
        }

        return max($months, 1);
    }

    /**
     * Contract end date moved back by the given number of months.
     *
     * Each month is counted from the day after the current end, like a
     * renewal: a contract ending on 30.11. runs from 01.12. to 31.12. for one
     * more month. The periods follow the billing periods of the membership,
     * so short months clamp to their last day.
     */
    private function extendEndDate(Membership $membership, int $months): Carbon
    {
        $endDate = Carbon::parse($membership->end_date)->startOfDay();

        for ($i = 0; $i < $months; $i++) {
            $endDate = $membership->billingPeriodEnd($endDate->copy()->addDay());
        }

        return $endDate;
    }

    /**
     * A linked free trial period belongs to the withdrawn contract and must end
     * as well, otherwise the member keeps access through it.
     */
    private function expireLinkedFreeTrial(Membership $membership, string $source): void
    {
        $freeTrial = $membership->linkedFreeMembership;

        if (! $freeTrial || $freeTrial->status === 'expired') {
            return;
        }

        $attributes = [
            'notes' => $this->appendNote(
                $freeTrial->notes,
                'Gratis-Testzeitraum beendet durch Widerruf am '.now()->format('d.m.Y H:i'),
            ),
        ];

        // The trial ends on the withdrawal date. A trial that already ended
        // earlier keeps its date — the withdrawal must not extend it.
        $today = now()->startOfDay();

        if (! $freeTrial->end_date || $freeTrial->end_date->gt($today)) {
            $attributes['end_date'] = $today;
        }

        $freeTrial->update($attributes);

        $freeTrial->markAsExpired($source);
    }

    /**
     * Booked add-ons are part of the withdrawn contract and end with it.
     *
     * They are cancelled rather than detached so the booking history stays
     * visible. They end on the withdrawal date, the same day the linked free
     * trial ends. Their payments belong to the membership and are already
     * voided or refunded with it.
     */
    private function endBookedAddons(Membership $membership): void
    {
        $lastUsableDay = now()->toDateString();

        $addons = $membership->addons()
            ->where(function ($query) use ($lastUsableDay) {
                $query->whereNull('addon_membership.cancellation_effective_at')
                    ->orWhereDate('addon_membership.cancellation_effective_at', '>', $lastUsableDay);
            })
            ->get();

        foreach ($addons as $addon) {
            // An add-on cancelled earlier keeps its cancellation date and only
            // ends sooner.
            $membership->addons()->updateExistingPivot($addon->id, [
                'cancelled_at' => $addon->pivot->cancelled_at ?? now(),
                'cancellation_effective_at' => $lastUsableDay,
            ]);
        }
    }

    /**
     * Cancels the recurring add-ons booked with a cancelled contract, so they
     * end together with it.
     *
     * Add-ons cancelled on their own with a later date are shortened to the
     * contract end, while earlier ones are left alone. Each touched add-on is
     * flagged, so revoking the contract cancellation can undo exactly this.
     * One-time add-ons are already billed and have no term to end.
     *
     * @param  Carbon  $effectiveAt  Last day of the contract
     */
    public function cancelBookedAddons(Membership $membership, Carbon $effectiveAt, ?int $cancelledBy = null): void
    {
        $lastUsableDay = $effectiveAt->copy()->startOfDay();

        $addons = $membership->addons()
            ->where('billing_type', Addon::BILLING_TYPE_RECURRING)
            ->where(function ($query) use ($lastUsableDay) {
                $query->whereNull('addon_membership.cancellation_effective_at')
                    ->orWhereDate('addon_membership.cancellation_effective_at', '>', $lastUsableDay->toDateString());
            })
            ->get();

        foreach ($addons as $addon) {
            $pivot = $addon->pivot;
            $wasCancelled = $pivot->cancelled_at !== null;

            $membership->addons()->updateExistingPivot($addon->id, [
                'cancelled_at' => $pivot->cancelled_at ?? now(),
                'cancellation_effective_at' => $lastUsableDay->toDateString(),
                'cancelled_by' => $wasCancelled ? $pivot->cancelled_by : $cancelledBy,
                'cancelled_with_membership' => true,
                'original_cancellation_effective_at' => $wasCancelled ? $pivot->cancellation_effective_at : null,
            ]);

            $this->paymentService->cancelScheduledAddonPayments($membership, $addon, $lastUsableDay);
        }
    }

    /**
     * Restores the add-ons that were cancelled together with the contract once
     * that cancellation is revoked.
     *
     * An add-on that had been cancelled on its own beforehand gets its own
     * cancellation date back instead of being reactivated.
     */
    public function restoreAddonsCancelledWithMembership(Membership $membership): void
    {
        $addons = $membership->addons()
            ->wherePivot('cancelled_with_membership', true)
            ->get();

        foreach ($addons as $addon) {
            $originalEffectiveAt = $addon->pivot->original_cancellation_effective_at;

            $attributes = $originalEffectiveAt === null
                ? ['cancelled_at' => null, 'cancellation_effective_at' => null, 'cancelled_by' => null]
                : ['cancellation_effective_at' => $originalEffectiveAt];

            $membership->addons()->updateExistingPivot($addon->id, $attributes + [
                'cancelled_with_membership' => false,
                'original_cancellation_effective_at' => null,
            ]);
        }
    }

    private function appendNote(?string $existing, string $note): string
    {
        return ($existing ? $existing."\n" : '').$note;
    }

    /**
     * @return array{eligible: false, reason: string}
     */
    private function ineligible(string $reason): array
    {
        return [
            'eligible' => false,
            'reason' => $reason,
        ];
    }
}
