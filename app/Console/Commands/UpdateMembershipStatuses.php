<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class UpdateMembershipStatuses extends Command
{
    /** Records held in memory at once, so the run does not grow with the data. */
    private const CHUNK_SIZE = 200;

    protected $signature = 'memberships:update-statuses';

    protected $description = 'Aktualisiert Mitgliedschaftsstatus basierend auf Kündigungs- und Pausierungsdaten';

    public function handle()
    {
        $this->info('Starte Aktualisierung der Mitgliedschaftsstatus...');

        // Gyms whose trial has expired without an active subscription are
        // skipped, every query below is limited to gyms with active access

        $updated = 0;
        $now = Carbon::now();

        // 1. Gekündigte Mitgliedschaften auf 'cancelled' setzen
        $cancelledCount = Membership::ofGymsWithActiveAccess()
            ->where('cancellation_date', '<', $now)
            ->whereIn('status', ['active', 'paused'])
            ->update(['status' => 'cancelled']);

        if ($cancelledCount > 0) {
            $updated += $cancelledCount;
            $this->info("$cancelledCount Mitgliedschaft(en) wurden auf 'cancelled' gesetzt.");
        }

        // 2. Automatically reactivate paused memberships
        // The pause period is cleared so the membership is not picked up again
        // on every following run, matching the manual resume
        $resumedCount = Membership::ofGymsWithActiveAccess()
            ->where('status', 'paused')
            ->where('pause_end_date', '<=', $now)
            ->update([
                'status' => 'active',
                'pause_start_date' => null,
                'pause_end_date' => null,
            ]);

        if ($resumedCount > 0) {
            $updated += $resumedCount;
            $this->info("$resumedCount pausierte Mitgliedschaft(en) wurden wieder aktiviert.");
        }

        // 3. Mitgliedschaften pausieren, deren Pausierungsdatum erreicht wurde
        $pausedCount = Membership::ofGymsWithActiveAccess()
            ->where('status', 'active')
            ->where('pause_start_date', '<=', $now)
            ->where('pause_end_date', '>', $now)
            ->update(['status' => 'paused']);

        if ($pausedCount > 0) {
            $updated += $pausedCount;
            $this->info("$pausedCount Mitgliedschaft(en) wurden pausiert.");
        }

        // 4. Abgelaufene Mitgliedschaften auf 'expired' setzen
        // Erst expired wenn der komplette End-Tag vergangen ist (end_date < today)
        // Unbefristete Mitgliedschaften (end_date=null) werden nicht expired
        $expiredMemberships = Membership::ofGymsWithActiveAccess()->shouldBeExpired()->lazyById(self::CHUNK_SIZE);
        $expiredCount = 0;

        foreach ($expiredMemberships as $membership) {
            $membership->markAsExpired('status_updater');
            $expiredCount++;
            $updated++;
        }

        if ($expiredCount > 0) {
            $this->info("{$expiredCount} Mitgliedschaft(en) sind abgelaufen.");
        }

        // 5. Ausstehende Mitgliedschaften prüfen (z.B. nach 30 Tagen automatisch stornieren)
        // Pre-registrations for a future opening stay pending well beyond 30
        // days, so the timeout only starts counting once the contract has started
        $timeoutCutoff = $now->copy()->subDays(Membership::PENDING_TIMEOUT_DAYS);
        $pendingTimeout = Membership::ofGymsWithActiveAccess()
            ->where('status', 'pending')
            ->where('created_at', '<=', $timeoutCutoff)
            ->whereDate('start_date', '<=', $timeoutCutoff->toDateString())
            ->lazyById(self::CHUNK_SIZE);

        foreach ($pendingTimeout as $membership) {
            $membership->update([
                'status' => 'expired',
                'cancellation_reason' => Membership::PENDING_TIMEOUT_REASON,
            ]);
            $updated++;

            Log::info("Ausstehende Mitgliedschaft #{$membership->id} wurde automatisch storniert.");
        }

        // 6. Mitglieder ohne aktive Mitgliedschaft auf 'inactive' setzen
        // Überspringe Mitglieder mit aktivem Gastzugang
        $activeMembers = Member::ofGymsWithActiveAccess()
            ->where('status', 'active')
            ->where('guest_access', false)
            ->lazyById(self::CHUNK_SIZE);
        $deactivatedCount = 0;

        foreach ($activeMembers as $member) {
            // Prüfen, ob Mitglied mindestens eine aktive Mitgliedschaft hat
            $hasActiveMembership = $member->memberships()
                ->where('status', 'active')
                ->exists();

            if (! $hasActiveMembership) {
                $member->logStatusChange(
                    'inactive',
                    'Automatisch deaktiviert - keine aktive Mitgliedschaft vorhanden',
                    ['action_source' => 'System']
                );
                $member->update(['status' => 'inactive']);
                $deactivatedCount++;
            }
        }

        if ($deactivatedCount > 0) {
            $this->info("$deactivatedCount Mitglied(er) ohne aktive Mitgliedschaft wurden auf 'inactive' gesetzt.");
        }

        // Mitglieder mit Gastzugang zählen (zur Information)
        $guestAccessCount = Member::ofGymsWithActiveAccess()
            ->where('status', 'active')
            ->where('guest_access', true)
            ->doesntHave('memberships', 'and', function ($query) {
                $query->where('status', 'active');
            })
            ->count();

        if ($guestAccessCount > 0) {
            $this->info("$guestAccessCount Mitglied(er) mit Gastzugang wurden übersprungen.");
        }

        $this->info("Aktualisierung abgeschlossen. $updated Mitgliedschaft(en) wurden aktualisiert.");

        return Command::SUCCESS;
    }
}
