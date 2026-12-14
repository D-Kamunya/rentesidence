<?php

namespace App\Console\Commands;

use App\Services\Subscription\PlanChangeService;
use Illuminate\Console\Command;

/** Apply switches to Free/Transaction that owners scheduled for when their paid period ends. Hourly. */
class ApplyScheduledPlanChanges extends Command
{
    protected $signature = 'plans:apply-scheduled';
    protected $description = 'Apply plan switches owners scheduled for the end of their paid period';

    public function handle(PlanChangeService $planChanges): int
    {
        $out = $planChanges->applyDue();
        if ($out['applied'] || $out['dropped']) {
            $this->line(now()->toDateTimeString() . " applied={$out['applied']} dropped={$out['dropped']}");
        }

        return self::SUCCESS;
    }
}
