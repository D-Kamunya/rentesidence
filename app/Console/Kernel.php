<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('reminder:invoice')->dailyAt('06:00')
        ->appendOutputTo(storage_path('logs/invoice_reminder_scheduler.log'));
        // Lapsed plan → grace → pause: refresh owners.standing and send each message once (platform-paid SMS).
        // Lost-callback cure: ask the provider about payments still pending after 5 minutes and settle
        // them exactly once (PaymentReconciler). Quiet log: only the table when something happened.
        $schedule->command('payments:reconcile')->everyFiveMinutes()->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/payments_reconcile.log'));
        // Switches to Free/Transaction scheduled for the end of a paid period (PlanChangeService).
        $schedule->command('plans:apply-scheduled')->hourlyAt(5)->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/plans_scheduler.log'));
        // Website sign-ups waiting for their check: System Health warns, then texts the admin (OwnerPublicCheck).
        $schedule->command('owners:public-check')->hourlyAt(10)->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/owner_public_check.log'));
        $schedule->command('owner:standing')->dailyAt('05:50')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/owner_standing_scheduler.log'));
        $schedule->command('reminder:subscription')->dailyAt('06:00')
        ->appendOutputTo(storage_path('logs/reminder_scheduler.log'));
        $schedule->command('generate:invoice')->dailyAt('06:00')
        ->appendOutputTo(storage_path('logs/generate_invoice_scheduler.log'));
        $schedule->command('queue:work --stop-when-empty --timeout=120 --tries=3 --memory=512')
            ->everyMinute()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/queue_worker.log'));
        $schedule->command('backup:database')
            ->dailyAt('00:00')
            ->appendOutputTo(storage_path('logs/db_backup.log'));

        // Disk housekeeping: logs, debug captures and backups all stay bounded (V1 died of a ~100 GB log).
        $schedule->command('housekeeping:files')->hourly()->withoutOverlapping();
        // Old operational history rows (SMS/email history, notifications, resolved incidents) and
        // expired API tokens. Never money, tenancy or legal records.
        $schedule->command('housekeeping:records')->dailyAt('03:45')->withoutOverlapping();
        $schedule->command('passport:purge')->dailyAt('03:50')->withoutOverlapping();

        // Comms safety net: surface persistent job failures (a send that didn't happen) to admins
        // daily, and prune old failed rows weekly so the table stays clean.
        $schedule->command('queue:alert-failed')->dailyAt('07:00')->withoutOverlapping();
        $schedule->command('queue:prune-failed --hours=168')->weekly();

        // Affiliate commission digest — 1st of each month, for the previous month.
        $schedule->command('affiliate:commission-digest')->monthlyOn(1, '08:00')->withoutOverlapping();
        // Outreach campaigns: reconcile conversions + send bounded follow-ups to non-responders.
        $schedule->command('outreach:process')->dailyAt('09:00')->withoutOverlapping();
        // Affiliate engagement follow-up: a bounded, stage-aware cadence that re-engages idle affiliates
        // through their current sticking point (academy → first lead → convert) until a real win.
        // Delivered into the welcome support thread AND emailed. Supersedes the old email-only
        // affiliate:activation-nudge, which stopped at the first lead and never chased a conversion.
        $schedule->command('affiliate:engagement-followup')->weeklyOn(3, '10:30')->withoutOverlapping();
        // Owner onboarding follow-up: a bounded, stage-aware cadence that nudges welcomed owners who
        // are stuck in setup through their current next step (incl. the get-paid/rent-account step).
        // Delivered into the welcome support thread AND emailed (stuck owners are usually outside the
        // app). This supersedes the old email-only owner:activation-nudge, which stopped at the tenant
        // step and never chased the rent-account step.
        $schedule->command('owner:setup-followup')->weeklyOn(3, '10:45')->withoutOverlapping();
        // Monthly SMS cushion for Transaction owners (granted resets — no rollover; purchased kept).
        $schedule->command('sms:transaction-cushion')->monthlyOn(1, '06:00')->withoutOverlapping();
        // Re-engage owners stuck out of SMS credits with a paused backlog. Weekly is the cadence;
        // a per-owner Cache throttle inside the command backs it up. (Skips topped-up owners.)
        $schedule->command('sms:paused-digest')->weeklyOn(1, '08:30')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/sms_paused_digest_scheduler.log'));
        $schedule->command('leads:generate-suggestions')->everyFourHours()
        ->appendOutputTo(storage_path('logs/generate_suggestions_scheduler.log'));
        $schedule->command('leads:generate-suggestions --notify')->dailyAt('09:00')
        ->appendOutputTo(storage_path('logs/generate_suggestions_emails_scheduler.log'));
        $schedule->command('leads:expire')->dailyAt('02:00')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/leads_expire_scheduler.log'));
        $schedule->command('trials:expire')->dailyAt('02:30')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/trials_expire_scheduler.log'));

        // Global Tenant ID backbone — refresh tenant payment-behaviour profiles nightly.
        $schedule->command('screening:recompute')->dailyAt('03:00')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/screening_recompute_scheduler.log'));

        // Escrow safety net: release held marketplace proceeds after the acceptance window.
        $schedule->command('marketplace:auto-release-settlements')->dailyAt('03:30')->withoutOverlapping();

        // House Watch: email vacancy-storefront prospects when a home matching their watch opens up
        // (a per-prospect cooldown inside the command keeps it to a real match, not a daily nag).
        $schedule->command('vacancy:watch-notify')->dailyAt('08:15')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/vacancy_watch_notify_scheduler.log'));

        // Applicants waiting a week on a PAUSED owner who opted in: one "similar homes" email.
        $schedule->command('applications:similar-homes')->dailyAt('09:30')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/applications_similar_homes_scheduler.log'));

        // Invite-a-landlord: confirm rewards for referred owners who crossed the revenue
        // threshold without buying a subscription (the paid-subscription case is instant).
        $schedule->command('referrals:evaluate-revenue')->dailyAt('04:00')->withoutOverlapping();
        // Nightly books check (money sweep round 4): stored money figures vs their records → System Health.
        $schedule->command('books:check')->dailyAt('04:30')->withoutOverlapping();

        // Rental income tax (Kenya MRI): on the 1st prepare + send last month's report to owners with
        // residential units (auto on); a daily pass reminds owners shortly before the due date.
        $schedule->command('mri:prepare')->monthlyOn(1, '07:00')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/mri_scheduler.log'));
        $schedule->command('mri:remind')->dailyAt('09:00')->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/mri_scheduler.log'));

    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
