<?php

namespace App\Console\Commands;

use App\Services\Tax\MriReportService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** 1st of the month: prepare + send last month's rental income (MRI) report to owners who have it on. */
class MriPrepare extends Command
{
    protected $signature = 'mri:prepare {--month= : YYYY-MM to prepare (default: last month)} {--owner= : Only this owner user id}';

    protected $description = 'Prepare and send the monthly rental income (MRI) report to owners with residential units';

    public function handle(MriReportService $mri): int
    {
        $period = $this->option('month')
            ? Carbon::createFromFormat('Y-m', $this->option('month'))->startOfMonth()
            : now()->subMonthNoOverflow()->startOfMonth();

        $owners = $this->option('owner') ? collect([(int) $this->option('owner')]) : $mri->autoOwners();
        $sent = 0;
        foreach ($owners as $ownerId) {
            // Paused accounts (plan not renewed, grace over) get no automatic work.
            if (! $this->option('owner') && app(\App\Services\OwnerStandingService::class)->isPaused((int) $ownerId)) {
                continue;
            }
            try {
                $r = $mri->prepareAndNotify((int) $ownerId, $period);
                $sent += ($r && $r->notified_at && $r->notified_at->isToday()) ? 1 : 0;
            } catch (\Throwable $e) {
                $this->error("Owner {$ownerId}: " . $e->getMessage());
            }
        }
        $this->info("MRI {$period->format('Y-m')}: {$owners->count()} owner(s) prepared, {$sent} notified.");
        return self::SUCCESS;
    }
}
