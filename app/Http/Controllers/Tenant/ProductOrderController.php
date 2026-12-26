<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\TenantProductOrderService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;
use App\Models\ProductOrder;
use App\Models\Owner;
use App\Jobs\SendOrderStatusNotificationJob;

class ProductOrderController extends Controller
{
    use ResponseTrait;

    public $productOrderService;

    public function __construct()
    {
        $this->productOrderService = new TenantProductOrderService();
    }

    public function index(Request $request)
    {
        if ($request->ajax()) {
            return $this->productOrderService->getAllProductOrdersData($request);
        }
    
        $responseData = $this->productOrderService->getAllProductOrders($request);
        return view('tenant.products.order.index')->with($responseData);
    }

    public function paidProductOrdersIndex(Request $request)
    {
        if ($request->ajax()) {
            return $this->productOrderService->getPaidProductOrdersData($request);
        }
    }

    public function pendingProductOrdersIndex(Request $request)
    {
        if ($request->ajax()) {
            return $this->productOrderService->getPendingProductOrdersData($request);
        }
    }

    public function bankPendingProductOrders(Request $request)
    {
        if ($request->ajax()) {
            return $this->productOrderService->getBankPendingProductOrdersData($request);
        }
    }

    public function cancel(Request $request, $id)
    {
        $order = ProductOrder::where('user_id', auth()->id())->findOrFail($id);

        // A tenant can self-cancel only while the order is still open, unpaid-or-paid, and NOT yet
        // dispatched. Once it's on its way, cancellation must go through the owner/caretaker.
        $cancellable = in_array($order->payment_status, [ORDER_PAYMENT_STATUS_PENDING, ORDER_PAYMENT_STATUS_PAID])
            && $order->order_status !== ORDER_STATUS_COMPLETED
            && $order->order_status !== ORDER_STATUS_CANCELLED
            && (int) $order->fulfilment_status < FULFILMENT_DISPATCHED;

        if (! $cancellable) {
            $message = (int) $order->fulfilment_status >= FULFILMENT_DISPATCHED
                ? __('This order is already on its way and can no longer be cancelled here. Please contact your property manager to arrange it.')
                : __('This order can no longer be cancelled.');

            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }
            return redirect()->back()->with('error', $message);
        }

        if ((int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID) {
            // Paid → queue a refund for admin green-light (the B2C payout moves on approval).
            app(\App\Services\CommissionService::class)->requestRefund($order);
        } else {
            // Unpaid: a prompt still out could land on a cancelled order, so wait for it to resolve.
            if ($order->paymentInFlight()) {
                $message = ProductOrder::paymentInFlightMessage();
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : redirect()->back()->with('error', $message);
            }
            // Cancel cleanly in one conditional write: a payment landing this instant is never overwritten.
            $cancelled = ProductOrder::whereKey($order->id)
                ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update(['payment_status' => PRODUCT_ORDER_STATUS_CANCELLED, 'order_status' => ORDER_STATUS_CANCELLED]) === 1;
            $order->refresh();
            if (! $cancelled) {
                $message = __('This order\'s payment just came through. Refresh the page to see it.');
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : redirect()->back()->with('error', $message);
            }
        }

        // Notify owner that tenant has cancelled
        $emailData = (object) [
            'subject' => __('Order #:id has been cancelled by the tenant', ['id' => $order->order_id]),
            'title'   => __('Order cancelled'),
            // The refund is our team's to send; the owner may agree to it, nothing more is needed from them.
            'message' => $order->payment_status === PRODUCT_ORDER_STATUS_REFUND_PENDING
                ? __('Order #:id was cancelled after payment. The buyer\'s refund is with our team; you can agree to it on your Product Orders page.', ['id' => $order->order_id])
                : __('Order #:id has been cancelled by the tenant.', ['id' => $order->order_id]),
        ];
        // Notify the owner (resolve owner user from order items)
        $ownerId = $order->orderItems->first()?->product?->owner_user_id;
        if ($ownerId) {
            $ownerUser = \App\Models\Owner::find($ownerId)?->user;
            if ($ownerUser) {
                $notificationData = (object) [
                    'title' => __('Order cancelled by tenant'),
                    'body'  => $emailData->message,
                    'url'   => route('owner.order.index'),
                ];
                // Re-use the job but send to owner instead of tenant
                SendOrderStatusNotificationJob::dispatchToUser(
                    $ownerUser, $order, $emailData, $notificationData
                );
            }
        }
    
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'refund_pending' => $order->payment_status === PRODUCT_ORDER_STATUS_REFUND_PENDING,
                'message' => $order->payment_status === PRODUCT_ORDER_STATUS_REFUND_PENDING
                    ? __('Order cancelled. Your refund is queued: our team will send it to your M-Pesa.')
                    : __('Order cancelled successfully.'),
            ]);
        }
    
        return redirect()->back()->with('success', __('Order cancelled.'));
    }

    /**
     * Buyer-initiated refund request — for a PAID order that's already on its way or delivered (so
     * self-cancel no longer applies). Queues it for admin green-light; the owner is notified. Does
     * NOT move money — an admin approves the B2C payout.
     */
    public function requestRefund(Request $request, $id)
    {
        $order = ProductOrder::where('user_id', auth()->id())->findOrFail($id);

        $completed  = (int) $order->order_status === ORDER_STATUS_COMPLETED;
        // Confirming receipt ends self-service refunds (user decision 2026-12-26): the seller was paid on
        // the buyer's word. A later problem goes through Help & Support to the admin.
        $confirmed  = $order->settlement_status === SETTLEMENT_STATUS_RELEASED;
        $refundable = (int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID
            && ! $confirmed
            && (int) $order->order_status !== ORDER_STATUS_CANCELLED
            && ! $order->refundInPlay()
            && (! $completed || $order->withinReturnWindow());

        if (! $refundable) {
            // Distinguish "the return window has closed" from a generic block.
            $message = match (true) {
                $confirmed => __('You confirmed receipt of this order, so it can\'t be refunded here. If something is wrong, contact us through Help & Support.'),
                $completed && ! $order->withinReturnWindow() => __('The return window for this order has closed, so it can no longer be refunded.'),
                default => __('This order can\'t be refunded right now.'),
            };
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->back()->with('error', $message);
        }

        app(\App\Services\CommissionService::class)->requestRefund($order);

        // Let the OWNER know a buyer wants a refund (overrideUserId — the job defaults to the buyer).
        SendOrderStatusNotificationJob::dispatch(
            $order,
            (object) [
                'subject' => __('Refund requested for order #:id', ['id' => $order->order_id]),
                'title'   => __('Refund requested'),
                'message' => __('The buyer has requested a refund for order #:id. It is queued for review.', ['id' => $order->order_id]),
            ],
            (object) [
                'title' => __('Refund requested'),
                'body'  => __('A refund was requested for order #:id.', ['id' => $order->order_id]),
                'url'   => route('owner.order.index'),
            ],
            $this->ownerUserId($order),
        );

        $message = __('Your refund request has been submitted and is being reviewed.');
        return $request->wantsJson()
            ? response()->json(['success' => true, 'message' => $message])
            : redirect()->back()->with('success', $message);
    }

    /**
     * ESCROW FAST-PATH — buyer confirms they received the order in good order, so the held proceeds
     * release to the owner IMMEDIATELY instead of waiting for the return window to close. Only a
     * delivered, still-held order with no refund in play qualifies.
     */
    public function confirmReceipt(Request $request, $id)
    {
        $order = ProductOrder::where('user_id', auth()->id())->with('orderItems.product')->findOrFail($id);

        // A refund that failed is an approved one awaiting the admin's retry: confirming then would pay the
        // seller and the retry would claw it back (it used to be allowed, and the button showed).
        $confirmable = $order->canBuyerConfirm(); // the same rule shows the button

        if (! $confirmable) {
            // Already confirmed (another tab or device, or released after the return window): say so plainly,
            // so the buyer isn't left thinking something is wrong. Nothing moves either way.
            $already = $order->settlement_status === SETTLEMENT_STATUS_RELEASED;
            $message = $already
                ? __('This order is already confirmed and the seller has been paid.')
                : __('This order can\'t be confirmed right now.');
            return $request->wantsJson()
                ? response()->json(['success' => false, 'already_confirmed' => $already, 'message' => $message], 422)
                : redirect()->back()->with('error', $message);
        }

        // Only the tap that actually released the money tells the owner: a double tap (or two devices)
        // used to send "payment released" once per tap. Every tap still gets the thank-you.
        $released = app(\App\Services\CommissionService::class)->releaseSettlement($order);
        if ($released) {
            SendOrderStatusNotificationJob::dispatch(
                $order,
                (object) [
                    'subject' => __('Payment released for order #:id', ['id' => $order->order_id]),
                    'title'   => __('Payment released'),
                    'message' => __('The buyer confirmed receipt of order #:id, so its payment has been released to your wallet.', ['id' => $order->order_id]),
                ],
                (object) [
                    'title' => __('Payment released'),
                    'body'  => __('Order #:id — the buyer confirmed receipt; payment released to your wallet.', ['id' => $order->order_id]),
                    'url'   => route('owner.order.index'),
                ],
                $this->ownerUserId($order),
            );
        }

        $message = __('Thank you for confirming receipt.');
        return $request->wantsJson()
            ? response()->json(['success' => true, 'message' => $message])
            : redirect()->back()->with('success', $message);
    }

    /** Resolve the owner's USER id for an order (products.owner_user_id = owners.id → users.id). */
    private function ownerUserId(ProductOrder $order): ?int
    {
        $order->loadMissing('orderItems.product');
        $ownerRecord = \App\Models\Owner::find($order->orderItems->first()?->product?->owner_user_id);
        return $ownerRecord?->user_id;
    }
}