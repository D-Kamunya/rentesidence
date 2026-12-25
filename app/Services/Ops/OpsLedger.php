<?php

namespace App\Services\Ops;

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What ops:snapshot needs but the app never recorded:
 *  - how many emails were really sent (or suppressed) per day, across EVERY mail path (the old
 *    mail_histories log only covers the legacy SMTP helper, so lifecycle / nudge / support mail
 *    was invisible): counts only, never an address;
 *  - when each scheduled task last started, finished, failed or was skipped, and its exit code
 *    (log-file times only move when a task prints, so a quiet task looked dead).
 *
 * Fed from the mail and scheduler events in AppServiceProvider. FAIL-OPEN everywhere: recording
 * must never block an email or break a scheduled task. Works before the migration (does nothing).
 */
class OpsLedger
{
    public const EMAIL_SENT       = 'email_sent';
    public const EMAIL_SUPPRESSED = 'email_suppressed';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('ops_daily_counts') && Schema::hasTable('ops_scheduled_runs');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    /** Tests and the migration's first run need a fresh look at the schema. */
    public static function forget(): void
    {
        self::$ready = null;
    }

    public static function count(string $metric, int $by = 1): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            $day = now()->toDateString();
            $hit = DB::table('ops_daily_counts')->where('day', $day)->where('metric', $metric)->increment('count', $by);
            if (! $hit) {
                try {
                    DB::table('ops_daily_counts')->insert(['day' => $day, 'metric' => $metric, 'count' => $by, 'created_at' => now(), 'updated_at' => now()]);
                } catch (\Throwable $e) {
                    // Lost a race with another process inserting the same day: add to its row.
                    DB::table('ops_daily_counts')->where('day', $day)->where('metric', $metric)->increment('count', $by);
                }
            }
        } catch (\Throwable $e) {
            // never block mail over a counter
        }
    }

    /** "generate:invoice" from "'/usr/local/bin/ea-php83' 'artisan' generate:invoice"; closures/jobs by description. */
    public static function taskKey(ScheduledEvent $event): string
    {
        $command = (string) ($event->command ?? '');
        if ($command !== '' && preg_match("/['\"]?artisan['\"]?\\s+(.+)$/", $command, $m)) {
            return mb_substr(trim($m[1]), 0, 191);
        }
        $label = $event->description ?: ($command ?: 'closure');

        return mb_substr((string) $label, 0, 191);
    }

    public static function started(ScheduledEvent $event): void
    {
        self::touch($event, ['last_started_at' => now()]);
    }

    public static function finished(ScheduledEvent $event, $runtimeSeconds = null): void
    {
        self::touch($event, [
            'last_finished_at' => now(),
            'last_exit_code'   => $event->exitCode,
            'last_runtime_ms'  => $runtimeSeconds !== null ? (int) round(((float) $runtimeSeconds) * 1000) : null,
        ]);
    }

    public static function failed(ScheduledEvent $event, ?\Throwable $e): void
    {
        self::touch($event, ['last_failed_at' => now(), 'last_error' => $e ? mb_substr($e->getMessage(), 0, 300) : null]);
    }

    public static function skipped(ScheduledEvent $event): void
    {
        self::touch($event, ['last_skipped_at' => now()]);
    }

    private static function touch(ScheduledEvent $event, array $values): void
    {
        if (! self::ready()) {
            return;
        }
        try {
            $key = self::taskKey($event);
            $values += ['expression' => mb_substr((string) $event->expression, 0, 60), 'updated_at' => now()];
            $hit = DB::table('ops_scheduled_runs')->where('task', $key)->update($values);
            if (! $hit) {
                try {
                    DB::table('ops_scheduled_runs')->insert($values + ['task' => $key, 'created_at' => now()]);
                } catch (\Throwable $e) {
                    DB::table('ops_scheduled_runs')->where('task', $key)->update($values);
                }
            }
        } catch (\Throwable $e) {
            // never break a scheduled task over its record
        }
    }

    /**
     * When the task should last have run before $now (its own timezone), or null if unknown.
     */
    public static function previousDue(ScheduledEvent $event, ?Carbon $now = null): ?Carbon
    {
        try {
            $tz  = $event->timezone ?: config('app.timezone');
            $now = ($now ?: now())->copy()->setTimezone($tz);

            return Carbon::instance((new \Cron\CronExpression($event->expression))->getPreviousRunDate($now));
        } catch (\Throwable $e) {
            return null;
        }
    }
}
