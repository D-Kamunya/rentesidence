<?php

namespace App\Services\Payment;

use App\Models\ProductOrder;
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

        $won = ProductOrder::where('id', $order->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->update($changes);

        $order->refresh();
        if ($won !== 1) {
            return false;
        }

        // From here on the buyer has paid; nothing below may undo that. Failures are logged.
        try {
            $order->load('orderItems.product');
            app(\App\Services\CommissionService::class)->holdOnPayment($order); // escrow; seller alert inside
        } catch (\Throwable $e) {
            Log::error('Marketplace escrow hold failed after payment', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            $this->incident($order, $e);
        }

        $this->tellBuyer($order);

        return true;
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
                'Marketplace escrow hold failed after a payment',
                'Product order #' . $order->id . ' was paid, but holding the proceeds failed: ' . $e->getMessage(),
                ['product_order_id' => $order->id, 'exception' => class_basename($e)],
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':product-settle:' . $order->id
            );
        } catch (\Throwable $ignored) {
        }
    }
}
