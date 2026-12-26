<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductOrder;
use App\Services\CommissionService;

/**
 * Admin green-light for marketplace refunds. Marketplace money is held by the platform, so the
 * B2C payout back to the buyer is gated behind an admin approval here (security). The actual
 * money movement + ledger reversal happen in CommissionService (async, M-Pesa-confirmed).
 */
class MarketplaceRefundController extends Controller
{
    public function index()
    {
        $refunds = ProductOrder::with(['user', 'orderItems.product'])
            ->whereIn('refund_status', [REFUND_STATUS_REQUESTED, REFUND_STATUS_PROCESSING, REFUND_STATUS_FAILED])
            ->orderByRaw("FIELD(refund_status, '" . REFUND_STATUS_REQUESTED . "', '" . REFUND_STATUS_FAILED . "', '" . REFUND_STATUS_PROCESSING . "')")
            ->latest()
            ->paginate(20);

        return view('admin.marketplace.refunds', [
            'pageTitle'  => __('Marketplace Refunds'),
            'refunds'    => $refunds,
            'payoutMode' => b2cPayoutsAutomated() ? 'auto_b2c' : 'manual',
            'refundTo'   => fn (ProductOrder $o) => app(CommissionService::class)->refundPhone($o),
        ]);
    }

    /** Green-light a requested (or retry a failed) refund → fire the B2C payout to the buyer. */
    public function approve($id, CommissionService $commissions)
    {
        $order = ProductOrder::findOrFail($id);

        $result = $commissions->approveAndSendRefund($order);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Manual leg: the admin sent the refund by M-Pesa themselves and records its code. Settles the order
     * exactly like a confirmed B2C refund. Works whichever way the payout switch is set.
     */
    public function markRefunded(\Illuminate\Http\Request $request, $id, CommissionService $commissions)
    {
        $request->validate(['mpesa_code' => ['required', 'string', 'max:20']]);
        $order = ProductOrder::findOrFail($id);

        $result = $commissions->markRefundedByHand($order, (string) $request->input('mpesa_code'));

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Decline a REQUESTED refund — for a mistaken/unwarranted request. Clears the refund flag so
     * the order returns to its normal held/completed state (the buyer can still confirm receipt or
     * the window auto-releases). Only a requested refund can be declined; once a payout is in
     * flight (processing) it can't be. The buyer is told.
     */
    public function decline($id, CommissionService $commissions)
    {
        $order = ProductOrder::findOrFail($id);

        // A cancelled order will never be delivered: declining would leave the buyer's money held for ever
        // (auto-release only pays out delivered orders). It has to be refunded.
        if ((int) $order->order_status === ORDER_STATUS_CANCELLED) {
            return back()->with('error', __('This order was cancelled, so it will never be delivered: the buyer has to be refunded. Approve the refund instead.'));
        }

        // Check and clear in one step, so it can't be declined while another admin is sending it.
        $declined = ProductOrder::whereKey($order->id)
            ->where('refund_status', REFUND_STATUS_REQUESTED)
            ->where('order_status', '!=', ORDER_STATUS_CANCELLED)
            ->update([
                'refund_status'  => null,
                // Asking for the refund moved it off "paid". Put it back, or the owner's held money would
                // never auto-release; an order nobody paid for goes back to awaiting payment.
                'payment_status' => $commissions->moneyReceived($order) ? PRODUCT_ORDER_STATUS_PAID : PRODUCT_ORDER_STATUS_PENDING,
            ]) === 1;
        if (! $declined) {
            return back()->with('error', __('Only a refund still awaiting review can be declined.'));
        }
        $order->refresh();

        try {
            \App\Jobs\SendOrderStatusNotificationJob::dispatch(
                $order,
                (object) [
                    'subject' => __('Refund request declined — order #:id', ['id' => $order->order_id]),
                    'title'   => __('Refund request declined'),
                    'message' => __('Your refund request for order #:id was reviewed and declined. If you have received the order in good order, please confirm receipt; otherwise reach us via Help & Support.', ['id' => $order->order_id]),
                ],
                (object) [
                    'title' => __('Refund request declined'),
                    'body'  => __('Your refund request for order #:id was declined.', ['id' => $order->order_id]),
                    'url'   => route('tenant.order.index'),
                ],
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Refund decline notify failed: ' . $e->getMessage(), ['order_id' => $order->id]);
        }

        return back()->with('success', __('Refund request declined. The order returns to its normal state.'));
    }
}
