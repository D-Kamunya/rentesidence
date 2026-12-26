<?php

namespace App\Console\Commands;

use App\Models\ProductOrder;
use App\Services\CommissionService;
use Illuminate\Console\Command;

/**
 * Escrow auto-confirm: a DELIVERED order whose return window has closed is paid out to the owner, as if
 * the buyer had confirmed receipt. A held order with a refund in play is skipped (the refund path owns
 * it). Idempotent: releaseSettlement won't double-credit.
 *
 * An order paid but never delivered is NEVER paid out automatically (user decision 2026-12-26): that
 * would pay the seller for goods the buyer may never have received. After the grace days the owner is
 * reminded once and the admin is alerted; the buyer can still cancel for a refund.
 */
class AutoReleaseMarketplaceSettlements extends Command
{
    protected $signature = 'marketplace:auto-release-settlements';

    protected $description = 'Release held marketplace proceeds to owners after the acceptance window.';

    public function handle(CommissionService $commissions): int
    {
        $windowDays = (int) getOption('marketplace_return_window_days', 2);
        $graceDays  = (int) getOption('marketplace_auto_release_days', 7);

        // (1) DELIVERED orders whose return window has closed → pay the owner (refunds can no
        //     longer be requested, so there's nothing left to claw back).
        $delivered = ProductOrder::where('settlement_status', SETTLEMENT_STATUS_HELD)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PAID)
            ->where('order_status', ORDER_STATUS_COMPLETED)
            ->whereNull('refund_status')
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<=', now()->subDays(max(1, $windowDays)))
            ->limit(500)
            ->get();

        $released = 0;
        foreach ($delivered as $order) {
            try {
                $order->loadMissing('orderItems.product');
                $commissions->releaseSettlement($order);
                $released++;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Auto-release failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }

        // (2) Paid, never delivered, past the grace days: remind, never pay out.
        $overdue = ProductOrder::where('settlement_status', SETTLEMENT_STATUS_HELD)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PAID)
            ->where('order_status', ORDER_STATUS_PENDING)
            ->whereNull('refund_status')
            ->where('updated_at', '<=', now()->subDays(max(1, $graceDays)))
            ->limit(500)
            ->get();
        $reminded = 0;
        foreach ($overdue as $order) {
            $reminded += $this->remindUndelivered($order, $graceDays) ? 1 : 0;
        }

        $this->info("Auto-released {$released} delivered order(s) past the {$windowDays}-day return window; reminded {$reminded} owner(s) of paid orders undelivered after {$graceDays} days (never paid out automatically).");
        return self::SUCCESS;
    }

    /**
     * Remind the owner, once per order, that a paid order is still not delivered, and alert the admin. The
     * owner's bell is the "once" marker (same title + order link). Never throws.
     */
    private function remindUndelivered(ProductOrder $order, int $graceDays): bool
    {
        try {
            $order->loadMissing('orderItems.product');
            $ownerUserId = (int) \App\Models\Owner::whereKey($order->orderItems->first()?->product?->owner_user_id)->value('user_id');
            if (! $ownerUserId) {
                return false;
            }

            $title = __('Paid order not delivered yet');
            $url   = route('owner.order.index') . '#order-' . $order->id;
            if (\App\Models\Notification::where('user_id', $ownerUserId)->where('title', $title)->where('url', $url)->exists()) {
                return false; // already reminded
            }

            $systemSender = \App\Models\User::where('role', USER_ROLE_ADMIN)->min('id');
            addNotification(
                $title,
                __('Order #:id was paid more than :days days ago and is not marked delivered. Deliver it and mark it delivered so you can be paid, or cancel it so the buyer is refunded.', ['id' => $order->order_id, 'days' => $graceDays]),
                $url,
                null,
                $ownerUserId,
                $systemSender ? (int) $systemSender : null
            );

            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_SHOP_ORDER,
                \App\Models\SystemIncident::SEVERITY_WARNING,
                'Paid shop order not delivered',
                'Product order #' . $order->id . ' (' . $order->order_id . ') was paid more than ' . $graceDays . ' days ago and is still not delivered. '
                    . 'Its money stays held (never paid out automatically). The owner has been reminded; follow up, or refund the buyer.',
                ['product_order_id' => $order->id],
                'marketplace-undelivered:' . $order->id
            );

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Undelivered-order reminder failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
