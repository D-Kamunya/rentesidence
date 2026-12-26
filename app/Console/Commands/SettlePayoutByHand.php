<?php

namespace App\Console\Commands;

use App\Services\Payment\B2CPayoutReconciler;
use Illuminate\Console\Command;

/**
 * Decide an M-Pesa B2C payout that M-Pesa never answered definitely (a queue timeout, or a send whose
 * answer was lost), by hand, after checking the M-Pesa statement for its reference. Money sweep round 2,
 * 2026-12-26. The incident that asks for this names the exact command.
 *
 *   php artisan payouts:settle refund 128                               # report only
 *   php artisan payouts:settle owner-withdrawal 14 --paid=QLX4ABC123 --force   # it went out
 *   php artisan payouts:settle affiliate-withdrawal 9 --failed --force         # it did not
 *   kinds: owner-withdrawal | affiliate-withdrawal | refund | referral
 *
 * Goes through the SAME path as M-Pesa's result callback (B2CPayoutReconciler::resolve): --paid marks it
 * paid (a refund closes the order, reverses a released sale, tells the buyer); --failed returns an owner's
 * balance, frees an affiliate's reserved balance or a referral reward, or lets a refund be retried. Only a
 * payout still in progress can be decided. Without --force nothing changes (cPanel can't answer prompts).
 */
class SettlePayoutByHand extends Command
{
    protected $signature = 'payouts:settle {kind : owner-withdrawal, affiliate-withdrawal, refund or referral} {id : The number from the alert}
        {--paid= : The M-Pesa receipt code from the statement: the money went out}
        {--failed : The statement shows it never went out}
        {--force : Apply; without it the command only reports}';

    protected $description = 'Decide an M-Pesa payout that was never confirmed, after checking the M-Pesa statement';

    public function handle(B2CPayoutReconciler $reconciler): int
    {
        $kind  = strtolower((string) $this->argument('kind'));
        $class = B2CPayoutReconciler::KINDS[$kind] ?? null;
        if (! $class) {
            $this->error('Kind must be one of: ' . implode(', ', array_keys(B2CPayoutReconciler::KINDS)));

            return self::FAILURE;
        }

        $receipt = strtoupper(trim((string) $this->option('paid')));
        $failed  = (bool) $this->option('failed');
        if ($failed && $receipt !== '') {
            $this->error('Give either --paid=RECEIPT (it went out) or --failed (it did not), not both.');

            return self::FAILURE;
        }
        if ($receipt !== '' && ! preg_match('/^[A-Z0-9]{10}$/', $receipt)) {
            $this->error("\"{$receipt}\" doesn't look like an M-Pesa receipt code (10 letters and digits).");

            return self::FAILURE;
        }

        $payout = $class::find((int) $this->argument('id'));
        if (! $payout) {
            $this->error("No {$kind} #{$this->argument('id')}.");

            return self::FAILURE;
        }

        $amount = $payout instanceof \App\Models\ProductOrder ? (float) ($payout->refund_amount ?: $payout->transaction_amount) : (float) $payout->amount;
        $this->line(sprintf('%s #%d · KES %s · reference %s · %s', $kind, $payout->getKey(), number_format($amount, 2),
            $reconciler->reference($payout) ?: '(none)', $reconciler->inFlight($payout) ? 'IN PROGRESS (waiting for M-Pesa)' : 'not in progress'));

        if (! $reconciler->inFlight($payout)) {
            $this->warn('Only a payout still in progress can be decided here; this one already has an outcome.');

            return self::FAILURE;
        }
        if ($receipt === '' && ! $failed) {
            $this->line('Find the reference on the M-Pesa statement, then run with --paid=RECEIPT --force or --failed --force.');

            return self::SUCCESS;
        }

        $what = $receipt !== '' ? "mark it PAID (receipt {$receipt})" : 'mark it NOT PAID (the money stays / returns to the balance, or the refund can be retried)';
        if (! $this->option('force')) {
            $this->line("Would {$what}. Add --force to apply.");

            return self::SUCCESS;
        }

        $reconciler->resolve($payout, $receipt !== '', $receipt ?: null, $receipt !== '' ? 'Settled by hand from the M-Pesa statement' : 'Not on the M-Pesa statement (settled by hand)', 'manual');
        $payout->refresh();
        if ($reconciler->inFlight($payout)) {
            $this->error('Nothing changed: it may have been decided at the same moment. Run again without --force to see its state.');

            return self::FAILURE;
        }
        \Illuminate\Support\Facades\Log::info('payouts:settle applied', ['kind' => $kind, 'id' => $payout->getKey(), 'paid' => $receipt !== '', 'receipt' => $receipt ?: null]);
        $this->info('Done: ' . $what . '.');

        return self::SUCCESS;
    }
}
