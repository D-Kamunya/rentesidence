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
 *  • Once the reconcile job has given up on an attempt to the OWNER's own till, cash may be recorded
 *    (the owner can see their own statement); should that payment still arrive, the settler books it
 *    as received, not applied.
 *  • An attempt to the PLATFORM's account that the reconcile job gave up on blocks cash, edits and
 *    deletion until an admin resolves it with `payments:settle` (2026-12-26): the money may be sitting
 *    in our account, and recording cash then left the owner's wallet uncredited for it.
 *  • A paid invoice stays paid. Only a payment recorded by hand (cash or bank, no provider reference)
 *    can be undone, never one a provider confirmed, and never once its deposit is on record.
 *  • A hand-recorded payment never takes over an order placed on the PLATFORM's gateway: that one is
 *    settled only by its provider's confirmation, which credits the owner's wallet once.
 */
class InvoicePaymentGuard
{
    /**
     * Lock the invoice row and return it as it stands NOW. Call inside the caller's transaction, before reading
     * the invoice's status: a second tap (or a payment settling at the same moment) waits here for the first,
     * then sees what the first did. Reading the status before the lock let a double tap record cash twice.
     */
    public function lock(Invoice $invoice): Invoice
    {
        return Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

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

    /**
     * Why the invoice can't be touched right now, or null when it can. $editing picks the wording for
     * editing or deleting the invoice. Call inside the caller's transaction (it locks the invoice row).
     */
    public function blockingMessage(Invoice $invoice, bool $editing = false): ?string
    {
        if ($this->lockAndFindAttemptInFlight($invoice)) {
            return $editing ? self::attemptInFlightEditMessage() : self::attemptInFlightMessage();
        }
        if ($this->unresolvedPlatformAttempt($invoice)) {
            return __('The tenant\'s M-Pesa payment on this invoice went to the Centresidence account and has not been confirmed yet. Our team has been alerted and will settle or close it; you can change this invoice once that is done.');
        }

        return null;
    }

    /**
     * A platform-routed attempt on the invoice that is unresolved: one the reconcile job gave up on, or a month
     * of a one-PIN bundle M-Pesa paid for a different amount (REVIEW: the money is in; the job never asks about
     * those, so no give-up is ever recorded for them). An admin closes either with payments:settle.
     */
    public function unresolvedPlatformAttempt(Invoice $invoice): ?Order
    {
        $gaveUp = fn (string $source) => \Illuminate\Support\Facades\Schema::hasTable('payment_reconciliations')
            ? \Illuminate\Support\Facades\DB::table('payment_reconciliations')->where('source', $source)->where('outcome', 'gave_up')->pluck('source_id')->all()
            : [];
        $inReview = \Illuminate\Support\Facades\Schema::hasTable('payment_bundles')
            ? \Illuminate\Support\Facades\DB::table('payment_bundles')->where('status', \App\Models\PaymentBundle::STATUS_REVIEW)->pluck('id')->all()
            : [];

        return Order::where('invoice_id', $invoice->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->where(fn ($q) => $q->whereIn('id', $gaveUp('rent'))->orWhereIn('bundle_id', array_merge($gaveUp('bundle'), $inReview)))
            ->get()
            ->first(fn (Order $o) => $o->isPlatformRoutedRent());
    }

    /**
     * Why a paid invoice can't be set back to pending, or null when it can: only a payment the owner or
     * caretaker recorded by hand (cash or bank on the owner's own gateway, no provider reference), and
     * only while no deposit from the invoice is on record.
     */
    public function reversalRefusal(Invoice $invoice, ?Order $order): ?string
    {
        $gateway = $order ? \App\Models\Gateway::withTrashed()->find($order->gateway_id) : null;
        $byHand  = $order && $gateway
            && (int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID
            && in_array($gateway->slug, ['cash', 'bank'], true)
            && (int) $gateway->owner_user_id === (int) $invoice->owner_user_id
            && empty($order->payment_id) && empty($order->bundle_id);
        if (! $byHand) {
            return __('This invoice was paid through a confirmed payment, so it stays paid. If something is wrong with it, contact support.');
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('tenant_deposits')
            && \Illuminate\Support\Facades\DB::table('tenant_deposits')->where('invoice_id', $invoice->id)->exists()) {
            return __('The deposit on this invoice is already recorded as held, so the payment can\'t be undone here. Contact support.');
        }

        return null;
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
