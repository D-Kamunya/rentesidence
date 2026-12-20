<?php

namespace App\Console\Commands;

use App\Models\Affiliate;
use App\Services\AffiliateEngagementService;
use Illuminate\Console\Command;

/**
 * Drives the affiliate engagement cadence — the automated follow-up that re-engages idle affiliates
 * through their current sticking point (academy → first lead → convert) until they land a real win.
 * Scheduled regularly; the service decides whether a follow-up is DUE (grace / spacing / per-stage cap)
 * and which stage to nudge. Affiliates who are active, or aren't due, are skipped — safe to run on a
 * cadence and it keeps catching affiliates who stall at each stage.
 *
 *   php artisan affiliate:engagement-followup
 *
 * --force sends to every welcomed, still-stuck affiliate NOW, ignoring grace/spacing/cap — a deliberate
 * sweep of the current idle cohort. Use sparingly (each send posts into their thread).
 *
 * --restart clears the counter of everyone who reached the cap, so a rewritten series reaches the people
 * the old one gave up on. It sends nothing itself; the next scheduled run does, one message a week.
 */
class AffiliateEngagementFollowup extends Command
{
    protected $signature = 'affiliate:engagement-followup {--force : Send to every welcomed, still-stuck affiliate now, ignoring grace/spacing/cap} {--restart : Sends nothing. Lets people who used up their nudges start the series again on the next scheduled run} {--yes : Skip the confirmation prompt (for non-interactive shells)}';
    protected $description = 'Follow up welcomed affiliates stuck before their first win, pointing each at their current next step.';

    public function handle(): int
    {
        if ($this->option('restart')) {
            $capped = Affiliate::whereNotNull('welcomed_at')->where('status', AFFILIATE_STATUS_ACTIVE)->where('engagement_followup_count', '>=', AffiliateEngagementService::MAX_PER_STEP);
            $count  = $capped->count();
            if (! $this->option('yes') && ! $this->confirm("This lets {$count} affiliate(s) who used up their nudges receive the series again, starting with the next scheduled run. Continue?")) {
                $this->warn('Aborted.');
                return self::SUCCESS;
            }
            $capped->update(['engagement_followup_count' => 0]);
            $this->info("{$count} affiliate(s) will start the series again. Nothing was sent.");
            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');

        if ($force && ! $this->option('yes') && ! $this->confirm('This sends a follow-up to EVERY welcomed affiliate who is still stuck right now, ignoring the usual grace/spacing/cap, posting into their support thread. Continue?')) {
            $this->warn('Aborted.');
            return self::SUCCESS;
        }

        $sent = 0;
        // Active only: suspended affiliates are paused (no nudges); archived drop out via the soft-delete scope.
        Affiliate::whereNotNull('welcomed_at')->where('status', AFFILIATE_STATUS_ACTIVE)->with('user')->chunkById(200, function ($affiliates) use (&$sent, $force) {
            foreach ($affiliates as $affiliate) {
                if ($affiliate->user && AffiliateEngagementService::send($affiliate->user, $force)) {
                    $sent++;
                }
            }
        });

        $this->info("Engagement follow-up sent to {$sent} stuck affiliate(s).");
        return self::SUCCESS;
    }
}
