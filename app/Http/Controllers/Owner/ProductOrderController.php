<?php

namespace App\Http\Controllers\Owner;


use App\Http\Controllers\Controller;
use App\Services\ProductOrderService;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Http\Request;
use App\Jobs\SendOrderStatusNotificationJob;
use App\Models\Owner;
use App\Models\ProductOrder;

class ProductOrderController extends Controller
{
    use ResponseTrait;
    public $productOrderService;

    public function __construct()
    {
        $this->productOrderService = new ProductOrderService();
    }

    public function index(Request $request)
    {
        if ($request->ajax()) {
            return $this->productOrderService->getAllProductOrdersData($request);
        }
    
        $responseData = $this->productOrderService->getAllProductOrders($request);
        return view('owner.products.order.index')->with($responseData);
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

    // public function bankPendingProductOrders(Request $request)
    // {
    //     if ($request->ajax()) {
    //         return $this->productOrderService->getBankPendingProductOrdersData($request);
    //     }
    // }

    /**
     * A refused action (wrong state, payment in flight): 422 with the reason. The shared error() answers
     * HTTP 500, which reads as a crash in the logs and monitoring for what is an ordinary refusal.
     */
    private function refuse(string $message)
    {
        return response()->json(['status' => false, 'data' => [], 'message' => $message], 422);
    }

    /** Owner toggle: does the on-site caretaker (maintainer) handle marketplace dispatch, or does
     *  the owner organise it themselves? Surfaced on the shop dashboard. Default ON. */
    public function updateDispatchSetting(Request $request)
    {
        $enabled = $request->boolean('caretaker_dispatch_enabled');

        // Can't delegate dispatch to a caretaker that doesn't exist — refuse enabling when the
        // owner has no maintainer (mirrors the UI gate; defends against a direct POST).
        if ($enabled && ! \App\Models\Maintainer::where('owner_user_id', auth()->id())->exists()) {
            return back()->with('error', __('Add a caretaker (maintainer) to your account first to delegate dispatch.'));
        }

        Owner::where('user_id', auth()->id())->update(['caretaker_dispatch_enabled' => $enabled]);

        return back()->with('success', $enabled
            ? __('Your caretaker will now handle dispatch for marketplace orders.')
            : __('You\'ll organise dispatch yourself — your caretaker won\'t see the dispatch queue.'));
    }

    public function markComplete(Request $request, $id)
    {
        // Scope to orders belonging to this owner only
        $ownerId = Owner::where('user_id', auth()->id())->value('id');
    
        $order = ProductOrder::whereHas('orderItems.product', function ($q) use ($ownerId) {
            $q->where('owner_user_id', $ownerId);
        })->findOrFail($id);
    
        if ($order->order_status === ORDER_STATUS_COMPLETED) {
            return $this->refuse(__('Order is already completed.'));
        }
    
        // Only a PAID, still-open order can be delivered, checked and written in one step. Delivery never
        // sets "paid": that is only ever written by a confirmed payment (ProductOrderSettler), because
        // refunds and the owner's payout both rely on it.
        $delivered = ProductOrder::whereKey($order->id)
            ->where('payment_status', PRODUCT_ORDER_STATUS_PAID)
            ->where('order_status', ORDER_STATUS_PENDING)
            ->update([
                'order_status'      => ORDER_STATUS_COMPLETED,
                'fulfilment_status' => FULFILMENT_DELIVERED, // keeps it out of the caretaker dispatch queue
                'delivered_at'      => $order->delivered_at ?: now(), // starts the return window
            ]) === 1;
        $order->refresh();
        if (! $delivered) {
            return $this->refuse(__('Only a paid order can be marked delivered. The tenant has to pay for it in the app first.'));
        }

        // Escrow: completing (delivered) STARTS the return window — it does NOT release the money.
        // Payout happens when the buyer confirms receipt or the window closes (held funds cover an
        // in-window refund with no clawback).

        // ── Dispatch notification to tenant ──────────────────────────
        $emailData = (object) [
            'subject' => __('Your order #:id is complete — please confirm receipt', ['id' => $order->order_id]),
            'title'   => __('Order complete'),
            'message' => __('Your order #:id has been completed. Once you have your product in good order, open the :app app and tap "Confirm receipt" so the seller can be paid.', ['id' => $order->order_id, 'app' => getOption('app_name') ?: 'Centresidence']),
        ];

        $notificationData = (object) [
            'title' => __('Order complete'),
            'body'  => __('Order #:id complete — tap Confirm receipt to close it out.', ['id' => $order->order_id]),
            'url'   => route('tenant.order.index'),
        ];
    
        SendOrderStatusNotificationJob::dispatch($order, $emailData, $notificationData);
    
        return $this->success([], __('Order marked as completed and tenant notified.'));
    }

    public function cancel(Request $request, $id)
    {
        $ownerId = Owner::where('user_id', auth()->id())->value('id');
    
        $order = ProductOrder::whereHas('orderItems.product', function ($q) use ($ownerId) {
                $q->where('owner_user_id', $ownerId);
            })
            ->where('order_status', '!=', ORDER_STATUS_COMPLETED)
            ->where('order_status', '!=', ORDER_STATUS_CANCELLED)
            ->findOrFail($id);
        
        if (in_array((int) $order->payment_status, [ORDER_PAYMENT_STATUS_PAID, PRODUCT_ORDER_STATUS_REFUND_PENDING], true)) {
            // Paid (or a refund already asked for) → the buyer is owed a refund. Queue it for admin
            // green-light (no money moves yet); the B2C payout to the buyer happens on admin approval.
            // A refund-pending order used to fall through to the unpaid branch and become plain
            // "cancelled" with the buyer's money still held.
            app(\App\Services\CommissionService::class)->requestRefund($order);
        } elseif ((int) $order->payment_status === ORDER_PAYMENT_STATUS_PENDING) {
            // Unpaid: a prompt still out could land on a cancelled order, so wait for it to resolve.
            if ($order->paymentInFlight()) {
                return $this->refuse(ProductOrder::paymentInFlightMessage());
            }
            $cancelled = ProductOrder::whereKey($order->id)
                ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update(['payment_status' => PRODUCT_ORDER_STATUS_CANCELLED]) === 1;
            if (! $cancelled) {
                return $this->refuse(__('This order\'s payment just came through. Refresh the page to see it.'));
            }
        }
        // (Payment already cancelled, e.g. the tenant cancelled it: the owner is just closing the order.)
        // Close the order; only one still open (never re-open a delivered one).
        ProductOrder::whereKey($order->id)->where('order_status', ORDER_STATUS_PENDING)->update(['order_status' => ORDER_STATUS_CANCELLED]);
        $order->refresh();

        $emailData = (object) [
            'subject' => __('Your order #:id has been cancelled', ['id' => $order->order_id]),
            'title'   => __('Order cancelled'),
            'message' => $order->refund_status === REFUND_STATUS_REQUESTED
                ? __('Your order #:id has been cancelled by the owner. A full refund to your M-Pesa is queued for our team to send.', ['id' => $order->order_id])
                : __('Your order #:id has been cancelled by the owner.', ['id' => $order->order_id]),
        ];
        $notificationData = (object) [
            'title' => __('Order cancelled'),
            'body'  => __('Order #:id has been cancelled.', ['id' => $order->order_id]),
            'url'   => route('tenant.order.index'),
        ];
        SendOrderStatusNotificationJob::dispatch($order, $emailData, $notificationData);
    
        return $this->success([], __('Order cancelled and tenant notified.'));
    }

    public function confirmRefund(Request $request, $id)
    {
        $ownerId = Owner::where('user_id', auth()->id())->value('id');
    
        $order = ProductOrder::whereHas('orderItems.product', function ($q) use ($ownerId) {
                $q->where('owner_user_id', $ownerId);
            })
            ->where('payment_status', PRODUCT_ORDER_STATUS_REFUND_PENDING)
            ->findOrFail($id);

        // The owner AGREES to the refund; only an admin approves it (and sends the money). Recorded so the
        // admin queue shows "Seller agreed". It used to tell the buyer "approved, money shortly" before any
        // admin had looked, and the admin could still decline it.
        $agreed = ProductOrder::whereKey($order->id)
            ->where('refund_status', REFUND_STATUS_REQUESTED)
            ->whereNull('refund_seller_agreed_at')
            ->update(['refund_seller_agreed_at' => now()]) === 1;
        $order->refresh();
        if (! $agreed) {
            return $this->refuse($order->refund_seller_agreed_at
                ? __('You have already agreed to this refund. Our team will send it.')
                : __('This refund is no longer waiting for a decision.'));
        }

        $emailData = (object) [
            'subject' => __('The seller agreed to your refund for order #:id', ['id' => $order->order_id]),
            'title'   => __('Seller agreed to refund'),
            'message' => __('The seller agreed to your refund for order #:id. It is now with our team, who will send the money to your M-Pesa.', ['id' => $order->order_id]),
        ];
        $notificationData = (object) [
            'title' => __('Seller agreed to refund'),
            'body'  => __('The seller agreed to your refund for order #:id. Our team will send it to your M-Pesa.', ['id' => $order->order_id]),
            'url'   => route('tenant.order.index'),
        ];
        SendOrderStatusNotificationJob::dispatch($order, $emailData, $notificationData);

        return $this->success([], __('Thanks. You agreed to the refund; our team will send it to the buyer.'));
    }

    // public function overDueInvoiceIndex(Request $request)
    // {
    //     if ($request->ajax()) {
    //         return $this->invoiceService->getOverDueInvoicesData($request);
    //     }
    // }

    // public function details($id)
    // {
    //     $data['invoice'] = $this->invoiceService->getById($id);
    //     $data['items'] = $this->invoiceService->getItemsByInvoiceId($id);
    //     $data['owner'] = $this->invoiceService->ownerInfo(auth()->id());
    //     $data['tenant'] = $this->tenantService->getDetailsById($data['invoice']->tenant_id);
    //     $data['order'] = $this->invoiceService->getOrderById($data['invoice']->order_id);

    //     if ($data['owner'] && empty($data['owner']->print_name)) {
    //         $data['owner']->print_name = getOption('app_name');
    //     } 
    //     if ($data['owner'] && empty($data['owner']->print_address)) {
    //         $data['owner']->print_address= getOption('app_location');
    //     } 
    //     if ($data['owner'] && empty($data['owner']->print_contact)) {
    //         $data['owner']->print_contact = getOption('app_contact_number');
    //     } 
    //     return $this->success($data);
    // }

    // public function print($id)
    // {
    //     $data['invoice'] = $this->invoiceService->getById($id);
    //     $data['items'] = $this->invoiceService->getItemsByInvoiceId($id);
    //     $data['owner'] = $this->invoiceService->ownerInfo(auth()->id());
    //     $data['tenant'] = $this->tenantService->getDetailsById($data['invoice']->tenant_id);
    //     $data['order'] = $this->invoiceService->getOrderById($data['invoice']->order_id);
    //     return view('tenant.invoices.print', $data);
    // }

    // public function store(InvoiceRequest $request)
    // {
    //     return $this->invoiceService->store($request);
    // }

    // public function paymentStatus(PaymentStatusRequest $request)
    // {
    //     return $this->invoiceService->paymentStatusChange($request);
    // }

    // public function destroy($id)
    // {
    //     return $this->invoiceService->destroy($id);
    // }

    // public function types()
    // {
    //     $invoiceTypes = $this->invoiceService->types();
    //     return $this->success($invoiceTypes);
    // }

    // public function sendNotification(NotificationRequest $request)
    // {
    //     try {
    //         if ($request->notification_type == NOTIFICATION_TYPE_SINGLE) {
    //             return $this->invoiceService->sendSingleNotification($request);
    //         } elseif ($request->notification_type == NOTIFICATION_TYPE_MULTIPLE) {
    //             return $this->invoiceService->sendMultiNotification($request);
    //         }
    //     } catch (Exception $e) {
    //         return $this->error([]);
    //     }
    // }
}
