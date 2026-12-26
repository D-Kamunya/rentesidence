<?php

namespace App\Services\Payment;

use App\Models\ProductOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Settles ONE paid marketplace order, exactly once, whichever path gets there first: the M-Pesa
 * STK callback, the browser verify fallback, or the polling confirmation. The marketplace twin of
 * RentOrderSettler.
 *
 * Exactly-once comes from the CLAIM: a single `UPDATE … WHERE payment_status = pending`. Only the
 * caller whose update changed the row puts the proceeds into escrow and tells the buyer; a late or
 * concurrent caller changes nothing. (Before 2026-12-14 each path did check-then-save, so a callback
 * retry and a page refresh could both pass the "still pending?" check.)
 *
 * Money itself is not credited here: holdOnPayment() only marks the proceeds HELD; the owner's
 * wallet is credited on release (CommissionService::releaseSettlement, row-locked).
 */
class ProductOrderSettler
{
    /** @return bool true when THIS call settled the order; false when nothing changed. */
    public function settle(ProductOrder $order, ?string $paymentId = null, ?string $mpesaReceipt = null): bool
    {
        $changes = [
            'payment_status' => ORDER_PAYMENT_STATUS_PAID,
            'transaction_id' => str_replace('-', '', uuid_create()),
            'updated_at'     => now(),
        ];
        if ($paymentId !== null) {
            $changes['payment_id'] = $paymentId;
        }
        if ($mpesaReceipt !== null) {
            $changes['mpesa_transaction_code'] = $mpesaReceipt;
        }

        // ALL-OR-NOTHING (money sweep round 2, pass 2, 2026-12-27): the claim and the escrow hold commit
        // together. The claim used to commit first: a crash before the hold left a PAID order with no money
        // on record (settlement_status null), so moneyReceived() said nothing had arrived, the sale's rates
        // were never frozen and the seller was never alerted. Now a failure rolls both back; the order stays
        // pending and the callback or payments:reconcile settles it again.
        try {
            $won = DB::transaction(function () use ($order, $changes) {
                $won = ProductOrder::where('id', $order->id)
                    ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                    ->update($changes);
                if ($won === 1) {
                    $order->refresh()->load('orderItems.product');
                    app(\App\Services\CommissionService::class)->holdOnPayment($order); // escrow; seller alert inside
                }

                return $won;
            });
        } catch (\Throwable $e) {
            Log::error('Marketplace payment could not be recorded', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            $this->incident($order, $e);
            throw new \App\Exceptions\PaymentNotRecorded($e);
        }

        $order->refresh();
        if ($won !== 1) {
            $this->receivedAfterCancel($order, $paymentId, $mpesaReceipt);

            return false;
        }

        $this->tellBuyer($order);

        return true;
    }

    /**
     * Money confirmed for an order that was already CANCELLED (the prompt was still out when it was
     * cancelled, or reconcile had given up on it). The sale never happens and nobody is credited, but the
     * money is real and in the platform account: it goes on record as held and straight into the admin
     * refund queue, the admin is alerted and the buyer is told. (It used to be dropped: the order stayed
     * cancelled, the money was not on record, so the admin couldn't even refund it.) One conditional write,
     * so a repeated callback does this once. Never throws.
     */
    private function receivedAfterCancel(ProductOrder $order, ?string $paymentId, ?string $mpesaReceipt): void
    {
        try {
            $changes = array_filter([
                'payment_status'         => PRODUCT_ORDER_STATUS_REFUND_PENDING,
                'order_status'           => ORDER_STATUS_CANCELLED,
                'settlement_status'      => SETTLEMENT_STATUS_HELD,
                'refund_status'          => REFUND_STATUS_REQUESTED,
                'payment_id'             => $paymentId,
                'mpesa_transaction_code' => $mpesaReceipt,
                'updated_at'             => now(),
            ], fn ($v) => $v !== null);

            $claimed = ProductOrder::whereKey($order->id)
                ->where('payment_status', ORDER_PAYMENT_STATUS_CANCELLED)
                ->whereNull('settlement_status')
                ->whereNull('refund_status')
                ->update($changes) === 1;
            $order->refresh();
            if (! $claimed) {
                return;
            }

            $amount = number_format((float) $order->transaction_amount, 2);
            $code   = $order->mpesa_transaction_code ?: ($order->payment_id ?: '?');

            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_SHOP_ORDER,
                \App\Models\SystemIncident::SEVERITY_CRITICAL,
                'Shop payment received for a cancelled order',
                'Product order #' . $order->id . ' (code ' . $code . ', KES ' . $amount . ') was paid after it had been cancelled. '
                    . 'The money is in the platform account and is queued for refund under Marketplace Refunds: approve it to send it back.',
                ['product_order_id' => $order->id],
                \App\Models\SystemIncident::TYPE_SHOP_ORDER . ':paid-after-cancel:' . $order->id
            );

            $systemSender = \App\Models\User::where('role', USER_ROLE_ADMIN)->min('id');
            addNotification(
                __('Payment received for a cancelled order'),
                __('Your payment of KES :amt (code :code) for order #:id arrived after the order was cancelled. We have queued a full refund to your M-Pesa.', ['amt' => $amount, 'code' => $code, 'id' => $order->order_id]),
                route('tenant.order.index'),
                null,
                $order->user_id,
                $systemSender ? (int) $systemSender : null
            );
        } catch (\Throwable $e) {
            Log::critical('Shop payment on a cancelled order could not be recorded', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function tellBuyer(ProductOrder $order): void
    {
        try {
            $gateway = $order->gateway;
            addNotification(
                __('Payment received'),
                __('Your product order payment was received successfully.'),
                route('tenant.order.index'),
                null,
                $order->user_id,
                $gateway->owner_user_id ?? null
            );

            if (getOption('send_email_status', 0) == ACTIVE && $order->user?->email) {
                \App\Jobs\SendPaymentsSuccessEmailJob::dispatch(
                    [$order->user->email],
                    __('Product Payment Successful!'),
                    __('You have successfully made the product order payment'),
                    __('Congratulations!'),
                    $gateway->slug ?? 'mpesa',
                    'Paid',
                    $order->amount,
                    'ProductOrder',
                    $order
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Marketplace payment notice failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function incident(ProductOrder $order, \Throwable $e): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                \App\Models\SystemIncident::SEVERITY_CRITICAL,
                'Shop payment confirmed but not recorded yet',
                'Product order #' . $order->id . ': M-Pesa confirmed the payment, but recording it failed, so nothing was saved (order still pending, '
                    . 'no money on hold). payments:reconcile retries it every 5 minutes; if it keeps failing it is raised as a stuck payment. Cause: ' . $e->getMessage(),
                ['product_order_id' => $order->id, 'exception' => class_basename($e)],
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':product-settle:' . $order->id
            );
        } catch (\Throwable $ignored) {
        }
    }
}
