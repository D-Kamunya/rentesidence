<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Models\Currency;
use App\Models\FileManager;
use App\Models\Gateway;
use App\Models\GatewayCurrency;
use App\Models\MpesaAccount;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\Payment\Payment;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProductPaymentController extends Controller
{
    protected CommissionService $commissionService;

    public function __construct()
    {
        $this->commissionService = new CommissionService();
    }

    public function checkout(CheckoutRequest $request)
    {
        // The seller's shop must be open: not paused (plan not renewed) and not suspended by an admin.
        // Checked before anything is placed; neutral wording for the buyer.
        $standing = app(\App\Services\OwnerStandingService::class);
        $sellerOwnerIds = \App\Models\Product::whereIn('id', collect($request->input('products'))->pluck('id')->filter()->all() ?: [0])
            ->pluck('owner_user_id')->unique();
        foreach (\App\Models\Owner::whereIn('id', $sellerOwnerIds)->pluck('user_id') as $sellerUserId) {
            if ($standing->marketplaceBlock((int) $sellerUserId)) {
                return response()->json(['success' => false, 'error' => __('This shop is unavailable right now, so new orders can\'t be placed.')]);
            }
        }

        DB::beginTransaction();
        try {
            // ── using Centresidence gateway, not owner's ──────
            // The centresidence_mpesa_account_id is set by admin in markeplace accounts settings
            // ALWAYS the platform's marketplace account. The order is booked as platform-collected
            // (held, then the owner's wallet is credited net), so a client-posted account id must
            // never redirect the STK: that would credit the owner for money the platform never got.
            $accountId = getOption('centresidence_mpesa_account_id');

            if (!$accountId) {
                throw new Exception('Marketplace payments are not configured. Please contact support.');
            }

            $mpesaAccount    = MpesaAccount::findOrFail($accountId);
            $gateway         = Gateway::findOrFail($mpesaAccount->gateway_id);
            $gatewayCurrency = GatewayCurrency::where('gateway_id', $gateway->id)->first();

            if (!$gatewayCurrency) {
                throw new Exception('Payment currency not configured. Please contact support.');
            }

            $products = $request->input('products');


            // SECURITY: never trust the client-supplied `cartTotal` as the charge amount.
            // Recompute the total server-side from the real product prices, so a tampered
            // cart total (e.g. cartTotal=1 for expensive goods) can't underpay an order.
            $cartAmount = $this->computeServerCartTotal($products, (float) $request->cartTotal);

            // ── Place order ──────────────────────────────────────────
            $order = $this->placeOrder($cartAmount, $gateway, $gatewayCurrency);
            $this->addProductOrderItems($order, $products);
            DB::commit();

            // ── Route to STK push via centresidence account ──────────
            $paymentData['mpesaAccount'] = $mpesaAccount;
            // Editable STK target (defaults to the buyer's registered number when blank —
            // MpesaService falls back to auth()->user()->contact_number).
            $paymentData['mpesaNumber'] = $request->filled('mpesa_number') ? $request->mpesa_number : null;

            $object = [
                'id'           => $order->id,
                'gateway'      => $gateway->slug,
                'callback_url' => route('payment.products.verify'),
                'currency'     => $gatewayCurrency->currency,
                'type'         => 'ProductOrder',
            ];

            $payment      = new Payment($gateway->slug, $object);
            $paymentData['amount'] = $order->total;
            $responseData = $payment->makePayment($paymentData);

            if ($responseData['success']) {
                $order->payment_id = $responseData['payment_id'];
                $order->save();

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
                return response()->json([
                    'success' => false,
                    'error'   => $responseData['message'],
                ]);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Marketplace payment failed: ' . $e->getMessage(), [
                'exception' => $e,
                'request'   => $request->all(),
            ]);
            return response()->json([
                'success' => false,
                'error'   => __('Payment failed. Please try again.'),
            ]);
        }
    }

    public function verify(Request $request)
    {
        $order_id     = $request->get('id', '');
        $callback     = $request->get('callback', false);
        $stkSuccess   = $request->get('stk_success', false);
        $payerId      = $request->get('PayerID', NULL);
        $gateway_slug = $request->get('gateway', NULL);
        $formattedGateway = ucfirst(strtolower($gateway_slug));

        if (filter_var($callback, FILTER_VALIDATE_BOOLEAN) === true) {
            if (filter_var($stkSuccess, FILTER_VALIDATE_BOOLEAN) === true) {

                $order = ProductOrder::find($order_id);
                if ($order && $order->payment_status !== ORDER_PAYMENT_STATUS_PAID) {
                    // SECURITY: the browser `stk_success` flag can't authorise settlement
                    // (it's client-set) — confirm the STK result server-side before marking
                    // the order paid / paying commission, so a buyer can't get goods free
                    // by forging the flag. The authenticated callback is the primary path;
                    // if we can't confirm yet, defer to the receipt (shows pending state).
                    if (!mpesaStkConfirmed($order->payment_id)) {
                        return redirect()->route('tenant.product.order.receipt', $order_id)
                            ->with('info', __('Your payment is being confirmed. This page will update shortly.'));
                    }

                    DB::beginTransaction();
                    try {
                        $order->payment_status = ORDER_PAYMENT_STATUS_PAID;
                        $order->transaction_id = str_replace('-', '', uuid_create());
                        $order->save();

                        // ── Escrow: hold proceeds on payment; released on delivery ─────
                        $order->load('orderItems.product');
                        $this->commissionService->holdOnPayment($order);

                        DB::commit();
                    } catch (\Exception $e) {
                        DB::rollBack();
                        Log::error('Commission processing failed: ' . $e->getMessage(), [
                            'order_id' => $order_id,
                            'trace'     => $e->getTraceAsString(),
                        ]);
                    }
                }

                return redirect()->route('tenant.product.order.receipt', $order_id)
                    ->with('success', __($formattedGateway . ' Payment Successful.'));

            } else {
                $order = ProductOrder::find($order_id);
                if ($order && $order->payment_status === ORDER_PAYMENT_STATUS_PENDING) {
                    DB::beginTransaction();
                    try {
                        $order->payment_status = PRODUCT_ORDER_STATUS_CANCELLED;
                        $order->save();
                        DB::commit();
                    } catch (\Exception $e) {
                        DB::rollBack();
                    }
                }

                return redirect()->route('tenant.product.index')
                    ->with('error', __($formattedGateway . ' STK Payment Declined!'));
            }
        }

        $order = ProductOrder::findOrFail($order_id);

        if ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
            return redirect()->route('tenant.product.order.receipt', $order->id)
                ->with('success', __($formattedGateway . ' Payment Successful.'));
        } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_CANCELLED) {
            return redirect()->route('tenant.product.index')
                ->with('error', __($formattedGateway . ' Payment Declined!'));
        }

        return handleProductPaymentConfirmation($order, $payerId, $gateway_slug, null);
    }

    /**
     * Server-authoritative cart total = sum(real product price × quantity). The client
     * `cartTotal` is display-only and must never be the charge amount. A material mismatch
     * is logged as a possible tampering signal, but we always charge the server figure.
     */
    private function computeServerCartTotal($products, float $clientTotal): float
    {
        $total = 0.0;

        foreach ((array) $products as $line) {
            $product = Product::find($line['id'] ?? null);
            $qty     = (int) ($line['quantity'] ?? 0);

            if (! $product || $qty < 1) {
                throw new Exception('One or more items in your cart are no longer available.');
            }

            $total += (float) $product->price * $qty;
        }

        $total = round($total, 2);

        if ($total < 1) {
            throw new Exception('Invalid cart total.');
        }

        if (abs($total - $clientTotal) > 0.01) {
            \Illuminate\Support\Facades\Log::warning('Marketplace checkout cart-total mismatch (charging server figure)', [
                'user_id' => auth()->id(),
                'client_total' => $clientTotal,
                'server_total' => $total,
            ]);
        }

        return $total;
    }

    public function addProductOrderItems($order, $products): void
    {
        foreach ($products as $product) {
            $order->orderItems()->create([
                'product_id' => $product['id'],
                'quantity'   => $product['quantity'],
            ]);
        }
    }

    public function placeOrder(
        $amount,
        $gateway,
        $gatewayCurrency
    ): ProductOrder {
        return ProductOrder::create([
            'user_id'            => auth()->id(),
            'amount'             => $amount,
            'system_currency'    => Currency::where('current_currency', 'on')->first()->currency_code,
            'gateway_id'         => $gateway->id,
            'gateway_currency'   => $gatewayCurrency->currency,
            'subtotal'           => $amount,
            'total'              => $amount,
            'transaction_amount' => $amount * $gatewayCurrency->conversion_rate,
            'conversion_rate'    => $gatewayCurrency->conversion_rate,
            'payment_status'     => ORDER_PAYMENT_STATUS_PENDING,
            'order_status'       => ORDER_STATUS_PENDING,
        ]);
    }
}