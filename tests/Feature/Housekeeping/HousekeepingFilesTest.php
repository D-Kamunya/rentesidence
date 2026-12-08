<?php

namespace Tests\Feature\Housekeeping;

use App\Support\Housekeeping\FileRetention;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Disk housekeeping (2026-12-08): V1 went down when logs reached ~100 GB. Every file the app writes
 * must stay bounded: logs, debug captures, nightly database backups.
 */
class HousekeepingFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cs-housekeeping-' . uniqid();
        foreach (['logs', 'debugbar', 'backups'] as $d) {
            File::ensureDirectoryExists("{$this->root}/$d");
        }
        config([
            'housekeeping.logs.path' => "{$this->root}/logs",
            'housekeeping.debugbar.path' => "{$this->root}/debugbar",
            'housekeeping.backups.path' => "{$this->root}/backups",
            'housekeeping.logs.days' => 14,
            'housekeeping.logs.file_max_mb' => 2,
            'housekeeping.logs.file_keep_mb' => 1,
            'housekeeping.logs.total_max_mb' => 6,
            'housekeeping.backups.keep_days' => 14,
            'housekeeping.backups.keep_months' => 6,
        ]);
        Carbon::setTestNow('2026-12-08 10:00:00');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function file(string $rel, int $bytes, string $line = "a log line\n"): string
    {
        $path = "{$this->root}/$rel";
        file_put_contents($path, str_repeat($line, intdiv($bytes, strlen($line)) + 1));

        return $path;
    }

    public function test_a_runaway_log_is_cut_to_its_tail_in_place(): void
    {
        $path = "{$this->root}/logs/queue_worker.log";
        file_put_contents($path, str_repeat("old line\n", 400000) . "LATEST ENTRY\n"); // ~3.6 MB
        $inode = fileinode($path);

        $this->artisan('housekeeping:files')->assertSuccessful();

        clearstatcache();
        $this->assertLessThanOrEqual(1048576 + 200, filesize($path));
        $this->assertSame($inode, fileinode($path));                 // same file: writers keep appending
        $body = file_get_contents($path);
        $this->assertStringEndsWith("LATEST ENTRY\n", $body);        // the newest lines survive
        $this->assertStringStartsWith('[', $body);
        $this->assertStringContainsString('housekeeping: file was', strtok($body, "\n"));
        $this->assertDoesNotMatchRegularExpression('/^d line/m', substr($body, 0, 200)); // starts on a whole line
    }

    public function test_dated_logs_expire_and_small_or_undated_ones_are_left_alone(): void
    {
        $old = $this->file('logs/laravel-2026-11-20.log', 100);
        $recent = $this->file('logs/laravel-2026-12-01.log', 100);
        $sms = $this->file('logs/sms-mail-2026-10-01.log', 100);
        $install = $this->file('logs/install.log', 100);

        $this->artisan('housekeeping:files')->assertSuccessful();

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($sms);
        $this->assertFileExists($recent);
        $this->assertFileExists($install);
    }

    public function test_the_log_folder_never_passes_its_ceiling(): void
    {
        foreach (range(1, 8) as $d) {                                 // 8 x ~1.5 MB of recent daily logs = ~12 MB
            $this->file(sprintf('logs/laravel-2026-12-%02d.log', $d), 1500000);
        }
        $today = $this->file('logs/laravel-2026-12-08.log', 1500000);

        $this->artisan('housekeeping:files')->assertSuccessful();

        $this->assertLessThanOrEqual(6 * 1048576, array_sum(FileRetention::sizes("{$this->root}/logs")));
        $this->assertFileExists($today);                              // today's log is the last to go
    }

    public function test_backups_keep_two_weeks_of_nights_and_the_first_of_each_month_for_six_months(): void
    {
        $names = [
            '2026-12-07_00-00-01.sql.gz', '2026-11-25_00-00-01.sql.gz',       // inside 14 days → keep
            '2026-11-20_00-00-01.sql.gz',                                       // old, not first of Nov → delete
            '2026-11-01_00-00-02.sql.gz',                                       // first of Nov → keep
            '2026-08-01_00-00-01.sql', '2026-08-02_00-00-01.sql',              // Aug: first kept, second deleted (old uncompressed too)
            '2026-05-01_00-00-01.sql.gz',                                       // beyond 6 months → delete
            'manual-before-migration.sql',                                      // not a nightly name → never touched
        ];
        foreach ($names as $n) {
            $this->file("backups/$n", 10);
        }

        $this->artisan('housekeeping:files')->assertSuccessful();

        $left = array_values(array_diff(scandir("{$this->root}/backups"), ['.', '..']));
        sort($left);
        $this->assertSame([
            '2026-08-01_00-00-01.sql', '2026-11-01_00-00-02.sql.gz', '2026-11-25_00-00-01.sql.gz',
            '2026-12-07_00-00-01.sql.gz', 'manual-before-migration.sql',
        ], $left);
    }

    public function test_old_debug_captures_are_cleared(): void
    {
        $old = $this->file('debugbar/X1.json', 50);
        touch($old, time() - 2 * 86400);
        $new = $this->file('debugbar/X2.json', 50);

        $this->artisan('housekeeping:files')->assertSuccessful();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($new);
    }

    public function test_report_mode_changes_nothing(): void
    {
        $big = $this->file('logs/queue_worker.log', 3 * 1048576);
        $old = $this->file('logs/laravel-2026-01-01.log', 100);

        $this->artisan('housekeeping:files', ['--report' => true])->assertSuccessful();

        $this->assertFileExists($old);
        $this->assertGreaterThan(3 * 1048576, filesize($big));
    }

    public function test_logging_now_rotates_daily_and_the_job_is_scheduled(): void
    {
        $this->assertSame(['daily'], config('logging.channels.stack.channels'));
        $this->assertSame(14, config('logging.channels.daily.days'));

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'housekeeping:files'));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);
    }
}
