<?php

namespace App\Services\Payment\Reconcile\Sources;

use App\Models\Order;
use App\Services\Payment\Reconcile\PendingPayment;
use App\Services\Payment\Reconcile\ReconcileSource;
use App\Services\Payment\RentOrderSettler;
use App\Services\Payment\Status\PaymentStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Single rent payments (one invoice, one STK). Bundle months are RentBundleSource's. */
class RentOrderSource implements ReconcileSource
{
    public function key(): string
    {
        return 'rent';
    }

    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection
    {
        $q = Order::query()
            ->join('gateways', 'gateways.id', '=', 'orders.gateway_id')
            ->where('orders.payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->whereNotNull('orders.payment_id')
            ->whereBetween('orders.created_at', [$since, $until])
            ->orderBy('orders.created_at')
            ->limit($limit)
            ->select('orders.id', 'orders.payment_id', 'orders.invoice_id', 'orders.created_at', 'gateways.slug as gateway_slug');

        if (Schema::hasColumn('orders', 'bundle_id')) {
            $q->whereNull('orders.bundle_id');
        }

        return $q->get()->map(fn ($o) => new PendingPayment(
            $this->key(), (int) $o->id, (string) $o->gateway_slug, (string) $o->payment_id,
            Carbon::parse($o->created_at), 'Rent order #' . $o->id . ' (invoice #' . $o->invoice_id . ')'
        ));
    }

    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool
    {
        $order = Order::find($payment->id);
        $settler = app(RentOrderSettler::class);
        if (! $order || ! $settler->settle($order)) {
            return false;
        }
        $settler->announce($order);

        return true;
    }

    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool
    {
        // The invoice stays unpaid; only this attempt closes, so the tenant can pay again.
        return Order::where('id', $payment->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'updated_at' => now()]) === 1;
    }
}
