<?php

namespace App\Services\Payment;

use App\Models\Currency;
use App\Models\Gateway;
use App\Models\GatewayCurrency;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentBundle;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One-PIN pay-ahead bundle (2026-12-10): ONE M-Pesa STK for several of a tenant's unpaid invoices.
 *
 * Money rules:
 *  - the total is always recomputed here from the invoices; nothing posted by the browser is trusted;
 *  - every invoice keeps its own ordinary Order, settled through RentOrderSettler (exactly once,
 *    routing from the order's gateway), so receipts, months and the owner's books are unchanged;
 *  - the bundle itself is claimed atomically, and the amount M-Pesa reports must equal the total;
 *  - a month already paid some other way by the time the money lands is never paid twice: it's
 *    flagged to admin as a critical incident (refund or credit note, decided by a person).
 */
class RentBundleService
{
    /** The tenant's invoices that can go into a bundle, oldest due date first. */
    public function payable(Tenant $tenant): Collection
    {
        $blocker = app(\App\Services\TenantApplicationService::class);

        return Invoice::where('tenant_id', $tenant->id)
            ->where('owner_user_id', $tenant->owner_user_id)
            ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])
            ->where('amount', '>', 0)
            ->orderBy('due_date')->orderBy('id')
            ->get()
            ->reject(fn (Invoice $inv) => $blocker->moveInPaymentBlocker($inv) !== null)
            ->values();
    }

    /**
     * The invoices for a requested set of ids, or an error the tenant can act on.
     *
     * @return Collection|string
     */
    public function select(Tenant $tenant, array $invoiceIds)
    {
        $ids = collect($invoiceIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return __('Pick at least one invoice to pay.');
        }

        $payable = $this->payable($tenant)->keyBy('id');
        if ($ids->contains(fn ($id) => ! $payable->has($id))) {
            // Someone else's invoice, a paid one, a credit, or a move-in that's gone: refuse it all.
            return __('One of those invoices can no longer be paid here. Refresh the page and try again.');
        }
        $invoices = $ids->map(fn ($id) => $payable[$id])->sortBy(fn ($i) => [$i->due_date, $i->id])->values();

        $total = self::charge($invoices);
        $cap   = (float) config('mpesa.stk_max_amount', 250000);
        if ($total > $cap) {
            return __('That comes to KES :total, above the M-Pesa limit of KES :cap for one payment. Pay fewer invoices now and the rest after.', [
                'total' => number_format($total), 'cap' => number_format($cap),
            ]);
        }

        if ($invoices->contains(fn ($inv) => $this->hasRecentPendingPayment($inv))) {
            return __('One of those invoices has a payment in progress. Check your phone, or try again in a few minutes.');
        }

        return $invoices;
    }

    /** Create the bundle and one pending Order per invoice, all at once. */
    public function open(Collection $invoices, Gateway $gateway, GatewayCurrency $gatewayCurrency, ?object $mpesaAccount, int $userId): PaymentBundle
    {
        return DB::transaction(function () use ($invoices, $gateway, $gatewayCurrency, $mpesaAccount, $userId) {
            $first  = $invoices->first();
            $bundle = PaymentBundle::create([
                'user_id'          => $userId,
                'tenant_id'        => $first->tenant_id,
                'owner_user_id'    => $first->owner_user_id,
                'gateway_id'       => $gateway->id,
                'mpesa_account_id' => $mpesaAccount->id ?? null,
                'total'            => self::charge($invoices),
                'invoice_count'    => $invoices->count(),
                'status'           => PaymentBundle::STATUS_PENDING,
            ]);

            $currency = optional(Currency::where('current_currency', 'on')->first())->currency_code;
            foreach ($invoices as $invoice) {
                // Each month carries its whole-shilling share, so the months add up to the prompt exactly.
                $charge = mpesaWholeShillings($invoice->amount);
                Order::create([
                    'user_id'            => $userId,
                    'invoice_id'         => $invoice->id,
                    'bundle_id'          => $bundle->id,
                    'amount'             => $charge,
                    'system_currency'    => $currency,
                    'gateway_id'         => $gateway->id,
                    'gateway_currency'   => $gatewayCurrency->currency,
                    'conversion_rate'    => $gatewayCurrency->conversion_rate,
                    'subtotal'           => $charge,
                    'total'              => $charge,
                    'transaction_amount' => $charge * $gatewayCurrency->conversion_rate,
                    'payment_status'     => ORDER_PAYMENT_STATUS_PENDING,
                ]);
            }

            return $bundle;
        });
    }

    /** The STK was accepted: remember its CheckoutRequestID on the bundle and every month in it. */
    public function recordPush(PaymentBundle $bundle, string $checkoutRequestId): void
    {
        DB::transaction(function () use ($bundle, $checkoutRequestId) {
            $bundle->update(['payment_id' => $checkoutRequestId]);
            Order::where('bundle_id', $bundle->id)->update(['payment_id' => $checkoutRequestId]);
        });
    }

    /**
     * The paid callback. Claims the bundle once, then settles each month exactly once.
     *
     * @return array{settled: Collection, surplus: Collection}|null  null = nothing to do (a repeat,
     *         or sent to review because the amount didn't match)
     */
    public function settleFromCallback(PaymentBundle $bundle, string $paymentId, ?string $receipt, ?float $paidAmount): ?array
    {
        $total = (float) $bundle->total;
        if ($paidAmount !== null && abs($paidAmount - $total) > 0.009) {
            $toReview = PaymentBundle::where('id', $bundle->id)->where('status', PaymentBundle::STATUS_PENDING)
                ->update(['status' => PaymentBundle::STATUS_REVIEW, 'payment_id' => $paymentId, 'mpesa_transaction_code' => $receipt, 'paid_amount' => $paidAmount]);
            if ($toReview === 1) {
                $ownTill = (int) optional(Gateway::find($bundle->gateway_id))->owner_user_id === (int) $bundle->owner_user_id;
                $this->incident('One-PIN rent payment amount mismatch', $bundle,
                    'M-Pesa reports KES ' . number_format($paidAmount, 2) . ' paid for a bundle of KES ' . number_format($total, 2)
                    . ' (code ' . ($receipt ?? '?') . '). Nothing was settled. '
                    . ($ownTill
                        ? 'The money is in the owner\'s own till: the owner refunds the tenant.'
                        : 'The money is in the Centresidence account and the owner can\'t record cash on these months meanwhile: refund the tenant.')
                    . ' Then close it: php artisan payments:settle bundle ' . $bundle->id . ' --refunded --force');
            }

            return null;
        }

        // ALL-OR-NOTHING (money sweep round 2, pass 2, 2026-12-27): the bundle's claim and every month in it
        // commit together. The claim used to commit first and the months one by one after it: a crash midway
        // left the bundle PAID with months still pending, and nothing ever finished them (reconcile only asks
        // about PENDING bundles), so after a day the owner could record cash on a month the tenant had paid.
        // Now a failure anywhere rolls the whole bundle back to pending, and the callback or
        // payments:reconcile settles it again.
        $settler = app(RentOrderSettler::class);
        $settled = collect();
        $surplus = collect();
        try {
            $closedBefore = DB::transaction(function () use ($bundle, $paymentId, $receipt, $paidAmount, $total, $settler, $settled, $surplus) {
                $claimed = PaymentBundle::where('id', $bundle->id)->where('status', PaymentBundle::STATUS_PENDING)
                    ->update(['status' => PaymentBundle::STATUS_PAID, 'payment_id' => $paymentId, 'mpesa_transaction_code' => $receipt,
                        'paid_amount' => $paidAmount ?? $total, 'settled_at' => now(), 'updated_at' => now()]);
                $bundle->refresh();
                // A repeat callback for a bundle we already claimed still finishes any month left pending
                // (each month settles at most once); anything else (cancelled, review) is left alone.
                if ($claimed !== 1 && (int) $bundle->status !== PaymentBundle::STATUS_PAID) {
                    return true;
                }

                foreach (Order::where('bundle_id', $bundle->id)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)->orderBy('id')->get() as $order) {
                    $invoice = Invoice::find($order->invoice_id);
                    // Paid some other way meanwhile (or removed): never settle the same month twice.
                    if (! $invoice || ((int) $invoice->status === INVOICE_STATUS_PAID && (int) $invoice->order_id !== (int) $order->id)) {
                        Order::where('id', $order->id)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                            ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'payment_id' => $paymentId, 'mpesa_transaction_code' => $receipt]);
                        $surplus->push($order);
                        continue;
                    }
                    if ($settler->settle($order, $paymentId, $receipt)) {
                        $settled->push($order->fresh());
                    }
                }

                return false;
            });
        } catch (\Throwable $e) {
            $bundle->refresh();
            $this->incident('One-PIN rent payment confirmed but not recorded yet', $bundle,
                'M-Pesa confirmed bundle #' . $bundle->id . ' (code ' . ($receipt ?? '?') . '), but recording it failed, so nothing was saved: '
                . 'the months are still unpaid and nobody was credited. payments:reconcile retries it every 5 minutes; if it keeps failing it is '
                . 'raised as a stuck payment. Cause: ' . $e->getMessage());
            throw new \App\Exceptions\PaymentNotRecorded($e);
        }

        if ($closedBefore) {
            $this->paidAfterClose($bundle, $paymentId, $receipt, $paidAmount ?? $total);

            return null;
        }

        if ($surplus->isNotEmpty()) {
            // Whose till holds the money decides who can refund it: the platform's (admin) or the owner's own.
            $ownTill = (int) optional(Gateway::find($bundle->gateway_id))->owner_user_id === (int) $bundle->owner_user_id;
            $this->incident('One-PIN rent payment covered a month already paid', $bundle,
                'Bundle #' . $bundle->id . ' (code ' . ($receipt ?? '?') . ') included ' . $surplus->count() . ' month(s) already paid another way: '
                . $surplus->map(fn ($o) => 'invoice #' . $o->invoice_id . ' KES ' . number_format((float) $o->amount, 2))->implode(', ')
                . ($ownTill
                    ? '. That money went to the owner\'s own till and was not applied; the owner has been asked to refund the tenant.'
                    : '. That money was received but not applied: refund it or issue a credit note.'));
            if ($ownTill) {
                $this->tellOwnerToRefund($bundle, $surplus, $receipt);
            }
        }

        return ['settled' => $settled, 'surplus' => $surplus];
    }

    /** A declined / cancelled / failed push: the bundle and its still-pending months are closed. */
    public function cancel(PaymentBundle $bundle, ?string $paymentId): bool
    {
        return DB::transaction(function () use ($bundle, $paymentId) {
            $n = PaymentBundle::where('id', $bundle->id)->where('status', PaymentBundle::STATUS_PENDING)
                ->update(['status' => PaymentBundle::STATUS_CANCELLED, 'payment_id' => $paymentId ?? $bundle->payment_id]);
            if ($n !== 1) {
                return false;
            }
            Order::where('bundle_id', $bundle->id)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);

            return true;
        });
    }

    /**
     * What one prompt for these invoices charges: each month rounded up to the whole shilling (M-Pesa
     * carries no cents), then added. The same sum the months' own orders record.
     */
    public static function charge(Collection $invoices): float
    {
        return (float) $invoices->sum(fn ($inv) => mpesaWholeShillings($inv->amount));
    }

    /** True while this month sits in a pending bundle started in the last few minutes (single checkout must wait). */
    public static function inPendingBundle(Invoice $invoice): bool
    {
        return Order::where('invoice_id', $invoice->id)
            ->whereNotNull('bundle_id')
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->where('created_at', '>=', now()->subMinutes((int) config('mpesa.bundle_lock_minutes', 3)))
            ->whereHas('bundle', fn ($q) => $q->where('status', PaymentBundle::STATUS_PENDING))
            ->exists();
    }

    /** Any pending payment (single or bundled) started on this month in the last few minutes. */
    private function hasRecentPendingPayment(Invoice $invoice): bool
    {
        return Order::where('invoice_id', $invoice->id)
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->whereNotNull('payment_id')
            ->where('created_at', '>=', now()->subMinutes((int) config('mpesa.bundle_lock_minutes', 3)))
            ->exists();
    }

    /** The owner holds money for months already paid: only they can give it back. Never throws. */
    private function tellOwnerToRefund(PaymentBundle $bundle, Collection $surplus, ?string $receipt): void
    {
        try {
            $months = $surplus->map(fn ($o) => optional(Invoice::withTrashed()->find($o->invoice_id))->invoice_no ?? ('#' . $o->invoice_id))->implode(', ');
            // The bell hides a null sender (inner join): an admin is the system sender.
            $systemSender = \App\Models\User::where('role', USER_ROLE_ADMIN)->min('id');
            addNotification(
                __('Rent paid twice'),
                __('The tenant\'s combined payment (code :code) also covered :invoices, already paid another way. KES :amt of it is in your till and was not applied. Please refund the tenant.', [
                    'code' => $receipt ?? '?', 'invoices' => $months, 'amt' => number_format((float) $surplus->sum('amount'), 2),
                ]),
                route('owner.invoice.index'),
                null,
                (int) $bundle->owner_user_id,
                $systemSender ? (int) $systemSender : null
            );
        } catch (\Throwable $e) {
            Log::critical('Bundle surplus could not be reported to the owner', ['bundle_id' => $bundle->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * M-Pesa confirms money for a bundle that was already CLOSED (a failure answer, the reconciler taking
     * Safaricom's "failed", or a hand close). Before (ledger 2026-12-26) this returned silently: the tenant had
     * paid and nothing recorded it. Nothing is applied automatically, because the months may have been paid
     * another way since the close, so applying could pay them twice. The bundle goes to REVIEW with the
     * receipt and a critical alert asks for the refund, closed by `payments:settle bundle N --refunded`.
     * Unlike an amount mismatch, the months are NOT blocked for cash: closing the bundle already cancelled
     * their orders, and the tenant may genuinely pay them another way; the refund settles it.
     * Once only: a repeat finds it in review.
     */
    private function paidAfterClose(PaymentBundle $bundle, string $paymentId, ?string $receipt, float $paidAmount): void
    {
        $moved = PaymentBundle::where('id', $bundle->id)->where('status', PaymentBundle::STATUS_CANCELLED)
            ->update(['status' => PaymentBundle::STATUS_REVIEW, 'payment_id' => $paymentId, 'mpesa_transaction_code' => $receipt,
                'paid_amount' => $paidAmount, 'updated_at' => now()]);
        if ($moved !== 1) {
            return;
        }
        $bundle->refresh();
        $ownTill = (int) optional(Gateway::find($bundle->gateway_id))->owner_user_id === (int) $bundle->owner_user_id;
        $this->incident('One-PIN rent payment arrived after the bundle was closed', $bundle,
            'M-Pesa confirms KES ' . number_format($paidAmount, 2) . ' paid (code ' . ($receipt ?? '?') . ') for bundle #' . $bundle->id
            . ', which had already been closed as not paid. Nothing was applied: its months may have been paid another way since. '
            . ($ownTill
                ? 'The money is in the owner\'s own till: the owner refunds the tenant.'
                : 'The money is in the Centresidence account: refund the tenant.')
            . ' Then close it: php artisan payments:settle bundle ' . $bundle->id . ' --refunded --force');
    }

    private function incident(string $title, PaymentBundle $bundle, string $body): void
    {
        Log::critical($title, ['bundle_id' => $bundle->id, 'detail' => $body]);
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                \App\Models\SystemIncident::SEVERITY_CRITICAL,
                $title,
                $body,
                ['bundle_id' => $bundle->id, 'tenant_id' => $bundle->tenant_id, 'owner_user_id' => $bundle->owner_user_id],
                \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':bundle:' . $bundle->id
            );
        } catch (\Throwable $ignored) {
        }
    }
}
