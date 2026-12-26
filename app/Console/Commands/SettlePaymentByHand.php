<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentBundle;
use App\Models\SystemIncident;
use App\Services\Payment\RentBundleService;
use App\Services\Payment\RentOrderSettler;
use App\Services\Payment\Status\MpesaStkStatusChecker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Resolve a rent payment that payments:reconcile gave up on (no answer from Safaricom in 24 hours), by
 * hand, after checking the M-Pesa statement. Money sweep, 2026-12-26.
 *
 *   php artisan payments:settle rent 752                          # report only: the order, Safaricom's answer now
 *   php artisan payments:settle rent 752 --receipt=QLX4ABC123     # report what settling would do
 *   php artisan payments:settle rent 752 --receipt=QLX4ABC123 --force   # settle it
 *   php artisan payments:settle rent 752 --failed --force         # no money arrived: close the attempt
 *   php artisan payments:settle bundle 12 --receipt=... --force   # a one-PIN bundle, every month in it
 *   php artisan payments:settle bundle 12 --refunded --force      # a bundle WAITING FOR REVIEW (M-Pesa reported a
 *                                                                 # different amount) once the tenant was refunded
 *
 * Settling goes through the SAME exactly-once path as an M-Pesa confirmation (RentOrderSettler /
 * RentBundleService): the invoice is marked paid and, for money in the platform's account, the owner's
 * wallet is credited once. Without --force nothing changes (cPanel's terminal can't answer prompts).
 *
 * SAFETY: only a still-pending attempt; a receipt code already on any payment is refused (one payment
 * can't settle two invoices); a bundle M-Pesa reported a different amount for is never settled here: a person
 * refunds the tenant, then closes it with --refunded (until then its months block cash: InvoicePaymentGuard).
 */
class SettlePaymentByHand extends Command
{
    protected $signature = 'payments:settle {kind : rent or bundle} {id : The order or bundle number from the alert}
        {--receipt= : The M-Pesa receipt code from the statement (to settle)}
        {--failed : No money arrived: close the attempt so the tenant can pay again}
        {--refunded : A bundle waiting for review whose money was refunded to the tenant: close it}
        {--force : Apply; without it the command only reports}';

    protected $description = 'Settle (or close) a rent payment the reconcile job gave up on, after checking the M-Pesa statement';

    public function handle(): int
    {
        $kind = strtolower((string) $this->argument('kind'));
        $id   = (int) $this->argument('id');
        if (! in_array($kind, ['rent', 'bundle'], true) || $id <= 0) {
            $this->error('Use: payments:settle rent <order id> | payments:settle bundle <bundle id>');

            return self::FAILURE;
        }

        $failed  = (bool) $this->option('failed');
        $receipt = strtoupper(trim((string) $this->option('receipt')));
        if ($this->option('refunded') && ($failed || $receipt !== '' || $kind !== 'bundle')) {
            $this->error('--refunded is only for a bundle waiting for review, on its own: payments:settle bundle <id> --refunded --force');

            return self::FAILURE;
        }
        if ($failed && $receipt !== '') {
            $this->error('Give either --receipt (money arrived) or --failed (it did not), not both.');

            return self::FAILURE;
        }
        if ($receipt !== '' && ! preg_match('/^[A-Z0-9]{10}$/', $receipt)) {
            $this->error("\"{$receipt}\" doesn't look like an M-Pesa receipt code (10 letters and digits).");

            return self::FAILURE;
        }

        return $kind === 'rent' ? $this->rent($id, $receipt, $failed) : $this->bundle($id, $receipt, $failed);
    }

    private function rent(int $id, string $receipt, bool $failed): int
    {
        $order = Order::find($id);
        if (! $order || ! $order->invoice_id) {
            $this->error("No rent order #{$id}.");

            return self::FAILURE;
        }
        if ($order->bundle_id) {
            $this->error("Order #{$id} is one month of bundle #{$order->bundle_id}: settle the bundle (payments:settle bundle {$order->bundle_id}).");

            return self::FAILURE;
        }

        $invoice  = Invoice::withTrashed()->find($order->invoice_id);
        $platform = $order->isPlatformRoutedRent();
        $this->line("Rent order #{$order->id}: invoice " . ($invoice->invoice_no ?? '#' . $order->invoice_id) . ($invoice && $invoice->trashed() ? ' (DELETED)' : '')
            . ', owner #' . ($invoice->owner_user_id ?? '?') . ', KES ' . number_format((float) $order->transaction_amount, 2)
            . ', ' . ($platform ? 'into the PLATFORM account (owner credited on settle)' : 'into the owner\'s own till')
            . ', started ' . $order->created_at . ', reference ' . ($order->payment_id ?: 'none') . '.');
        $this->safaricomSays($order->payment_id);

        if ((int) $order->payment_status !== ORDER_PAYMENT_STATUS_PENDING) {
            $this->warn('This attempt is no longer pending (' . ((int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID ? 'paid' : 'closed') . '): nothing to do.');

            return self::SUCCESS;
        }
        if (! $this->decided($receipt, $failed)) {
            return self::SUCCESS;
        }

        if ($failed) {
            if (! $this->option('force')) {
                $this->report(true, 'Closed: the invoice stays unpaid and the tenant can pay again.');

                return self::SUCCESS;
            }
            $closed = Order::where('id', $order->id)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'updated_at' => now()]) === 1;
            if ($closed) {
                $this->resolved('rent', $order->id, 'failed', 'closed by hand: no money arrived');
            }
            $this->report($closed, 'Closed: the invoice stays unpaid and the tenant can pay again.');

            return self::SUCCESS;
        }

        if ($clash = $this->receiptInUse($receipt)) {
            $this->error("Receipt {$receipt} is already on {$clash}: one payment can't settle two invoices.");

            return self::FAILURE;
        }
        if (! $this->option('force')) {
            $this->info("Would settle it with receipt {$receipt}" . ($platform ? ' and credit the owner\'s wallet once' : '') . '. Add --force to do it.');

            return self::SUCCESS;
        }

        $settler = app(RentOrderSettler::class);
        if ($settler->settle($order, null, $receipt)) {
            $settler->announce($order);
            $this->resolved('rent', $order->id, 'settled', "settled by hand, receipt {$receipt}");
            $this->info('Settled: invoice paid' . ($platform ? ', owner credited.' : '.'));
        } else {
            $this->resolved('rent', $order->id, 'settled', "received by hand, receipt {$receipt}, not applied (invoice already paid or deleted)");
            $this->warn('Recorded as received but NOT applied: the invoice was already paid another way or deleted. A critical incident says who refunds it.');
        }
        Log::info('payments:settle rent', ['order_id' => $order->id, 'receipt' => $receipt]);

        return self::SUCCESS;
    }

    private function bundle(int $id, string $receipt, bool $failed): int
    {
        $bundle = PaymentBundle::find($id);
        if (! $bundle) {
            $this->error("No bundle #{$id}.");

            return self::FAILURE;
        }
        $this->line("Bundle #{$bundle->id}: {$bundle->invoice_count} invoice(s), KES " . number_format((float) $bundle->total, 2)
            . ', owner #' . $bundle->owner_user_id . ', started ' . $bundle->created_at . ', reference ' . ($bundle->payment_id ?: 'none') . '.');
        $this->safaricomSays($bundle->payment_id);

        if ((int) $bundle->status === PaymentBundle::STATUS_REVIEW) {
            return $this->option('refunded') ? $this->closeRefundedReview($bundle) : $this->refuseReview($bundle);
        }
        if ($this->option('refunded')) {
            $this->error('This bundle is not waiting for review: --refunded does not apply. Use --receipt or --failed.');

            return self::FAILURE;
        }
        if ((int) $bundle->status !== PaymentBundle::STATUS_PENDING) {
            $this->warn('This bundle is no longer pending: nothing to do.');

            return self::SUCCESS;
        }
        if (! $this->decided($receipt, $failed)) {
            return self::SUCCESS;
        }

        $bundles = app(RentBundleService::class);
        if ($failed) {
            if (! $this->option('force')) {
                $this->report(true, 'Would close the bundle and its months.');

                return self::SUCCESS;
            }
            $bundles->cancel($bundle, null);
            $this->resolved('bundle', $bundle->id, 'failed', 'closed by hand: no money arrived');
            $this->info('Closed: the months stay unpaid and the tenant can pay again.');

            return self::SUCCESS;
        }

        if ($clash = $this->receiptInUse($receipt)) {
            $this->error("Receipt {$receipt} is already on {$clash}: one payment can't settle two invoices.");

            return self::FAILURE;
        }
        if (! $this->option('force')) {
            $this->info("Would settle every month in it with receipt {$receipt}. Add --force to do it.");

            return self::SUCCESS;
        }

        $result = $bundles->settleFromCallback($bundle, (string) ($bundle->payment_id ?: $receipt), $receipt, null);
        $settled = $result ? $result['settled']->count() : 0;
        if ($result && $settled > 0) {
            app(\App\Services\Payment\RentBundleNotifier::class)->paid($bundle->fresh(), $result['settled']);
        }
        $this->resolved('bundle', $bundle->id, 'settled', "settled by hand, receipt {$receipt}");
        $this->info("Settled {$settled} month(s)" . ($result && $result['surplus']->isNotEmpty() ? '; ' . $result['surplus']->count() . ' already paid another way (incident raised).' : '.'));
        Log::info('payments:settle bundle', ['bundle_id' => $bundle->id, 'receipt' => $receipt]);

        return self::SUCCESS;
    }

    private function refuseReview(PaymentBundle $bundle): int
    {
        $this->error('M-Pesa reported KES ' . number_format((float) $bundle->paid_amount, 2) . ' (code ' . ($bundle->mpesa_transaction_code ?: '?')
            . ') for this bundle, not its total of KES ' . number_format((float) $bundle->total, 2) . '. This command will not guess. Refund the tenant, then run: '
            . "payments:settle bundle {$bundle->id} --refunded --force (its months stay unpaid and can be paid again).");

        return self::FAILURE;
    }

    /** The tenant was refunded the money of a review bundle: close it and its months, so they can be paid again. */
    private function closeRefundedReview(PaymentBundle $bundle): int
    {
        if (! $this->option('force')) {
            $this->info('Would close this review bundle as refunded: its ' . $bundle->invoice_count . ' month(s) stay unpaid and can be paid again. Add --force to do it.');

            return self::SUCCESS;
        }
        $closed = DB::transaction(function () use ($bundle) {
            $n = PaymentBundle::where('id', $bundle->id)->where('status', PaymentBundle::STATUS_REVIEW)
                ->update(['status' => PaymentBundle::STATUS_CANCELLED, 'updated_at' => now()]);
            if ($n === 1) {
                Order::where('bundle_id', $bundle->id)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                    ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'updated_at' => now()]);
            }

            return $n === 1;
        });
        if (! $closed) {
            $this->warn('Nothing changed: it was no longer waiting for review.');

            return self::SUCCESS;
        }
        $this->resolved('bundle', $bundle->id, 'failed', 'review bundle closed by hand: money refunded to the tenant');
        $this->info('Closed: the months stay unpaid and the tenant can pay again (or the owner can record cash).');
        Log::info('payments:settle bundle refunded', ['bundle_id' => $bundle->id]);

        return self::SUCCESS;
    }

    /** Report-only until the admin says which way it went. */
    private function decided(string $receipt, bool $failed): bool
    {
        if ($receipt === '' && ! $failed) {
            $this->line('Check the M-Pesa statement for this reference, then run again with --receipt=<code> (money arrived) or --failed (it did not).');

            return false;
        }

        return true;
    }

    private function safaricomSays(?string $reference): void
    {
        if (! $reference) {
            return;
        }
        try {
            $status = app(MpesaStkStatusChecker::class)->check($reference);
            // Safaricom answers 500.001.1001 both for "still processing" and, for an old attempt, "does not exist".
            // The second is the usual answer by the time an admin is here: it says nothing about whether money moved.
            if (preg_match('/not\s*exist/i', (string) $status->description)) {
                $this->line("Safaricom no longer has this attempt on record ({$status->code}, \"{$status->description}\"): it keeps them only a short while. "
                    . 'That does not say whether the money moved: check the M-Pesa statement for the receipt.');

                return;
            }
            $this->line('Safaricom now says: ' . $status->state . ($status->code ? " ({$status->code})" : '') . ($status->description ? ', ' . $status->description : '') . '.');
            if ($status->isFailed()) {
                $this->warn('Safaricom reports this prompt FAILED. Only settle it if the statement shows the money for this invoice.');
            }
        } catch (\Throwable $e) {
            $this->line('Safaricom could not be asked right now: ' . $e->getMessage());
        }
    }

    /** Where a receipt code is already recorded, or null. */
    private function receiptInUse(string $receipt): ?string
    {
        foreach (['orders' => 'rent order', 'payment_bundles' => 'bundle', 'product_orders' => 'shop order', 'subscription_orders' => 'subscription order'] as $table => $label) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'mpesa_transaction_code')) {
                $hit = DB::table($table)->where('mpesa_transaction_code', $receipt)->value('id');
                if ($hit) {
                    return "{$label} #{$hit}";
                }
            }
        }

        return null;
    }

    private function report(bool $changed, string $what): void
    {
        if (! $this->option('force')) {
            $this->info(preg_replace('/^Closed:/', 'Would close it:', $what) . ' Add --force to do it.');

            return;
        }
        $changed ? $this->info($what) : $this->warn('Nothing changed: it was no longer pending.');
    }

    /** Close the reconcile record and its alert, so System Health shows it handled. */
    private function resolved(string $source, int $id, string $outcome, string $note): void
    {
        if (Schema::hasTable('payment_reconciliations')) {
            DB::table('payment_reconciliations')->where('source', $source)->where('source_id', $id)
                ->update(['outcome' => $outcome, 'resolved_at' => now(), 'last_description' => mb_substr($note, 0, 255), 'updated_at' => now()]);
        }
        if (Schema::hasTable('system_incidents')) {
            // The give-up alert, and for a bundle the amount-mismatch / surplus alert raised by RentBundleService.
            SystemIncident::whereIn('dedup_key', array_merge([SystemIncident::TYPE_PAYMENT_UNCONFIRMED . ':' . $source . ':' . $id],
                    $source === 'bundle' ? [SystemIncident::TYPE_CALLBACK_EXCEPTION . ':bundle:' . $id] : []))
                ->where('status', '!=', SystemIncident::STATUS_RESOLVED)
                ->get()
                ->each(fn (SystemIncident $i) => $i->forceFill([
                    'status' => SystemIncident::STATUS_RESOLVED, 'resolved_at' => now(),
                    'message' => trim(($i->message ?? '') . ' Resolved with payments:settle: ' . $note . '.'),
                ])->save());
        }
    }
}
