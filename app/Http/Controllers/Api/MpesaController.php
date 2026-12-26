<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use App\Models\SubscriptionOrder;
use App\Models\Gateway;
use App\Models\Package;
use Illuminate\Support\Facades\DB;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\ProductOrder;
use App\Models\User;
use App\Services\SmsMail\MailService;
use App\Models\EmailTemplate;
use App\Events\MpesaTransactionProcessed;
use App\Jobs\SendSmsJob;
use App\Jobs\SendPaymentsSuccessEmailJob;
use App\Jobs\SendInvoiceNotificationAndEmailJob;
use App\Models\OwnerCreditTransaction;
use App\Services\Credit\CreditService;
use App\Models\AffiliateWithdrawal;
use App\Models\WithdrawalRequest;
use App\Models\WalletTransaction;
use App\Jobs\SendWalletNotificationJob;

class MpesaController extends Controller
{
    public function MpesaPaymentConfirm(Request $request)
    {
        
        $response    = json_decode($request->getContent(), true);
        // Not an STK callback at all (a probe, a malformed post): ignore it quietly. This endpoint is
        // public, so garbage must never throw (it used to log an ERROR on every such request).
        if (! isset($response['Body']['stkCallback']['ResultCode'], $response['Body']['stkCallback']['CheckoutRequestID'])) {
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Ignored'], 200);
        }
        $resultCode  = $response['Body']['stkCallback']['ResultCode'];
        $paymentId   = $response['Body']['stkCallback']['CheckoutRequestID'];
        $orderId     = $request->get('id', '');
        $paymentType = $request->get('type', '');

        // The real M-Pesa receipt code lives in the STK callback metadata (present only on a
        // successful ResultCode==0). Pull it out so it can be stored on the order — previously
        // only a random uuid was written to transaction_id and the actual code was discarded,
        // so the M-Pesa code never showed on the orders pages.
        $mpesaReceipt = null;
        foreach (($response['Body']['stkCallback']['CallbackMetadata']['Item'] ?? []) as $item) {
            if (($item['Name'] ?? null) === 'MpesaReceiptNumber') {
                $mpesaReceipt = $item['Value'] ?? null;
                break;
            }
        }

        // Authenticity gate (access-leak sweep 2026-12-06). A genuine callback carries the server-only
        // token we put in its URL. Without it (a push started before this fix, or a forgery) only a
        // SERVER-confirmed success may proceed — an STK query to Safaricom, never the posted body.
        $signed = hash_equals(b2cCallbackSecret(), (string) $request->query('token'));
        if (! $signed) {
            if ((int) $resultCode !== 0 || ! $this->stkPaidPerSafaricom($paymentId)) {
                Log::warning('M-Pesa STK callback rejected: missing/invalid authenticity token', [
                    'type' => $paymentType, 'id' => $orderId, 'ip' => $request->ip(),
                ]);
                return;
            }
        }

        $originalQueueConnection = config('queue.default');

        try {
            if ($paymentType == 'subscription') {
                $order   = SubscriptionOrder::findOrFail($orderId);
                $this->adoptLostReference($order, 'payment_id', 'payment_status', ORDER_PAYMENT_STATUS_PENDING, $paymentId, $signed);
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway = Gateway::find($order->gateway_id);
                if ($resultCode == 0) {
                    // Exactly-once (atomic claim): plan to the order's owner, affiliate commission,
                    // referral, bell + email all inside. A repeated callback or a won fallback changes nothing.
                    if (app(\App\Services\Payment\SubscriptionOrderSettler::class)->settle($order, $paymentId, $mpesaReceipt)) {
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($order, true);
                        config(['queue.default' => $originalQueueConnection]);
                    }
                } elseif ($this->closeFailedAttempt($order, $paymentId, (int) $resultCode === 1032)) {
                    config(['queue.default' => 'sync']);
                    MpesaTransactionProcessed::dispatch($order, false);
                    config(['queue.default' => $originalQueueConnection]);
                }

            } elseif ($paymentType == 'RentPayment') {
                $order   = Order::findOrFail($orderId);
                $this->adoptLostReference($order, 'payment_id', 'payment_status', ORDER_PAYMENT_STATUS_PENDING, $paymentId, $signed);
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway = Gateway::find($order->gateway_id);
                $invoice = Invoice::find($order->invoice_id);
                if ($resultCode == 0) {
                    // Exactly-once settlement shared by every rent path (atomic claim; routing from the
                    // order's gateway; deposit, owner credit and Centresidence settlement inside).
                    // A repeated or late callback, or the browser fallback having won, settles nothing.
                    if (app(\App\Services\Payment\RentOrderSettler::class)->settle($order, $paymentId, $mpesaReceipt)) {
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($order, true);
                        config(['queue.default' => $originalQueueConnection]);

                        // Bell + receipt email, shared with the reconciler (one way of telling the tenant).
                        app(\App\Services\Payment\RentOrderSettler::class)->announce($order);
                    }
                } elseif ($this->closeFailedAttempt($order, $paymentId, (int) $resultCode === 1032)) {
                    config(['queue.default' => 'sync']);
                    MpesaTransactionProcessed::dispatch($order, false);
                    config(['queue.default' => $originalQueueConnection]);
                }

            } elseif ($paymentType == 'RentBundle') {
                // One-PIN bundle: one STK for several months. Claimed once; every month settled once
                // through RentOrderSettler; the paid amount must equal the bundle total.
                $bundle = \App\Models\PaymentBundle::findOrFail($orderId);
                if ($this->adoptLostReference($bundle, 'payment_id', 'status', \App\Models\PaymentBundle::STATUS_PENDING, $paymentId, $signed)) {
                    Order::where('bundle_id', $bundle->id)->whereNull('payment_id')->update(['payment_id' => $paymentId]);
                }
                $this->assertCallbackAuthentic($bundle->payment_id, $paymentId);
                $bundles = app(\App\Services\Payment\RentBundleService::class);

                if ($resultCode == 0) {
                    $paidAmount = null;
                    foreach (($response['Body']['stkCallback']['CallbackMetadata']['Item'] ?? []) as $item) {
                        if (($item['Name'] ?? null) === 'Amount' && is_numeric($item['Value'] ?? null)) {
                            $paidAmount = (float) $item['Value'];
                        }
                    }
                    $result = $bundles->settleFromCallback($bundle, $paymentId, $mpesaReceipt, $paidAmount);

                    if ($result && $result['settled']->isNotEmpty()) {
                        $bundle->refresh();
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($bundle, true);
                        config(['queue.default' => $originalQueueConnection]);

                        $months = $result['settled']->map(fn ($o) => optional(Invoice::find($o->invoice_id))->month)->filter()->implode(', ');
                        addNotification(
                            __('Rent payment successful'),
                            trans_choice('{1} 1 invoice paid: :months|[2,*] :count invoices paid in one go: :months', $result['settled']->count(), ['count' => $result['settled']->count(), 'months' => $months]),
                            route('tenant.invoice.index'),
                            null,
                            $bundle->user_id,
                            $bundle->owner_user_id
                        );
                        app(\App\Services\Payment\RentBundleNotifier::class)->paid($bundle, $result['settled']);
                    }
                } else {
                    if ($bundles->cancel($bundle, $paymentId)) {
                        $bundle->refresh();
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($bundle, false);
                        config(['queue.default' => $originalQueueConnection]);
                    }
                }

            } elseif ($paymentType == 'ProductOrder') {
                $order       = ProductOrder::findOrFail($orderId);
                $this->adoptLostReference($order, 'payment_id', 'payment_status', ORDER_PAYMENT_STATUS_PENDING, $paymentId, $signed);
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway     = Gateway::find($order->gateway_id);
                $ownerNumber = $order->gateway->owner->contact_number;
                if ($resultCode == 0) {
                    // Exactly-once (atomic claim): escrow hold + seller alert + buyer notice inside.
                    // A repeated callback or a won fallback changes nothing.
                    if (app(\App\Services\Payment\ProductOrderSettler::class)->settle($order, $paymentId, $mpesaReceipt)) {
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($order, true);
                        config(['queue.default' => $originalQueueConnection]);
                    }
                } elseif ($this->closeFailedAttempt($order, $paymentId, (int) $resultCode === 1032)) {
                    config(['queue.default' => 'sync']);
                    MpesaTransactionProcessed::dispatch($order, false);
                    config(['queue.default' => $originalQueueConnection]);
                }

            } elseif (str_starts_with((string) $paymentType, 'credit:')) {

                // Unified prepaid-credit top-up (SMS, agreement, ...). The bucket is encoded
                // in the callback `type` (credit:<bucket>) that the checkout set. One
                // idempotent path credits any bucket exactly once, whether this callback or
                // the browser verify() fallback wins the race.
                $bucket = substr((string) $paymentType, 7);
                CreditService::config($bucket); // reject an unknown/forged bucket

                $pending = OwnerCreditTransaction::where('bucket', $bucket)->findOrFail($orderId);
                $this->adoptLostReference($pending, 'reference', 'status', 'pending', $paymentId, $signed);
                $this->assertCallbackAuthentic($pending->reference, $paymentId);

                if ($resultCode == 0) {
                    DB::beginTransaction();
                    try {
                        // Atomic lock - if verify() is also running, one waits and finds
                        // status !== 'pending' after the lock releases.
                        $locked = OwnerCreditTransaction::where('id', $orderId)
                            ->where('bucket', $bucket)
                            ->where('status', 'pending')
                            ->lockForUpdate()
                            ->first();

                        if ($locked) {
                            CreditService::addCredits($bucket, $locked->owner_user_id, (int) $locked->quantity, [
                                'type'                    => 'purchase',
                                'amount_paid'             => (float) $locked->amount_paid,
                                'reference'               => $locked->reference,
                                'payment_id'              => $paymentId,
                                'description'             => $locked->description,
                                'existing_transaction_id' => $locked->id,
                            ]);
                            DB::commit();

                            // Accelerate the buyer's countdown page (Pusher) - broadcasts on
                            // transaction.{payment_id}, which the buy JS subscribes to.
                            $locked->refresh();
                            config(['queue.default' => 'sync']);
                            MpesaTransactionProcessed::dispatch($locked, true);
                            config(['queue.default' => $originalQueueConnection]);
                        } else {
                            // Already finalized by the verify() fallback.
                            DB::commit();
                        }
                    } catch (\Exception $e) {
                        DB::rollBack();
                        Log::error(ucfirst($bucket) . ' credits callback failed: ' . $e->getMessage());

                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($pending, false);
                        config(['queue.default' => $originalQueueConnection]);
                    }
                } else {
                    // Only a purchase still pending on THIS attempt is closed: a late failure notice must never turn a
                    // credited purchase into "failed" (the old unconditional write did), the same rule as orders.
                    $closed = OwnerCreditTransaction::whereKey($pending->id)
                        ->where('status', 'pending')
                        ->where('reference', $paymentId)
                        ->update(['status' => 'failed', 'payment_id' => $paymentId]) === 1;

                    if ($closed) {
                        $pending->refresh();
                        config(['queue.default' => 'sync']);
                        MpesaTransactionProcessed::dispatch($pending, false);
                        config(['queue.default' => $originalQueueConnection]);
                    }
                }
            }

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            config(['queue.default' => $originalQueueConnection]);
            try {
                if ($e instanceof \App\Exceptions\PaymentNotRecorded) {
                    throw $e; // the settler has raised its own, specific alert: no second one
                }
                app(\App\Services\SystemIncidentService::class)->report(
                    \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                    \App\Models\SystemIncident::SEVERITY_CRITICAL,
                    'Payment callback processing failed',
                    'An M-Pesa result (' . ((int) $resultCode === 0 ? 'PAID' : 'not paid, code ' . $resultCode) . ') for ' . ($paymentType ?: '?') . ' #' . ($orderId ?: '?')
                        . ' (CheckoutRequestID ' . ($paymentId ?: '?') . ', receipt ' . ($mpesaReceipt ?: 'none') . ') could not be processed, and nothing was saved: ' . $e->getMessage(),
                    ['exception' => class_basename($e), 'type' => $paymentType, 'id' => $orderId, 'checkout_request_id' => $paymentId, 'receipt' => $mpesaReceipt],
                    \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':stk'
                );
            } catch (\Throwable $ignored) {
            }
        } finally {
            config(['queue.default' => $originalQueueConnection]);
        }
    }

    /**
     * Reject a forged / mismatched STK callback. M-Pesa echoes the CheckoutRequestID
     * it issued when the STK push was initiated; we stored that same value on the
     * order (`payment_id`) / SMS pending (`reference`) at init time, and a genuine
     * callback always carries it back. Requiring the match stops an attacker from
     * POSTing a fake `ResultCode: 0` against a guessable, sequential order id to
     * mark it paid without ever paying â this endpoint is unauthenticated by
     * necessity (public webhook), so the unguessable CheckoutRequestID is the proof
     * of authenticity. Throws (caught by the handler â rolled back, nothing settled).
     */
    /**
     * Ask Safaricom (STK query, platform credentials — every push uses the platform shortcode)
     * whether this CheckoutRequestID was really paid. Used only for an UNSIGNED callback; fails
     * closed. (The global mpesaStkConfirmed() needs a logged-in user, which a webhook never has.)
     */
    private function stkPaidPerSafaricom(?string $checkoutRequestId): bool
    {
        if (empty($checkoutRequestId)) {
            return false;
        }
        try {
            $result = json_decode((string) app(\App\Services\Payment\MpesaStkService::class)->stkquery($checkoutRequestId));

            return isset($result->ResultCode) && (string) $result->ResultCode === '0';
        } catch (\Throwable $e) {
            Log::error('STK query for unsigned callback failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * A failed STK attempt (1032 = the payer cancelled; anything else = timeout, wrong PIN, ...). Written in
     * ONE conditional update, only while the order is still PENDING on this very attempt: an order already
     * settled (by the browser fallback or reconcile), cancelled, or moved on to a newer attempt is left as
     * it is. The old read-then-save could overwrite a paid order's receipt code. 1032 also closes the
     * order; other failures leave it pending (reconcile asks Safaricom later). True when it changed the row.
     */
    private function closeFailedAttempt(\Illuminate\Database\Eloquent\Model $order, ?string $paymentId, bool $cancelled): bool
    {
        $changes = ['transaction_id' => str_replace('-', '', uuid_create())];
        if ($cancelled) {
            $changes['payment_status'] = ORDER_PAYMENT_STATUS_CANCELLED;
        }
        $changed = $order->newQuery()
            ->whereKey($order->getKey())
            ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
            ->where('payment_id', $paymentId)
            ->update($changes) === 1;
        $order->refresh();

        return $changed;
    }

    /**
     * The answer to our STK send was lost (timeout, 5xx, unreadable), so no CheckoutRequestID was stored,
     * yet Safaricom took the request and the payer approved it. The callback is SIGNED (the server-only token
     * we put in its URL at send time, never shown to a browser) and names this record, so it is the genuine
     * answer for it: take its CheckoutRequestID, once, only while the record is still pending with none.
     * Before (money sweep round 2, pass 2, 2026-12-27) such a callback was refused as a forgery: the money
     * landed, the attempt stayed pending with no reference, and reconcile could not even ask about it.
     * An unsigned callback never adopts anything. True when it adopted.
     */
    private function adoptLostReference(\Illuminate\Database\Eloquent\Model $record, string $refColumn, string $statusColumn, $pending, ?string $callbackId, bool $signed): bool
    {
        if (! $signed || empty($callbackId) || ! empty($record->{$refColumn})) {
            return false;
        }
        $adopted = $record->newQuery()->whereKey($record->getKey())
            ->where(fn ($q) => $q->whereNull($refColumn)->orWhere($refColumn, ''))
            ->where($statusColumn, $pending)
            ->update([$refColumn => $callbackId]) === 1;
        $record->refresh();
        if ($adopted) {
            Log::warning('M-Pesa callback for an attempt whose send answer was lost: reference adopted', [
                'record' => class_basename($record), 'id' => $record->getKey(), 'checkout_request_id' => $callbackId,
            ]);
        }

        return $adopted;
    }

    private function assertCallbackAuthentic(?string $storedReference, ?string $callbackCheckoutId): void
    {
        if (empty($callbackCheckoutId)
            || empty($storedReference)
            || ! hash_equals((string) $storedReference, (string) $callbackCheckoutId)) {
            throw new \RuntimeException('M-Pesa callback rejected: CheckoutRequestID mismatch (possible forgery).');
        }
    }

    /**
     * B2C payout result callback (Daraja ResultURL).
     *
     * This is the authoritative confirmation that a B2C transfer actually completed.
     * The synchronous /paymentrequest response only says "accepted for processing",
     * so payouts are held in an in-flight state (affiliate: PROCESSING, owner:
     * 'processing') until this callback lands and flips them to the terminal state:
     *   - success -> APPROVED / 'approved'   (money delivered)
     *   - failure -> FAILED / 'failed'        (money never left -> reservation released
     *                                          / owner balance refunded)
     *
     * Both the affiliate (AffiliateWithdrawal) and owner-wallet (WithdrawalRequest)
     * payouts share this one ResultURL, correlated by the ConversationID we stored
     * as mpesa_reference at send time. Reconciliation is idempotent - only an
     * in-flight record is touched, so Safaricom retries are safe.
     */
    public function B2CResult(Request $request)
    {
        // Authenticity gate: a genuine Safaricom result carries the server-only token
        // embedded in the ResultURL at send time. A forged callback can't (the token is
        // never exposed to any user), so it's rejected before touching any payout —
        // closes the forged-failure double-spend on withdrawals/refunds.
        if (! hash_equals(b2cCallbackSecret(), (string) $request->query('token'))) {
            Log::warning('B2C result callback rejected: missing/invalid authenticity token', ['ip' => $request->ip()]);
            $this->reportForgedCallback('B2C result', $request->ip());
            return $this->b2cAck();
        }

        $response = json_decode($request->getContent(), true);
        $result   = $response['Result'] ?? [];

        $resultCode       = $result['ResultCode'] ?? -1;
        $conversationId   = $result['ConversationID'] ?? null;
        $originatorConvId = $result['OriginatorConversationID'] ?? null;
        $transactionId    = $result['TransactionID'] ?? null;
        $resultDesc       = $result['ResultDesc'] ?? null;
        $isSuccess        = (string) $resultCode === '0';

        try {
            $refs = array_values(array_filter([$conversationId, $originatorConvId]));

            if (empty($refs)) {
                Log::warning('B2C result with no correlation reference', ['result' => $result]);
                return $this->b2cAck();
            }

            $reconciler = app(\App\Services\Payment\B2CPayoutReconciler::class);
            $payout     = $reconciler->find($refs);
            if ($payout) {
                $wasInFlight = $reconciler->inFlight($payout);
                $reconciler->resolve($payout, $isSuccess, $transactionId, $resultDesc, $resultCode);
                if (! $wasInFlight) {
                    // Already decided (an earlier callback, or by hand): a different answer now must be loud.
                    $reconciler->reportContradiction($payout, $isSuccess, $transactionId, $resultDesc);
                } elseif (! $isSuccess) {
                    $this->reportPayoutFailure($reconciler->label($payout), $payout->getKey(), $resultDesc, $resultCode);
                }
                return $this->b2cAck();
            }

            if ($isSuccess) {
                $reconciler->reportUnmatchedSuccess($refs, $transactionId);
            }
            Log::warning('B2C result matched no withdrawal, refund or payout', ['refs' => $refs, 'result_code' => $resultCode]);
        } catch (\Throwable $e) {
            // Never let a reconciliation error bubble - Safaricom retries, and the
            // idempotency guards make a retry safe.
            Log::error('B2CResult reconciliation failed: ' . $e->getMessage());
            try {
                app(\App\Services\SystemIncidentService::class)->report(
                    \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                    \App\Models\SystemIncident::SEVERITY_CRITICAL,
                    'Payout callback processing failed',
                    'A B2C result callback threw while reconciling a payout: ' . $e->getMessage(),
                    ['exception' => class_basename($e)],
                    \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION . ':b2c'
                );
            } catch (\Throwable $ignored) {
            }
        }

        return $this->b2cAck();
    }

    /**
     * A payout Safaricom confirmed FAILED (money never left; the reconciler has already
     * released the reservation). Definitive per M-Pesa's ResultCode — not a transient blip —
     * so it's a critical incident the moment it lands. Fail-safe: never breaks the callback.
     */
    private function reportPayoutFailure(string $kind, $refId, $resultDesc, $resultCode): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_PAYOUT_FAILURE,
                \App\Models\SystemIncident::SEVERITY_CRITICAL,
                'M-Pesa payout failed (' . $kind . ')',
                ucfirst($kind) . ' #' . $refId . ' was declined by M-Pesa: ' . ($resultDesc ?: 'no description'),
                ['kind' => $kind, 'ref_id' => $refId, 'result_code' => $resultCode, 'result_desc' => $resultDesc],
                \App\Models\SystemIncident::TYPE_PAYOUT_FAILURE . ':' . $kind . ':' . $refId
            );
        } catch (\Throwable $e) {
            // incident recording must never disrupt reconciliation
        }
    }

    /**
     * A callback that failed the authenticity gate (forged/misconfigured). A single one is
     * likely a stray probe, so it opens as a WARNING and only escalates to a critical page
     * once they repeat — the "genuine, not one-off" gate for security noise.
     */
    private function reportForgedCallback(string $which, ?string $ip): void
    {
        try {
            app(\App\Services\SystemIncidentService::class)->report(
                \App\Models\SystemIncident::TYPE_CALLBACK_REJECTED,
                \App\Models\SystemIncident::SEVERITY_WARNING,
                'Forged/invalid payment callbacks',
                'One or more ' . $which . ' callbacks failed the authenticity token check.',
                ['last_ip' => $ip, 'last_which' => $which],
                \App\Models\SystemIncident::TYPE_CALLBACK_REJECTED,
                5,   // page only after the 5th
                5    // …by which point it has escalated to critical
            );
        } catch (\Throwable $e) {
            //
        }
    }

    /**
     * B2C QueueTimeOutURL — Safaricom did not process the payout within its queue window. That is NOT
     * proof the money stayed (it can still complete), so nothing is failed or restored here: the payout
     * stays in progress and a critical incident asks a person to check the statement and run
     * payouts:settle (B2CPayoutReconciler::markUnconfirmed). A late result still settles it.
     * Fail-safe; always ACKs so Safaricom stops retrying.
     */
    public function B2CTimeout(Request $request)
    {
        // Same authenticity gate as B2CResult — a forged timeout must not be able to
        // fail an in-flight payout and restore the reserved balance.
        if (! hash_equals(b2cCallbackSecret(), (string) $request->query('token'))) {
            Log::warning('B2C timeout callback rejected: missing/invalid authenticity token', ['ip' => $request->ip()]);
            $this->reportForgedCallback('B2C timeout', $request->ip());
            return $this->b2cAck();
        }

        try {
            $body   = json_decode($request->getContent(), true) ?: [];
            $result = $body['Result'] ?? $body;
            $refs   = array_values(array_filter([
                $result['ConversationID'] ?? ($body['ConversationID'] ?? null),
                $result['OriginatorConversationID'] ?? ($body['OriginatorConversationID'] ?? null),
            ]));

            if (empty($refs)) {
                Log::warning('B2C timeout with no correlation reference', ['body' => $body]);
                return $this->b2cAck();
            }

            // NOT a failure: M-Pesa did not process the request in time, which does not prove the money
            // stayed. Failing it here restored the balance (or allowed a refund retry) while the payment
            // could still complete: paid twice. It stays in progress until a result or a person decides.
            $reconciler = app(\App\Services\Payment\B2CPayoutReconciler::class);
            $payout     = $reconciler->find($refs);
            if ($payout) {
                if ($reconciler->inFlight($payout)) {
                    $reconciler->markUnconfirmed($payout, 'M-Pesa reported a queue timeout');
                }
                return $this->b2cAck();
            }

            Log::warning('B2C timeout matched no in-flight payout', ['refs' => $refs]);
        } catch (\Throwable $e) {
            Log::error('B2CTimeout handling failed: ' . $e->getMessage());
        }

        return $this->b2cAck();
    }

    /** Standard 200 ACK body Safaricom expects for a B2C result. */
    private function b2cAck()
    {
        return response()->json(['ResultDesc' => 'Accepted', 'ResultCode' => '00000000']);
    }
}
