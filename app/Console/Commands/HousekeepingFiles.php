<?php

namespace App\Console\Commands;

use App\Support\Housekeeping\FileRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Keeps disk use bounded (hourly). Logs: dated files expire, any one file is cut to its tail, and the
 * folder has a hard ceiling. Debug-bar captures expire after a day. Database backups: every night for
 * two weeks + the first of each month for six months. Money records are never touched (files only).
 */
class HousekeepingFiles extends Command
{
    protected $signature = 'housekeeping:files {--report : only print sizes, change nothing}';

    protected $description = 'Bound the size of logs, debug captures and database backups';

    public function handle(): int
    {
        $cfg = config('housekeeping');
        $mb = 1048576;
        $logs = $cfg['logs']['path'];

        if ($this->option('report')) {
            foreach (['logs' => $logs, 'debugbar' => $cfg['debugbar']['path'], 'backups' => $cfg['backups']['path']] as $label => $dir) {
                $sizes = FileRetention::sizes($dir);
                $this->line(sprintf('%-9s %8.1f MB in %d files  (%s)', $label, array_sum($sizes) / $mb, count($sizes), $dir));
                foreach (array_slice($sizes, 0, 5, true) as $path => $bytes) {
                    $this->line(sprintf('            %8.1f MB  %s', $bytes / $mb, basename($path)));
                }
            }

            return self::SUCCESS;
        }

        $done = [];

        // 1) Dated logs (laravel-2026-12-08.log, sms-mail-…) past their days.
        $gone = FileRetention::pruneDated($logs, '/-(?<date>\d{4}-\d{2}-\d{2})\.log$/', $cfg['logs']['days']);
        if ($gone) {
            $done[] = count($gone) . ' old log files deleted';
        }

        // 2) No single log above its cap (queue_worker.log, db_backup.log, a legacy laravel.log…).
        foreach (FileRetention::sizes($logs, '*.log') as $path => $bytes) {
            if (FileRetention::trimToTail($path, $cfg['logs']['file_max_mb'] * $mb, $cfg['logs']['file_keep_mb'] * $mb)) {
                $done[] = basename($path) . ' trimmed from ' . round($bytes / $mb, 1) . ' MB';
            }
        }

        // 3) Hard ceiling for the folder: oldest dated files first, then cut the biggest files to 1 MB.
        $ceiling = $cfg['logs']['total_max_mb'] * $mb;
        if (array_sum(FileRetention::sizes($logs)) > $ceiling) {
            for ($days = $cfg['logs']['days'] - 1; $days >= 1 && array_sum(FileRetention::sizes($logs)) > $ceiling; $days--) {
                FileRetention::pruneDated($logs, '/-(?<date>\d{4}-\d{2}-\d{2})\.log$/', $days);
            }
            foreach (FileRetention::sizes($logs, '*.log') as $path => $bytes) {
                if (array_sum(FileRetention::sizes($logs)) <= $ceiling) {
                    break;
                }
                FileRetention::trimToTail($path, $mb, $mb);
            }
            $done[] = 'log folder brought under ' . $cfg['logs']['total_max_mb'] . ' MB';
        }

        // 4) Debug-bar captures (should be off on live; bounded anyway).
        $cut = time() - $cfg['debugbar']['hours'] * 3600;
        $n = 0;
        foreach (FileRetention::sizes($cfg['debugbar']['path'], '*.json') as $path => $bytes) {
            if (@filemtime($path) < $cut && @unlink($path)) {
                $n++;
            }
        }
        if ($n) {
            $done[] = "$n debug captures deleted";
        }

        // 5) Database backups (2026-12-08_00-00-01.sql[.gz]).
        $gone = FileRetention::pruneDated($cfg['backups']['path'], '/^(?<date>\d{4}-\d{2}-\d{2})_[\d-]+\.sql(\.gz)?$/',
            $cfg['backups']['keep_days'], $cfg['backups']['keep_months']);
        if ($gone) {
            $done[] = count($gone) . ' old database backups deleted';
        }

        if ($done) {
            $summary = 'housekeeping:files — ' . implode('; ', $done);
            Log::info($summary);
            $this->info($summary);
        }

        return self::SUCCESS;
    }
}
