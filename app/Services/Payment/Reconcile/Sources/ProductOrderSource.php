<?php

namespace App\Services\Payment\Reconcile\Sources;

use App\Models\ProductOrder;
use App\Services\Payment\ProductOrderSettler;
use App\Services\Payment\Reconcile\PendingPayment;
use App\Services\Payment\Reconcile\ReconcileSource;
use App\Services\Payment\Status\PaymentStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Marketplace orders. Settled through ProductOrderSettler (escrow hold + seller alert + buyer notice). */
class ProductOrderSource implements ReconcileSource
{
    public function key(): string
    {
        return 'product';
    }

    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection
    {
        return ProductOrder::query()
            ->join('gateways', 'gateways.id', '=', 'product_orders.gateway_id')
            ->where('product_orders.payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->whereNotNull('product_orders.payment_id')
            ->whereBetween('product_orders.created_at', [$since, $until])
            ->orderBy('product_orders.created_at')
            ->limit($limit)
            ->get(['product_orders.id', 'product_orders.order_id', 'product_orders.payment_id', 'product_orders.created_at', 'gateways.slug as gateway_slug'])
            ->map(fn ($o) => new PendingPayment(
                $this->key(), (int) $o->id, (string) $o->gateway_slug, (string) $o->payment_id,
                Carbon::parse($o->created_at), 'Marketplace order #' . $o->id . ($o->order_id ? ' (' . $o->order_id . ')' : '')
            ));
    }

    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool
    {
        $order = ProductOrder::find($payment->id);

        return $order ? app(ProductOrderSettler::class)->settle($order) : false;
    }

    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool
    {
        return ProductOrder::where('id', $payment->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'updated_at' => now()]) === 1;
    }
}
