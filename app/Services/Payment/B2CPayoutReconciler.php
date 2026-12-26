<?php

namespace App\Services\Payment;

use App\Jobs\SendWalletNotificationJob;
use App\Models\AffiliateWithdrawal;
use App\Models\ProductOrder;
use App\Models\ReferralPayout;
use App\Models\SystemIncident;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One place that decides an M-Pesa B2C payout, whoever brings the news: the ResultURL callback, the
 * QueueTimeOut callback, or a person with the statement in hand (payouts:settle). Four payouts ride
 * this rail: owner withdrawals, affiliate withdrawals, marketplace refunds and referral rewards.
 *
 * The rule (money sweep round 2, 2026-12-26): only a DEFINITE answer moves a payout out of "in
 * progress". A result callback is definite. A queue timeout is not: M-Pesa says it did not process the
 * request in time, not that the money did not move, so treating it as failed (balance restored, retry
 * allowed) could pay twice. A timeout, like a send whose answer was lost, leaves the payout in progress
 * and opens a critical incident for a person to check the statement.
 */
class B2CPayoutReconciler
{
    public const KINDS = [
        'owner-withdrawal'     => WithdrawalRequest::class,
        'affiliate-withdrawal' => AffiliateWithdrawal::class,
        'refund'               => ProductOrder::class,
        'referral'             => ReferralPayout::class,
    ];

    /** The payout a callback is about, by the references it carries. */
    public function find(array $refs): ?Model
    {
        $refs = array_values(array_filter($refs));
        if ($refs === []) {
            return null;
        }

        return AffiliateWithdrawal::whereIn('mpesa_reference', $refs)->first()
            ?? WithdrawalRequest::whereIn('mpesa_reference', $refs)->first()
            ?? ProductOrder::whereIn('refund_reference', $refs)->first()
            ?? ReferralPayout::whereIn('mpesa_reference', $refs)->first();
    }

    public function kind(Model $payout): string
    {
        return array_search(get_class($payout), self::KINDS, true) ?: class_basename($payout);
    }

    /** How people call it (alert titles keep the wording they had before the move). */
    public function label(Model $payout): string
    {
        return [
            'owner-withdrawal'     => 'owner withdrawal',
            'affiliate-withdrawal' => 'affiliate withdrawal',
            'refund'               => 'marketplace refund',
            'referral'             => 'referral payout',
        ][$this->kind($payout)] ?? $this->kind($payout);
    }

    /** What our books say happened to a decided payout: true = paid, false = not paid; null while in progress. */
    public function recordedPaid(Model $payout): ?bool
    {
        if ($this->inFlight($payout)) {
            return null;
        }

        return match (true) {
            $payout instanceof WithdrawalRequest   => $payout->status === 'approved',
            $payout instanceof AffiliateWithdrawal => (int) $payout->status === AFFILIATE_WITHDRAWAL_APPROVED,
            $payout instanceof ProductOrder        => $payout->refund_status === REFUND_STATUS_REFUNDED,
            $payout instanceof ReferralPayout      => $payout->status === ReferralPayout::STATUS_PAID,
            default                                => false,
        };
    }

    /**
     * M-Pesa's definite result arrived for a payout that was ALREADY decided (by an earlier callback, or by a
     * person with payouts:settle). The same answer again is a harmless repeat. A different answer means our
     * books are wrong: paid but recorded as not paid (its balance went back, or a refund may be sent again:
     * paid twice), or recorded as paid but M-Pesa says it failed (the person never got the money). Critical.
     */
    public function reportContradiction(Model $payout, bool $success, ?string $receipt, ?string $resultDesc): void
    {
        $payout->refresh();
        $recorded = $this->recordedPaid($payout);
        if ($recorded === null || $recorded === $success) {
            return;
        }
        $what = ucfirst($this->label($payout)) . ' #' . $payout->getKey();
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                SystemIncident::TYPE_PAYOUT_FAILURE,
                SystemIncident::SEVERITY_CRITICAL,
                'M-Pesa result contradicts the books (' . $this->label($payout) . ')',
                $success
                    ? $what . ' is recorded as NOT paid, but M-Pesa now confirms it was paid (receipt ' . ($receipt ?: '?') . '). If it was sent again, or its balance returned, the money went out twice: recover it, and correct the record.'
                    : $what . ' is recorded as PAID, but M-Pesa now says it failed (' . ($resultDesc ?: 'no description') . '). Check the M-Pesa statement: the person may never have received the money.',
                ['kind' => $this->kind($payout), 'ref_id' => $payout->getKey(), 'mpesa_says_paid' => $success, 'receipt' => $receipt],
                SystemIncident::TYPE_PAYOUT_FAILURE . ':contradiction:' . $this->kind($payout) . ':' . $payout->getKey()
            );
        } catch (\Throwable $e) {
            Log::critical('B2C contradiction could not be reported', ['id' => $payout->getKey(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * M-Pesa confirms a PAYMENT OUT that matches no payout on record (a refund retried under a new reference
     * after being wrongly closed as failed, or a record changed by hand). Money left the account with nothing to
     * show for it: critical. (An unmatched FAILURE moved no money and is only logged.)
     */
    public function reportUnmatchedSuccess(array $refs, ?string $receipt): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                SystemIncident::TYPE_PAYOUT_FAILURE,
                SystemIncident::SEVERITY_CRITICAL,
                'M-Pesa paid out money that matches no record',
                'M-Pesa confirmed a B2C payment (receipt ' . ($receipt ?: '?') . ', references ' . implode(', ', $refs) . ') that matches no withdrawal, refund or reward on record. Find it on the M-Pesa statement: it may be a payout sent twice.',
                ['refs' => $refs, 'receipt' => $receipt],
                SystemIncident::TYPE_PAYOUT_FAILURE . ':unmatched:' . ($receipt ?: implode(',', $refs))
            );
        } catch (\Throwable $e) {
            Log::critical('Unmatched B2C payout could not be reported', ['refs' => $refs, 'error' => $e->getMessage()]);
        }
    }

    /**
     * How long a payout must have been waiting before a person may decide it by hand. M-Pesa normally answers
     * within a minute. Deciding "not paid" while its answer is still on the way could send the money twice
     * (a contradiction alert would follow, but the money would already be out). Ledger 2026-12-26.
     */
    public const HAND_SETTLE_AFTER_MINUTES = 10;

    /**
     * A person decides an unconfirmed payout from the M-Pesa statement: $receipt = it went out (the code on
     * the statement), null = it did not. ONE path for the screen (Admin\PayoutsWaitingController) and the
     * command (payouts:settle), so both refuse the same things: a payout already decided, one still inside
     * the wait, a malformed code, or a code already recorded on another payout (one M-Pesa payment can't pay
     * two records). Applies through resolve(), the same path as M-Pesa's own result.
     * Returns ['ok' => bool, 'message' => string].
     */
    public function settleByHand(Model $payout, ?string $receipt, ?int $byUserId, string $via): array
    {
        $receipt = $receipt !== null ? strtoupper(trim($receipt)) : null;
        if ($receipt !== null && ! preg_match('/^[A-Z0-9]{10}$/', $receipt)) {
            return ['ok' => false, 'message' => __('":code" doesn\'t look like an M-Pesa receipt code (10 letters and digits).', ['code' => $receipt])];
        }
        $payout->refresh();
        if (! $this->inFlight($payout)) {
            return ['ok' => false, 'message' => __('This payout already has an outcome; nothing was changed.')];
        }
        $waited = $payout->updated_at ? $payout->updated_at->diffInMinutes(now(), true) : PHP_INT_MAX;
        if ($waited < self::HAND_SETTLE_AFTER_MINUTES) {
            return ['ok' => false, 'message' => __('Sent :n minutes ago: M-Pesa usually answers within a minute, and deciding it now could pay twice if its answer is still on the way. Try again after :wait minutes.', ['n' => (int) $waited, 'wait' => self::HAND_SETTLE_AFTER_MINUTES])];
        }
        if ($receipt !== null && $this->receiptUsedElsewhere($receipt, $payout)) {
            return ['ok' => false, 'message' => __('M-Pesa code :code is already recorded on another payout.', ['code' => $receipt])];
        }

        $this->resolve($payout, $receipt !== null, $receipt,
            $receipt !== null ? 'Settled by hand from the M-Pesa statement' : 'Not on the M-Pesa statement (settled by hand)', 'manual');
        $payout->refresh();
        if ($this->inFlight($payout)) {
            return ['ok' => false, 'message' => __('Nothing changed: it may have been decided at the same moment. Reload to see its state.')];
        }

        Log::notice('B2C payout settled by hand', ['kind' => $this->kind($payout), 'id' => $payout->getKey(), 'paid' => $receipt !== null, 'receipt' => $receipt, 'by_user_id' => $byUserId, 'via' => $via]);
        SystemIncident::where('dedup_key', $this->unconfirmedKey($payout))->whereNull('resolved_by')->update(['resolved_by' => $byUserId]);

        return ['ok' => true, 'message' => $receipt !== null
            ? __(':what #:id marked paid (M-Pesa :code).', ['what' => ucfirst($this->label($payout)), 'id' => $payout->getKey(), 'code' => $receipt])
            : __(':what #:id marked not paid.', ['what' => ucfirst($this->label($payout)), 'id' => $payout->getKey()])];
    }

    private function receiptUsedElsewhere(string $receipt, Model $payout): bool
    {
        $others = [
            [WithdrawalRequest::class, 'mpesa_reference'], [WithdrawalRequest::class, 'transaction_id'], [AffiliateWithdrawal::class, 'transaction_id'],
            [AffiliateWithdrawal::class, 'mpesa_reference'], [ProductOrder::class, 'refund_reference'],
            [ReferralPayout::class, 'transaction_id'], [ReferralPayout::class, 'mpesa_reference'],
        ];
        foreach ($others as [$class, $column]) {
            $q = $class::where($column, $receipt);
            if (get_class($payout) === $class) {
                $q->whereKeyNot($payout->getKey());
            }
            if ($q->exists()) {
                return true;
            }
        }

        return false;
    }

    /** How many payouts are waiting for M-Pesa (the menu badge): plain counts, no rows loaded. */
    public function waitingCount(): int
    {
        return WithdrawalRequest::where('status', 'processing')->count()
            + AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PROCESSING)->count()
            + ProductOrder::where('refund_status', REFUND_STATUS_PROCESSING)->count()
            + ReferralPayout::where('status', ReferralPayout::STATUS_PROCESSING)->count();
    }

    /**
     * Every payout waiting for M-Pesa's answer, oldest first, for the admin screen.
     * Each row: kind, label, payout, who, phone, amount, reference, since, settleable.
     */
    public function waiting(): array
    {
        $rows = [];
        $add  = function (Model $p, ?string $who, ?string $phone, float $amount) use (&$rows) {
            $rows[] = [
                'kind' => $this->kind($p), 'label' => $this->label($p), 'payout' => $p, 'who' => $who ?: '—',
                'phone' => $phone ?: '—', 'amount' => $amount, 'reference' => $this->reference($p),
                'since' => $p->updated_at,
                'settleable' => ! $p->updated_at || $p->updated_at->diffInMinutes(now(), true) >= self::HAND_SETTLE_AFTER_MINUTES,
            ];
        };
        foreach (WithdrawalRequest::with('wallet.user')->where('status', 'processing')->get() as $p) {
            $add($p, $p->wallet?->user?->name, $p->phone, (float) $p->amount);
        }
        foreach (AffiliateWithdrawal::with('affiliate.user')->where('status', AFFILIATE_WITHDRAWAL_PROCESSING)->get() as $p) {
            $add($p, $p->affiliate?->user?->name, $p->phone, (float) $p->amount);
        }
        $commission = app(\App\Services\CommissionService::class);
        foreach (ProductOrder::where('refund_status', REFUND_STATUS_PROCESSING)->get() as $p) {
            $add($p, \App\Models\User::whereKey($p->user_id)->value('first_name') . ' (order ' . $p->order_id . ')', $commission->refundPhone($p), (float) ($p->refund_amount ?: $p->transaction_amount));
        }
        foreach (ReferralPayout::where('status', ReferralPayout::STATUS_PROCESSING)->get() as $p) {
            $add($p, \App\Models\User::whereKey($p->referrer_user_id)->value('first_name'), $p->phone, (float) $p->amount);
        }
        usort($rows, fn ($a, $b) => ($a['since']?->timestamp ?? 0) <=> ($b['since']?->timestamp ?? 0));

        return $rows;
    }

    public function reference(Model $payout): ?string
    {
        return $payout instanceof ProductOrder ? $payout->refund_reference : $payout->mpesa_reference;
    }

    /** Is the payout waiting for M-Pesa's answer? Only then may anything decide it. */
    public function inFlight(Model $payout): bool
    {
        return match (true) {
            $payout instanceof WithdrawalRequest   => $payout->status === 'processing',
            $payout instanceof AffiliateWithdrawal => (int) $payout->status === AFFILIATE_WITHDRAWAL_PROCESSING,
            $payout instanceof ProductOrder        => $payout->refund_status === REFUND_STATUS_PROCESSING,
            $payout instanceof ReferralPayout      => $payout->status === ReferralPayout::STATUS_PROCESSING,
            default                                => false,
        };
    }

    /**
     * A definite answer: paid ($success) or not paid. Idempotent: only an in-flight payout moves, and only
     * the caller that flips its status touches money.
     */
    public function resolve(Model $payout, bool $success, ?string $receipt = null, ?string $resultDesc = null, $resultCode = null): void
    {
        match (true) {
            $payout instanceof AffiliateWithdrawal => $this->affiliateWithdrawal($payout, $success, $receipt, $resultDesc, $resultCode),
            $payout instanceof WithdrawalRequest   => $this->ownerWithdrawal($payout, $success, $resultDesc, $resultCode, $receipt),
            $payout instanceof ProductOrder        => app(\App\Services\CommissionService::class)->handleRefundResult($payout, $success, $receipt),
            $payout instanceof ReferralPayout      => app(\App\Services\LandlordReferralService::class)->reconcilePayout($payout, $success, $receipt, $resultDesc),
            default                                => null,
        };

        $this->clearUnconfirmed($payout);
    }

    /**
     * No definite answer (a queue timeout, or a send whose answer was lost). Nothing moves: the payout
     * stays in progress, so the balance stays reserved and nobody can send it again. A person checks
     * the M-Pesa statement for the reference and settles it with payouts:settle; a late result callback
     * still settles it on its own.
     */
    public function markUnconfirmed(Model $payout, string $why): void
    {
        $kind = $this->kind($payout);
        $ref  = $this->reference($payout) ?: '(none)';
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                SystemIncident::TYPE_PAYOUT_FAILURE,
                SystemIncident::SEVERITY_CRITICAL,
                'M-Pesa payout not confirmed (' . $this->label($payout) . ')',
                ucfirst(str_replace('-', ' ', $kind)) . ' #' . $payout->getKey() . ': ' . $why . '. It may or may not have been paid, so it is held as in progress and cannot be sent again. '
                    . 'Look for reference ' . $ref . ' on the M-Pesa statement, then record what it shows on Wallets & Withdrawals → Waiting for M-Pesa, or run: php artisan payouts:settle ' . $kind . ' ' . $payout->getKey()
                    . ' --paid=RECEIPT --force (it went out) or --failed --force (it did not). A late M-Pesa result settles it on its own.',
                ['kind' => $kind, 'ref_id' => $payout->getKey(), 'reference' => $ref, 'why' => $why],
                $this->unconfirmedKey($payout)
            );
        } catch (\Throwable $e) {
            Log::critical('Unconfirmed B2C payout could not be reported', ['kind' => $kind, 'id' => $payout->getKey(), 'error' => $e->getMessage()]);
        }
    }

    private function unconfirmedKey(Model $payout): string
    {
        return SystemIncident::TYPE_PAYOUT_FAILURE . ':unconfirmed:' . $this->kind($payout) . ':' . $payout->getKey();
    }

    /** Once decided, the "not confirmed" alert for this payout has done its job. */
    private function clearUnconfirmed(Model $payout): void
    {
        try {
            $payout->refresh();
            if ($this->inFlight($payout)) {
                return;
            }
            SystemIncident::where('dedup_key', $this->unconfirmedKey($payout))
                ->where('status', '!=', SystemIncident::STATUS_RESOLVED)
                ->get()
                ->each(fn (SystemIncident $i) => $i->forceFill([
                    'status'      => SystemIncident::STATUS_RESOLVED,
                    'resolved_at' => now(),
                ])->save());
        } catch (\Throwable $e) {
            // an alert that stays open is harmless; never disturb the payout over it
        }
    }

    /**
     * Reconcile an affiliate B2C payout. Idempotent: only an in-flight (PROCESSING)
     * withdrawal is acted on. A FAILED payout needs no ledger reversal - the balance
     * simply stops reserving it (see getReservedWithdrawals).
     */
    private function affiliateWithdrawal(AffiliateWithdrawal $withdrawal, bool $success, $transactionId, $resultDesc, $resultCode): void
    {
        if ((int) $withdrawal->status !== AFFILIATE_WITHDRAWAL_PROCESSING) {
            return; // already reconciled, or was never in-flight
        }

        $recipient = $withdrawal->affiliate?->user;

        if ($success) {
            if (! $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PROCESSING, [
                'status'         => AFFILIATE_WITHDRAWAL_APPROVED,
                'transaction_id' => $transactionId,
                'processed_at'   => now(),
            ])) {
                return; // another callback settled it first
            }

            if ($recipient) {
                $emailData = (object) [
                    'subject' => __('Withdrawal completed — :amount', ['amount' => currencyPrice($withdrawal->amount)]),
                    'message' => __('Your withdrawal of :amount has been sent to your M-Pesa and confirmed. M-Pesa ref: :ref.', ['amount' => currencyPrice($withdrawal->amount), 'ref' => $transactionId ?: '—']),
                ];
                $notificationData = (object) [
                    'title' => __('Withdrawal completed'),
                    'body'  => __(':amount has been paid to your M-Pesa.', ['amount' => currencyPrice($withdrawal->amount)]),
                    'url'   => route('affiliate.commissions.index', ['tab' => 'withdrawals']),
                ];
                // SMS on the PAID event (parity with owners) — the affiliate's money has landed.
                SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal, true);
            }
            return;
        }

        // Failure -> terminal FAILED; reservation releases automatically -> balance restored.
        $reason = $resultDesc ?: __('code :c', ['c' => $resultCode]);
        if (! $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PROCESSING, [
            'status'       => AFFILIATE_WITHDRAWAL_FAILED,
            'processed_at' => now(),
            'notes'        => trim(($withdrawal->notes ? $withdrawal->notes . "\n" : '') . 'M-Pesa failed: ' . $reason),
        ])) {
            return; // another callback settled it first
        }

        if ($recipient) {
            $emailData = (object) [
                'subject' => __('Withdrawal failed — :amount returned', ['amount' => currencyPrice($withdrawal->amount)]),
                'message' => __('Your withdrawal of :amount could not be completed by M-Pesa and the amount has been returned to your available balance. You can request it again.', ['amount' => currencyPrice($withdrawal->amount)]),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal failed'),
                'body'  => __(':amount was returned to your balance.', ['amount' => currencyPrice($withdrawal->amount)]),
                'url'   => route('affiliate.commissions.index', ['tab' => 'withdrawals']),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal, false);
        }

        Log::warning('Affiliate B2C payout failed', [
            'withdrawal_id' => $withdrawal->id,
            'result_code'   => $resultCode,
            'result_desc'   => $resultDesc,
        ]);
    }

    /**
     * Reconcile an owner-wallet B2C payout. Idempotent on the 'processing' status.
     * The owner's balance was debited at request time, so a FAILED payout must refund
     * it (mirrors rejectWithdrawal): restore balance + a credit reversal ledger row.
     */
    private function ownerWithdrawal(WithdrawalRequest $withdrawal, bool $success, $resultDesc, $resultCode, ?string $receipt = null): void
    {
        if ($withdrawal->status !== 'processing') {
            return; // already reconciled, or was never in-flight
        }

        $recipient = $withdrawal->wallet?->user;

        if ($success) {
            // The M-Pesa receipt is kept: without it a paid owner payout can't be matched to the statement (ledger 2026-12-26).
            if (! $withdrawal->claimStatus('processing', ['status' => 'approved', 'processed_at' => now(), 'transaction_id' => $receipt])) {
                return; // another callback settled it first
            }

            WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
                ->where('description', "Withdrawal request #{$withdrawal->id} — processing")
                ->update(['description' => "Withdrawal #{$withdrawal->id} — paid via M-Pesa B2C"]);

            if ($recipient) {
                $emailData = (object) [
                    'subject' => __('Withdrawal Completed — KSh ') . number_format($withdrawal->amount, 2),
                    'message' => __('Your withdrawal of KSh ') . number_format($withdrawal->amount, 2) . __(' has been sent to ') . $withdrawal->phone . __(' via M-Pesa and confirmed.'),
                ];
                $notificationData = (object) [
                    'title' => __('Withdrawal Completed'),
                    'body'  => __('KSh ') . number_format($withdrawal->amount, 2) . __(' has been paid to ') . $withdrawal->phone . '.',
                    'url'   => route('owner.wallet.index'),
                ];
                SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
            }
            return;
        }

        // Failure -> refund the wallet and mark terminal 'failed'.
        $refunded = DB::transaction(function () use ($withdrawal) {
            // A result and a timeout callback can land together: only the one that flips the status refunds.
            if (! $withdrawal->claimStatus('processing', ['status' => 'failed', 'processed_at' => now()])) {
                return false;
            }
            $withdrawal->wallet->increment('balance', $withdrawal->amount);

            WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
                ->where('description', "Withdrawal request #{$withdrawal->id} — processing")
                ->update(['description' => "Withdrawal #{$withdrawal->id} — failed (refunded)"]);

            WalletTransaction::create([
                'owner_wallet_id'   => $withdrawal->owner_wallet_id,
                'product_order_id'  => null,
                'gross_amount'      => null,
                'commission_rate'   => null,
                'commission_amount' => null,
                'net_amount'        => $withdrawal->amount,
                'type'              => 'credit',
                'description'       => "Refund — failed withdrawal #{$withdrawal->id}",
            ]);

            return true;
        });
        if (! $refunded) {
            return;
        }

        if ($recipient) {
            $emailData = (object) [
                'subject' => __('Withdrawal Failed — KSh ') . number_format($withdrawal->amount, 2) . __(' Returned'),
                'message' => __('Your withdrawal of KSh ') . number_format($withdrawal->amount, 2) . __(' could not be completed by M-Pesa. The full amount has been returned to your wallet balance. You can try again.'),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal Failed'),
                'body'  => __('KSh ') . number_format($withdrawal->amount, 2) . __(' has been returned to your wallet.'),
                'url'   => route('owner.wallet.index'),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
        }

        Log::warning('Owner B2C payout failed', [
            'withdrawal_id' => $withdrawal->id,
            'result_code'   => $resultCode,
            'result_desc'   => $resultDesc,
        ]);
    }
}
