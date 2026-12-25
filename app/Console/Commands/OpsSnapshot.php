<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ops:snapshot — a read-only health picture of the live system, safe to paste into a chat.
 * Emails come from the OpsLedger tally (every mail path) and scheduled tasks from its run record,
 * checked against the real schedule.
 *
 * Counts, sums and dates ONLY: it never selects a name, email, phone number, message body, error
 * text or incident title, so the output carries no personal data. It writes nothing. Every section
 * is guarded (missing table or column = "n/a"), so it runs on any install.
 *
 *   php artisan ops:snapshot            (last 7 days)
 *   php artisan ops:snapshot --days=3
 */
class OpsSnapshot extends Command
{
    protected $signature = 'ops:snapshot {--days=7 : How many days back the daily tables cover (1–31)}';

    protected $description = 'Read-only system health snapshot: counts and dates only, no personal data';

    public function handle(): int
    {
        $days  = max(1, min(31, (int) $this->option('days')));
        $since = now()->startOfDay()->subDays($days - 1);

        $this->line('== Centresidence ops snapshot · ' . now()->format('Y-m-d H:i T') . ' · last ' . $days . ' day(s)');
        $this->line('env=' . app()->environment() . '  php=' . PHP_VERSION . '  commit=' . $this->commit()
            . '  last migration=' . ($this->safe(fn () => DB::table('migrations')->orderByDesc('id')->value('migration')) ?? 'n/a'));

        $this->section('People');
        $this->kv([
            'owners'               => $this->count('users', fn ($q) => $q->where('role', USER_ROLE_OWNER)->whereNull('deleted_at')),
            'owners new in period' => $this->count('users', fn ($q) => $q->where('role', USER_ROLE_OWNER)->where('created_at', '>=', $since)),
            'active tenants'       => $this->count('tenants', fn ($q) => $q->where('status', TENANT_STATUS_ACTIVE)->whereNull('deleted_at')),
            'affiliates'           => $this->count('affiliates', fn ($q) => $q->whereNull('deleted_at')),
        ]);

        $this->section('Sign-up check');
        if ($this->has('owners', 'public_verified_at')) {
            $waiting = DB::table('owners')->whereNull('public_verified_at')->where('signup_source', 'self');
            $oldest  = (clone $waiting)->min('created_at');
            $this->kv([
                'check switched on'   => (int) getOption('owner_public_check', 1) === 1 ? 'yes' : 'no',
                'waiting'             => (clone $waiting)->count(),
                'oldest waiting (h)'  => $oldest ? Carbon::parse($oldest)->diffInHours(now()) : '-',
                'logins held'         => $this->count('users', fn ($q) => $q->whereNotNull('credentials_held_at')),
            ]);
        } else {
            $this->line('  n/a (migration not run)');
        }

        $this->section('Rent billing (active tenants with no automatic rent schedule)');
        $this->unbilled();

        $this->section('Phone numbers on 2+ live accounts (ids and roles only)');
        $this->sharedPhones();

        $this->section('Messages by day');
        $this->messages($since, $days);

        $this->section('Follow-up series sent by day');
        $this->followups($since, $days);

        $this->section('Queue');
        $this->kv([
            'jobs waiting'          => $this->count('jobs'),
            'failed jobs (24h)'     => $this->count('failed_jobs', fn ($q) => $q->where('failed_at', '>=', now()->subDay())),
            'failed jobs in period' => $this->count('failed_jobs', fn ($q) => $q->where('failed_at', '>=', $since)),
        ]);

        $this->section('System Health (open, by type and severity)');
        $open = $this->safe(fn () => DB::table('system_incidents')->whereIn('status', ['open', 'acknowledged'])
            ->select('type', 'severity', 'status', DB::raw('count(*) as c'))->groupBy('type', 'severity', 'status')->get());
        if ($open === null) {
            $this->line('  n/a');
        } elseif ($open->isEmpty()) {
            $this->line('  none open');
        } else {
            foreach ($open as $r) {
                $this->line(sprintf('  %-22s %-9s %-13s %d', $r->type, $r->severity, $r->status, $r->c));
            }
        }

        $this->section('Money (counts and totals only)');
        $this->groupSum('owner withdrawals', 'withdrawal_requests', 'status', 'amount', $since);
        $this->groupSum('affiliate withdrawals', 'affiliate_withdrawals', 'status', 'amount', $since);
        if ($this->has('invoices', 'paid_at')) {
            $paid = DB::table('invoices')->where('status', INVOICE_STATUS_PAID)->where('paid_at', '>=', $since)->whereNull('deleted_at');
            $this->line(sprintf('  invoices paid in period: %d, total %s', (clone $paid)->count(), number_format((float) (clone $paid)->sum('amount'), 2)));
            $this->line(sprintf('  invoices overdue now:    %d', DB::table('invoices')->where('status', INVOICE_STATUS_OVER_DUE)->whereNull('deleted_at')->count()));
        }

        $this->section('Scheduled tasks (last run, from the run record)');
        $this->scheduled();

        $this->section('Disk');
        $logBytes = array_sum(array_map('filesize', glob(storage_path('logs/*')) ?: []));
        $free     = @disk_free_space(base_path());
        $this->kv([
            'storage/logs size' => $this->mb($logBytes),
            'disk free'         => $free === false ? 'n/a' : $this->mb((int) $free),
        ]);

        return self::SUCCESS;
    }

    /** Why an active tenant has no active rent schedule, counted per reason (and owners affected). */
    /**
     * One line, one account is the rule; older paths compared the exact text, so differently spelled copies
     * got in. Lists each shared line as account ids + roles (never the number), so they can be resolved.
     */
    private function sharedPhones(): void
    {
        if (! $this->has('users', 'contact_number')) {
            $this->line('  n/a');

            return;
        }
        $roles = [USER_ROLE_OWNER => 'owner', USER_ROLE_TENANT => 'tenant', USER_ROLE_MAINTAINER => 'maintainer', USER_ROLE_ADMIN => 'admin', USER_ROLE_AFFILIATE => 'affiliate'];
        $byLine = [];
        DB::table('users')->whereNull('deleted_at')->whereNotNull('contact_number')->where('contact_number', '!=', '')
            ->orderBy('id')->select('id', 'role', 'contact_number')
            ->each(function ($u) use (&$byLine, $roles) {
                $key = \App\Support\PhoneNumber::canonical($u->contact_number);
                if ($key !== '') {
                    $byLine[$key][] = '#' . $u->id . ' ' . ($roles[(int) $u->role] ?? 'role ' . $u->role);
                }
            });
        $shared = array_values(array_filter($byLine, fn ($ids) => count($ids) > 1));
        if (! $shared) {
            $this->line('  none');

            return;
        }
        foreach ($shared as $ids) {
            $this->line('  ' . implode(' + ', $ids));
        }
        $this->line('  ' . count($shared) . ' shared line(s): phone sign-in asks these people for their email.');
    }

    private function unbilled(): void
    {
        if (! $this->has('property_units', 'rent_type') || ! $this->has('invoice_recurring_settings', 'property_unit_id')) {
            $this->line('  n/a');

            return;
        }
        $rows = DB::table('tenants as t')
            ->leftJoin('property_units as u', function ($j) {
                $j->on('u.id', '=', 't.unit_id')->whereNull('u.deleted_at');
            })
            ->where('t.status', TENANT_STATUS_ACTIVE)->whereNull('t.deleted_at')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('invoice_recurring_settings as r')
                    ->whereColumn('r.property_unit_id', 't.unit_id')->where('r.status', ACTIVE);
            })
            ->selectRaw("CASE
                    WHEN u.id IS NULL THEN 'no unit'
                    WHEN u.rent_type IS NULL OR u.rent_type NOT IN (1,2,3) THEN 'unit has no rent type'
                    WHEN u.rent_type = 3 THEN 'custom lease (by design)'
                    WHEN COALESCE(NULLIF(t.general_rent, 0), u.general_rent, 0) <= 0 THEN 'rent is 0'
                    ELSE 'other' END AS reason, COUNT(*) AS c, COUNT(DISTINCT t.owner_user_id) AS owners")
            ->groupBy('reason')->orderByDesc('c')->get();
        if ($rows->isEmpty()) {
            $this->line('  none: every active tenant has a schedule');

            return;
        }
        foreach ($rows as $r) {
            $this->line(sprintf('  %-26s %4d tenant(s), %d owner(s)', $r->reason, $r->c, $r->owners));
        }
    }

    /**
     * Email = the tally of what really left (every mail path) and what the guard suppressed; it only
     * exists from the deploy that added it, so earlier days say "-". SMS = sms_histories.
     */
    private function messages(Carbon $since, int $days): void
    {
        $tally = [];
        $tallySince = null;
        if ($this->has('ops_daily_counts', 'metric')) {
            $tallySince = DB::table('ops_daily_counts')->min('day');
            foreach (DB::table('ops_daily_counts')->where('day', '>=', $since->toDateString())->get() as $r) {
                $tally[substr((string) $r->day, 0, 10)][$r->metric] = (int) $r->count;
            }
        }
        $sms = [];
        $hasSms = $this->has('sms_histories', 'status');
        if ($hasSms) {
            foreach (DB::table('sms_histories')->where('created_at', '>=', $since)
                ->select(DB::raw('DATE(created_at) as d'), 'status', DB::raw('count(*) as c'))->groupBy('d', 'status')->get() as $r) {
                $sms[$r->d][(int) $r->status] = (int) $r->c;
            }
        }
        $trackedFrom = $this->has('ops_daily_counts', 'metric') ? ($tallySince ? substr((string) $tallySince, 0, 10) : now()->toDateString()) : null;
        $this->line('  email = sent / suppressed (counted from ' . ($trackedFrom ?? 'n/a: run migrate') . ');  sms = delivered / failed / pending');
        $this->line(sprintf('  %-12s %-14s %-16s', 'day', 'email s/x', 'sms d/f/p'));
        for ($i = 0; $i < $days; $i++) {
            $d = $since->copy()->addDays($i)->toDateString();
            $email = ($trackedFrom === null || $d < $trackedFrom)
                ? '-'
                : ($tally[$d][\App\Services\Ops\OpsLedger::EMAIL_SENT] ?? 0) . '/' . ($tally[$d][\App\Services\Ops\OpsLedger::EMAIL_SUPPRESSED] ?? 0);
            $text = $hasSms ? implode('/', array_map(fn ($c) => $sms[$d][$c] ?? 0, [SMS_STATUS_DELIVERED, SMS_STATUS_FAILED, SMS_STATUS_PENDING])) : 'n/a';
            $this->line(sprintf('  %-12s %-14s %-16s', $d, $email, $text));
        }
    }

    /**
     * Every task in the real schedule, with its last run from ops_scheduled_runs:
     *   ok · FAILED (threw, or exit code ≠ 0) · LATE (missed its last due time) · not seen yet.
     * LATE is only claimed when tracking already existed at that due time, so a fresh deploy
     * doesn't cry wolf; skipped runs (overlap / filters) count as seen.
     */
    private function scheduled(): void
    {
        if (! $this->has('ops_scheduled_runs', 'task')) {
            $this->line('  n/a (run migrate)');

            return;
        }
        $rows    = DB::table('ops_scheduled_runs')->get()->keyBy('task');
        $since   = DB::table('ops_scheduled_runs')->min('created_at');
        $since   = $since ? Carbon::parse($since) : null;
        $events  = $this->safe(fn () => app(\Illuminate\Console\Scheduling\Schedule::class)->events()) ?? [];
        $grace   = 15; // minutes a task may take to start after its due time
        $tasks   = [];
        foreach ($events as $event) {
            $tasks[\App\Services\Ops\OpsLedger::taskKey($event)] = $event;
        }
        foreach ($rows as $key => $r) {
            $tasks[$key] = $tasks[$key] ?? null; // recorded but no longer scheduled
        }
        if (! $tasks) {
            $this->line('  no scheduled tasks found');

            return;
        }
        $this->line('  tracking since ' . ($since ? $since->format('Y-m-d H:i') : 'not yet (first run pending)'));
        ksort($tasks);
        $problems = 0;
        foreach ($tasks as $key => $event) {
            $r       = $rows[$key] ?? null;
            $lastRun = $r ? collect([$r->last_started_at, $r->last_skipped_at])->filter()->map(fn ($t) => Carbon::parse($t))->max() : null;
            $due     = $event ? \App\Services\Ops\OpsLedger::previousDue($event) : null;

            if ($r && $r->last_failed_at && (! $r->last_finished_at || Carbon::parse($r->last_failed_at)->gte(Carbon::parse($r->last_finished_at)))) {
                $state = 'FAILED';
            } elseif ($r && $r->last_exit_code !== null && (int) $r->last_exit_code !== 0 && $r->last_finished_at && (! $r->last_skipped_at || Carbon::parse($r->last_finished_at)->gte(Carbon::parse($r->last_skipped_at)))) {
                $state = 'FAILED (exit ' . $r->last_exit_code . ')';
            } elseif ($due && $since && $since->lte($due) && $due->lte(now()->subMinutes($grace)) && (! $lastRun || $lastRun->lt($due))) {
                $state = 'LATE';
            } elseif (! $lastRun) {
                $state = 'not seen yet';
            } else {
                $state = 'ok';
            }
            if (str_starts_with($state, 'FAILED') || $state === 'LATE') {
                $problems++;
            }
            $this->line(sprintf('  %-34s %-14s %-16s %s', mb_strimwidth($key, 0, 34, '…'), $event ? $event->expression : '(unscheduled)',
                $lastRun ? $lastRun->diffForHumans() : '-', $state));
        }
        $this->line('  ' . ($problems ? $problems . ' need attention' : 'nothing failed or late'));
    }

    private function followups(Carbon $since, int $days): void
    {
        $series = [
            'owner set-up'         => ['owners', 'setup_followup_at'],
            'affiliate engagement' => ['affiliates', 'engagement_followup_at'],
        ];
        foreach ($series as $label => [$table, $col]) {
            if (! $this->has($table, $col)) {
                $this->line("  {$label}: n/a");
                continue;
            }
            $byDay = DB::table($table)->where($col, '>=', $since)
                ->select(DB::raw("DATE({$col}) as d"), DB::raw('count(*) as c'))->groupBy('d')->pluck('c', 'd');
            $parts = [];
            for ($i = 0; $i < $days; $i++) {
                $d = $since->copy()->addDays($i)->toDateString();
                if (($byDay[$d] ?? 0) > 0) {
                    $parts[] = substr($d, 5) . ': ' . $byDay[$d];
                }
            }
            // Last-touch columns: a row counts on the day of its LATEST send only.
            $this->line(sprintf('  %-22s %s', $label, $parts ? implode('  ', $parts) : 'none in period'));
        }
    }

    private function groupSum(string $label, string $table, string $statusCol, string $amountCol, Carbon $since): void
    {
        if (! $this->has($table, $statusCol)) {
            $this->line("  {$label}: n/a");

            return;
        }
        $rows = DB::table($table)->select($statusCol, DB::raw('count(*) as c'), DB::raw("sum({$amountCol}) as s"),
            DB::raw('sum(case when created_at >= ' . DB::getPdo()->quote($since->toDateTimeString()) . ' then 1 else 0 end) as recent'))
            ->groupBy($statusCol)->get();
        $this->line("  {$label} (status: all-time count, total, new in period):");
        if ($rows->isEmpty()) {
            $this->line('    none');
        }
        foreach ($rows as $r) {
            $this->line(sprintf('    %-12s %5d  %14s  %4d', (string) $r->{$statusCol}, $r->c, number_format((float) $r->s, 2), $r->recent));
        }
    }

    private function count(string $table, ?callable $scope = null): int|string
    {
        return $this->safe(function () use ($table, $scope) {
            $q = DB::table($table);
            if ($scope) {
                $scope($q);
            }

            return $q->count();
        }) ?? 'n/a';
    }

    private function has(string $table, string $column): bool
    {
        return (bool) $this->safe(fn () => Schema::hasTable($table) && Schema::hasColumn($table, $column));
    }

    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function commit(): string
    {
        $head = @file_get_contents(base_path('.git/HEAD'));
        if (! $head) {
            return 'n/a';
        }
        $head = trim($head);
        if (str_starts_with($head, 'ref: ')) {
            $ref = @file_get_contents(base_path('.git/' . substr($head, 5)));
            if ($ref === false) {
                // Packed refs (after git gc).
                $packed = @file_get_contents(base_path('.git/packed-refs')) ?: '';
                preg_match('/^([0-9a-f]{40}) ' . preg_quote(substr($head, 5), '/') . '$/m', $packed, $m);
                $ref = $m[1] ?? 'n/a';
            }

            return substr(trim($ref), 0, 8);
        }

        return substr($head, 0, 8);
    }

    private function section(string $title): void
    {
        $this->line('');
        $this->line('-- ' . $title);
    }

    private function kv(array $pairs): void
    {
        foreach ($pairs as $k => $v) {
            $this->line(sprintf('  %-24s %s', $k, $v));
        }
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
}
