<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Http\Requests\InstantCheckoutRequest;
use App\Models\Bank;
use App\Models\MpesaAccount;
use App\Models\Currency;
use App\Models\FileManager;
use App\Models\Gateway;
use App\Models\GatewayCurrency;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\CommissionService;
use App\Services\Payment\Payment;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    protected CommissionService $commissionService;

    public function __construct()
    {
        $this->commissionService = new CommissionService();
    }

    // ──────────────────────────────────────────────────────────────────────────
    // CHECKOUT (authenticated tenant)
    // ──────────────────────────────────────────────────────────────────────────

    public function checkout(CheckoutRequest $request)
    {
        // No active landlord relationship → no paying an old balance into a closed tenancy (round 5 pass 2,
        // 2026-12-27). The pay page, the pay link (410) and the one-PIN bundle already refused; a direct POST here
        // didn't, so a moved-out tenant could still push money to the defunct account.
        if (auth()->user()->isOwnerlessTenant()) {
            $msg = __('This invoice can no longer be paid — your tenancy has ended.');
            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'error' => $msg])
                : redirect()->route('tenant.invoice.index')->with('error', $msg);
        }

        $invoice = Invoice::where('owner_user_id', auth()->user()->owner_user_id)
            ->where('tenant_id', auth()->user()->tenant->id)
            ->findOrFail($request->invoice_id);

        // Already paid (a pay page left open while cash was recorded): never start a second payment.
        // The pay link and the one-PIN bundle refuse paid invoices the same way.
        if ((int) $invoice->status === INVOICE_STATUS_PAID) {
            $msg = __('This invoice is already paid.');

            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'error' => $msg])
                : redirect()->back()->with('error', $msg);
        }

        // Nothing to pay: an invoice totalling zero or less is a credit. Refuse before any STK push.
        if ((float) $invoice->amount <= 0) {
            $msg = __('There is nothing to pay on this invoice.');

            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'error' => $msg])
                : redirect()->back()->with('error', $msg);
        }

        // A move-in (booking) invoice for a unit that has since gone to someone else → refuse
        // before any payment starts.
        if ($blocker = app(\App\Services\TenantApplicationService::class)->moveInPaymentBlocker($invoice)) {
            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'error' => $blocker])
                : redirect()->back()->with('error', $blocker);
        }

        // A month inside a one-PIN bundle that's still waiting for M-Pesa can't be pushed again alone.
        if (\App\Services\Payment\RentBundleService::inPendingBundle($invoice)) {
            $msg = __('This month is part of a combined payment in progress. Check your phone, or try again in a few minutes.');

            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'error' => $msg])
                : redirect()->back()->with('error', $msg);
        }

        // Editable STK target (defaults to the tenant's registered number when blank —
        // MpesaService falls back to auth()->user()->contact_number). Set once up front so
        // every M-Pesa path below (transaction-model and standard owner-gateway) uses it.
        $paymentData = [];
        $paymentData['mpesaNumber'] = $request->filled('mpesa_number') ? $request->mpesa_number : null;

        // ── Transaction model: resolve company gateway and return early ────────
        // STK push fires to the company's M-Pesa account.
        // Completely bypasses owner gateway lookup — nothing below this block
        // runs for transaction-model tenants.
        $isRentTransaction = $this->ownerIsTransactionModel($invoice);


        if ($isRentTransaction) {
            DB::beginTransaction();
            try {
                $rentGateway                 = $this->centresidenceRentGateway();
                $gateway                     = $rentGateway['gateway'];
                $gatewayCurrency             = $rentGateway['gatewayCurrency'];
                $paymentData['mpesaAccount'] = $rentGateway['mpesaAccount'];
                $order                       = $this->placeOrder($invoice, $gateway, $gatewayCurrency);
                $invoice->order_id = $order->id;
                $invoice->save();
                
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Checkout transaction model failed: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'error'   => $e->getMessage(),
                ]);
            }

            // Fire STK push to company account
            $object = [
                'id'                  => $order->id,
                'gateway'             => $gateway->slug,
                'callback_url'        => route('payment.verify'),
                'currency'            => $gatewayCurrency->currency,
                'type'                => 'RentPayment',
                'is_rent_transaction' => true,
            ];

            $payment               = new Payment($gateway->slug, $object);
            $paymentData['amount'] = $order->total;
            $responseData          = $payment->makePayment($paymentData);

            if ($responseData['success']) {
                $order->payment_id = $responseData['payment_id'];
                $order->save();

                $url = $responseData['redirect_url']
                     . '&merchant_id='         . $responseData['merchant_request_id']
                     . '&checkout_id='         . $responseData['checkout_request_id']
                     . '&is_rent_transaction=1';

                return response()->json([
                    'success'             => true,
                    'redirect_url'        => $url,
                    'transaction_id'      => $responseData['checkout_request_id'],
                    'is_rent_transaction' => true,
                ]);
            }

            return response()->json([
                'success' => false,
                'error'   => $responseData['message'],
            ]);
        }

        // ── Standard path: owner's own gateway ────────────────────────────────
        // Only reached for subscription-model owners.
        // STK push fires to the owner's own M-Pesa account.
        $gateway = Gateway::where([
            'owner_user_id' => auth()->user()->owner_user_id,
            'slug'          => $request->gateway,
            'status'        => ACTIVE,
        ])->firstOrFail();

        $gatewayCurrency = GatewayCurrency::where([
            'owner_user_id' => auth()->user()->owner_user_id,
            'gateway_id'    => $gateway->id,
            'currency'      => $request->currency,
        ])->firstOrFail();

        // ── Bank ──────────────────────────────────────────────────────────────
        if ($gateway->slug == 'bank') {
            DB::beginTransaction();
            try {
                $bank                = Bank::where(['gateway_id' => $gateway->id, 'id' => $request->bank_id])->firstOrFail();
                $bank_id             = $bank->id;
                $bank_name           = $bank->name;
                $bank_account_number = $bank->bank_account_number;
                $deposit_by          = $request->deposit_by;
                $deposit_slip_id     = null;

                if ($request->hasFile('bank_slip')) {
                    $newFile = new FileManager();
                    $upload  = $newFile->upload('Order', $request->bank_slip);
                    if ($upload['status']) {
                        $deposit_slip_id             = $upload['file']->id;
                        $upload['file']->origin_type = "App\Models\Order";
                        $upload['file']->save();
                    } else {
                        throw new Exception($upload['message']);
                    }
                } else {
                    throw new Exception('The Bank slip is required');
                }

                $order                  = $this->placeOrder($invoice, $gateway, $gatewayCurrency, $bank_id, $bank_name, $bank_account_number, $deposit_by, $deposit_slip_id);
                $order->deposit_slip_id = $deposit_slip_id;
                $order->save();
                $invoice->order_id      = $order->id;
                $invoice->save();
                DB::commit();

                return redirect()->route('tenant.invoice.index')
                    ->with('success', __('Bank Details Sent Successfully! Wait for approval'));
            } catch (\Exception $e) {
                DB::rollBack();
                return redirect()->route('tenant.invoice.index')->with('error', __('Payment Failed!'));
            }

        // ── M-Pesa (subscription model — STK push to owner's own account) ────
        } elseif ($gateway->slug == 'mpesa') {

            // Manual transaction code submission — no STK push
            if ($request->has('mpesa_transaction_code')) {
                $order = $this->placeOrder($invoice, $gateway, $gatewayCurrency, null, null, null, null, null, $request->mpesa_transaction_code);
                $order->save();
                return redirect()->route('tenant.invoice.index')
                    ->with('success', __('Mpesa Transaction Code Submitted Successfully! Wait for approval'));
            }

            // STK push to owner's own M-Pesa account — the one that serves THIS invoice's property
            // (MpesaAccountResolver). A posted mpesa_account_id only counts when it's a valid candidate,
            // so a tampered form can't push to an inactive account or another property's account.
            $mpesaAccount = app(\App\Services\MpesaAccountResolver::class)
                ->resolveForInvoice($invoice, $request->filled('mpesa_account_id') ? (int) $request->mpesa_account_id : null);
            if (is_null($mpesaAccount) || (int) $mpesaAccount->gateway_id !== (int) $gateway->id) {
                return response()->json([
                    'success' => false,
                    'error'   => __('M-Pesa isn\'t set up for this property yet. Please contact your landlord.'),
                ]);
            }

            DB::beginTransaction();
            try {
                $paymentData['mpesaAccount'] = $mpesaAccount;
                $order                       = $this->placeOrder($invoice, $gateway, $gatewayCurrency);
                
                $invoice->order_id = $order->id;
                $invoice->save();
                
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Checkout mpesa setup failed: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'error'   => __('Payment Failed. Please try again.'),
                ]);
            }

        // ── Cash ──────────────────────────────────────────────────────────────
        } elseif ($gateway->slug == 'cash') {
            $order             = $this->placeOrder($invoice, $gateway, $gatewayCurrency);
            $invoice->order_id = $order->id;
            $invoice->save();
            return redirect()->route('tenant.invoice.index')
                ->with('success', __('Cash Payment Request Sent Successfully! Wait for approval'));

        // ── Other gateways ────────────────────────────────────────────────────
        } else {
            $order = $this->placeOrder($invoice, $gateway, $gatewayCurrency);
        }

        // ── Fire payment for subscription-model owners ─────────────────────────
        // Reached by: mpesa STK push and other non-bank/cash gateways.
        // Bank and cash return early above; transaction model returns early at top.
        $object = [
            'id'                  => $order->id,
            'gateway'             => $gateway->slug,
            'callback_url'        => route('payment.verify'),
            'currency'            => $gatewayCurrency->currency,
            'type'                => 'RentPayment',
            'is_rent_transaction' => false,
        ];

        $payment               = new Payment($gateway->slug, $object);
        $paymentData['amount'] = $order->total;
        $responseData          = $payment->makePayment($paymentData);

        if ($responseData['success']) {
            $order->payment_id = $responseData['payment_id'];
            $order->save();

            if ($gateway->slug == 'mpesa') {
                $url = $responseData['redirect_url']
                     . '&merchant_id='         . $responseData['merchant_request_id']
                     . '&checkout_id='         . $responseData['checkout_request_id']
                     . '&is_rent_transaction=0';

                return response()->json([
                    'success'             => true,
                    'redirect_url'        => $url,
                    'transaction_id'      => $responseData['checkout_request_id'],
                    'is_rent_transaction' => false,
                ]);
            }

            return redirect($responseData['redirect_url']);

        } else {
            if ($gateway->slug == 'mpesa') {
                return response()->json([
                    'success' => false,
                    'error'   => $responseData['message'],
                ]);
            }
            return redirect()->back()->with('error', $responseData['message']);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // INSTANT CHECKOUT (unauthenticated external link)
    // ──────────────────────────────────────────────────────────────────────────

    public function instantCheckout(InstantCheckoutRequest $request, string $token)
    {
        $invoice = Invoice::where('payment_token', $token)
            ->where('payment_token_expires_at', '>', now())
            // whereIn, not where: `where('status', [0,2])` silently binds only the
            // first element (status = 0 / PENDING), so OVERDUE invoices — the ones
            // most likely being paid late via this link — failed firstOrFail.
            ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])
            ->firstOrFail();

        // Refuse payment on a closed/released tenancy — no active landlord to receive it.
        if (optional($invoice->tenant)->status == TENANT_STATUS_CLOSE) {
            return response()->json([
                'success' => false,
                'error'   => __('This payment link is no longer active — the tenancy has ended.'),
            ], 410);
        }

        // Nothing to pay: an invoice totalling zero or less is a credit. Refuse before any STK push.
        if ((float) $invoice->amount <= 0) {
            return response()->json(['success' => false, 'error' => __('There is nothing to pay on this invoice.')], 422);
        }

        // A move-in (booking) invoice for a unit that has since gone to someone else → refuse
        // BEFORE the STK, so nobody pays for a unit they can't have.
        if ($blocker = app(\App\Services\TenantApplicationService::class)->moveInPaymentBlocker($invoice)) {
            return response()->json(['success' => false, 'error' => $blocker], 409);
        }

        // A month inside a one-PIN bundle that's still waiting for M-Pesa can't be pushed again alone.
        if (\App\Services\Payment\RentBundleService::inPendingBundle($invoice)) {
            return response()->json(['success' => false, 'error' => __('This month is part of a combined payment in progress. Check your phone, or try again in a few minutes.')], 409);
        }

        // ── Transaction model: resolve company gateway and return early ────────
        // Mirrors the same pattern as checkout(). Owner may have no M-Pesa
        // gateway of their own — we must not look it up before checking this.
        $isRentTransaction = $this->ownerIsTransactionModel($invoice);

        if ($isRentTransaction) {
            try {
                $rentGateway                 = $this->centresidenceRentGateway();
                $gateway                     = $rentGateway['gateway'];
                $gatewayCurrency             = $rentGateway['gatewayCurrency'];
                $paymentData['mpesaAccount'] = $rentGateway['mpesaAccount'];
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'error'   => $e->getMessage(),
                ], 422);
            }
        } else {
            // ── Standard: owner's own M-Pesa gateway ──────────────────────────
            $gateway = Gateway::where([
                'owner_user_id' => $invoice->owner_user_id,
                'slug'          => 'mpesa',
                'status'        => ACTIVE,
            ])->first();

            if (!$gateway) {
                return response()->json([
                    'success' => false,
                    'error'   => 'M-Pesa payment is currently unavailable. Please contact your landlord.',
                ], 422);
            }

            $gatewayCurrency = GatewayCurrency::where([
                'owner_user_id' => $invoice->owner_user_id,
                'gateway_id'    => $gateway->id,
                'currency'      => 'KES',
            ])->first();

            if (!$gatewayCurrency) {
                return response()->json([
                    'success' => false,
                    'error'   => 'M-Pesa payment is currently unavailable. Please contact your landlord.',
                ], 422);
            }

            // Was `first()` on the gateway with no status check — it could push to a switched-off
            // account. Now: the ACTIVE account that serves this invoice's property.
            $mpesaAccount = app(\App\Services\MpesaAccountResolver::class)
                ->resolveForInvoice($invoice, $request->filled('mpesa_account_id') ? (int) $request->mpesa_account_id : null);
            if (is_null($mpesaAccount) || (int) $mpesaAccount->gateway_id !== (int) $gateway->id) {
                return response()->json([
                    'success' => false,
                    'error'   => __('M-Pesa payment is currently unavailable. Please contact your landlord.'),
                ], 422);
            }
            $paymentData['mpesaAccount'] = $mpesaAccount;
        }

        $paymentData['mpesaNumber'] = $request->mpesa_number;
        $order = $this->placeOrder($invoice, $gateway, $gatewayCurrency);
        // A pay link is the invoice tenant's: whoever opens it, the payer of record is that tenant.
        if ($invoice->tenant && (int) $order->user_id !== (int) $invoice->tenant->user_id) {
            $order->user_id = $invoice->tenant->user_id;
            $order->save();
        }

        $object = [
            'id'                  => $order->id,
            'owner_id'            => $invoice->owner_user_id,
            'gateway'             => $gateway->slug,
            'callback_url'        => route('payment.verify'),
            'currency'            => $gatewayCurrency->currency,
            'type'                => 'RentPayment',
            'is_rent_transaction' => $isRentTransaction,
        ];

        $payment               = new Payment($gateway->slug, $object);
        $paymentData['amount'] = $order->total;
        $responseData          = $payment->makePayment($paymentData);

        if ($responseData['success']) {
            $order->payment_id = $responseData['payment_id'];
            $order->save();

            $url = $responseData['redirect_url']
                 . '&merchant_id='         . $responseData['merchant_request_id']
                 . '&checkout_id='         . $responseData['checkout_request_id']
                 . '&payment_token='       . $invoice->payment_token
                 . '&is_rent_transaction=' . ($isRentTransaction ? '1' : '0');

            return response()->json([
                'success'             => true,
                'redirect_url'        => $url,
                'transaction_id'      => $responseData['checkout_request_id'],
                'is_rent_transaction' => $isRentTransaction,
            ]);
        }

        return response()->json([
            'success' => false,
            'error'   => $responseData['message'],
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // VERIFY (STK callback redirect)
    // ──────────────────────────────────────────────────────────────────────────

    public function verify(Request $request)
    {
        $order_id          = $request->get('id');
        $callback          = $request->get('callback', false);
        $stkSuccess        = $request->get('stk_success', false);
        $payerId           = $request->get('PayerID', null);
        $payment_id        = $request->get('paymentId', null);
        $gateway_slug      = $request->get('gateway', null);
        $merchant_id       = $request->get('merchant_id', null);
        $checkout_id       = $request->get('checkout_id', null);
        $formattedGateway  = ucfirst(strtolower($gateway_slug));
        $payment_token     = $request->get('payment_token', null);
        // NOT read from the request: is_rent_transaction in this URL is client-controlled. Routing is
        // decided per order from the gateway it was placed on (Order::isPlatformRoutedRent), below.
        $isRentTransaction = false;

        // The instant-pay link is a BEARER link, not tied to a logged-in session — a guest, the
        // tenant, or an owner/admin testing may all tap it. So whenever we have a payment_token,
        // land on the PUBLIC instant-pay page (which renders the paid receipt). Redirecting an
        // authenticated NON-tenant (or a guarded tenant) to tenant.invoice.index 403'd on the
        // ['auth','tenant'] middleware, so the payer couldn't see the receipt they just paid for.
        $redirect = $payment_token
            ? route('instant.invoice.pay', ['token' => $payment_token])
            : (auth()->check() ? route('tenant.invoice.index') : route('login'));

        // ── Guard: missing order ID ────────────────────────────────────────────
        // Prevents findOrFail('') throwing an unhandled ModelNotFoundException
        // when someone hits the verify URL with no id parameter.
        if (!$order_id) {
            return redirect($redirect)->with('error', __('Invalid payment reference.'));
        }

        // ── Pusher callback branch ─────────────────────────────────────────────
        if (filter_var($callback, FILTER_VALIDATE_BOOLEAN) === true) {

            if (filter_var($stkSuccess, FILTER_VALIDATE_BOOLEAN) === true) {

                $order  = Order::find($order_id);
                $isPaid = $order && (int) $order->payment_status === INVOICE_STATUS_PAID;

                // SECURITY: the browser `stk_success` flag is client-set and cannot
                // authorise settlement — confirm the STK result server-side before marking
                // the order paid / crediting rent commission, so a payer can't forge "paid"
                // (and phantom commission) without paying. The authenticated M-Pesa callback
                // stays the primary settlement path (it may already have marked it paid).
                if ($order && !$isPaid && mpesaStkConfirmed($order->payment_id)) {
                    // Same exactly-once settler as the callback: if the callback already won, this
                    // settles nothing; if this wins, the callback will settle nothing.
                    try {
                        app(\App\Services\Payment\RentOrderSettler::class)->settle($order);
                    } catch (\App\Exceptions\PaymentNotRecorded $e) {
                        // Paid but not recorded yet: it stays pending for reconcile and says "being confirmed" below.
                    }
                    $isPaid = (int) $order->fresh()->payment_status === ORDER_PAYMENT_STATUS_PAID;
                }

                // Not yet confirmed (callback still in flight) — don't claim success.
                if (!$isPaid) {
                    return redirect($redirect)
                        ->with('info', __('Your rent payment is being confirmed. Please refresh in a moment.'));
                }

                // Authenticated tenants land on the rent receipt (mirrors the marketplace
                // order receipt); guests on an instant link keep their token page.
                $successRedirect = (auth()->check() && $order && $order->invoice_id)
                    ? route('tenant.invoice.receipt', $order->invoice_id)
                    : $redirect;

                return redirect($successRedirect)
                    ->with('success', __($formattedGateway . ' STK Payment Successful. Rent Paid!'));

            } else {
                return redirect($redirect)
                    ->with('error', __($formattedGateway . ' STK Payment Declined! Rent Not Paid'));
            }
        }

        // ── Non-callback branch (polling fallback) ─────────────────────────────
        // handlePaymentConfirmation() already handles commission with its own
        // idempotency guard, so no additional commission call is needed here.
        $order = Order::findOrFail($order_id);
        $isRentTransaction = $order->isPlatformRoutedRent();

        if ($order->payment_status == INVOICE_STATUS_PAID) {
            $successRedirect = (auth()->check() && $order->invoice_id)
                ? route('tenant.invoice.receipt', $order->invoice_id)
                : $redirect;
            return redirect($successRedirect)
                ->with('success', __($formattedGateway . ' Payment Successful. Rent Paid!'));
        }

        if ($order->payment_status == ORDER_PAYMENT_STATUS_CANCELLED) {
            return redirect($redirect)
                ->with('error', __($formattedGateway . ' Payment Declined! Rent Not Paid'));
        }

        return handlePaymentConfirmation($order, $payment_token, $payerId, $gateway_slug, null, $isRentTransaction);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // ONE-PIN BUNDLE (several unpaid months, one M-Pesa prompt) — 2026-12-10
    // ──────────────────────────────────────────────────────────────────────────

    /** Tenant portal: pay the ticked months in one prompt. */
    public function bundleCheckout(Request $request)
    {
        $request->merge(['mpesa_number' => preg_replace('/[\s-]/', '', (string) $request->input('mpesa_number'))]);
        $request->validate([
            'invoice_ids'   => ['required', 'array', 'min:1', 'max:24'],
            'invoice_ids.*' => ['integer'],
            'mpesa_number'  => ['nullable', 'regex:/^(?:\+?254|0)?[17]\d{8}$/'],
        ]);

        $user = auth()->user();
        if ($user->isOwnerlessTenant() || ! $user->tenant) {
            return response()->json(['success' => false, 'error' => __('These invoices can no longer be paid — your tenancy has ended.')]);
        }

        return $this->startBundle(
            $user->tenant,
            (array) $request->input('invoice_ids'),
            $request->filled('mpesa_number') ? $request->mpesa_number : $user->contact_number,
            $request->filled('mpesa_account_id') ? (int) $request->mpesa_account_id : null,
            null
        );
    }

    /** Pay link (no login): the link's own tenant's unpaid months only. */
    public function instantBundleCheckout(InstantCheckoutRequest $request, string $token)
    {
        $request->validate(['invoice_ids' => ['required', 'array', 'min:1', 'max:24'], 'invoice_ids.*' => ['integer']]);

        $anchor = Invoice::where('payment_token', $token)
            ->where('payment_token_expires_at', '>', now())
            ->firstOrFail();
        $tenant = $anchor->tenant;
        if (! $tenant || (int) $tenant->status === TENANT_STATUS_CLOSE) {
            return response()->json(['success' => false, 'error' => __('This payment link is no longer active — the tenancy has ended.')], 410);
        }

        return $this->startBundle(
            $tenant,
            (array) $request->input('invoice_ids'),
            $request->mpesa_number,
            $request->filled('mpesa_account_id') ? (int) $request->mpesa_account_id : null,
            $token
        );
    }

    /**
     * Shared: validate the months (server-side, the tenant's own only), route the money exactly as a
     * single payment would, open the bundle and send ONE STK for the recomputed total.
     */
    private function startBundle(\App\Models\Tenant $tenant, array $invoiceIds, ?string $mpesaNumber, ?int $postedAccountId, ?string $paymentToken)
    {
        $bundles  = app(\App\Services\Payment\RentBundleService::class);
        $invoices = $bundles->select($tenant, $invoiceIds);
        if (is_string($invoices)) {
            return response()->json(['success' => false, 'error' => $invoices], 422);
        }
        $first = $invoices->first();

        // Routing: the same decision a single checkout makes for these invoices, fixed now.
        $isRentTransaction = $this->ownerIsTransactionModel($first);
        if ($isRentTransaction) {
            try {
                // Its exceptions are written for people ("not configured, contact support").
                $rentGateway = $this->centresidenceRentGateway();
            } catch (\Exception $e) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }
            $gateway         = $rentGateway['gateway'];
            $gatewayCurrency = $rentGateway['gatewayCurrency'];
            $mpesaAccount    = $rentGateway['mpesaAccount'];
        } else {
            $gateway = Gateway::where(['owner_user_id' => $first->owner_user_id, 'slug' => 'mpesa', 'status' => ACTIVE])->first();
            $gatewayCurrency = $gateway
                ? GatewayCurrency::where(['owner_user_id' => $first->owner_user_id, 'gateway_id' => $gateway->id, 'currency' => 'KES'])->first()
                : null;
            // Every month must be paid into the SAME account (the one serving its property).
            $resolver = app(\App\Services\MpesaAccountResolver::class);
            $accounts = $invoices->map(fn ($inv) => $resolver->resolveForInvoice($inv, $postedAccountId));
            $mpesaAccount = $accounts->first();
            if (! $gateway || ! $gatewayCurrency || ! $mpesaAccount || (int) $mpesaAccount->gateway_id !== (int) $gateway->id
                || $accounts->contains(fn ($a) => ! $a || (int) $a->id !== (int) $mpesaAccount->id)) {
                return response()->json(['success' => false, 'error' => __('These months can\'t be paid together. Pay them one at a time, or contact your landlord.')], 422);
            }
        }

        // The payer of record: the logged-in tenant in the portal; on a pay link ALWAYS the link's tenant
        // (an owner or admin who opens a tenant's link must not become the payer of the tenant's rent).
        $payerId = $paymentToken ? (int) $tenant->user_id : (int) (auth()->id() ?? $tenant->user_id);
        $bundle = $bundles->open($invoices, $gateway, $gatewayCurrency, $mpesaAccount, $payerId);

        $payment = new Payment($gateway->slug, [
            'id'           => $bundle->id,
            'owner_id'     => $first->owner_user_id,
            'gateway'      => $gateway->slug,
            'callback_url' => route('payment.bundle.verify', $bundle->id),
            'currency'     => $gatewayCurrency->currency,
            'type'         => 'RentBundle',
        ]);
        $responseData = $payment->makePayment([
            'amount'       => (float) $bundle->total,
            'mpesaNumber'  => $mpesaNumber,
            'phone'        => $mpesaNumber,
            'mpesaAccount' => $mpesaAccount,
        ]);

        if (! $responseData['success']) {
            // A send whose outcome is unknown may still be paid: keep the bundle open so its signed callback can
            // record it (it only blocks these months for a few minutes). A definite failure closes it.
            if (empty($responseData['unknown'])) {
                $bundles->cancel($bundle, null);
            }

            return response()->json(['success' => false, 'error' => $responseData['message']]);
        }
        $bundles->recordPush($bundle, $responseData['payment_id']);

        $url = $responseData['redirect_url']
             . '&checkout_id=' . $responseData['checkout_request_id']
             . ($paymentToken ? '&payment_token=' . urlencode($paymentToken) : '');

        return response()->json([
            'success'        => true,
            'redirect_url'   => $url,
            'transaction_id' => $responseData['checkout_request_id'],
            'months'         => $bundle->invoice_count,
            'total'          => (float) $bundle->total,
        ]);
    }

    /** Where the browser lands after the bundle's STK. Reports the outcome; never settles anything. */
    public function bundleVerify(Request $request, int $bundle)
    {
        $paymentToken = $request->get('payment_token');
        $redirect = $paymentToken
            ? route('instant.invoice.pay', ['token' => $paymentToken])
            : (auth()->check() ? route('tenant.invoice.index') : route('login'));

        $record = \App\Models\PaymentBundle::find($bundle);
        if (! $record) {
            return redirect($redirect)->with('error', __('Invalid payment reference.'));
        }

        return match ((int) $record->status) {
            \App\Models\PaymentBundle::STATUS_PAID => redirect($redirect)->with('success', trans_choice(
                '{1} Paid: 1 invoice, KES :total. Your receipt is ready.|[2,*] Paid: :count invoices in one go, KES :total. Each one has its own receipt.',
                (int) $record->invoice_count, ['count' => $record->invoice_count, 'total' => number_format((float) $record->total)])),
            \App\Models\PaymentBundle::STATUS_REVIEW => redirect($redirect)->with('info', __('We received your payment and are confirming it. You\'ll get your receipts shortly.')),
            \App\Models\PaymentBundle::STATUS_CANCELLED => redirect($redirect)->with('error', __('The M-Pesa payment didn\'t go through, so nothing was paid. You can try again.')),
            default => filter_var($request->get('stk_success', true), FILTER_VALIDATE_BOOLEAN) === false && filter_var($request->get('callback', false), FILTER_VALIDATE_BOOLEAN)
                ? redirect($redirect)->with('error', __('The M-Pesa payment didn\'t go through, so nothing was paid. You can try again.'))
                : redirect($redirect)->with('info', __('Your payment is being confirmed. Please refresh in a moment.')),
        };
    }

    public function verifyRedirect($type = 'error')
    {
        $data['type']    = $type;
        $data['message'] = $type === 'success' ? __('Payment Successful!') : __('Payment Failed!');
        return view('common.verify-redirect', $data);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // PRIVATE HELPERS
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Place an invoice order.
     */
    public function placeOrder(
        $invoice,
        $gateway,
        $gatewayCurrency,
        $bank_id = null,
        $bank_name = null,
        $bank_account_number = null,
        $deposit_by = null,
        $deposit_slip_id = null,
        $mpesa_transaction_code = null
    ) {
        // An M-Pesa prompt charges whole shillings (rounded up): the order records what is charged, so
        // the owner is credited what actually arrives. A typed-in M-Pesa code, bank or cash: as billed.
        $charge = ($gateway->slug === 'mpesa' && $mpesa_transaction_code === null)
            ? mpesaWholeShillings($invoice->amount)
            : (float) $invoice->amount;

        return Order::create([
            'user_id'                => auth()->id() ?? $invoice->tenant->user_id,
            'invoice_id'             => $invoice->id,
            'amount'                 => $charge,
            'system_currency'        => Currency::where('current_currency', 'on')->first()->currency_code,
            'gateway_id'             => $gateway->id,
            'gateway_currency'       => $gatewayCurrency->currency,
            'conversion_rate'        => $gatewayCurrency->conversion_rate,
            'subtotal'               => $charge,
            'total'                  => $charge,
            'transaction_amount'     => $charge * $gatewayCurrency->conversion_rate,
            'payment_status'         => INVOICE_STATUS_PENDING,
            'bank_id'                => $bank_id,
            'bank_name'              => $bank_name,
            'bank_account_number'    => $bank_account_number,
            'deposit_by'             => $deposit_by,
            'deposit_slip_id'        => $deposit_slip_id,
            'mpesa_transaction_code' => $mpesa_transaction_code,
        ]);
    }

    /**
     * Check if the owner of this invoice is on a transaction pricing model.
     * Looks up the owner's active subscription in owner_packages.
     */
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

    /**
     * Resolve the centresidence rent M-Pesa account, gateway, and currency.
     * Throws a descriptive Exception if not configured — caller must handle.
     *
     * @return array{mpesaAccount: MpesaAccount, gateway: Gateway, gatewayCurrency: GatewayCurrency}
     * @throws Exception
     */
    private function centresidenceRentGateway(): array
    {
        $accountId = getOption('centresidence_rent_mpesa_account_id');

        if (!$accountId) {
            throw new Exception(
                'Rent transaction payments are not configured. Please contact support.'
            );
        }

        $mpesaAccount    = MpesaAccount::findOrFail($accountId);
        $gateway         = Gateway::findOrFail($mpesaAccount->gateway_id);
        $gatewayCurrency = GatewayCurrency::where('gateway_id', $gateway->id)->first();

        if (!$gatewayCurrency) {
            throw new Exception(
                'Rent payment currency not configured. Please contact support.'
            );
        }

        return compact('mpesaAccount', 'gateway', 'gatewayCurrency');
    }
}