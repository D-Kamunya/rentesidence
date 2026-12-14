<?php

namespace App\Services\Payment;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Settles ONE paid rent order, exactly once, whichever path gets there first: the M-Pesa STK
 * callback (authoritative), the browser verify fallback, or the polling confirmation — and, for a
 * one-PIN bundle, once per month inside it.
 *
 * Exactly-once comes from the CLAIM: a single `UPDATE … WHERE payment_status = pending`. Only the
 * caller whose update changed the row goes on to credit anything; a concurrent or late caller sees
 * 0 rows and does nothing. (The old check-then-save let a webhook and a page refresh both pass the
 * "still pending?" check and credit the wallet + commission twice.)
 *
 * Routing — whether the owner's wallet is credited — comes from the order's own gateway
 * (Order::isPlatformRoutedRent), never from the request or the owner's current plan.
 */
class RentOrderSettler
{
    /**
     * @return bool true when THIS call settled the order; false when it was already settled
     *              (or isn't a pending order), in which case nothing was changed.
     */
    public function settle(Order $order, ?string $paymentId = null, ?string $mpesaReceipt = null): bool
    {
        $invoice = null;

        $claimed = DB::transaction(function () use ($order, $paymentId, $mpesaReceipt, &$invoice) {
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

            $won = Order::where('id', $order->id)
                ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update($changes);
            if ($won !== 1) {
                return false;
            }

            $invoice = Invoice::find($order->invoice_id);
            if ($invoice) {
                $invoice->status   = INVOICE_STATUS_PAID;
                $invoice->order_id = $order->id;
                $invoice->save();
            } else {
                Log::warning('RentOrderSettler: invoice not found for a paid order', ['order_id' => $order->id, 'invoice_id' => $order->invoice_id]);
            }

            return true;
        });

        $order->refresh();
        if (! $claimed) {
            return false;
        }

        // Everything below happens once per order. None of it may undo the payment itself: the
        // tenant has paid and the invoice is settled; a failure here is logged for follow-up.
        if ($invoice) {
            // Any deposit line on this now-PAID invoice becomes a HELD liability (idempotent per line).
            app(\App\Services\DepositService::class)->recordFromPaidInvoice($invoice);
        }

        if ($invoice && $order->isPlatformRoutedRent()) {
            $this->creditOwner($order);
            $this->settleCentresidence($order, $invoice);
        }

        return true;
    }

    /**
     * Tell the tenant their rent is paid: bell + the receipt email (the single tenant-facing payment
     * email). Called once, by whichever path settled the order (callback or reconciler). Never throws.
     */
    public function announce(Order $order): void
    {
        try {
            $invoice = Invoice::find($order->invoice_id);
            if ($invoice) {
                addNotification(
                    __('Rent payment successful'),
                    $invoice->invoice_no . ' ' . __('paid successfully'),
                    route('tenant.invoice.receipt', $invoice->id),
                    null,
                    $order->user_id,
                    $invoice->owner_user_id
                );
            }

            if (getOption('send_email_status', 0) == ACTIVE && $order->user?->email) {
                \App\Jobs\SendPaymentsSuccessEmailJob::dispatch(
                    [$order->user->email],
                    __('Invoice Payment Successful!'),
                    __('You have successfully made your payment.'),
                    __('Congratulations!'),
                    optional(\App\Models\Gateway::find($order->gateway_id))->slug ?? 'mpesa',
                    'Paid',
                    $order->amount,
                    'RentPayment',
                    $order
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Rent payment notice failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** The owner's wallet credit (rent less 1%) for money that landed in the platform account. */
    private function creditOwner(Order $order): void
    {
        // Belt and braces: the claim already makes this once-only; a pre-existing credit (e.g. from
        // before this settler) must still never be doubled.
        if (WalletTransaction::where('invoice_order_id', $order->id)->exists()) {
            return;
        }
        try {
            (new \App\Services\CommissionService())->processRentCommission($order);
        } catch (\Throwable $e) {
            Log::error('Rent commission failed after settlement', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            $this->incident('Owner wallet credit failed after a rent payment', $order, $e);
        }
    }

    /**
     * Centresidence facility repayment / settlement on the RENT portion only (late fees, deposits
     * and other charges pass through). Idempotent per order (rent_transaction_id); a no-op when
     * the property has no Centresidence obligations.
     */
    private function settleCentresidence(Order $order, Invoice $invoice): void
    {
        $rentPortion = min((float) $invoice->rentPortion(), (float) $order->transaction_amount);
        if (
            $rentPortion <= 0 || ! config('centresidence.enabled', true)
            || ! app(\App\Centresidence\Services\PaymentModeService::class)->isTransactionMode((int) $invoice->owner_user_id)
        ) {
            return;
        }
        try {
            app(\App\Centresidence\Services\RentSettlementService::class)->handleRentPayment(
                (int) $invoice->property_id,
                (int) $invoice->owner_user_id,
                \App\Centresidence\Support\Money::fromDecimal((string) $rentPortion),
                ['rent_transaction_id' => (int) $order->id]
            );
        } catch (\Throwable $e) {
            Log::error('Centresidence rent settlement failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function incident(string $title, Order $order, \Throwable $e): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                \App\Models\SystemIncident::SEVERITY_CRITICAL,
                $title,
                'Order #' . $order->id . ' was paid and settled, but this step failed: ' . $e->getMessage(),
                ['order_id' => $order->id, 'exception' => class_basename($e)],
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':rent-settle:' . $order->id
            );
        } catch (\Throwable $ignored) {
        }
    }
}
