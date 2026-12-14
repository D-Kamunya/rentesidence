<?php

namespace App\Services\Payment;

use App\Models\SubscriptionOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Settles ONE paid subscription order, exactly once, whichever path gets there first: the M-Pesa
 * STK callback or the polling confirmation. The subscription twin of RentOrderSettler.
 *
 * - Exactly-once: a single `UPDATE … WHERE payment_status = pending`; a late or concurrent caller
 *   changes nothing (no second plan row, no second set of notices).
 * - The plan goes to the order's OWNER (order->user_id), never to whoever is logged in. The polling
 *   path used auth()->id(), so another account reaching the public verify URL with someone else's
 *   order id could have taken the plan that owner paid for.
 * - The claim and the plan activation commit together: if activation throws, the order stays
 *   pending and the callback can settle it again.
 */
class SubscriptionOrderSettler
{
    /** @return bool true when THIS call settled the order; false when nothing changed. */
    public function settle(SubscriptionOrder $order, ?string $paymentId = null, ?string $mpesaReceipt = null): bool
    {
        $duration = $this->durationDays($order);

        $claimed = DB::transaction(function () use ($order, $paymentId, $mpesaReceipt) {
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

            $won = SubscriptionOrder::where('id', $order->id)
                ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                ->update($changes);
            if ($won !== 1) {
                return false;
            }

            // One activation rule for every path (renewal continues from the current end, a prorated
            // upgrade keeps the renewal date, a scheduled switch is superseded) — PlanChangeService.
            app(\App\Services\Subscription\PlanChangeService::class)->activate($order->fresh());

            return true;
        });

        $order->refresh();
        if (! $claimed) {
            return false;
        }

        // Once per order, after the plan is live. None of these may undo the payment.
        // The claim is a query-builder update, so SubscriptionOrder's `updated` hook does not fire:
        // book the affiliate commission here (idempotent per order via the ledger's unique ref).
        try {
            app(\App\Services\AffiliateCommissionService::class)->handleSubscriptionPayment($order);
        } catch (\Throwable $e) {
            Log::error('Affiliate subscription commission failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        // Invite-a-landlord: a paid subscription confirms a pending tenant referral (idempotent).
        try {
            app(\App\Services\LandlordReferralService::class)->confirmForOwnerUser((int) $order->user_id, 'first_subscription');
        } catch (\Throwable $e) {
            report($e);
        }

        $this->tellOwner($order, $duration);

        return true;
    }

    private function durationDays(SubscriptionOrder $order): int
    {
        return match ((int) $order->duration_type) {
            (int) PACKAGE_DURATION_TYPE_MONTHLY => 30,
            (int) PACKAGE_DURATION_TYPE_YEARLY  => 365,
            default                             => 0,
        };
    }

    private function tellOwner(SubscriptionOrder $order, int $duration): void
    {
        try {
            $admin = \App\Models\User::where('role', USER_ROLE_ADMIN)->first();
            addNotification(
                __('Subscription activated'),
                __('Your subscription payment was received — your plan is now active.'),
                route('owner.subscription.index'),
                null,
                $order->user_id,
                $admin?->id
            );

            if (getOption('send_email_status', 0) == ACTIVE && $order->user?->email) {
                $gateway = \App\Models\Gateway::find($order->gateway_id);
                \App\Jobs\SendPaymentsSuccessEmailJob::dispatch(
                    [$order->user->email],
                    __('Subscription Payment Successful!'),
                    __('You have successfully made the payment'),
                    __('Congratulations!'),
                    $gateway->slug ?? 'mpesa',
                    'Paid',
                    $order->amount,
                    'subscription',
                    $order,
                    $duration
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Subscription payment notice failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
