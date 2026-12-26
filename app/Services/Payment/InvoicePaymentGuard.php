<?php

namespace App\Services\Payment;

use App\Models\Invoice;
use App\Models\Order;

/**
 * Rules for recording a payment BY HAND (owner's "Payment status", caretaker's cash confirm) on an
 * invoice a tenant may also be paying online (money sweep round 4, pass 2, 2026-12-26).
 *
 *  • While the tenant's online payment on the invoice is still being confirmed, cash is refused: if
 *    both went through the tenant would pay twice. The invoice row is locked first; the rent settler
 *    locks the same row before it settles, so a confirmation and a click can never both win.
 *  • Once the reconcile job has given up on the attempt (payments.reconcile.give_up_hours) cash may be
 *    recorded; should that payment still arrive, the settler books it as received, not applied.
 *  • A hand-recorded payment never takes over an order placed on the PLATFORM's gateway: that one is
 *    settled only by its provider's confirmation, which credits the owner's wallet once.
 */
class InvoicePaymentGuard
{
    /** Call inside the caller's transaction. The tenant's unconfirmed online attempt, if any. */
    public function lockAndFindAttemptInFlight(Invoice $invoice): ?Order
    {
        Invoice::whereKey($invoice->id)->lockForUpdate()->first();

        return Order::where('invoice_id', $invoice->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->whereNotNull('payment_id')     // a prompt actually sent; an abandoned form never reached the provider
            ->where('created_at', '>=', now()->subHours(max(1, (int) config('payments.reconcile.give_up_hours', 24))))
            ->latest('id')
            ->first();
    }

    public static function attemptInFlightMessage(): string
    {
        return __('The tenant\'s M-Pesa payment on this invoice is still being confirmed. Try again in a few minutes, so the rent is not paid twice.');
    }

    /** For editing or deleting the invoice while the tenant's payment is out. */
    public static function attemptInFlightEditMessage(): string
    {
        return __('The tenant\'s M-Pesa payment on this invoice is still being confirmed. Try again in a few minutes, once it has gone through or failed.');
    }

    /** The invoice's order a hand-recorded payment may reuse: never one on the platform's gateway. */
    public function reusableOrder(Invoice $invoice): ?Order
    {
        $order = Order::find($invoice->order_id);

        return $order && ! $order->isPlatformRoutedRent() ? $order : null;
    }
}
