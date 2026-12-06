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
        if (! hash_equals(b2cCallbackSecret(), (string) $request->query('token'))) {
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
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway = Gateway::find($order->gateway_id);
                if ($resultCode == 0) {
                    if ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                        DB::beginTransaction();
                        $order->payment_id    = $paymentId;
                        $order->payment_status = ORDER_PAYMENT_STATUS_PAID;
                        $order->transaction_id = str_replace('-', '', uuid_create());
                        $order->mpesa_transaction_code = $mpesaReceipt;
                        $order->save();

                        $package  = Package::find($order->package_id);
                        $duration = 0;
                        if ($order->duration_type == PACKAGE_DURATION_TYPE_MONTHLY) {
                            $duration = 30;
                        } elseif ($order->duration_type == PACKAGE_DURATION_TYPE_YEARLY) {
                            $duration = 365;
                        }

                        setUserPackage($order->user_id, $package, $duration, $order->quantity, $order->id);
                        DB::commit();

                        config(['queue.default' => 'sync']);
                        $success = true;
                        MpesaTransactionProcessed::dispatch($order, $success);
                        config(['queue.default' => $originalQueueConnection]);

                        $invoiceUrl = route('owner.subscription.index');
                        $title      = __("Subscription activated");
                        $body       = __("Your subscription payment was received — your plan is now active.");
                        $adminUser  = User::where('role', USER_ROLE_ADMIN)->first();
                        addNotification($title, $body, $invoiceUrl, null, $order->user_id, $adminUser->id);

                        if (getOption('send_email_status', 0) == ACTIVE) {
                            $emails  = [$order->user->email];
                            $subject = __('Subscription Payment Successful!');
                            $title   = __('Congratulations!');
                            $message = __('You have successfully made the payment');
                            $method  = $gateway->slug;
                            $status  = 'Paid';
                            $amount  = $order->amount;

                            SendPaymentsSuccessEmailJob::dispatch(
                                $emails, $subject, $message, $title, $method,
                                $status, $amount, $paymentType, $order, $duration
                            );
                        }
                    }
                } elseif ($resultCode == 1032) {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->payment_status = ORDER_PAYMENT_STATUS_CANCELLED;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
                    config(['queue.default' => $originalQueueConnection]);
                } else {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
                    config(['queue.default' => $originalQueueConnection]);
                }

            } elseif ($paymentType == 'RentPayment') {
                $order   = Order::findOrFail($orderId);
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway = Gateway::find($order->gateway_id);
                $invoice = Invoice::find($order->invoice_id);
                if ($resultCode == 0) {
                    if ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                        DB::beginTransaction();
                        $order->payment_id    = $paymentId;
                        $order->payment_status = ORDER_PAYMENT_STATUS_PAID;
                        $order->transaction_id = str_replace('-', '', uuid_create());
                        $order->mpesa_transaction_code = $mpesaReceipt;
                        $order->save();
                        $invoice->status   = INVOICE_STATUS_PAID;
                        $invoice->order_id = $order->id;
                        $invoice->save();
                        DB::commit();

                        // Record any deposit line on this now-PAID invoice as a HELD liability
                        // (held == collected). Idempotent per line; never disturbs the payment.
                        app(\App\Services\DepositService::class)->recordFromPaidInvoice($invoice);

                        // ââ Rent commission âââââââââââââââââââââââââââââââââ
                        $isRentTransaction = $this->ownerIsTransactionModel($invoice);
                        if ($isRentTransaction) {
                            try {
                                $commissionService = new \App\Services\CommissionService();
                                $commissionService->processRentCommission($order);
                            } catch (\Exception $e) {
                                Log::error('Rent commission failed in webhook', [
                                    'order_id' => $order->id,
                                    'error'    => $e->getMessage(),
                                ]);
                            }
                        }

                        // Centresidence facility repayment / settlement: the webhook is
                        // the authoritative STK path, so it must deduct active facility
                        // repayments from this rent too (not just the polling fallback in
                        // handlePaymentConfirmation). Scoped to the RENT portion only —
                        // late fees, deposits and other charges pass through untouched.
                        // Idempotent per order; a no-op when there are no obligations.
                        $rentPortion = min((float) $invoice->rentPortion(), (float) $order->transaction_amount);
                        if (
                            $isRentTransaction && config('centresidence.enabled', true) && $rentPortion > 0
                            && app(\App\Centresidence\Services\PaymentModeService::class)
                                ->isTransactionMode((int) $invoice->owner_user_id)
                        ) {
                            try {
                                app(\App\Centresidence\Services\RentSettlementService::class)->handleRentPayment(
                                    (int) $invoice->property_id,
                                    (int) $invoice->owner_user_id,
                                    \App\Centresidence\Support\Money::fromDecimal((string) $rentPortion),
                                    ['rent_transaction_id' => (int) $order->id]
                                );
                            } catch (\Throwable $settlementException) {
                                Log::error('Centresidence rent settlement failed in webhook', [
                                    'order_id' => $order->id,
                                    'error'    => $settlementException->getMessage(),
                                ]);
                            }
                        }
                        // ââââââââââââââââââââââââââââââââââââââââââââââââââââ

                        config(['queue.default' => 'sync']);
                        $success = true;
                        MpesaTransactionProcessed::dispatch($order, $success);
                        config(['queue.default' => $originalQueueConnection]);

                        // In-app bell notification (mirrors the marketplace order flow).
                        addNotification(
                            __('Rent payment successful'),
                            $invoice->invoice_no . ' ' . __('paid successfully'),
                            route('tenant.invoice.receipt', $invoice->id),
                            null,
                            $order->user_id,
                            $invoice->owner_user_id
                        );

                        // Rent receipt email â the single tenant-facing payment email
                        // (mirrors the product order success email). Not paired with the
                        // generic invoice email, to avoid double-emailing on one payment.
                        if (getOption('send_email_status', 0) == ACTIVE) {
                            SendPaymentsSuccessEmailJob::dispatch(
                                [$order->user->email],
                                __('Invoice Payment Successful!'),
                                __('You have successfully made your payment.'),
                                __('Congratulations!'),
                                $gateway->slug,
                                'Paid',
                                $order->amount,
                                'RentPayment',
                                $order
                            );
                        }
                    }
                } elseif ($resultCode == 1032) {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->payment_status = ORDER_PAYMENT_STATUS_CANCELLED;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
                    config(['queue.default' => $originalQueueConnection]);
                } else {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
                    config(['queue.default' => $originalQueueConnection]);
                }

            } elseif ($paymentType == 'ProductOrder') {
                $order       = ProductOrder::findOrFail($orderId);
                $this->assertCallbackAuthentic($order->payment_id, $paymentId);
                $gateway     = Gateway::find($order->gateway_id);
                $ownerNumber = $order->gateway->owner->contact_number;
                if ($resultCode == 0) {
                    if ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                        DB::beginTransaction();
                        $order->payment_id    = $paymentId;
                        $order->payment_status = ORDER_PAYMENT_STATUS_PAID;
                        $order->transaction_id = str_replace('-', '', uuid_create());
                        $order->mpesa_transaction_code = $mpesaReceipt;
                        $order->save();
                        DB::commit();
                        
                        // ââ Product commission âââââââââââââââââââââââââââââââ
                        try {
                            $order->load('orderItems.product');
                            $commissionService = new \App\Services\CommissionService();
                            $commissionService->holdOnPayment($order); // escrow: hold until delivered
                        } catch (\Exception $e) {
                            Log::error('Product commission failed in webhook', [
                                'order_id' => $order->id,
                                'error'    => $e->getMessage(),
                            ]);
                        }
                        // ââââââââââââââââââââââââââââââââââââââââââââââââââââ

                        config(['queue.default' => 'sync']);
                        $success = true;
                        MpesaTransactionProcessed::dispatch($order, $success);
                        config(['queue.default' => $originalQueueConnection]);

                        $invoiceUrl  = route('tenant.order.index');
                        $title       = __("Payment received");
                        $body        = __("Your product order payment was received successfully.");
                        $ownerUserID = $gateway->owner_user_id;
                        addNotification($title, $body, $invoiceUrl, null, $order->user_id, $ownerUserID);

                        if (getOption('send_email_status', 0) == ACTIVE) {
                            $emails       = [$order->user->email];
                            $subject      = __('Product Payment Successful!');
                            $title        = __('Congratulations!');
                            $message      = __('You have successfully made the product order payment');
                            $tenantUserId = $order->user_id;
                            $method       = $gateway->slug;
                            $status       = 'Paid';
                            $amount       = $order->amount;

                            SendPaymentsSuccessEmailJob::dispatch(
                                $emails, $subject, $message, $title, $method,
                                $status, $amount, $paymentType, $order
                            );
                        }

                        // Owner/maintainer dispatch alert is handled once by SendSellerDispatchAlertJob
                        // (dispatched from CommissionService::holdOnPayment above) — covering every
                        // payment path + email + in-app + the caretaker, with the SMS carved from the
                        // owner's credit pool. No inline owner SMS here (would double-send on STK).
                    }
                } elseif ($resultCode == 1032) {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->payment_status = ORDER_PAYMENT_STATUS_CANCELLED;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
                    config(['queue.default' => $originalQueueConnection]);
                } else {
                    DB::beginTransaction();
                    $order->payment_id    = $paymentId;
                    $order->transaction_id = str_replace('-', '', uuid_create());
                    $order->mpesa_transaction_code = $mpesaReceipt;
                    $order->save();
                    DB::commit();

                    config(['queue.default' => 'sync']);
                    $success = false;
                    MpesaTransactionProcessed::dispatch($order, $success);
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
                    $pending->update(['status' => 'failed', 'payment_id' => $paymentId]);

                    config(['queue.default' => 'sync']);
                    MpesaTransactionProcessed::dispatch($pending, false);
                    config(['queue.default' => $originalQueueConnection]);
                }
            }

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            config(['queue.default' => $originalQueueConnection]);
            try {
                app(\App\Services\SystemIncidentService::class)->report(
                    \App\Models\SystemIncident::TYPE_CALLBACK_EXCEPTION,
                    \App\Models\SystemIncident::SEVERITY_CRITICAL,
                    'Payment callback processing failed',
                    'An M-Pesa payment confirmation was received but processing threw (payment recorded, downstream steps rolled back): ' . $e->getMessage(),
                    ['exception' => class_basename($e)],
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

            // 1) Affiliate payout?
            $affiliate = AffiliateWithdrawal::whereIn('mpesa_reference', $refs)->first();
            if ($affiliate) {
                $this->reconcileAffiliateB2C($affiliate, $isSuccess, $transactionId, $resultDesc, $resultCode);
                if (! $isSuccess) {
                    $this->reportPayoutFailure('affiliate withdrawal', $affiliate->id, $resultDesc, $resultCode);
                }
                return $this->b2cAck();
            }

            // 2) Owner-wallet payout?
            $owner = WithdrawalRequest::whereIn('mpesa_reference', $refs)->first();
            if ($owner) {
                $this->reconcileOwnerB2C($owner, $isSuccess, $resultDesc, $resultCode);
                if (! $isSuccess) {
                    $this->reportPayoutFailure('owner withdrawal', $owner->id, $resultDesc, $resultCode);
                }
                return $this->b2cAck();
            }

            // 3) Marketplace refund to a buyer?
            $refundOrder = \App\Models\ProductOrder::whereIn('refund_reference', $refs)->first();
            if ($refundOrder) {
                app(\App\Services\CommissionService::class)->handleRefundResult($refundOrder, $isSuccess, $transactionId);
                if (! $isSuccess) {
                    $this->reportPayoutFailure('marketplace refund', $refundOrder->id, $resultDesc, $resultCode);
                }
                return $this->b2cAck();
            }

            // 4) Invite-a-landlord reward payout to a tenant?
            $referralPayout = \App\Models\ReferralPayout::whereIn('mpesa_reference', $refs)->first();
            if ($referralPayout) {
                app(\App\Services\LandlordReferralService::class)
                    ->reconcilePayout($referralPayout, $isSuccess, $transactionId, $resultDesc);
                if (! $isSuccess) {
                    $this->reportPayoutFailure('referral payout', $referralPayout->id, $resultDesc, $resultCode);
                }
                return $this->b2cAck();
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
     * B2C QueueTimeOutURL — Safaricom could not process the payout within its queue window, so it
     * was NOT completed. Mirror B2CResult's correlation but treat it as a FAILURE, so an in-flight
     * payout (owner withdrawal / affiliate withdrawal / marketplace refund) never sits stuck in
     * PROCESSING: the reconcilers mark it failed and restore the balance / allow a retry. Idempotent
     * (only in-flight rows transition) and fail-safe; always ACKs so Safaricom stops retrying.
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

            $timeoutDesc = __('M-Pesa queue timeout — payout not processed');

            $affiliate = AffiliateWithdrawal::whereIn('mpesa_reference', $refs)->first();
            if ($affiliate) {
                $this->reconcileAffiliateB2C($affiliate, false, null, $timeoutDesc, 'timeout');
                return $this->b2cAck();
            }

            $owner = WithdrawalRequest::whereIn('mpesa_reference', $refs)->first();
            if ($owner) {
                $this->reconcileOwnerB2C($owner, false, $timeoutDesc, 'timeout');
                return $this->b2cAck();
            }

            $refundOrder = \App\Models\ProductOrder::whereIn('refund_reference', $refs)->first();
            if ($refundOrder) {
                app(\App\Services\CommissionService::class)->handleRefundResult($refundOrder, false);
                return $this->b2cAck();
            }

            $referralPayout = \App\Models\ReferralPayout::whereIn('mpesa_reference', $refs)->first();
            if ($referralPayout) {
                app(\App\Services\LandlordReferralService::class)
                    ->reconcilePayout($referralPayout, false, null, $timeoutDesc);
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

    /**
     * Reconcile an affiliate B2C payout. Idempotent: only an in-flight (PROCESSING)
     * withdrawal is acted on. A FAILED payout needs no ledger reversal - the balance
     * simply stops reserving it (see getReservedWithdrawals).
     */
    private function reconcileAffiliateB2C(AffiliateWithdrawal $withdrawal, bool $success, $transactionId, $resultDesc, $resultCode): void
    {
        if ((int) $withdrawal->status !== AFFILIATE_WITHDRAWAL_PROCESSING) {
            return; // already reconciled, or was never in-flight
        }

        $recipient = $withdrawal->affiliate?->user;

        if ($success) {
            $withdrawal->update([
                'status'         => AFFILIATE_WITHDRAWAL_APPROVED,
                'transaction_id' => $transactionId,
                'processed_at'   => now(),
            ]);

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
                SendWalletNotificationJob::dispatch($recipient, $emailData, $notificationData, $withdrawal, true);
            }
            return;
        }

        // Failure -> terminal FAILED; reservation releases automatically -> balance restored.
        $reason = $resultDesc ?: __('code :c', ['c' => $resultCode]);
        $withdrawal->update([
            'status'       => AFFILIATE_WITHDRAWAL_FAILED,
            'processed_at' => now(),
            'notes'        => trim(($withdrawal->notes ? $withdrawal->notes . "\n" : '') . 'M-Pesa failed: ' . $reason),
        ]);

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
            SendWalletNotificationJob::dispatch($recipient, $emailData, $notificationData, $withdrawal, false);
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
    private function reconcileOwnerB2C(WithdrawalRequest $withdrawal, bool $success, $resultDesc, $resultCode): void
    {
        if ($withdrawal->status !== 'processing') {
            return; // already reconciled, or was never in-flight
        }

        $recipient = $withdrawal->wallet?->user;

        if ($success) {
            $withdrawal->update(['status' => 'approved', 'processed_at' => now()]);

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
                SendWalletNotificationJob::dispatch($recipient, $emailData, $notificationData, $withdrawal);
            }
            return;
        }

        // Failure -> refund the wallet and mark terminal 'failed'.
        DB::transaction(function () use ($withdrawal) {
            $withdrawal->wallet->increment('balance', $withdrawal->amount);

            $withdrawal->update(['status' => 'failed', 'processed_at' => now()]);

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
        });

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
            SendWalletNotificationJob::dispatch($recipient, $emailData, $notificationData, $withdrawal);
        }

        Log::warning('Owner B2C payout failed', [
            'withdrawal_id' => $withdrawal->id,
            'result_code'   => $resultCode,
            'result_desc'   => $resultDesc,
        ]);
    }
    
    private function ownerIsTransactionModel(Invoice $invoice): bool
    {
        $subscription = DB::table('owner_packages')
            ->where('user_id', $invoice->owner_user_id)
            ->where('status', 1)
            ->latest()
            ->first();

        $pricingModel = $subscription?->pricing_model ?? 'free';
        return $pricingModel === 'transaction';
    }
}
