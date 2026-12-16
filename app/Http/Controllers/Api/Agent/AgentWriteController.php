<?php

namespace App\Http\Controllers\Api\Agent;

use App\Events\ContractCancelled;
use App\Exceptions\MembershipAlreadyCancelledException;
use App\Exceptions\MembershipNotPausableException;
use App\Exceptions\MembershipNotResumableException;
use App\Http\Requests\Agent\UpdateMemberContactRequest;
use App\Mail\CancellationConfirmationMail;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Mail\PauseConfirmationMail;
use App\Models\AgentApiLog;
use App\Models\Member;
use App\Notifications\AgentWriteLimitReachedNotification;
use App\Notifications\Concerns\NotifiesGymUsers;
use App\Services\MembershipService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Write side of the Agent API.
 *
 * Every write is a two-step: without `"confirm": true` the request only
 * returns what would happen (`preview: true`) and changes nothing. An agent
 * can therefore show the member the exact effect before anything is stored.
 *
 * The rules themselves are not reimplemented here. Dates and eligibility come
 * from the same model and service code the portal and the member app use.
 */
class AgentWriteController extends AgentController
{
    use NotifiesGymUsers;

    private const CANCELLATION_REASONS = [
        'move' => 'Umzug',
        'financial' => 'Finanzielle Gründe',
        'health' => 'Gesundheitliche Gründe',
        'dissatisfied' => 'Unzufriedenheit',
        'no_time' => 'Zeitmangel',
        'other' => 'Sonstiges',
    ];

    public function updateMember(UpdateMemberContactRequest $request, string $memberId): JsonResponse
    {
        $member = $this->member($request, $memberId);

        if (! $member) {
            return $this->memberNotFound();
        }

        // The e-mail address is the login of the member app. Changing it here
        // would hand that login to whoever asked the agent, so it stays a task
        // for the portal.
        if ($request->has('email')) {
            return $this->fail('email_change_not_supported', 'The e-mail address is the member app login; change it in the portal.', 422);
        }

        $validated = $request->validated();

        // Emptying a field takes naming it in `clear`; a given value never empties one.
        $values = collect($validated)->except(['confirm', 'clear'])->all();

        foreach ($validated['clear'] ?? [] as $field) {
            $values[$field] = null;
        }

        $changes = [];

        foreach ($values as $field => $value) {
            if ((string) $member->{$field} !== (string) $value) {
                $changes[$field] = ['from' => $member->{$field}, 'to' => $value];
            }
        }

        if ($changes === []) {
            return $this->fail('nothing_to_change', 'The given values match what is stored.', 422);
        }

        if (! $this->confirmed($request)) {
            return $this->ok(['preview' => true, 'changes' => $changes]);
        }

        if ($limited = $this->throttleWrite($request)) {
            return $limited;
        }

        DB::transaction(function () use ($member, $changes, $request) {
            $member->update(array_map(static fn (array $change) => $change['to'], $changes));

            $this->recordWrite($request, 'member updated: '.implode(', ', array_keys($changes)), $changes);
        });

        return $this->ok([
            'preview' => false,
            'changes' => $changes,
            'member' => $this->presentMember($member->fresh()),
        ]);
    }

    /**
     * Appends a dated note to the member, as staff would in the portal.
     */
    public function addNote(Request $request, string $memberId): JsonResponse
    {
        $member = $this->member($request, $memberId);

        if (! $member) {
            return $this->memberNotFound();
        }

        $validated = $request->validate([
            'confirm' => 'nullable|boolean',
            'text' => 'required|string|max:1000',
        ]);

        $line = now()->format('d.m.Y H:i').' ('.$this->client($request)->name.'): '.trim($validated['text']);

        if (! $this->confirmed($request)) {
            return $this->ok(['preview' => true, 'note' => $line]);
        }

        $idempotencyKey = $request->header('Idempotency-Key');

        if ($idempotencyKey === null) {
            return $this->appendNote($request, $member, $line);
        }

        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 255) {
            return $this->fail('invalid_idempotency_key', 'Idempotency-Key must be 1 to 255 characters.', 422);
        }

        // A note is the one write that is not idempotent by itself: a retry
        // after a client timeout would append the same line twice. With the
        // same key within a day, the stored result comes back instead.
        $cacheKey = 'agent-idempotency:'.$this->client($request)->id.':'.hash('sha256', $member->id.'|'.$idempotencyKey);

        try {
            return Cache::lock($cacheKey.':lock', 10)->block(5, function () use ($request, $member, $line, $cacheKey) {
                $stored = Cache::get($cacheKey);

                if ($stored !== null) {
                    return $this->ok($stored)->header('Idempotent-Replayed', 'true');
                }

                $response = $this->appendNote($request, $member, $line);

                if ($response->isSuccessful()) {
                    Cache::put($cacheKey, $response->getData(true)['data'], now()->addDay());
                }

                return $response;
            });
        } catch (LockTimeoutException) {
            return $this->fail('idempotency_key_in_use', 'A request with this Idempotency-Key is still running.', 409);
        }
    }

    private function appendNote(Request $request, Member $member, string $line): JsonResponse
    {
        if ($limited = $this->throttleWrite($request)) {
            return $limited;
        }

        DB::transaction(function () use ($member, $line, $request) {
            // Append to the notes as they are now, not as they were when the
            // request started, so a concurrent edit in the portal or another
            // agent call is not overwritten.
            Member::whereKey($member->getKey())->lockForUpdate()->first();
            $member->refresh();

            $member->update(['notes' => ($member->notes ? $member->notes."\n" : '').$line]);

            // Only the new line: the earlier notes may hold health reasons and
            // would grow the log with every call.
            $this->recordWrite($request, 'note added to member', ['notes' => ['appended' => $line]]);
        });

        return $this->ok(['preview' => false, 'note' => $line]);
    }

    /**
     * Ordinary cancellation to the next reachable date, the same rule the
     * member app applies: it is always accepted and takes effect at the next
     * possible date.
     */
    public function cancel(
        Request $request,
        string $memberId,
        MembershipService $membershipService,
        MemberMailDispatcher $mailDispatcher,
    ): JsonResponse {
        $member = $this->member($request, $memberId);

        if (! $member) {
            return $this->memberNotFound();
        }

        $validated = $request->validate([
            'confirm' => 'nullable|boolean',
            'reason' => 'nullable|string|in:'.implode(',', array_keys(self::CANCELLATION_REASONS)),
            'note' => 'nullable|string|max:255',
            'expected_effective_date' => 'nullable|date_format:Y-m-d',
        ]);

        $membership = $this->contractMembership($member);

        if (! $membership) {
            return $this->fail('no_cancellable_membership', 'This member has no membership that can be cancelled.', 422);
        }

        if ($membership->cancellation_date) {
            return $this->fail('already_cancelled', 'This membership is already cancelled.', 409, [
                'effective_date' => $this->dateString($membership->getRawOriginal('cancellation_date')),
            ]);
        }

        $effectiveDate = $membership->nextPossibleCancellationDate();

        if (! $effectiveDate) {
            return $this->fail('no_cancellation_date', 'No cancellation date can be derived for this membership.', 422);
        }

        $reasonKey = $validated['reason'] ?? 'other';
        $note = trim($validated['note'] ?? '');
        $reasonText = self::CANCELLATION_REASONS[$reasonKey]
            .' ('.($note !== '' ? $note : 'Ordentliche Kündigung über Agent-API').')';
        $effect = [
            'membership_id' => $membership->id,
            'plan' => $membership->membershipPlan?->name,
            'effective_date' => $effectiveDate,
            'reason' => $reasonText,
            // Always: the member must learn about a cancellation made on their
            // behalf, and § 312k BGB asks for a confirmation in text form.
            'confirmation_mail' => true,
        ];

        if (! $this->confirmed($request)) {
            return $this->ok(['preview' => true, 'cancellation' => $effect]);
        }

        // Preview and confirmation are bound by the date. If it moved in between,
        // for instance because the notice period ended overnight, nothing is
        // stored and the new date comes back for a new decision.
        if (empty($validated['expected_effective_date'])) {
            return $this->fail('expected_effective_date_required', 'Confirm with expected_effective_date set to the effective_date of the preview.', 422, [
                'cancellation' => $effect,
            ]);
        }

        if ($validated['expected_effective_date'] !== $effectiveDate) {
            return $this->fail('effective_date_changed', 'The cancellation date is no longer the one of the preview.', 409, [
                'cancellation' => $effect,
            ]);
        }

        if ($limited = $this->throttleWrite($request, contractChange: true)) {
            return $limited;
        }

        try {
            DB::transaction(function () use ($membership, $effectiveDate, $reasonText, $membershipService, $request) {
                $membershipService->cancelOrdinary(
                    $membership,
                    $effectiveDate,
                    $reasonText,
                    'Gekündigt am '.now()->format('d.m.Y H:i').' zum '.Carbon::parse($effectiveDate)->format('d.m.Y')
                        .' über Agent-API ('.$this->client($request)->name.')',
                );

                $this->recordWrite($request, 'membership '.$membership->id.' cancelled to '.$effectiveDate, [
                    'cancellation_date' => ['from' => null, 'to' => $effectiveDate],
                ]);
            });
        } catch (MembershipAlreadyCancelledException) {
            // A concurrent confirm got there first; no second mail or event.
            return $this->fail('already_cancelled', 'This membership is already cancelled.', 409, [
                'effective_date' => $this->dateString($membership->fresh()->getRawOriginal('cancellation_date')),
            ]);
        }

        $membership = $membership->fresh();

        // After the commit, so a mail failure cannot undo a stored cancellation.
        $mailDispatcher->sendToMember(
            $member,
            new CancellationConfirmationMail($member, $membership, $member->gym),
        );

        ContractCancelled::dispatch($member, $membership, $member->gym);

        return $this->ok([
            'preview' => false,
            'cancellation' => $effect,
            'membership' => $this->presentMembership($membership->loadMissing('membershipPlan')),
        ]);
    }

    public function pause(
        Request $request,
        string $memberId,
        MembershipService $membershipService,
        MemberMailDispatcher $mailDispatcher,
    ): JsonResponse {
        $member = $this->member($request, $memberId);

        if (! $member) {
            return $this->memberNotFound();
        }

        $validated = $request->validate([
            'confirm' => 'nullable|boolean',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after:start_date',
            'reason' => 'nullable|string|max:500',
            'expected_end_date' => 'nullable|date_format:Y-m-d',
        ]);

        $membership = $member->activeMembership();

        if (! $membership) {
            return $this->fail('no_active_membership', 'This member has no active membership.', 422);
        }

        // Pausing the free period would move its end and leave the paid
        // contract running, so the portal decides that case.
        if ($membership->is_free_trial) {
            return $this->fail('free_period_running', 'The member is in a free period; pause the contract in the portal.', 422);
        }

        // A retried or second confirm must not replace a scheduled pause and
        // extend the end date again, and a pause must not move the end date
        // past a pending cancellation. Both are conflicts with the stored state.
        if ($membership->hasOpenPause()) {
            return $this->fail('pause_already_scheduled', 'A pause is already scheduled or running for this membership.', 409, [
                'pause' => [
                    'start_date' => $this->dateString($membership->getRawOriginal('pause_start_date')),
                    'end_date' => $this->dateString($membership->getRawOriginal('pause_end_date')),
                ],
            ]);
        }

        if ($membership->cancellation_date) {
            return $this->fail('cancellation_pending', 'The membership is cancelled; a pause would move its end past the cancellation date.', 409, [
                'cancellation_date' => $this->dateString($membership->getRawOriginal('cancellation_date')),
            ]);
        }

        $eligibility = $membershipService->checkPauseEligibility($membership);

        if (! $eligibility['eligible']) {
            return $this->fail('not_eligible', (string) $eligibility['reason'], 422);
        }

        $start = Carbon::parse($validated['start_date'])->startOfDay();
        $end = Carbon::parse($validated['end_date'])->startOfDay();
        $maxMonths = (int) config('gymportal.agent.pause_max_months');

        if ($end->gt($start->copy()->addMonths($maxMonths))) {
            return $this->fail('pause_too_long', "An agent may pause a contract for at most {$maxMonths} months; longer pauses go through the portal.", 422, [
                'max_months' => $maxMonths,
            ]);
        }

        $currentEndDate = $this->dateString($membership->getRawOriginal('end_date'));
        $newEndDate = $membershipService->endDateAfterPause($membership, $start, $end)?->toDateString();

        $effect = [
            'membership_id' => $membership->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'starts_today' => $start->isToday(),
            // The contract end moves back by the pause, in whole months.
            'contract_end_date' => ['from' => $currentEndDate, 'to' => $newEndDate],
            // Always, so a member learns about a pause made on their behalf.
            'confirmation_mail' => true,
        ];

        if (! $this->confirmed($request)) {
            return $this->ok(['preview' => true, 'pause' => $effect]);
        }

        // Like a cancellation, the confirmation names the outcome of the
        // preview. A contract without an end date has none to name.
        if ($newEndDate !== null) {
            if (empty($validated['expected_end_date'])) {
                return $this->fail('expected_end_date_required', 'Confirm with expected_end_date set to contract_end_date.to of the preview.', 422, [
                    'pause' => $effect,
                ]);
            }

            if ($validated['expected_end_date'] !== $newEndDate) {
                return $this->fail('end_date_changed', 'The contract end date after the pause is no longer the one of the preview.', 409, [
                    'pause' => $effect,
                ]);
            }
        }

        if ($limited = $this->throttleWrite($request, contractChange: true)) {
            return $limited;
        }

        $previousEndDate = $currentEndDate;

        try {
            $membership = DB::transaction(function () use ($membership, $membershipService, $start, $end, $validated, $effect, $previousEndDate, $request) {
                $membership = $membershipService->pause(
                    $membership,
                    $start,
                    $end,
                    ($validated['reason'] ?? 'Pause').' (Agent-API: '.$this->client($request)->name.')',
                );

                $this->recordWrite($request, 'membership '.$membership->id.' paused '.$effect['start_date'].' to '.$effect['end_date'], [
                    'pause' => ['from' => null, 'to' => [$effect['start_date'], $effect['end_date']]],
                    'end_date' => ['from' => $previousEndDate, 'to' => $this->dateString($membership->getRawOriginal('end_date'))],
                ]);

                return $membership;
            });
        } catch (MembershipNotPausableException $e) {
            // A concurrent request paused it first; the service checked again
            // on the locked row.
            return $this->fail('not_pausable', $e->getMessage(), 409);
        }

        // After the commit, so a mail failure cannot undo a stored pause.
        $mailDispatcher->sendToMember(
            $member,
            new PauseConfirmationMail($member, $membership->fresh()->loadMissing('membershipPlan'), $member->gym),
        );

        return $this->ok([
            'preview' => false,
            'pause' => $effect,
            'membership' => $this->presentMembership($membership->fresh()->loadMissing('membershipPlan')),
        ]);
    }

    public function resume(Request $request, string $memberId, MembershipService $membershipService): JsonResponse
    {
        $member = $this->member($request, $memberId);

        if (! $member) {
            return $this->memberNotFound();
        }

        $request->validate(['confirm' => 'nullable|boolean']);

        $membership = $member->memberships()
            ->where(fn ($q) => $q->where('status', 'paused')->orWhereNotNull('pause_start_date'))
            ->orderByDesc('start_date')
            ->first();

        if (! $membership) {
            return $this->fail('not_paused', 'This member has no paused membership.', 422);
        }

        $eligibility = $membershipService->checkResumeEligibility($membership);

        if (! $eligibility['eligible']) {
            return $this->fail('not_eligible', (string) $eligibility['reason'], 422);
        }

        if (! $this->confirmed($request)) {
            return $this->ok(['preview' => true, 'resume' => ['membership_id' => $membership->id]]);
        }

        if ($limited = $this->throttleWrite($request)) {
            return $limited;
        }

        $previousPause = [
            $this->dateString($membership->getRawOriginal('pause_start_date')),
            $this->dateString($membership->getRawOriginal('pause_end_date')),
        ];

        try {
            $membership = DB::transaction(function () use ($membership, $membershipService, $previousPause, $request) {
                $membership = $membershipService->resume($membership);

                $this->recordWrite($request, 'membership '.$membership->id.' resumed', [
                    'pause' => ['from' => $previousPause, 'to' => null],
                ]);

                return $membership;
            });
        } catch (MembershipNotResumableException $e) {
            // A concurrent request resumed it first.
            return $this->fail('not_resumable', $e->getMessage(), 409);
        }

        return $this->ok([
            'preview' => false,
            'resume' => ['membership_id' => $membership->id],
            'membership' => $this->presentMembership($membership->fresh()->loadMissing('membershipPlan')),
        ]);
    }

    /**
     * Only `"confirm": true` in a JSON body executes a write. A query string
     * never does, so a logged or repeated URL cannot change anything.
     */
    private function confirmed(Request $request): bool
    {
        return $request->isJson() && $request->json('confirm') === true;
    }

    /**
     * Counts an executed write against the limits of the client and refuses
     * it with 429 once a limit is reached, so an agent in a loop cannot
     * cancel or pause a whole gym. Previews are not counted. The staff of the
     * gym is notified once per limit window.
     */
    private function throttleWrite(Request $request, bool $contractChange = false): ?JsonResponse
    {
        $client = $this->client($request);

        $limits = [[
            'name' => 'per_minute',
            'key' => 'agent-writes:'.$client->id,
            'max' => (int) config('gymportal.agent.writes_per_minute'),
            'decay' => 60,
            'code' => 'write_limit_reached',
        ]];

        if ($contractChange) {
            $limits[] = [
                'name' => 'contract_changes_per_day',
                'key' => 'agent-contract-changes:'.$client->id.':'.today()->toDateString(),
                'max' => (int) config('gymportal.agent.contract_changes_per_day'),
                'decay' => 86400,
                'code' => 'daily_contract_limit_reached',
            ];
        }

        foreach ($limits as $limit) {
            if (RateLimiter::tooManyAttempts($limit['key'], $limit['max'])) {
                if (Cache::add($limit['key'].':notified', true, $limit['decay'])) {
                    $this->notifyGymUsers(
                        $this->gym($request),
                        new AgentWriteLimitReachedNotification($this->gym($request), $client, $limit['name'], $limit['max']),
                        ['gym_api_client_id' => $client->id, 'limit' => $limit['name']],
                    );
                }

                return $this->fail($limit['code'], 'This token reached its write limit; nothing was changed.', 429, [
                    'limit' => $limit['name'],
                    'max' => $limit['max'],
                    'retry_after' => RateLimiter::availableIn($limit['key']),
                ]);
            }
        }

        foreach ($limits as $limit) {
            RateLimiter::hit($limit['key'], $limit['decay']);
        }

        return null;
    }

    /**
     * Stores the audit line of an executed write. Called inside the
     * transaction of the write, so a write without its line is rolled back
     * (fail closed) and a line is never missing for a stored change, even if
     * something after the commit fails. The middleware only adds the final
     * status.
     */
    private function recordWrite(Request $request, string $summary, ?array $changes = null): void
    {
        $line = AgentApiLog::record($request, $this->client($request), 200, true, $summary, $changes);

        $request->attributes->set('agent_log_id', $line->id);
    }
}
