<?php

namespace App\Console\Commands;

use App\Services\Payment\Reconcile\PaymentReconciler;
use Illuminate\Console\Command;

/**
 * Settle payments whose provider callback never arrived (see PaymentReconciler). Scheduled every
 * five minutes. --dry-run asks the providers and reports, changing nothing.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile {--dry-run : ask the providers and report, change nothing}';
    protected $description = 'Ask payment providers about payments still pending and settle or close them';

    public function handle(PaymentReconciler $reconciler): int
    {
        $dry    = (bool) $this->option('dry-run');
        $report = $reconciler->run($dry);

        $rows = [];
        foreach ($report as $source => $c) {
            // Only sources where something was looked at: the scheduler log must not grow on quiet runs
            // (V1 died of a ~100 GB log).
            if (array_sum($c) - $c['deferred'] - $c['skipped'] > 0) {
                $rows[] = [$source, $c['settled'], $c['already'], $c['failed'], $c['waiting'], $c['gave_up'], $c['skipped']];
            }
        }
        if ($rows) {
            $this->line(now()->toDateTimeString());
            $this->table(['source', 'settled', 'already', 'failed', 'waiting', 'gave up', 'skipped'], $rows);
        }
        if ($dry) {
            $this->comment('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }
}
