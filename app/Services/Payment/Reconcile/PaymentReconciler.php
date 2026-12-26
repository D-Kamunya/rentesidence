<?php

namespace App\Services\Payment\Reconcile;

use App\Models\SystemIncident;
use App\Services\Payment\Status\PaymentStatus;
use App\Services\Payment\Status\PaymentStatusChecker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The cure for lost callbacks. Every few minutes: for each kind of payment (ReconcileSource), take
 * what is still pending after `after_minutes`, ask its provider (PaymentStatusChecker), and
 *  - paid    → settle through the source's exactly-once settler (a late callback then changes nothing);
 *  - failed  → close that attempt (no money moved; the customer can pay again);
 *  - pending / unknown → ask again later, backing off; after `give_up_hours`, raise ONE admin alert
 *    and stop, so a payment can never sit unseen.
 *
 * Whether or not anyone has the payment page open. Nothing here trusts a browser.
 */
class PaymentReconciler
{
    /** @var array<int, ReconcileSource> */
    private array $sources;

    /** @var array<int, PaymentStatusChecker> */
    private array $checkers;

    /** Checkers whose provider blocked us this run (firewall): not asked again until the next run. */
    private array $blocked = [];

    public function __construct(?array $sources = null, ?array $checkers = null)
    {
        $this->sources  = array_map(fn ($c) => is_string($c) ? app($c) : $c, $sources ?? config('payments.reconcile.sources', []));
        $this->checkers = array_map(fn ($c) => is_string($c) ? app($c) : $c, $checkers ?? config('payments.status_checkers', []));
    }

    /**
     * @return array<string, array<string, int>> counts per source: settled, already, failed, waiting (asked,
     *         still open), gave_up, skipped (no provider to ask), deferred (not asked this run: backing off / alerted)
     */
    public function run(bool $dryRun = false): array
    {
        if (! Schema::hasTable('payment_reconciliations')) {
            Log::warning('payments:reconcile — payment_reconciliations table missing; run migrations.');

            return [];
        }

        $after  = max(1, (int) config('payments.reconcile.after_minutes', 5));
        $giveUp = max(1, (int) config('payments.reconcile.give_up_hours', 24));
        $batch  = max(1, (int) config('payments.reconcile.batch', 40));

        $until = now()->subMinutes($after);
        // Look a little past the give-up line so a payment that crosses it is seen once more and alerted.
        $since = now()->subHours($giveUp)->subHours(2);

        $this->blocked = [];
        $report = [];
        foreach ($this->sources as $source) {
            $counts = ['settled' => 0, 'already' => 0, 'failed' => 0, 'waiting' => 0, 'gave_up' => 0, 'skipped' => 0, 'deferred' => 0];

            foreach ($source->pending($since, $until, $batch) as $payment) {
                $counts[$this->reconcileOne($source, $payment, $giveUp, $dryRun)]++;
            }
            $report[$source->key()] = $counts;
        }

        return $report;
    }

    private function reconcileOne(ReconcileSource $source, PendingPayment $payment, int $giveUpHours, bool $dryRun): string
    {
        $checker = $this->checkerFor($payment);
        if (! $checker) {
            return 'skipped'; // no provider we can ask (e.g. a manual code): left to the owner/admin as before
        }

        $row = DB::table('payment_reconciliations')
            ->where('source', $source->key())->where('source_id', $payment->id)->first();

        if ($row && $row->outcome === 'gave_up') {
            return 'deferred'; // alerted already; an admin owns it now
        }
        if ($row && ! $this->dueAgain($row)) {
            return 'deferred'; // backing off; not asked this run
        }

        if (isset($this->blocked[get_class($checker)])) {
            return 'deferred'; // the provider's firewall blocked us earlier this run: don't make it worse
        }

        $status = $checker->check($payment->reference);
        if ($status->isBlocked()) {
            $this->blocked[get_class($checker)] = true;
            Log::warning('payments:reconcile — provider firewall blocked a status query; pausing it for this run', ['checker' => class_basename($checker)]);
        }
        if ($dryRun) {
            return $status->isPaid() ? 'settled' : ($status->isFailed() ? 'failed' : 'waiting');
        }

        $outcome = null;
        $result  = 'waiting';
        try {
            if ($status->isPaid()) {
                $outcome = $source->settlePaid($payment, $status) ? 'settled' : 'already';
                $result  = $outcome;
            } elseif ($status->isFailed()) {
                $source->markFailed($payment, $status);
                $outcome = 'failed';
                $result  = 'failed';
            }
        } catch (\Throwable $e) {
            // Settling threw: nothing claimed is half-done (settlers roll back their claim). Keep
            // asking; it alerts like any other stuck payment if it never succeeds.
            Log::error('payments:reconcile — settling failed', ['source' => $source->key(), 'id' => $payment->id, 'error' => $e->getMessage()]);
            $outcome = null;
            $result  = 'waiting';
        }

        $alert = false;
        if ($outcome === null && $payment->startedAt->lte(now()->subHours($giveUpHours))) {
            $outcome = 'gave_up';
            $result  = 'gave_up';
            $alert   = true;
        }

        $this->record($source, $payment, $status, $row, $outcome, $alert);
        if ($alert) {
            $this->alert($source, $payment, $status);
        }

        return $result;
    }

    private function checkerFor(PendingPayment $payment): ?PaymentStatusChecker
    {
        foreach ($this->checkers as $checker) {
            if ($checker->supports($payment->gateway, $payment->reference)) {
                return $checker;
            }
        }

        return null;
    }

    /**
     * Back off: after the n-th open answer wait ~5 × n minutes (one run, two runs, …), at most an
     * hour. One minute of slack so scheduler drift doesn't skip a whole run.
     */
    private function dueAgain(object $row): bool
    {
        if (! $row->last_checked_at) {
            return true;
        }
        $wait = min(60, 5 * max(1, (int) $row->attempts)) - 1;

        return \Carbon\Carbon::parse($row->last_checked_at)->lte(now()->subMinutes($wait));
    }

    private function record(ReconcileSource $source, PendingPayment $payment, PaymentStatus $status, ?object $row, ?string $outcome, bool $alerted): void
    {
        $values = [
            'gateway'          => $payment->gateway,
            'reference'        => mb_substr($payment->reference, 0, 120),
            'attempts'         => (int) ($row->attempts ?? 0) + 1,
            'last_state'       => $status->state,
            'last_code'        => $status->code !== null ? mb_substr($status->code, 0, 40) : null,
            'last_description' => $status->description !== null ? mb_substr($status->description, 0, 255) : null,
            'last_checked_at'  => now(),
            'outcome'          => $outcome,
            'resolved_at'      => $outcome !== null ? now() : null,
            'updated_at'       => now(),
        ];
        if ($alerted) {
            $values['alerted_at'] = now();
        }

        if ($row) {
            DB::table('payment_reconciliations')->where('id', $row->id)->update($values);
        } else {
            DB::table('payment_reconciliations')->insert($values + [
                'source' => $source->key(), 'source_id' => $payment->id, 'created_at' => now(),
            ]);
        }
    }

    private function alert(ReconcileSource $source, PendingPayment $payment, PaymentStatus $status): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                SystemIncident::TYPE_PAYMENT_UNCONFIRMED,
                SystemIncident::SEVERITY_CRITICAL,
                'Payment still unconfirmed: ' . $payment->label,
                'Started ' . $payment->startedAt->toDateTimeString() . ' via ' . $payment->gateway
                    . '. The provider never confirmed it paid or failed (last answer: ' . $status->state
                    . ($status->code ? ' ' . $status->code : '') . ($status->description ? ', ' . $status->description : '')
                    . '). Check the provider statement for reference ' . $payment->reference . '. '
                    . (in_array($source->key(), ['rent', 'bundle'], true)
                        // Settled through the same path as a confirmation, so the owner is credited once.
                        ? 'If the money arrived: php artisan payments:settle ' . $source->key() . ' ' . $payment->id
                            . ' --receipt=<M-Pesa code> (it reports first; add --force to settle). If it did not: php artisan payments:settle '
                            . $source->key() . ' ' . $payment->id . ' --failed --force. Until then the owner cannot record cash on this invoice.'
                        : 'If the money arrived, mark it paid by hand.'),
                ['source' => $source->key(), 'source_id' => $payment->id, 'reference' => $payment->reference],
                SystemIncident::TYPE_PAYMENT_UNCONFIRMED . ':' . $source->key() . ':' . $payment->id
            );
        } catch (\Throwable $e) {
            Log::error('payments:reconcile — alert failed', ['source' => $source->key(), 'id' => $payment->id, 'error' => $e->getMessage()]);
        }
    }
}
