<?php

namespace Tests\Feature\Console;

use App\Services\Ops\OpsLedger;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The snapshot's two blind spots, closed:
 *  - emails: the tally counts every email that really left (whatever sent it) and every one the guard
 *    suppressed, per day, with no address stored;
 *  - scheduled tasks: the run record says when each task last started / finished (exit code) / failed
 *    / was skipped, and the snapshot marks each real scheduled task ok, FAILED, LATE or not seen yet.
 */
class OpsLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.ol_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'ol_sqlite']);
        DB::purge('ol_sqlite');
        Queue::fake();

        Schema::create('email_suppressions', function ($t) { $t->id(); $t->string('email')->unique(); $t->string('reason')->nullable(); $t->string('source', 20)->default('auto'); $t->timestamps(); });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type', 40); $t->string('severity', 12)->default('warning'); $t->string('status', 16)->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); $t->timestamp('first_seen_at')->nullable(); $t->timestamp('last_seen_at')->nullable(); $t->timestamp('alerted_at')->nullable(); $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamp('resolved_at')->nullable(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_12_26_000001_create_ops_tracking_tables.php'))->up();
        OpsLedger::forget();
        config(['mail.default' => 'array']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        OpsLedger::forget();
        parent::tearDown();
    }

    private function counted(string $metric, ?string $day = null): int
    {
        return (int) DB::table('ops_daily_counts')->where('day', $day ?? now()->toDateString())->where('metric', $metric)->value('count');
    }

    // ── Emails ──────────────────────────────────────────────────────────────────

    public function test_every_email_that_leaves_is_counted_and_suppressed_ones_are_counted_apart(): void
    {
        Mail::raw('Hello', fn ($m) => $m->to('dennis.muriithi@gmail.com')->subject('One'));
        Mail::raw('Hello', fn ($m) => $m->to('dennis.muriithi@gmail.com')->subject('Two'));
        DB::table('email_suppressions')->insert(['email' => 'bounced.affiliate@gmail.com', 'reason' => 'bounced', 'source' => 'admin']);
        Mail::raw('Hello', fn ($m) => $m->to('bounced.affiliate@gmail.com')->subject('Three'));

        $this->assertSame(2, $this->counted(OpsLedger::EMAIL_SENT));
        $this->assertSame(1, $this->counted(OpsLedger::EMAIL_SUPPRESSED));
        // Counts only: no address or subject anywhere in the tally.
        $this->assertStringNotContainsString('gmail', DB::table('ops_daily_counts')->get()->toJson());
    }

    public function test_each_day_gets_its_own_count(): void
    {
        Carbon::setTestNow('2026-12-26 09:00');
        OpsLedger::count(OpsLedger::EMAIL_SENT);
        OpsLedger::count(OpsLedger::EMAIL_SENT);
        Carbon::setTestNow('2026-12-27 09:00');
        OpsLedger::count(OpsLedger::EMAIL_SENT);

        $this->assertSame(2, $this->counted(OpsLedger::EMAIL_SENT, '2026-12-26'));
        $this->assertSame(1, $this->counted(OpsLedger::EMAIL_SENT, '2026-12-27'));
    }

    public function test_without_the_tables_nothing_breaks_and_mail_still_goes(): void
    {
        Schema::drop('ops_daily_counts');
        Schema::drop('ops_scheduled_runs');
        OpsLedger::forget();

        Mail::raw('Hello', fn ($m) => $m->to('dennis.muriithi@gmail.com')->subject('Still sent'));
        event(new ScheduledTaskStarting($this->task('demo:quiet')));

        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
    }

    // ── Scheduled tasks ─────────────────────────────────────────────────────────

    private function task(string $command, string $cron = '0 * * * *'): ScheduledEvent
    {
        $e = new ScheduledEvent(app(\Illuminate\Console\Scheduling\CacheEventMutex::class), "'/usr/local/bin/ea-php83' 'artisan' {$command}");
        $e->expression = $cron;

        return $e;
    }

    public function test_the_scheduler_events_record_start_finish_exit_code_failure_and_skip(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:05');
        $ok = $this->task('generate:invoice', '0 6 * * *');
        event(new ScheduledTaskStarting($ok));
        $ok->exitCode = 0;
        event(new ScheduledTaskFinished($ok, 1.25));

        $bad = $this->task('reminder:invoice');
        event(new ScheduledTaskStarting($bad));
        event(new ScheduledTaskFailed($bad, new \RuntimeException('boom')));
        event(new ScheduledTaskSkipped($this->task('queue:work --stop-when-empty', '* * * * *')));

        $row = DB::table('ops_scheduled_runs')->where('task', 'generate:invoice')->first();
        $this->assertNotNull($row->last_started_at);
        $this->assertNotNull($row->last_finished_at);
        $this->assertSame(0, (int) $row->last_exit_code);
        $this->assertSame(1250, (int) $row->last_runtime_ms);
        $this->assertSame('0 6 * * *', $row->expression);
        $this->assertSame('boom', DB::table('ops_scheduled_runs')->where('task', 'reminder:invoice')->value('last_error'));
        $this->assertNotNull(DB::table('ops_scheduled_runs')->where('task', 'queue:work --stop-when-empty')->value('last_skipped_at'));
        $exit = $this->task('mri:remind', '0 9 * * *');
        event(new ScheduledTaskStarting($exit));
        $exit->exitCode = 2;
        event(new ScheduledTaskFinished($exit, 0.5));
        $this->assertSame(2, (int) DB::table('ops_scheduled_runs')->where('task', 'mri:remind')->value('last_exit_code'));
        $this->assertNotNull(DB::table('ops_scheduled_runs')->where('task', 'mri:remind')->value('last_exit_code'));

        $this->assertSame(4, DB::table('ops_scheduled_runs')->count());       // one row per task, keyed without the php path
    }

    public function test_the_snapshot_marks_each_scheduled_task_ok_failed_late_or_not_seen_yet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 10:30:00', config('app.timezone')));
        $this->app->instance(Schedule::class, $schedule = new Schedule());     // only these tasks, not the app's real 36
        foreach (['demo:ok', 'demo:late', 'demo:failed', 'demo:exit', 'demo:skipped'] as $c) {
            $schedule->command($c)->hourly();
        }
        $schedule->command('demo:new')->dailyAt('06:00');
        $at = fn (string $hm) => Carbon::parse("2026-12-26 {$hm}", config('app.timezone'));
        $row = fn (string $task, array $v) => DB::table('ops_scheduled_runs')->insert($v + ['task' => $task, 'created_at' => $at('08:00'), 'updated_at' => $at('08:00')]);
        $row('demo:ok', ['last_started_at' => $at('10:00:03'), 'last_finished_at' => $at('10:00:09'), 'last_exit_code' => 0]);
        $row('demo:late', ['last_started_at' => $at('09:00:02'), 'last_finished_at' => $at('09:00:05'), 'last_exit_code' => 0]);
        $row('demo:failed', ['last_started_at' => $at('10:00:01'), 'last_failed_at' => $at('10:00:02')]);
        $row('demo:exit', ['last_started_at' => $at('10:00:01'), 'last_finished_at' => $at('10:00:04'), 'last_exit_code' => 1]);
        $row('demo:skipped', ['last_skipped_at' => $at('10:00:00')]);

        Artisan::call('ops:snapshot', ['--days' => 1]);
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/demo:ok\s+0 \* \* \* \*\s+.+\sok\n/', $out);
        $this->assertMatchesRegularExpression('/demo:late\s+0 \* \* \* \*\s+.+\sLATE\n/', $out);
        $this->assertMatchesRegularExpression('/demo:failed\s+0 \* \* \* \*\s+.+\sFAILED\n/', $out);
        $this->assertMatchesRegularExpression('/demo:exit\s+0 \* \* \* \*\s+.+\sFAILED \(exit 1\)\n/', $out);
        $this->assertMatchesRegularExpression('/demo:skipped\s+0 \* \* \* \*\s+.+\sok\n/', $out);
        // Due at 06:00, but tracking only began at 08:00: not blamed for a run nobody could see.
        $this->assertMatchesRegularExpression('/demo:new\s+0 6 \* \* \*\s+-\s+not seen yet\n/', $out);
        $this->assertStringContainsString('tracking since 2026-12-26 08:00', $out);
        $this->assertMatchesRegularExpression('/\b3 need attention/', $out);
    }

    public function test_a_task_that_just_came_due_is_not_late_yet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 10:05:00', config('app.timezone')));
        $this->app->instance(Schedule::class, $schedule = new Schedule());
        $schedule->command('demo:slow')->hourly();
        DB::table('ops_scheduled_runs')->insert(['task' => 'demo:slow', 'last_started_at' => Carbon::parse('2026-12-26 09:00:01', config('app.timezone')), 'created_at' => Carbon::parse('2026-12-26 08:00', config('app.timezone'))]);

        Artisan::call('ops:snapshot', ['--days' => 1]);

        $this->assertMatchesRegularExpression('/demo:slow\s+0 \* \* \* \*\s+.+\sok\n/', Artisan::output());   // within the 15-minute grace
    }

    public function test_the_snapshot_shows_the_email_tally_and_dashes_before_it_existed(): void
    {
        Carbon::setTestNow('2026-12-27 12:00');
        DB::table('ops_daily_counts')->insert([
            ['day' => '2026-12-26', 'metric' => OpsLedger::EMAIL_SENT, 'count' => 14],
            ['day' => '2026-12-26', 'metric' => OpsLedger::EMAIL_SUPPRESSED, 'count' => 2],
            ['day' => '2026-12-27', 'metric' => OpsLedger::EMAIL_SENT, 'count' => 3],
        ]);

        Artisan::call('ops:snapshot', ['--days' => 3]);
        $out = Artisan::output();

        $this->assertStringContainsString('counted from 2026-12-26', $out);
        $this->assertMatchesRegularExpression('/2026-12-25\s+-\s/', $out);
        $this->assertMatchesRegularExpression('/2026-12-26\s+14\/2\s/', $out);
        $this->assertMatchesRegularExpression('/2026-12-27\s+3\/0\s/', $out);
    }
}
