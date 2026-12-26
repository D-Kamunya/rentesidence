<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Models\Bank;
use App\Models\Currency;
use App\Models\FileManager;
use App\Models\Gateway;
use App\Models\MpesaAccount;
use App\Models\GatewayCurrency;
use App\Models\Package;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Services\Payment\Payment;
use App\Services\Sms\PackageSmsCreditsService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentSubscriptionController extends Controller
{
    public function checkout(CheckoutRequest $request)
    {
        // Only an owner buys a plan (money sweep round 5, 2026-12-27). The route only asks for a login and
        // the order is opened on auth()->id(): a tenant, caretaker or affiliate could pay for a plan on
        // their own account (money taken, a package set on a non-owner). Same rule as the shop: tenants only.
        if ((int) auth()->user()->role !== USER_ROLE_OWNER) {
            abort(403);
        }
        DB::beginTransaction();
        try {
            $user = User::where('role', USER_ROLE_ADMIN)->first();
            $durationType = $request->duration_type == PACKAGE_DURATION_TYPE_MONTHLY
                ? PACKAGE_DURATION_TYPE_MONTHLY
                : PACKAGE_DURATION_TYPE_YEARLY;
            $quantity = (int) $request->quantity > 0 ? $request->quantity : 1;
            $package  = Package::findOrFail($request->package_id);
            // Only an active, paid subscription tier is bought at checkout. The trial, Free and
            // Transaction plans have their own switch flows — a "renewal" of the trial must never
            // create an order (it would re-grant a free trial once approved).
            if (! Package::isPurchasable($package)) {
                throw new Exception(__('This plan can’t be bought here. Choose a plan from the plans page.'));
            }
            // A plan smaller than the owner's unit count is never bought (PlanChangeService::unitCapRefusal).
            if ($msg = app(\App\Services\Subscription\PlanChangeService::class)->unitCapRefusal((int) auth()->id(), $package)) {
                throw new Exception($msg);
            }
            // Mid-period changes (PlanChangeService): a move to a cheaper plan waits for renewal.
            $quote = app(\App\Services\Subscription\PlanChangeService::class)->quote((int) auth()->id(), $package, (int) $durationType);
            if (! $quote->isPayableNow()) {
                throw new Exception(self::atRenewalMessage($quote));
            }
            $gateway  = Gateway::where([
                'owner_user_id' => $user->id,
                'slug'          => $request->gateway,
                'status'        => ACTIVE,
            ])->firstOrFail();
            $gatewayCurrency = GatewayCurrency::where([
                'gateway_id' => $gateway->id,
                'currency'   => $request->currency,
            ])->firstOrFail();

            $paymentData = [];

            if ($gateway->slug == 'bank') {
                $bank = Bank::where([
                    'owner_user_id' => $user->id,
                    'gateway_id'    => $gateway->id,
                    'id'            => $request->bank_id,
                ])->first();
                if (is_null($bank)) {
                    throw new Exception('Bank not found');
                }
                $deposit_slip_id = null;
                if ($request->hasFile('bank_slip')) {
                    $newFile = new FileManager();
                    $upload  = $newFile->upload('Order', $request->bank_slip);
                    if ($upload['status']) {
                        $deposit_slip_id = $upload['file']->id;
                        $upload['file']->origin_type = "App\Models\Order";
                        $upload['file']->save();
                    } else {
                        throw new Exception($upload['message']);
                    }
                } else {
                    throw new Exception('The Bank slip is required');
                }
                $order = $this->placeOrder(
                    $package, $durationType, $quantity, $gateway, $gatewayCurrency,
                    $bank->id, $bank->name, $bank->bank_account_number,
                    $request->deposit_by, $deposit_slip_id
                );
                $order->deposit_slip_id = $deposit_slip_id;
                $order->save();
                DB::commit();
                return redirect()->route('owner.subscription.index')
                    ->with('success', __('Bank Details Sent Successfully! Wait for approval'));

            } elseif ($gateway->slug == 'cash') {
                $order = $this->placeOrder($package, $durationType, $quantity, $gateway, $gatewayCurrency);
                $order->save();
                DB::commit();
                return redirect()->route('owner.subscription.index')
                    ->with('success', __('Cash Payment Request Sent Successfully! Wait for approval'));

            } elseif ($gateway->slug == 'mpesa') {
                if ($request->has('mpesa_transaction_code')) {
                    $order = $this->placeOrder(
                        $package, $durationType, $quantity, $gateway, $gatewayCurrency,
                        null, null, null, null, null, $request->mpesa_transaction_code
                    );
                    $order->save();
                    DB::commit();
                    return redirect()->route('owner.subscription.index')
                        ->with('success', __('Mpesa Transaction Code Submitted Successfully! Wait for approval'));
                }

                // STK push — auto-resolve platform subscription account
                $accountId = getOption('centresidence_mpesa_account_id');
                if (!$accountId) {
                    throw new Exception('Subscription payment account is not configured. Please contact support.');
                }
                $mpesaAccount = MpesaAccount::findOrFail($accountId);
                $paymentData['mpesaAccount'] = $mpesaAccount;

                $order = $this->placeOrder($package, $durationType, $quantity, $gateway, $gatewayCurrency);
                // fall through to makePayment below

            } else {
                $order = $this->placeOrder($package, $durationType, $quantity, $gateway, $gatewayCurrency);
                // fall through to makePayment below
            }

            $object = [
                'id'           => $order->id,
                'gateway'      => $gateway->slug,
                'callback_url' => route('payment.subscription.verify'),
                'currency'     => $gatewayCurrency->currency,
                'type'         => 'subscription',
            ];

            $payment      = new Payment($gateway->slug, $object);
            $paymentData['amount'] = self::chargeAmount($order);
            $responseData = $payment->makePayment($paymentData);

            if ($responseData['success']) {
                $order->payment_id = $responseData['payment_id'];
                $order->save();
                DB::commit(); // ← commit only after successful payment initiation

                if ($gateway->slug == 'mpesa') {
                    $url           = $responseData['redirect_url']
                        . '&merchant_id=' . $responseData['merchant_request_id']
                        . '&checkout_id=' . $responseData['checkout_request_id'];
                    $transactionId = $responseData['checkout_request_id'];
                    return response()->json([
                        'success'        => true,
                        'redirect_url'   => $url,
                        'transaction_id' => $transactionId,
                        'order_id'       => $order->id,
                    ]);
                } else {
                    return redirect($responseData['redirect_url']);
                }
            } 
            else {
                // Unknown send outcome: the prompt may still arrive and be paid, so the order must exist for its
                // signed callback to record (round 2 pass 2, 2026-12-27). Rolled back, the payment had nowhere to go.
                ! empty($responseData['unknown']) ? DB::commit() : DB::rollBack();
                if ($gateway->slug == 'mpesa') {
                    return response()->json([
                        'success' => false, 
                        'error'   => $responseData['message']
                    ]);
                }
                return redirect()->back()->with('error', $responseData['message']);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Subscription payment failed: ' . $e->getMessage(), [
                'exception' => $e,
                'request'   => $request->all(),
            ]);
            
            // M-Pesa STK uses fetch() so must return JSON, not a redirect
            if ($request->input('gateway') === 'mpesa' && !$request->has('mpesa_transaction_code')) {
                return response()->json([
                    'success' => false,
                    'error'   => __('Payment failed: ') . $e->getMessage(),
                ]);
            }
            
            return redirect()->route('owner.subscription.index')
                ->with('error', __('Payment Failed!'));
        }
    }

    public function verify(Request $request)
    {
        $order_id     = $request->get('id', '');
        $callback     = $request->get('callback', false);
        $stkSuccess   = $request->get('stk_success', false);
        $payerId      = $request->get('PayerID', null);
        $payment_id   = $request->get('paymentId', null);
        $gateway_slug = $request->get('gateway', null);
        $merchant_id  = $request->get('merchant_id', null);
        $checkout_id  = $request->get('checkout_id', null);
        $formattedGateway = ucfirst(strtolower($gateway_slug));
    
        if (filter_var($callback, FILTER_VALIDATE_BOOLEAN) === true) {
            if (filter_var($stkSuccess, FILTER_VALIDATE_BOOLEAN) === true) {
                // The browser's flag is client-set: say "renewed" only when the order really is paid (money sweep
                // round 3, 2026-12-27). It used to say so on the URL alone.
                $order = SubscriptionOrder::find($order_id);
                if (! $order || (int) $order->payment_status !== ORDER_PAYMENT_STATUS_PAID) {
                    return redirect()->route('owner.subscription.index')
                        ->with('info', __('Your payment is being confirmed. Please refresh in a moment.'));
                }

                return redirect()->route('owner.subscription.index')
                    ->with('success', __($formattedGateway . ' STK Payment Successfull. \nPackage Subscription Renewed!'));
            } else {
                return redirect()->route('owner.subscription.index')
                    ->with('error', __($formattedGateway . ' STK Payment Declined! \nPackage Subscription Not Renewed'));
            }
        }
    
        $order = SubscriptionOrder::findOrFail($order_id);
    
        if ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
            return redirect()->route('owner.subscription.index')
                ->with('success', __($formattedGateway . ' Payment Successfull. \nPackage Subscription Renewed!'));
        } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_CANCELLED) {
            return redirect()->route('owner.subscription.index')
                ->with('error', __($formattedGateway . ' Payment Declined! \nPackage Subscription Not Renewed'));
        }
    
        return handleSubscriptionPaymentConfirmation($order, $payerId, $gateway_slug, null);
    }

    public function placeOrder($package, $durationType, $quantity, $gateway, $gatewayCurrency, $bank_id = null, $bank_name = null, $bank_account_number = null, $deposit_by = null, $deposit_slip_id = null, $mpesa_transaction_code = null)
    {
        // What this purchase costs NOW for this owner: full price for a new plan or a renewal; only the
        // difference for the days left on an upgrade (PlanChangeService). Per-unit prices are display
        // only — the plan's flat price is what is charged.
        $quote = app(\App\Services\Subscription\PlanChangeService::class)->quote((int) auth()->id(), $package, (int) $durationType);
        $price = $quote->charge;

        // MERGE (B2 stage 4): bundle the owner's outstanding module-infra into the
        // actual charge. Infra is KES, so only bundle when the transaction currency
        // is KES (never add it across a currency conversion). Base-currency fields
        // (amount/subtotal/total) stay plan-only; only the charged transaction_amount
        // and the audit `infra_amount` reflect the bundle. Settled on payment success.
        $infraAmount = 0.0;
        if (strtoupper((string) $gatewayCurrency->currency) === 'KES') {
            $infraAmount = (float) app(\App\Centresidence\Services\InfraBillPaymentService::class)
                ->outstanding((int) auth()->id())['total'];
        }

        return SubscriptionOrder::create([
            'user_id'               => auth()->id(),
            'package_id'            => $package->id,
            'package_type'          => $package->type,
            'quantity'              => $quantity,
            'system_currency'       => Currency::where('current_currency', 'on')->first()->currency_code,
            'gateway_id'            => $gateway->id,
            'duration_type'         => $durationType,
            'gateway_currency'      => $gatewayCurrency->currency,
            'amount'                => $price,
            'subtotal'              => $price,
            'total'                 => $price,
            'transaction_amount'    => ($price * $gatewayCurrency->conversion_rate) + $infraAmount,
            'infra_amount'          => $infraAmount,
            'conversion_rate'       => $gatewayCurrency->conversion_rate,
            'payment_status'        => ORDER_PAYMENT_STATUS_PENDING,
            'bank_id'               => $bank_id,
            'bank_name'             => $bank_name,
            'bank_account_number'   => $bank_account_number,
            'deposit_by'            => $deposit_by,
            'deposit_slip_id'       => $deposit_slip_id,
            'mpesa_transaction_code'=> $mpesa_transaction_code,
            'change_type'           => $quote->kind,
            'period_end_at'         => $quote->kind === \App\Services\Subscription\PlanChangeQuote::UPGRADE ? $quote->endsAt : null,
            'credit_amount'         => $quote->credit > 0 ? $quote->credit : null,
        ]);
    }

    /**
     * What the payment provider is asked to collect, in the plan currency: the plan charge PLUS any
     * module infra bundled into the order. (Until 2026-12-14 only the plan was charged, yet a paid
     * order still marked the bundled infra bill paid — the bill was cleared without being collected.)
     */
    public static function chargeAmount(SubscriptionOrder $order): float
    {
        $rate  = (float) ($order->conversion_rate ?: 1);
        $infra = (float) ($order->infra_amount ?? 0);

        return round((float) $order->total + ($infra > 0 ? $infra / $rate : 0), 2);
    }

    public static function atRenewalMessage(\App\Services\Subscription\PlanChangeQuote $quote): string
    {
        return __('You are on :current until :end. Moving to :target takes effect when that period ends: from :opens you can renew straight onto :target, and the days left on :current are kept.', [
            'current' => $quote->current->name ?? __('your plan'),
            'end'     => $quote->startsAt?->format('j M Y'),
            'target'  => $quote->target->name,
            'opens'   => $quote->renewalOpensAt?->format('j M Y'),
        ]);
    }
}