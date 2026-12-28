<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\GatewayService;
use App\Services\InvoiceService;
use App\Services\TenantService;
use App\Models\Order;
use App\Models\PaymentCheck;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Traits\ResponseTrait;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

class InvoiceController extends Controller
{
    use ResponseTrait;
    public $invoiceService;
    public $tenantService;
    public $gatewayService;

    public function __construct()
    {
        $this->invoiceService = new InvoiceService;
        $this->tenantService = new TenantService();
        $this->gatewayService = new GatewayService;
    }
    public function index()
    {
        $tenantId = auth()->user()->tenant->user_id;
        $data['pageTitle'] = __('Invoices');
        // Security deposit the landlord is holding for this tenancy — surfaced as reassurance
        // ("your money is recorded, refundable at move-out"), the tenant-facing half of Model A.
        $tenantRecord = auth()->user()->tenant;
        $data['depositHeld'] = $tenantRecord
            ? app(\App\Services\DepositService::class)->totalHeldForTenant((int) $tenantRecord->id)
            : 0;
        // The latest deposit settlement (if any) — the tenant confirms receipt / disputes it here.
        $data['depositSettlement'] = $tenantRecord
            ? \App\Models\DepositSettlement::with('items')->where('tenant_id', $tenantRecord->id)->latest('id')->first()
            : null;
        // Context for the settlement record (property + landlord) — makes it a self-contained,
        // portable record once the tenant is ownerless and the affiliation has ended.
        $data['settlementProperty'] = $tenantRecord ? optional(\App\Models\Property::find($tenantRecord->property_id))->name : null;
        $settlementOwner = ($tenantRecord && $tenantRecord->owner_user_id) ? \App\Models\User::find($tenantRecord->owner_user_id) : null;
        $data['settlementLandlord'] = $settlementOwner ? (trim($settlementOwner->first_name . ' ' . $settlementOwner->last_name) ?: null) : null;

        // Notice-to-vacate context: required period, earliest valid move-out, and any move-out.
        // activeNotice PERSISTS through completed (settlement done) so the tenant keeps seeing
        // "Moving out" until the owner closes them, rather than reverting to "Give notice".
        $vn = app(\App\Services\VacationNoticeService::class);
        $ownerId = (int) ($tenantRecord->owner_user_id ?? 0);
        $activeNotice = $tenantRecord ? $vn->movingOutNotice((int) $tenantRecord->id) : null;
        $data['noticeDays']     = $tenantRecord ? $vn->noticePeriodDays($ownerId) : 30;
        $data['noticeEarliest'] = $tenantRecord ? $vn->earliestMoveOut($ownerId)->toDateString() : null;
        $data['activeNotice']   = $activeNotice;
        $data['canGiveNotice']  = $tenantRecord && (int) $tenantRecord->status === TENANT_STATUS_ACTIVE;
        $data['tenancyEnded']   = $tenantRecord && (int) $tenantRecord->status === TENANT_STATUS_CLOSE;
        // Once the move-out date has arrived on an acknowledged/completed notice and the owner
        // hasn't closed the tenancy, let the tenant nudge them ("in case the owner forgot").
        $data['canRemindClose'] = $activeNotice
            && in_array($activeNotice->status, [\App\Models\VacationNotice::STATUS_ACKNOWLEDGED, \App\Models\VacationNotice::STATUS_COMPLETED], true)
            && \Carbon\Carbon::parse($activeNotice->intended_move_out_date)->lte(\Carbon\Carbon::today());
        // Retrieve records from the SubscriptionOrder model
        // $latestMpesaOrder = Order::whereNotNull('payment_id')
        //     ->where('user_id', $tenantId) // Filter by user_id
        //     ->latest() // Order by created_at in descending order
        //     ->first(); // Retrieve only the latest record
        // // Handle any pending mpesa subscription transactions
        // if($latestMpesaOrder && strpos($latestMpesaOrder->payment_id, 'ws') === 0 && $latestMpesaOrder->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
        //     $paymentCheck = PaymentCheck::where('invoice_payment_id', $latestMpesaOrder->id)->first();
        //     if (!$paymentCheck) {
        //         $paymentCheck = new PaymentCheck();
        //         $paymentCheck->invoice_payment_id = $latestMpesaOrder->id;
        //         $paymentCheck->check_count=0;
        //         $paymentCheck->last_check_at=now();
        //         $paymentCheck->save();
        //         $gateway = Gateway::find($latestMpesaOrder->gateway_id);
        //         // Clear specific flash messages
        //         Session::forget('success');
        //         Session::forget('error');
        //         handlePaymentConfirmation($latestMpesaOrder, null, $gateway->slug, $paymentCheck);
        //     }else{
        //         if($paymentCheck->check_count < 3){
        //             $gateway = Gateway::find($latestMpesaOrder->gateway_id);
        //             // Clear specific flash messages
        //             Session::forget('success');
        //             Session::forget('error');
        //             handlePaymentConfirmation($latestMpesaOrder, null, $gateway->slug, $paymentCheck);
        //         }else {
        //             // Get the creation timestamp of the subscription order
        //             $subscriptionOrderCreatedAt = $latestMpesaOrder->created_at;
        //             // Add 5 hours to the subscription order creation timestamp
        //             $fiveHoursAfterSubscriptionOrderCreation = $subscriptionOrderCreatedAt->copy()->addHours(5);
        //             // Check if the last_check_at timestamp in the payment check is greater than or equal to 5 hours after subscription order creation
        //             $paymentCheckLastCheck = $paymentCheck->last_check_at;
        //             if ($paymentCheckLastCheck->greaterThanOrEqualTo($fiveHoursAfterSubscriptionOrderCreation)) {
        //                 // Last check is more than or equal to 5 hours after subscription order creation
        //                 // Your logic here
        //             } else {
        //                 // Last check is less than 5 hours after subscription order creation
        //                 $gateway = Gateway::find($latestMpesaOrder->gateway_id);
        //                 // Clear specific flash messages
        //                 Session::forget('success');
        //                 Session::forget('error');
        //                 handlePaymentConfirmation($latestMpesaOrder, null, $gateway->slug, $paymentCheck);
        //             }
        //         }
        //     }
            
        // }
        $data['invoices'] = $this->invoiceService->getByTenantId(auth()->user()->tenant->id);
        // Upcoming rent months (name + amount + state) for the "Pay Upcoming Rent" modal.
        // Authoritative gate: a tenant with no active landlord (ownerless/Helper) or a pending
        // move-out has no business pre-paying future rent — offer no months in the first place.
        $canPayAhead = ! auth()->user()->isOwnerlessTenant() && empty($activeNotice);
        $data['upcomingRentMonths'] = $canPayAhead
            ? app(\App\Services\InvoiceRecurringService::class)->upcomingRentMonths(auth()->user()->tenant)
            : [];

        // One-PIN bundle (2026-12-10): every payable invoice gets a tick box in the table (all ticked),
        // paid in ONE M-Pesa prompt. Not for an ownerless tenant (nobody to pay). Re-checked on submit.
        $tenantModel = auth()->user()->tenant;
        $data['bundleRows'] = (! auth()->user()->isOwnerlessTenant() && $tenantModel && (int) $tenantModel->status === TENANT_STATUS_ACTIVE)
            ? app(\App\Services\Payment\RentBundleService::class)->payable($tenantModel)->load('invoiceItems.invoiceType')
            : collect();
        $data['bundleAccounts'] = $data['bundleRows']->isNotEmpty()
            && app(\App\Centresidence\Services\PaymentModeService::class)->currentMode((int) $tenantModel->owner_user_id) !== 'transaction'
            ? app(\App\Services\MpesaAccountResolver::class)->forInvoice($data['bundleRows']->first())
            : collect();

        return view('tenant.invoices.index', $data);
    }

    public function details($id)
    {
        // SECURITY: the tenant's OWN invoice (getById only checked the landlord → other tenants' invoices).
        $data['invoice'] = $this->invoiceService->getByIdCheckTenantAuthId($id);
        $data['items'] = $this->invoiceService->getItemsByInvoiceId($id);
        $data['owner'] = $this->invoiceService->ownerInfo(auth()->user()->owner_user_id);
        $data['tenant'] = $this->tenantService->getDetailsById($data['invoice']->tenant_id);
        $data['order'] = $this->invoiceService->getOrderById($data['invoice']->order_id);
        return view('tenant.invoices.print', $data);
    }

    /**
     * Post-payment rent receipt (mirrors the marketplace order receipt). Distinct from the
     * formal invoice document (details()/print) — this is the celebratory confirmation the
     * tenant lands on after a successful rent payment, with buttons back to their invoices.
     * Scoped to the authenticated tenant via getByIdCheckTenantAuthId (owner + tenant match),
     * so a tenant can never open another tenant's receipt by id.
     */
    public function receipt($id)
    {
        $invoice = $this->invoiceService->getByIdCheckTenantAuthId($id);

        $data['pageTitle'] = __('Payment Receipt');
        $data['invoice']   = $invoice;
        $data['items']     = $this->invoiceService->getItemsByInvoiceId($id);
        $data['owner']     = $this->invoiceService->ownerInfo(auth()->user()->owner_user_id);
        $data['order']     = $invoice->order_id
            ? $this->invoiceService->getOrderById($invoice->order_id)
            : null;

        return view('tenant.invoices.receipt', $data);
    }

    /**
     * PUBLIC, bearer-token receipt PDF for the instant-pay flow — so a guest who paid via the link
     * can download a receipt without logging in (the authed receipt above needs a tenant session).
     * Only works once the invoice is PAID. Mirrors the PDF the success email attaches.
     */
    public function instantReceiptPdf($token)
    {
        $invoice = Invoice::with(['tenant.user', 'landlord', 'property', 'propertyUnit', 'paidOrder', 'order', 'invoiceItems.invoiceType'])
            ->where('payment_token', $token)
            ->firstOrFail();

        abort_unless((int) $invoice->status === INVOICE_STATUS_PAID, 404);

        // The PAID order: an invoice can also carry a cancelled attempt (e.g. a declined bundle).
        $order  = $invoice->paidOrder ?? $invoice->order;
        // Never "now": a receipt downloaded later must still show when it was paid (as the proof page does).
        $paidAt = $order?->updated_at ?? $order?->created_at ?? $invoice->updated_at;

        // Same rule as the proof page (instantRentPayShow): once the link has lapsed or the tenant has
        // moved out, the link is only a bare confirmation, so its receipt carries no tenant name, unit
        // or landlord either. The full receipt stays in the payment email and the tenant's account.
        $live       = $invoice->payment_token_expires_at && \Carbon\Carbon::parse($invoice->payment_token_expires_at)->isFuture();
        $sharedCopy = ! $live || optional($invoice->tenant)->status == TENANT_STATUS_CLOSE;

        $tenantUser   = $sharedCopy ? null : optional($invoice->tenant)->user;
        $tenantName   = $tenantUser ? trim($tenantUser->first_name . ' ' . $tenantUser->last_name) : null;
        $landlord     = $sharedCopy ? null : $invoice->landlord;
        $landlordName = $landlord ? ($landlord->print_name ?: trim($landlord->first_name . ' ' . $landlord->last_name)) : null;
        $propertyLine = trim(
            (optional($invoice->property)->name ?? '')
            . (! $sharedCopy && optional($invoice->propertyUnit)->unit_name ? ' · ' . $invoice->propertyUnit->unit_name : '')
        );
        $code = optional($order)->mpesa_transaction_code;
        $type = $invoice->invoiceItems
            ->map(fn ($i) => optional($i->invoiceType)->name)
            ->filter()->unique()->implode(', ');

        $r = [
            'appName'      => getOption('app_name') ?: config('app.name'),
            'receiptNo'    => $invoice->invoice_no,
            'type'         => $type ?: null,
            'issuedAt'     => $paidAt,
            'billingMonth' => trim($invoice->month . ' ' . optional($paidAt)->format('Y')),
            'tenantName'   => $tenantName ?: null,
            'landlordName' => $landlordName ?: null,
            'propertyLine' => $propertyLine ?: null,
            'method'       => $code ? 'M-Pesa' : __('Payment'),
            'code'         => $code,
            'amount'       => currencyPrice($invoice->amount),
            'paid'         => true,
            'sharedCopy'   => $sharedCopy,
        ];

        $pdf = Pdf::loadView('mail.pdf.rent-receipt', ['r' => $r]);
        return $pdf->download('Receipt-' . ($invoice->invoice_no ?: $invoice->id) . '.pdf');
    }


    public function pay($id)
    {
        // No active landlord relationship → an old balance can't be paid to a closed/released
        // tenancy (the money would go to a defunct account). The invoice stays on record and in
        // the credit history, but there's no pay path here.
        if (auth()->user()->isOwnerlessTenant()) {
            return redirect()->route('tenant.invoice.index')
                ->with('error', __('This invoice can no longer be paid — your tenancy has ended.'));
        }

        $data['pageTitle']              = __('Invoices Pay');
        $data['navInvoiceMMActiveClass'] = 'mm-active';
        $data['navInvoiceActiveClass']   = 'active';
        $data['invoice']                = $this->invoiceService->getByIdCheckTenantAuthId($id);
        $data['gateways']               = $this->gatewayService->getActiveAll(auth()->user()->owner_user_id);
        $data['banks']                  = $this->gatewayService->getActiveBanks();
        // Only the account(s) that serve THIS invoice's property (MpesaAccountResolver) — normally
        // exactly one, so the tenant sees "Paying to" and never chooses.
        $data['mpesaAccounts']          = app(\App\Services\MpesaAccountResolver::class)->forInvoice($data['invoice']);
    
        // ── Transaction model check ──────────────────────────────────────────────
        // Determines whether the owner is on transaction pricing.
        // If true, the blade hides gateway selection and shows M-Pesa-only UI.
        $subscription = \Illuminate\Support\Facades\DB::table('owner_packages')
            ->where('user_id', auth()->user()->owner_user_id)
            ->where('status', 1)
            ->latest()
            ->first();
    
        $pricingModel                   = $subscription?->pricing_model ?? 'free';
        $data['isTransactionModel']     = $pricingModel === 'transaction';
    
        // Resolve the centresidence rent gateway ID for the JS currency auto-fetch.
        // Only needed when isTransactionModel is true, but safe to pass always.
        $rentAccountId                  = getOption('centresidence_rent_mpesa_account_id');
        $rentMpesaAccount               = $rentAccountId
            ? \App\Models\MpesaAccount::find($rentAccountId)
            : null;
        $rentGateway                    = $rentMpesaAccount
            ? \App\Models\Gateway::find($rentMpesaAccount->gateway_id)
            : null;
        $data['ownerMpesaGatewayId']    = $rentGateway?->id;
    
        return view('tenant.invoices.pay', $data);
    }

    /**
     * Advance / early rent: generate the current + up to 10 future months' rent invoices on
     * demand (idempotent — never double-bills, and the cron won't re-generate them), then send
     * the tenant back to their invoices where the new ones are payable via the normal flow.
     */
    public function generateUpcoming(Request $request)
    {
        $tenant = auth()->user()->tenant;
        if (!$tenant || (int) $tenant->status !== TENANT_STATUS_ACTIVE) {
            return back()->with('error', __('No active tenancy found.'));
        }

        // A tenant who has given notice to vacate shouldn't pre-pay months they won't be around
        // for — mirrors the hidden UI, and hard-stops a direct POST (money surface, defense in depth).
        if (app(\App\Services\VacationNoticeService::class)->movingOutNotice((int) $tenant->id)) {
            return back()->with('error', __('You have a pending move-out, so paying rent ahead isn\'t available right now.'));
        }

        $recurringService = app(\App\Services\InvoiceRecurringService::class);

        // Only periods the tenant is actually shown as "available" (not already invoiced/paid,
        // within the 10-month window, monthly-rent unit) can be generated — tamper-safe.
        $available = collect($recurringService->upcomingRentMonths($tenant))
            ->where('state', 'available')
            ->keyBy('period');

        if ($available->isEmpty()) {
            return back()->with('error', __('There are no upcoming rent months available to prepare right now.'));
        }

        $selected = array_filter((array) $request->input('periods', []), fn ($p) => $available->has($p));
        if (empty($selected)) {
            return back()->with('error', __('Please pick at least one month to prepare.'));
        }

        $setting = $recurringService->ensureUnitRecurringSetting($tenant);
        $setting->loadMissing('items');

        $count = 0;
        $prepared = [];
        foreach ($selected as $periodStr) {
            $period  = Carbon::parse($periodStr)->startOfMonth();
            $pr      = $recurringService->leaseMonthProration($tenant, $setting, $period); // the lease's own month: from move-in
            $invoice = $recurringService->generateRentInvoiceForPeriod($tenant, $setting, $period, $pr['amount'] ?? null, $pr['description'] ?? null);
            if ($invoice) {
                $prepared[] = (int) $invoice->id;
            }
            $count++;
        }

        // Straight to the pay panel with ONLY the months the tenant just picked ticked. Anything else
        // they owe stays unticked: pay-ahead never adds an amount the tenant didn't choose.
        return redirect()->route('tenant.invoice.index')
            ->with('success', __(':n rent invoice(s) prepared and ticked below. Pay them with one M-Pesa prompt.', ['n' => $count]))
            ->with('bundle_focus', true)
            ->with('bundle_preselect', $prepared);
    }

    public function getCurrencyByGateway(Request $request)
    {
        $data = $this->invoiceService->getCurrencyByGatewayId($request->id);
        return $this->success($data);
    }

    public function instantRentPayShow($token)
    {
        $invoice = Invoice::where('payment_token', $token)->first();
        // A link to an invoice that is gone (cancelled booking, replaced or purged): a plain page that says so,
        // still a 404, instead of the bare error page.
        if (! $invoice) {
            return response()->view('tenant.invoices.link-ended', ['reason' => 'gone'], 404);
        }

        $live   = $invoice->payment_token_expires_at && \Carbon\Carbon::parse($invoice->payment_token_expires_at)->isFuture();
        $closed = optional($invoice->tenant)->status == TENANT_STATUS_CLOSE;

        // Proof of payment never expires (2026-12-07): once the link has lapsed, or the tenant has moved
        // out, a PAID invoice still opens — but only as a bare confirmation (property, invoice, month,
        // amount, date paid). No tenant name, unit, phone or landlord, so an old forwarded link
        // reveals almost nothing personal. Nothing can be paid from it.
        if (! $live || $closed) {
            if ((int) $invoice->status === INVOICE_STATUS_PAID) {
                $invoice->loadMissing(['property', 'paidOrder', 'invoiceItems.invoiceType']);

                return view('tenant.invoices.paid-proof', compact('invoice'));
            }
            // An unpaid invoice: a lapsed link is gone; a closed tenancy has no landlord to receive it.
            return $closed
                ? response()->view('tenant.invoices.link-ended', ['reason' => 'closed'], 410)
                : response()->view('tenant.invoices.link-ended', ['reason' => 'gone'], 404);
        }

        // "Paying to": the owner's account that serves this property. Transaction-plan rent goes to the
        // platform account, so nothing is shown there. More than one only for legacy overlap → picker.
        $mpesaAccounts = app(\App\Centresidence\Services\PaymentModeService::class)->currentMode((int) $invoice->owner_user_id) === 'transaction'
            ? collect()
            : app(\App\Services\MpesaAccountResolver::class)->forInvoice($invoice);

        // The tenant's OTHER unpaid months (same tenant only, looked up here — never from the request):
        // an "also owe" banner while unpaid, "still unpaid" after paying (pay-card decision 3).
        $otherUnpaid = \App\Services\PayCard\PayCardService::unpaidFor((int) $invoice->tenant_id)
            ->where('id', '!=', $invoice->id)
            ->values()
            ->load('invoiceItems.invoiceType');

        // This phone is remembered for this tenant → offer "Not you? Forget this phone".
        $remembered = (string) request()->cookie(\App\Services\PayCard\PayCardService::REMEMBER_COOKIE) === (string) $invoice->tenant_id;

        return view('tenant.invoices.instant-pay', compact('invoice', 'mpesaAccounts', 'otherUnpaid', 'remembered'));
    }

    /**
     * Switch from one live instant-pay link to another unpaid month of the SAME tenant. The current
     * token must be live; the target is looked up inside that tenant's own unpaid invoices only.
     */
    public function instantSwitch($token, $invoiceId)
    {
        $current = Invoice::where('payment_token', $token)
            ->where('payment_token_expires_at', '>', now())
            ->firstOrFail();

        abort_if(empty($current->tenant_id), 404);
        abort_if(optional($current->tenant)->status == TENANT_STATUS_CLOSE, 410, __('This payment link is no longer active — the tenancy has ended.'));

        $target = Invoice::where('tenant_id', $current->tenant_id)
            ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])
            ->findOrFail($invoiceId);
        abort_if((float) $target->amount <= 0, 404); // a credit, not something to pay

        return redirect()->route('instant.invoice.pay', ['token' => \App\Services\PayCard\PayCardService::liveToken($target)])
            ->with('pay_switched', true);
    }
}
