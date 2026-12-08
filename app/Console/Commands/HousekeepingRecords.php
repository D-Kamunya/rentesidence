<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes old operational history rows (daily). Retention agreed with the user 2026-12-08; see
 * config/housekeeping.php. Only the tables named below are ever touched — never money, tenancy or
 * legal records. Deletes in small batches by id so live tables never lock for long.
 */
class HousekeepingRecords extends Command
{
    protected $signature = 'housekeeping:records {--dry-run : count what would go, delete nothing}';

    protected $description = 'Delete old SMS/email history, notifications and resolved incidents';

    public function handle(): int
    {
        $c = config('housekeeping.records');

        $rules = [
            'SMS history' => ['sms_histories', fn ($q) => $q->where('created_at', '<', now()->subMonths($c['sms_history_months']))],
            'email history' => ['mail_histories', fn ($q) => $q->where('created_at', '<', now()->subMonths($c['mail_history_months']))],
            'read notifications' => ['notifications', fn ($q) => $q->where('is_seen', 1)
                ->where('created_at', '<', now()->subDays($c['notifications_read_days']))],
            'unread notifications' => ['notifications', fn ($q) => $q->where(fn ($w) => $w->where('is_seen', '!=', 1)->orWhereNull('is_seen'))
                ->where('created_at', '<', now()->subMonths($c['notifications_unread_months']))],
            'resolved incidents' => ['system_incidents', fn ($q) => $q->where('status', 'resolved')
                ->whereRaw('COALESCE(resolved_at, updated_at) < ?', [now()->subMonths($c['incidents_resolved_months'])])],
        ];

        $done = [];
        foreach ($rules as $label => [$table, $scope]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->option('dry-run')) {
                $n = $scope(DB::table($table))->count();
                $this->line(sprintf('%-22s %8d rows would be deleted', $label, $n));
                continue;
            }

            $n = 0;
            for ($i = 0; $i < $c['max_batches']; $i++) {
                $ids = $scope(DB::table($table))->orderBy('id')->limit($c['batch'])->pluck('id');
                if ($ids->isEmpty()) {
                    break;
                }
                $n += DB::table($table)->whereIn('id', $ids->all())->delete();
            }
            if ($n) {
                $done[] = "$n $label";
            }
        }

        if ($done) {
            $summary = 'housekeeping:records — deleted ' . implode(', ', $done);
            Log::info($summary);
            $this->info($summary);
        }

        return self::SUCCESS;
    }
}
