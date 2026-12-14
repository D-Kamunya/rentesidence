<?php

namespace App\Console\Commands;

use App\Models\Owner;
use App\Models\User;
use App\Services\OwnerStandingNotifier;
use App\Services\OwnerStandingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily: move owners between active → grace → paused (the owners.standing snapshot) and send each
 * lapse message exactly once per lapse.
 *
 * Idempotent: a message is sent only when its stamp is empty for the current cycle, where the cycle
 * is the moment the plan lapsed. A renewal (back to active) clears the cycle, so a later lapse
 * starts fresh. Gates never depend on this job — they compute standing live.
 */
class OwnerStandingSweep extends Command
{
    protected $signature = 'owner:standing {--owner= : only this owner (user id)} {--dry-run : report without saving or sending}';

    protected $description = 'Refresh owner standing (active/grace/paused) and send the grace/pause messages once';

    public function handle(OwnerStandingService $standing, OwnerStandingNotifier $notifier): int
    {
        if (! Schema::hasColumn('owners', 'standing')) {
            $this->warn('owners.standing is missing — run migrations.');
            return self::SUCCESS;
        }
        $dry = (bool) $this->option('dry-run');

        // Apply any switch to Free/Transaction that falls due first, so an owner who chose one is never
        // messaged as "lapsed" in the gap before the hourly plans:apply-scheduled run.
        if (! $dry) {
            try {
                app(\App\Services\Subscription\PlanChangeService::class)->applyDue();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('owner:standing — applying scheduled plan changes failed: ' . $e->getMessage());
            }
        }

        $ids = $this->option('owner') ? collect([(int) $this->option('owner')]) : $this->candidates();
        $counts = ['grace' => 0, 'midgrace' => 0, 'paused' => 0, 'renewed' => 0];

        foreach ($ids as $ownerId) {
            $user = User::where('id', $ownerId)->where('role', USER_ROLE_OWNER)->first();
            if (! $user) {
                continue;
            }
            $s = $dry ? $standing->standing((int) $ownerId, now()) : $standing->refreshSnapshot((int) $ownerId);
            $owner = Owner::firstOrCreate(['user_id' => $ownerId]);

            if ($s['state'] === OwnerStandingService::ACTIVE) {
                if ($owner->standing_cycle !== null) {
                    $counts['renewed']++;
                    if (! $dry) {
                        $owner->forceFill(['standing_cycle' => null, 'lapse_grace_notified_at' => null,
                            'lapse_midgrace_notified_at' => null, 'lapse_paused_notified_at' => null])->save();
                    }
                }
                continue;
            }

            // A new lapse (different lapse moment) → fresh stamps.
            $cycle = $s['lapsed_at']->toDateTimeString();
            if ((string) $owner->standing_cycle !== $cycle) {
                $owner->forceFill(['standing_cycle' => $cycle, 'lapse_grace_notified_at' => null,
                    'lapse_midgrace_notified_at' => null, 'lapse_paused_notified_at' => null]);
            }

            if ($s['state'] === OwnerStandingService::GRACE) {
                if (! $owner->lapse_grace_notified_at) {
                    $counts['grace']++;
                    $dry ?: $notifier->graceStarted($user, $s);
                    $owner->lapse_grace_notified_at = now();
                } elseif (! $owner->lapse_midgrace_notified_at && $standing->graceDays() >= 2
                    && $s['days_left'] <= intdiv($standing->graceDays(), 2)) {
                    $counts['midgrace']++;
                    $dry ?: $notifier->graceMidway($user, $s);
                    $owner->lapse_midgrace_notified_at = now();
                }
            } elseif ($s['state'] === OwnerStandingService::PAUSED && ! $owner->lapse_paused_notified_at) {
                $counts['paused']++;
                $dry ?: $notifier->paused($user, $s);
                // Late detection (job missed the grace days): don't send stale grace messages after.
                $owner->lapse_grace_notified_at = $owner->lapse_grace_notified_at ?: now();
                $owner->lapse_midgrace_notified_at = $owner->lapse_midgrace_notified_at ?: now();
                $owner->lapse_paused_notified_at = now();
            }

            if (! $dry) {
                $owner->save();
            }
        }

        $this->info(($dry ? '[dry-run] ' : '') . sprintf('Owner standing: %d grace-start, %d mid-grace, %d paused message(s); %d renewed.',
            $counts['grace'], $counts['midgrace'], $counts['paused'], $counts['renewed']));
        return self::SUCCESS;
    }

    /** Owners whose newest active plan has ended, plus anyone not currently "active" in the snapshot. */
    private function candidates()
    {
        $lapsed = DB::table('owner_packages')
            ->where('status', ACTIVE)
            ->groupBy('user_id')
            ->havingRaw('MAX(end_date) < ?', [now()->startOfDay()->toDateTimeString()])
            ->pluck('user_id');

        $flagged = Owner::where(fn ($q) => $q->where('standing', '!=', OwnerStandingService::ACTIVE)->orWhereNotNull('standing_cycle'))
            ->pluck('user_id');

        // Owners who never had a plan but are over the Free cap (paused straight away).
        $cap = freeTierUnitCap();
        $noPlanOverCap = $cap === null ? collect() : User::where('role', USER_ROLE_OWNER)
            ->whereNotIn('id', DB::table('owner_packages')->select('user_id'))
            ->pluck('id')->filter(fn ($id) => ownerUnitCount($id) > $cap);

        return $lapsed->merge($flagged)->merge($noPlanOverCap)->unique()->values();
    }
}
