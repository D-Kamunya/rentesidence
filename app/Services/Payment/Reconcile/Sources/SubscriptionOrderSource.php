<?php

namespace App\Services\Payment\Reconcile\Sources;

use App\Models\SubscriptionOrder;
use App\Services\Payment\Reconcile\PendingPayment;
use App\Services\Payment\Reconcile\ReconcileSource;
use App\Services\Payment\Status\PaymentStatus;
use App\Services\Payment\SubscriptionOrderSettler;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Owner plan payments. Settled through SubscriptionOrderSettler (plan to the order's owner, once). */
class SubscriptionOrderSource implements ReconcileSource
{
    public function key(): string
    {
        return 'subscription';
    }

    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection
    {
        return SubscriptionOrder::query()
            ->join('gateways', 'gateways.id', '=', 'subscription_orders.gateway_id')
            ->where('subscription_orders.payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->whereNotNull('subscription_orders.payment_id')
            ->whereBetween('subscription_orders.created_at', [$since, $until])
            ->orderBy('subscription_orders.created_at')
            ->limit($limit)
            ->get(['subscription_orders.id', 'subscription_orders.user_id', 'subscription_orders.payment_id', 'subscription_orders.created_at', 'gateways.slug as gateway_slug'])
            ->map(fn ($o) => new PendingPayment(
                $this->key(), (int) $o->id, (string) $o->gateway_slug, (string) $o->payment_id,
                Carbon::parse($o->created_at), 'Subscription order #' . $o->id . ' (owner #' . $o->user_id . ')'
            ));
    }

    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool
    {
        $order = SubscriptionOrder::find($payment->id);

        return $order ? app(SubscriptionOrderSettler::class)->settle($order) : false;
    }

    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool
    {
        return SubscriptionOrder::where('id', $payment->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'updated_at' => now()]) === 1;
    }
}
