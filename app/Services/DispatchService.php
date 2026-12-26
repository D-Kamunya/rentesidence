<?php

namespace App\Services;

use App\Jobs\SendOrderStatusNotificationJob;
use App\Models\ProductOrder;
use Illuminate\Support\Facades\Log;

/**
 * Marketplace fulfilment transitions (dispatch). A paid order goes NONE → DISPATCHED → DELIVERED;
 * delivery completes the order. Handled by the on-site caretaker (maintainer) or the owner.
 * Idempotent transitions + a tenant notification on each step. Never changes payment_status.
 */
class DispatchService
{
    /**
     * The caretaker's dispatch queue: paid, still-open orders not yet delivered, bought by tenants on the
     * properties this caretaker looks after. One query for the Dispatch page and its menu badge. Empty when
     * the owner organises dispatch themselves.
     */
    public function caretakerQueue(\App\Models\User $caretaker): \Illuminate\Database\Eloquent\Builder
    {
        $enabled = (bool) \App\Models\Owner::where('user_id', $caretaker->owner_user_id)->value('caretaker_dispatch_enabled');
        $tenantUserIds = \App\Models\Tenant::whereIn('property_id', \App\Models\Property::where('maintainer_id', $caretaker->id)->pluck('id'))
            ->pluck('user_id')->unique();

        return self::soldByCaretakersOwner(ProductOrder::query(), $caretaker)
            ->when(! $enabled, fn ($q) => $q->whereRaw('1 = 0'))
            ->whereIn('user_id', $tenantUserIds)
            ->where('payment_status', PRODUCT_ORDER_STATUS_PAID)
            ->where('fulfilment_status', '<', FULFILMENT_DELIVERED)
            ->where('order_status', ORDER_STATUS_PENDING); // not owner-completed, not cancelled
    }

    /**
     * Only orders from the caretaker's OWN owner's shop (money sweep round 5, 2026-12-27). The queue picks
     * orders by "the buyer was ever a tenant on my property": a tenant who later rents elsewhere (or moves
     * to another of the owner's buildings) keeps the old tenancy row, so another shop's orders would show
     * up here and could be marked delivered (which starts that seller's payout clock). products.owner_user_id
     * holds the OWNERS-table id (see Owner\ProductOrderController::markComplete).
     */
    public static function soldByCaretakersOwner(\Illuminate\Database\Eloquent\Builder $query, \App\Models\User $caretaker): \Illuminate\Database\Eloquent\Builder
    {
        $sellerOwnerId = (int) \App\Models\Owner::where('user_id', (int) $caretaker->owner_user_id)->value('id');

        return $query->whereHas('orderItems.product', fn ($q) => $q->where('owner_user_id', $sellerOwnerId ?: -1));
    }

    public function markDispatched(ProductOrder $order, ?int $byUserId = null): array
    {
        if ((int) $order->payment_status !== PRODUCT_ORDER_STATUS_PAID) {
            // Paid, then cancelled or a refund asked for: say so, it is not an unpaid order.
            return ['ok' => false, 'message' => (int) $order->payment_status === PRODUCT_ORDER_STATUS_REFUND_PENDING
                ? __('This order was cancelled and its refund is being handled, so don\'t dispatch it.')
                : __('Only a paid order can be dispatched.')];
        }
        if ((int) $order->fulfilment_status >= FULFILMENT_DISPATCHED) {
            return ['ok' => false, 'message' => __('This order is already dispatched.')];
        }

        // Checked and written in one step: the owner may have cancelled it (refund queued) since the
        // caretaker's page loaded, and a stale order must not be marked on its way.
        $moved = ProductOrder::whereKey($order->id)
            ->where('payment_status', PRODUCT_ORDER_STATUS_PAID)
            ->where('order_status', ORDER_STATUS_PENDING)
            ->where('fulfilment_status', '<', FULFILMENT_DISPATCHED)
            ->update(['fulfilment_status' => FULFILMENT_DISPATCHED, 'dispatched_at' => now(), 'dispatched_by' => $byUserId, 'updated_at' => now()]) === 1;
        $order->refresh();
        if (! $moved) {
            return ['ok' => false, 'message' => __('This order changed in the meantime (it may have been cancelled). Refresh the page.')];
        }

        $this->notifyTenant(
            $order,
            __('Your order #:id is on the way', ['id' => $order->order_id]),
            __('Order dispatched'),
            __('Your order #:id has been dispatched and is on its way to you.', ['id' => $order->order_id]),
            __('Order #:id is on the way.', ['id' => $order->order_id])
        );

        return ['ok' => true, 'message' => __('Order marked as dispatched.')];
    }

    public function markDelivered(ProductOrder $order, ?int $byUserId = null): array
    {
        if ((int) $order->fulfilment_status < FULFILMENT_DISPATCHED) {
            return ['ok' => false, 'message' => __('Dispatch the order before marking it delivered.')];
        }
        if ((int) $order->fulfilment_status >= FULFILMENT_DELIVERED) {
            return ['ok' => false, 'message' => __('This order is already delivered.')];
        }
        if ((int) $order->payment_status !== PRODUCT_ORDER_STATUS_PAID) {
            return ['ok' => false, 'message' => __('Only a paid order can be marked delivered. If a refund was requested, wait for it to be decided.')];
        }

        // Checked and written in one step (delivery completes the order): an order the owner cancelled, or
        // whose buyer asked for a refund, since the page loaded used to be completed over the top of it.
        $moved = ProductOrder::whereKey($order->id)
            ->where('payment_status', PRODUCT_ORDER_STATUS_PAID)
            ->where('order_status', ORDER_STATUS_PENDING)
            ->where('fulfilment_status', FULFILMENT_DISPATCHED)
            ->update([
                'fulfilment_status' => FULFILMENT_DELIVERED,
                'delivered_at'      => now(),
                'dispatched_by'     => $order->dispatched_by ?: $byUserId,
                'order_status'      => ORDER_STATUS_COMPLETED,
                'updated_at'        => now(),
            ]) === 1;
        $order->refresh();
        if (! $moved) {
            return ['ok' => false, 'message' => __('This order changed in the meantime (it may have been cancelled or a refund asked for). Refresh the page.')];
        }

        // Escrow: delivery STARTS the return window (delivered_at above); it does NOT release yet.
        // The owner is paid out when the buyer confirms receipt (fast-path) or the window closes
        // (auto-release), so held funds cover an in-window refund with no clawback.

        $this->notifyTenant(
            $order,
            __('Order #:id delivered — please confirm receipt', ['id' => $order->order_id]),
            __('Order delivered'),
            __('Your order #:id has been delivered. Once you have it in good order, open the :app app and tap "Confirm receipt" so the seller can be paid. Thank you!', ['id' => $order->order_id, 'app' => getOption('app_name') ?: 'Centresidence']),
            __('Order #:id delivered — open the app and tap Confirm receipt to close it out.', ['id' => $order->order_id])
        );

        return ['ok' => true, 'message' => __('Order marked as delivered.')];
    }

    private function notifyTenant(ProductOrder $order, string $subject, string $title, string $message, string $body): void
    {
        try {
            $emailData        = (object) ['subject' => $subject, 'title' => $title, 'message' => $message];
            $notificationData = (object) ['title' => $title, 'body' => $body, 'url' => route('tenant.order.index')];
            SendOrderStatusNotificationJob::dispatch($order, $emailData, $notificationData);
        } catch (\Throwable $e) {
            Log::error('Dispatch notification failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
