<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OwnerWallet;
use App\Models\Package;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CommissionService
{
    /**
     * Minimum commission floor — overrides all other logic for marketplace.
     */
    const MINIMUM_COMMISSION = 3.0;

    /**
     * Flat commission rate for rent transaction-model owners.
     */
    const RENT_COMMISSION_RATE = 1.0;

    // ──────────────────────────────────────────────────────────
    // MARKETPLACE
    // ──────────────────────────────────────────────────────────

    /**
     * Get the effective commission rate for a product given an owner's package.
     * Formula: MAX(base_commission + markup - discount, MINIMUM_COMMISSION)
     */
    public function effectiveRate(Product $product, int $ownerUserId): float
    {
        $baseCommission = $product->productCategory?->base_commission ?? 0;
        $package        = $this->ownerPackage($ownerUserId);

        $markup   = $package?->commission_markup   ?? 3.0;
        $discount = $package?->commission_discount ?? 0.0;

        $effective = $baseCommission + $markup - $discount;

        return max($effective, self::MINIMUM_COMMISSION);
    }

    /**
     * An order's rates, line by line: each line at its own category's rate, weighted by what the line was
     * charged (a mixed cart used to pay the FIRST product's rate on everything). Returns
     * ['rate' => our % of the order, 'affiliate_rate' => the affiliate's % of our commission, weighted the
     * same way]. One line gives exactly that product's rates.
     *
     * @return array{rate: float, affiliate_rate: float}
     */
    public function orderRates(ProductOrder $order, int $ownerUserId): array
    {
        $charged = 0.0;
        $ours    = 0.0;
        $theirs  = 0.0;
        foreach ($order->orderItems as $item) {
            if (! $item->product) {
                continue;
            }
            [$rate, $affiliateRate] = $this->lineRates($item, $ownerUserId);
            $amount = $item->chargedUnitPrice() * max(1, (int) $item->quantity);
            $cut    = $amount * $rate / 100;
            $charged += $amount;
            $ours    += $cut;
            $theirs  += $cut * $affiliateRate;
        }

        if ($charged <= 0) {
            $first = $order->orderItems->first()?->product;

            return [
                'rate'           => $first ? $this->effectiveRate($first, $ownerUserId) : self::MINIMUM_COMMISSION,
                'affiliate_rate' => (float) ($first?->productCategory->affiliate_commission ?? 0),
            ];
        }

        return ['rate' => $ours / $charged * 100, 'affiliate_rate' => $ours > 0 ? $theirs / $ours : 0.0];
    }

    /**
     * A line's [our %, the affiliate's % of our commission]: the rates frozen when the payment arrived
     * (freezeRates), or, for a line paid before rates were frozen, the rates as they are now.
     */
    private function lineRates($item, int $ownerUserId): array
    {
        if ($item->commission_rate !== null) {
            return [(float) $item->commission_rate, (float) ($item->affiliate_rate ?? 0)];
        }

        return [
            $this->effectiveRate($item->product, $ownerUserId),
            (float) ($item->product->productCategory->affiliate_commission ?? 0),
        ];
    }

    /**
     * Freeze each line's rates at the moment the payment arrives: the sale's terms. Release can come days
     * later (confirm receipt, or the return window); by then the owner may have changed plan (or let it
     * lapse), moved the product to another category, or an admin may have changed a category's rate, and
     * none of that may change what this sale pays. Lines already frozen are left alone.
     */
    public function freezeRates(ProductOrder $order): void
    {
        $ownerUserId = $this->sellerUserId($order);
        if (! $ownerUserId) {
            return;
        }
        $order->loadMissing('orderItems.product.productCategory');
        foreach ($order->orderItems as $item) {
            if ($item->commission_rate !== null || ! $item->product) {
                continue;
            }
            $item->forceFill([
                'commission_rate' => $this->effectiveRate($item->product, $ownerUserId),
                'affiliate_rate'  => (float) ($item->product->productCategory->affiliate_commission ?? 0),
            ])->save();
        }
    }

    /** users.id of the order's seller (products.owner_user_id holds owners.id). */
    private function sellerUserId(ProductOrder $order): ?int
    {
        $ownerId = $order->orderItems->first()?->product?->owner_user_id;
        $userId  = $ownerId ? \App\Models\Owner::whereKey($ownerId)->value('user_id') : null;

        return $userId ? (int) $userId : null;
    }

    /**
     * Calculate commission breakdown for a given gross amount and rate.
     *
     * @return array ['commission_rate' => float, 'commission_amount' => float, 'net_amount' => float]
     */
    public function calculate(float $grossAmount, float $rate): array
    {
        $commissionAmount = round($grossAmount * ($rate / 100), 2);
        $netAmount        = round($grossAmount - $commissionAmount, 2);

        return [
            'commission_rate'   => $rate,
            'commission_amount' => $commissionAmount,
            'net_amount'        => $netAmount,
        ];
    }

    /**
     * ESCROW — hold a paid order's proceeds with the platform. Called when the order is PAID:
     * the owner is NOT credited yet (best-practice marketplace escrow), so a refund before
     * delivery is trivial. Release happens on buyer-confirm or window-close via releaseSettlement().
     * leaves legacy pre-escrow orders (already credited under the old immediate model) alone.
     */
    public function holdOnPayment(ProductOrder $order): void
    {
        if ($order->settlement_status === null && ! $this->alreadyCredited($order)) {
            $order->forceFill(['settlement_status' => SETTLEMENT_STATUS_HELD])->save();

            // The sale's terms are the ones in force now, when the money arrived. paid_at = that moment: the
            // affiliate window is measured to it. Written apart from the HELD save above, inside this guard, so
            // a missing column (a payment landing between a deploy's pull and its migrate) can never stop the
            // money hold itself. Ledger 2026-12-26.
            try {
                $stamp = now();
                if (ProductOrder::whereKey($order->id)->whereNull('paid_at')->update(['paid_at' => $stamp]) === 1) {
                    // in memory only (no refresh: a caller's unsaved changes on $order must survive)
                    $order->forceFill(['paid_at' => $stamp])->syncOriginalAttribute('paid_at');
                }
            } catch (\Throwable $e) {
                Log::error('Marketplace paid_at stamp failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
            try {
                $this->freezeRates($order);
            } catch (\Throwable $e) {
                Log::error('Marketplace rate freeze failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            // Seller-side dispatch alert — fires exactly once here (the null→HELD transition is the
            // single authoritative "paid & awaiting fulfilment" point across every payment path).
            // Queued + self-contained; never let a notification failure disturb the money hold.
            try {
                \App\Jobs\SendSellerDispatchAlertJob::dispatch($order->id);
            } catch (\Throwable $e) {
                Log::error('Seller dispatch alert dispatch failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * ESCROW — release held proceeds to the owner: credit the wallet + book the platform/affiliate
     * commission, exactly once, then stamp the order released. Delivery no longer releases directly;
     * release happens when the buyer CONFIRMS receipt (fast-path) or the return window CLOSES
     * (auto-release), so held funds cover an in-window refund with no clawback. A refunded or
     * already-released order is a no-op. Legacy orders (settlement_status null) also release cleanly.
     */
    public function releaseSettlement(ProductOrder $order): ?WalletTransaction
    {
        return DB::transaction(function () use ($order) {
            // Decide on the row as it is NOW, locked: the caller may have loaded it before a refund
            // finished, and releasing then would pay the owner for a sale the buyer got back.
            $now = ProductOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $now
                || in_array($now->settlement_status, [SETTLEMENT_STATUS_RELEASED, SETTLEMENT_STATUS_REFUNDED], true)
                || $now->refundInPlay()) { // incl. a FAILED refund: approved, awaiting the admin's retry
                return null;
            }

            $wt = $this->processOrderCommission($order);

            $order->forceFill([
                'settlement_status'      => SETTLEMENT_STATUS_RELEASED,
                'settlement_released_at' => now(),
            ])->save();

            return $wt;
        });
    }

    /**
     * Did this order's money actually reach us? payment_status can't answer that: an owner marking an
     * order delivered sets it to paid. Money is only ever HELD by a confirmed payment.
     */
    public function moneyReceived(ProductOrder $order): bool
    {
        return in_array($order->settlement_status, [SETTLEMENT_STATUS_HELD, SETTLEMENT_STATUS_RELEASED], true)
            || $this->alreadyCredited($order);
    }

    /** Has this order already been credited to the owner's wallet? */
    public function alreadyCredited(ProductOrder $order): bool
    {
        return WalletTransaction::where('product_order_id', $order->id)
            ->where('type', 'credit')
            ->where('transaction_source', 'marketplace')
            ->exists();
    }

    /**
     * Process commission for a completed product order — the RELEASE step (credit owner wallet
     * net + book platform/affiliate commission). Called from releaseSettlement() on buyer-confirm / window-close.
     *
     * Owner resolution: products.owner_user_id = owners.id (primary key)
     * So we must do Owner::find() first to get the actual users.id.
     *
     * Idempotent — safe to call multiple times, will not double-process.
     */
    public function processOrderCommission(ProductOrder $order): WalletTransaction
    {
        return DB::transaction(function () use ($order) {
        // Serialize per-order so concurrent payment callbacks (an M-Pesa webhook retry racing
        // the verify fallback / another caller) can't both credit: the second waits for the
        // first, then finds the existing credit row and returns it. Makes the method genuinely
        // idempotent regardless of caller — the counterpart to reverseOrderCommission().
        \App\Models\ProductOrder::whereKey($order->id)->lockForUpdate()->first();

        $existingCredit = WalletTransaction::where('product_order_id', $order->id)
            ->where('type', 'credit')
            ->where('transaction_source', 'marketplace')
            ->first();
        if ($existingCredit) {
            return $existingCredit; // already processed — never double-credit
        }

        // Resolve owner from the first order item's product
        $firstProduct = $order->orderItems->first()?->product;
        if (!$firstProduct) {
            throw new \Exception("Cannot process commission: no products found on order #{$order->id}");
        }

        // products.owner_user_id stores owners.id (NOT users.id)
        // Must look up Owner first to get the correct users.id for the wallet
        $ownerRecord = \App\Models\Owner::find($firstProduct->owner_user_id);
        if (!$ownerRecord) {
            throw new \Exception("Cannot process commission: owner record not found for order #{$order->id} (owner_user_id={$firstProduct->owner_user_id})");
        }
        $ownerUserId = $ownerRecord->user_id; // this is the correct users.id

        // Calculate commission: every line at its own category's rate, on what was charged.
        $grossAmount = (float) $order->transaction_amount;
        $rate        = $this->orderRates($order, $ownerUserId)['rate'];
        $breakdown   = $this->calculate($grossAmount, $rate);

        // Get or create wallet
        $wallet = OwnerWallet::forUser($ownerUserId);

        // Credit wallet
        $wallet->increment('balance', $breakdown['net_amount']);

        // Log transaction
        $walletTransaction = WalletTransaction::create([
            'owner_wallet_id'    => $wallet->id,
            'product_order_id'   => $order->id,
            'invoice_order_id'   => null,
            'transaction_source' => 'marketplace',
            'gross_amount'       => $grossAmount,
            'commission_rate'    => $breakdown['commission_rate'],
            'commission_amount'  => $breakdown['commission_amount'],
            'net_amount'         => $breakdown['net_amount'],
            'type'               => 'credit',
            'description'        => "Marketplace sale — Order #{$order->order_id}",
        ]);

        // ── Affiliate commission (a share of OUR commission, like rent) ──
        try {
            app(\App\Services\AffiliateCommissionService::class)
                ->handleMarketplaceCommission($order, $breakdown['commission_amount']);
        } catch (\Exception $e) {
            Log::error('Affiliate marketplace commission failed', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }
        return $walletTransaction;
        });
    }

    /**
     * Reverse a marketplace sale's money when a refund is confirmed — the counter-entry to
     * processOrderCommission. Debits the owner's wallet by the net they were credited and books a
     * matching affiliate reversal. Idempotent (won't double-reverse). If the owner (or affiliate)
     * has already WITHDRAWN those proceeds, the balance simply goes negative — a carried-forward
     * clawback recovered from their future earnings; we never force-claw already-paid-out cash,
     * but the books reconcile. Returns null if there was nothing to reverse.
     */
    public function reverseOrderCommission(ProductOrder $order): ?WalletTransaction
    {
        return DB::transaction(function () use ($order) {
            $original = WalletTransaction::where('product_order_id', $order->id)
                ->where('type', 'credit')
                ->where('transaction_source', 'marketplace')
                ->first();
            if (! $original) {
                return null; // never credited (e.g. unpaid) — nothing to reverse
            }

            // Idempotency: a reversal already exists for this order.
            $alreadyReversed = WalletTransaction::where('product_order_id', $order->id)
                ->where('type', 'refund')
                ->exists();
            if ($alreadyReversed) {
                return null;
            }

            $wallet = OwnerWallet::find($original->owner_wallet_id);
            if ($wallet) {
                // May drive the balance negative if already withdrawn — recovered from future credits.
                $wallet->decrement('balance', $original->net_amount);
            }

            // Store the counter-entry with NEGATIVE amounts so every report that SUMs
            // wallet_transactions untyped (platform commission, GMV, per-owner commission) nets to
            // zero for a refunded sale — otherwise a positive reversal row would DOUBLE-count our
            // commission + GMV instead of reversing them.
            $reversal = WalletTransaction::create([
                'owner_wallet_id'    => $original->owner_wallet_id,
                'product_order_id'   => $order->id,
                'invoice_order_id'   => null,
                'transaction_source' => 'marketplace',
                'gross_amount'       => -1 * abs((float) $original->gross_amount),
                'commission_rate'    => $original->commission_rate,
                'commission_amount'  => -1 * abs((float) $original->commission_amount),
                'net_amount'         => -1 * abs((float) $original->net_amount),
                'type'               => 'refund',
                'description'        => "Refund reversal — Order #{$order->order_id}",
            ]);

            // Reverse the affiliate's cut too (secondary — never block the owner reversal on it).
            try {
                app(\App\Services\AffiliateCommissionService::class)->reverseMarketplaceCommission($order);
            } catch (\Throwable $e) {
                Log::error('Affiliate marketplace reversal failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            return $reversal;
        });
    }

    // ──────────────────────────────────────────────────────────
    // MARKETPLACE REFUNDS (escrow-aware, admin-green-lit B2C to the buyer)
    // ──────────────────────────────────────────────────────────

    /**
     * A refund is requested (buyer wants their money back, or the owner can't fulfil). This only
     * QUEUES it for admin approval — money never moves without an admin green-light. Idempotent.
     */
    public function requestRefund(ProductOrder $order): void
    {
        // One conditional write: a stale page must not put a refund that is already being sent (or done)
        // back in the queue, where it could be approved and paid a second time.
        ProductOrder::whereKey($order->id)
            ->where(fn ($q) => $q->whereNull('refund_status')
                ->orWhereNotIn('refund_status', [REFUND_STATUS_PROCESSING, REFUND_STATUS_REFUNDED]))
            ->update([
                'payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING,
                'refund_status'  => REFUND_STATUS_REQUESTED,
            ]);
        $order->refresh();
    }

    /**
     * ADMIN green-lights the refund → send the buyer their money back via M-Pesa B2C. The send is
     * fired OUTSIDE any transaction (an accepted request must survive) and the order is left in
     * `processing` until the async B2C ResultURL confirms (handleRefundResult). Retryable from a
     * previously FAILED state. Returns ['ok'=>bool, 'message'=>string].
     */
    public function approveAndSendRefund(ProductOrder $order): array
    {
        if (! in_array($order->refund_status, [REFUND_STATUS_REQUESTED, REFUND_STATUS_FAILED], true)) {
            return ['ok' => false, 'message' => __('This refund is not awaiting approval.')];
        }

        if (! b2cPayoutsAutomated()) {
            return ['ok' => false, 'message' => __('Payouts are manual right now: send the refund by M-Pesa, then mark it refunded with the M-Pesa code.')];
        }

        $phone = $this->refundPhone($order);
        if (empty($phone)) {
            return ['ok' => false, 'message' => __('The buyer has no M-Pesa phone number on file to refund to.')];
        }

        if (! $this->moneyReceived($order)) {
            return ['ok' => false, 'message' => __('We have no record of receiving money for this order, so there is nothing to refund. Decline the request, or check the M-Pesa statement first.')];
        }

        $amount = (float) $order->transaction_amount; // full gross the buyer paid
        if ($amount <= 0) {
            return ['ok' => false, 'message' => __('Nothing to refund on this order.')];
        }

        // Claim it BEFORE sending: a second click (or a decline at the same moment) must not refund twice.
        // Our reference goes on with the claim, so M-Pesa's result can always be matched to this order.
        $reference = \App\Services\Payment\MpesaB2CService::newReference();
        $claimed = ProductOrder::whereKey($order->id)
            ->whereIn('refund_status', [REFUND_STATUS_REQUESTED, REFUND_STATUS_FAILED])
            ->update(['refund_status' => REFUND_STATUS_PROCESSING, 'refund_reference' => $reference, 'refund_amount' => $amount]) === 1;
        $order->refresh();
        if (! $claimed) {
            return ['ok' => false, 'message' => __('This refund is not awaiting approval.')];
        }

        $b2c     = \App\Services\Payment\MpesaB2CService::class;
        $result  = app(\App\Services\Payment\MpesaB2CService::class)->send($phone, $amount, 'Marketplace refund #' . $order->order_id, 'MarketplaceRefund', $reference);
        $outcome = $result['outcome'] ?? $b2c::UNKNOWN;

        if (in_array($outcome, [$b2c::REJECTED, $b2c::NOT_SENT], true)) {
            // No money moved: FAILED, retryable (or refund by hand).
            ProductOrder::whereKey($order->id)->where('refund_status', REFUND_STATUS_PROCESSING)
                ->update(['refund_status' => REFUND_STATUS_FAILED, 'refund_reference' => null]);
            $order->refresh();
            Log::warning('Marketplace refund B2C not sent', ['order_id' => $order->id, 'outcome' => $outcome, 'message' => $result['message'] ?? null]);

            return ['ok' => false, 'message' => $outcome === $b2c::REJECTED
                ? __('M-Pesa rejected the refund: ') . ($result['message'] ?? __('unknown error'))
                : __('The refund payout could not be initiated (M-Pesa B2C is not available right now). It has been marked failed: retry, or send it by M-Pesa and mark it refunded.')];
        }

        if (($result['reference'] ?? null) && $result['reference'] !== $reference) {
            $order->forceFill(['refund_reference' => $result['reference']])->save();
        }

        if ($outcome === $b2c::UNKNOWN) {
            // M-Pesa may have taken it: held in progress (never sent again) until its result or a person decides.
            app(\App\Services\Payment\B2CPayoutReconciler::class)->markUnconfirmed($order, 'the answer to the refund request was lost (' . mb_substr((string) ($result['message'] ?? ''), 0, 120) . ')');

            return ['ok' => false, 'message' => __('M-Pesa did not answer clearly, so we cannot tell whether the refund went out. It is held as in progress and will not be sent again. Check the M-Pesa statement; Incidents explains how to settle it.')];
        }

        return ['ok' => true, 'message' => __('Refund payout initiated — awaiting M-Pesa confirmation.')];
    }

    /**
     * MANUAL refund leg (the payout switch's default until Safaricom clears B2C): the admin has sent the
     * buyer's money back by M-Pesa themselves and records the M-Pesa code. Settles exactly like a
     * confirmed B2C refund (same reversal, same buyer notice, same final state). Works in both modes.
     * Returns ['ok' => bool, 'message' => string].
     */
    public function markRefundedByHand(ProductOrder $order, string $mpesaCode): array
    {
        $mpesaCode = strtoupper(trim($mpesaCode));
        if (! preg_match('/^[A-Z0-9]{10}$/', $mpesaCode)) {
            return ['ok' => false, 'message' => __('Enter the M-Pesa code of the refund you sent (10 letters and digits).')];
        }
        if (! in_array($order->refund_status, [REFUND_STATUS_REQUESTED, REFUND_STATUS_FAILED], true)) {
            return ['ok' => false, 'message' => __('This refund is not awaiting approval.')];
        }
        if (! $this->moneyReceived($order)) {
            return ['ok' => false, 'message' => __('We have no record of receiving money for this order, so there is nothing to refund. Decline the request, or check the M-Pesa statement first.')];
        }
        if (ProductOrder::where('refund_reference', $mpesaCode)->whereKeyNot($order->id)->exists()) {
            return ['ok' => false, 'message' => __('That M-Pesa code is already recorded on another refund.')];
        }

        // The same claim the B2C leg makes, so a click here and an Approve (or a second admin) can't both act.
        $claimed = ProductOrder::whereKey($order->id)
            ->whereIn('refund_status', [REFUND_STATUS_REQUESTED, REFUND_STATUS_FAILED])
            ->update([
                'refund_status'    => REFUND_STATUS_PROCESSING,
                'refund_reference' => $mpesaCode,
                'refund_amount'    => (float) $order->transaction_amount,
            ]) === 1;
        $order->refresh();
        if (! $claimed) {
            return ['ok' => false, 'message' => __('This refund is not awaiting approval.')];
        }

        $this->handleRefundResult($order, true, $mpesaCode);

        return ['ok' => true, 'message' => __('Refund recorded as sent by hand. The buyer has been told.')];
    }

    /**
     * Where a refund goes: the number that paid (the STK prompt went to it and its PIN approved it),
     * falling back to the buyer's account number for orders placed before it was kept.
     */
    public function refundPhone(ProductOrder $order): ?string
    {
        $paid = trim((string) ($order->payer_phone ?? ''));
        if ($paid !== '') {
            return $paid;
        }

        return \App\Models\User::whereKey($order->user_id)->value('contact_number') ?: null;
    }

    /**
     * Async B2C ResultURL outcome for a refund. Idempotent — only a `processing` refund transitions,
     * so a re-fired Safaricom callback is a no-op. On success we finalize (reverse the owner ledger
     * only if the proceeds were already RELEASED — a held order was never credited, so nothing to
     * claw back); on failure we mark FAILED for admin retry.
     */
    public function handleRefundResult(ProductOrder $order, bool $success, ?string $receipt = null): void
    {
        if ($order->refund_status !== REFUND_STATUS_PROCESSING) {
            return;
        }

        // A result and a timeout callback can land together: only the one that flips the status acts.
        $claimed = ProductOrder::whereKey($order->id)
            ->where('refund_status', REFUND_STATUS_PROCESSING)
            ->update(['refund_status' => $success ? REFUND_STATUS_REFUNDED : REFUND_STATUS_FAILED]) === 1;
        $order->refresh();
        if (! $claimed || ! $success) {
            return;
        }

        // Reverse the owner/platform/affiliate ledger ONLY if proceeds were released (or a legacy
        // order was credited under the old immediate model). A held order was never credited.
        $reversed = false;
        if ($order->settlement_status === SETTLEMENT_STATUS_RELEASED || $this->alreadyCredited($order)) {
            try {
                $this->reverseOrderCommission($order);
                $reversed = true;
            } catch (\Throwable $e) {
                Log::error('Refund ledger reversal failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }

        $order->forceFill([
            'refund_status'     => REFUND_STATUS_REFUNDED,
            'settlement_status' => SETTLEMENT_STATUS_REFUNDED,
            'payment_status'    => PRODUCT_ORDER_STATUS_CANCELLED,
            'order_status'      => ORDER_STATUS_CANCELLED,
            'refund_reference'  => $receipt ?: $order->refund_reference,
            'refunded_at'       => now(),
        ])->save();

        // Tell the buyer the money has actually landed.
        try {
            \App\Jobs\SendOrderStatusNotificationJob::dispatch(
                $order,
                (object) [
                    'subject' => __('Refund completed for order #:id', ['id' => $order->order_id]),
                    'title'   => __('Refund completed'),
                    'message' => __('Your refund for order #:id has been sent to your M-Pesa. Thank you.', ['id' => $order->order_id]),
                ],
                (object) [
                    'title' => __('Refund completed'),
                    'body'  => __('Your refund for order #:id has been sent to your M-Pesa.', ['id' => $order->order_id]),
                    'url'   => route('tenant.order.index'),
                ],
            );
        } catch (\Throwable $e) {
            Log::error('Refund completion notification failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        // If the owner had already been paid, their wallet was just clawed back — tell them, since
        // it's a debit they didn't initiate at this moment (a held/unreleased order needs no notice).
        if ($reversed) {
            try {
                $ownerRecord = \App\Models\Owner::find($order->orderItems->first()?->product?->owner_user_id);
                if ($ownerRecord && $ownerRecord->user_id) {
                    // The bell INNER-JOINs users on sender_id, so a null sender is created-but-hidden;
                    // this is a system wallet-reversal notice → use an admin as the system sender.
                    $systemSender = \App\Models\User::where('role', USER_ROLE_ADMIN)->min('id');
                    addNotification(
                        __('Marketplace refund reversed'),
                        __('A refund on order #:id was issued to the buyer, so its proceeds were reversed from your wallet.', ['id' => $order->order_id]),
                        route('owner.order.index'),
                        null,
                        $ownerRecord->user_id,
                        $systemSender ? (int) $systemSender : null,
                    );
                }
            } catch (\Throwable $e) {
                Log::error('Refund owner notification failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }
    }

    // ──────────────────────────────────────────────────────────
    // RENT
    // ──────────────────────────────────────────────────────────

    /**
     * Process commission for a completed rent payment.
     *
     * Owner resolution: invoices.owner_user_id = users.id (directly)
     * No Owner model lookup needed — use the value directly with OwnerWallet::forUser().
     *
     * Idempotent — safe to call multiple times, will not double-process.
     */
    public function processRentCommission(Order $order): WalletTransaction
    {
        // Resolve invoice using order->invoice_id (reliable)
        $invoice = $order->invoice ?? \App\Models\Invoice::find($order->invoice_id);
        if (!$invoice) {
            throw new \Exception("Cannot process rent commission: invoice not found on order #{$order->id}");
        }

        // invoices.owner_user_id stores users.id directly (confirmed by DB inspection)
        // No Owner::find() needed — use directly with OwnerWallet::forUser()
        $ownerUserId = $invoice->owner_user_id;
        if (!\App\Models\User::where('id', $ownerUserId)->exists()) {
            throw new \Exception("Cannot process rent commission: owner user {$ownerUserId} not found for order #{$order->id}");
        }

        // Flat 1% rent commission. This method is reached ONLY for transaction-
        // mode owners: every call site gates on ownerIsTransactionModel($invoice)
        // because only then does rent route to the Centresidence M-Pesa account
        // where the fee is levied. The gate lives at checkout (the routing
        // decision), NOT here — do not re-check the owner's current mode, which
        // can change between checkout and the payment callback after the money
        // has already landed in the company account.
        $grossAmount      = (float) $order->transaction_amount;
        $rate             = self::RENT_COMMISSION_RATE;
        // The 1% applies to the RENT portion only. In transaction mode every tenant
        // payment routes to the company account, but late fees, deposits and other
        // charges are not commissionable — only rent is. A pure non-rent payment
        // therefore carries zero commission and is credited to the owner in full.
        $rentPortion      = min((float) $invoice->rentPortion(), $grossAmount);
        $commissionAmount = round($rentPortion * ($rate / 100), 2);
        $netAmount        = round($grossAmount - $commissionAmount, 2);

        // Get or create wallet
        $wallet = OwnerWallet::forUser($ownerUserId);

        // The balance and its ledger line move together or not at all: a failure between the two used
        // to leave the wallet credited with no line behind it (books:check "wallet_ledger").
        $walletTransaction = DB::transaction(function () use ($wallet, $order, $grossAmount, $rate, $commissionAmount, $netAmount, $invoice) {
            $wallet->increment('balance', $netAmount);

            return WalletTransaction::create([
                'owner_wallet_id'    => $wallet->id,
                'product_order_id'   => null,
                'invoice_order_id'   => $order->id,
                'transaction_source' => 'rent',
                'gross_amount'       => $grossAmount,
                'commission_rate'    => $rate,
                'commission_amount'  => $commissionAmount,
                'net_amount'         => $netAmount,
                'type'               => 'credit',
                'description'        => "payment — Invoice #{$invoice->invoice_no}",
            ]);
        });

        // ── Affiliate commission (15% of our 1%) ───────────────────
        try {
            app(\App\Services\AffiliateCommissionService::class)->handleRentCommission($order);
        } catch (\Exception $e) {
            Log::error('Affiliate rent commission failed', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }
        return $walletTransaction;
    }

    // ──────────────────────────────────────────────────────────
    // SHARED HELPERS
    // ──────────────────────────────────────────────────────────

    /**
     * Preview commission for display in UI (no DB writes).
     */
    public function preview(float $price, float $baseCommission, int $ownerUserId): array
    {
        $package  = $this->ownerPackage($ownerUserId);
        $markup   = $package?->commission_markup   ?? 3.0;
        $discount = $package?->commission_discount ?? 0.0;

        $effective        = max($baseCommission + $markup - $discount, self::MINIMUM_COMMISSION);
        $commissionAmount = round($price * ($effective / 100), 2);
        $netAmount        = round($price - $commissionAmount, 2);

        return [
            'base_commission'   => $baseCommission,
            'markup'            => $markup,
            'discount'          => $discount,
            'effective_rate'    => $effective,
            'commission_amount' => $commissionAmount,
            'net_amount'        => $netAmount,
            'price'             => $price,
        ];
    }

    /**
     * Get the active package for an owner user.
     * Falls back to the default/free package if none found.
     */
    private function ownerPackage(int $ownerUserId): ?Package
    {
        // Only a LIVE (unexpired) plan earns its markup/discount. Previously this ignored end_date,
        // so a lapsed paid owner kept their paid-tier marketplace rate indefinitely. A lapsed owner
        // (any size) pays the Free plan's rate — the least favourable catalog rate, not a penalty.
        $current = ownerCurrentPackage($ownerUserId);
        if ($current) {
            return Package::find($current->package_id);
        }

        return defaultFreePackage() ?? Package::where('is_default', 1)->first();
    }
}