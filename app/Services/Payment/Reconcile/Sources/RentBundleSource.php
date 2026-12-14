<?php

namespace App\Services\Payment\Reconcile\Sources;

use App\Models\PaymentBundle;
use App\Services\Payment\Reconcile\PendingPayment;
use App\Services\Payment\Reconcile\ReconcileSource;
use App\Services\Payment\RentBundleNotifier;
use App\Services\Payment\RentBundleService;
use App\Services\Payment\Status\PaymentStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * One-PIN bundles (several months, one STK). Settled through RentBundleService::settleFromCallback,
 * exactly as the callback does (bundle claimed once; every month through RentOrderSettler).
 *
 * The status query doesn't report the amount paid, so the bundle is settled at the total we pushed:
 * the payer can only approve the amount on the prompt, which is the bundle total.
 */
class RentBundleSource implements ReconcileSource
{
    public function key(): string
    {
        return 'bundle';
    }

    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection
    {
        if (! Schema::hasTable('payment_bundles')) {
            return collect();
        }

        return PaymentBundle::query()
            ->where('status', PaymentBundle::STATUS_PENDING)
            ->whereNotNull('payment_id')
            ->whereBetween('created_at', [$since, $until])
            ->orderBy('created_at')
            ->limit($limit)
            ->get(['id', 'payment_id', 'invoice_count', 'created_at'])
            ->map(fn ($b) => new PendingPayment(
                $this->key(), (int) $b->id, 'mpesa', (string) $b->payment_id,
                Carbon::parse($b->created_at), 'Rent bundle #' . $b->id . ' (' . (int) $b->invoice_count . ' invoices)'
            ));
    }

    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool
    {
        $bundle = PaymentBundle::find($payment->id);
        if (! $bundle) {
            return false;
        }

        $result = app(RentBundleService::class)->settleFromCallback($bundle, $payment->reference, null, null);
        if (! $result || $result['settled']->isEmpty()) {
            return false;
        }

        $bundle->refresh();
        $months = $result['settled']->map(fn ($o) => optional(\App\Models\Invoice::find($o->invoice_id))->month)->filter()->implode(', ');
        try {
            addNotification(
                __('Rent payment successful'),
                trans_choice('{1} 1 invoice paid: :months|[2,*] :count invoices paid in one go: :months', $result['settled']->count(), ['count' => $result['settled']->count(), 'months' => $months]),
                route('tenant.invoice.index'),
                null,
                $bundle->user_id,
                $bundle->owner_user_id
            );
            app(RentBundleNotifier::class)->paid($bundle, $result['settled']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Bundle payment notice failed', ['bundle_id' => $bundle->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool
    {
        $bundle = PaymentBundle::find($payment->id);

        return $bundle ? app(RentBundleService::class)->cancel($bundle, $payment->reference) : false;
    }
}
