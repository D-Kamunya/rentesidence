<?php

namespace App\Http\Controllers\Saas;

use App\Centresidence\Exceptions\FacilityActiveModeLockException;
use App\Centresidence\Services\PaymentModeService;
use App\Http\Controllers\Controller;
use App\Models\Bank;
use App\Models\MpesaAccount;
use App\Models\SubscriptionOrder;
use App\Models\PaymentCheck;
use App\Models\Gateway;
use App\Models\User;
use App\Models\Package;
use App\Services\GatewayService;
use App\Services\SubscriptionService;
use App\Traits\ResponseTrait;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

class SubscriptionController extends Controller
{
    use ResponseTrait;
    public $subscriptionService;

    public function __construct()
    {
        $this->subscriptionService = new SubscriptionService;
    }

    public function index(Request $request)
    {
        $ownerId = auth()->user()->id;
        $data['pageTitle'] = __('My Subscription');
        // Retrieve records from the SubscriptionOrder model
        // $latestMpesaSubscriptionOrder = SubscriptionOrder::whereNotNull('payment_id')
        //     ->where('user_id', $ownerId) // Filter by user_id
        //     ->latest() // Order by created_at in descending order
        //     ->first(); // Retrieve only the latest record
        // // Handle any pending mpesa subscription transactions
        // if($latestMpesaSubscriptionOrder && strpos($latestMpesaSubscriptionOrder->payment_id, 'ws') === 0 && $latestMpesaSubscriptionOrder->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
        //     $paymentCheck = PaymentCheck::where('subscription_payment_id', $latestMpesaSubscriptionOrder->id)->first();
        //     if (!$paymentCheck) {
        //         $paymentCheck = new PaymentCheck();
        //         $paymentCheck->subscription_payment_id = $latestMpesaSubscriptionOrder->id;
        //         $paymentCheck->check_count=0;
        //         $paymentCheck->last_check_at=now();
        //         $paymentCheck->save();
        //         $gateway = Gateway::find($latestMpesaSubscriptionOrder->gateway_id);
        //         // Clear specific flash messages
        //         Session::forget('success');
        //         Session::forget('error');
        //         handleSubscriptionPaymentConfirmation($latestMpesaSubscriptionOrder, null, $gateway->slug, $paymentCheck);
        //     }else{
        //         if($paymentCheck->check_count < 3){
        //             $gateway = Gateway::find($latestMpesaSubscriptionOrder->gateway_id);
        //             // Clear specific flash messages
        //             Session::forget('success');
        //             Session::forget('error');
        //             handleSubscriptionPaymentConfirmation($latestMpesaSubscriptionOrder, null, $gateway->slug, $paymentCheck);
        //         }else {
        //             // Get the creation timestamp of the subscription order
        //             $subscriptionOrderCreatedAt = $latestMpesaSubscriptionOrder->created_at;
        //             // Add 5 hours to the subscription order creation timestamp
        //             $fiveHoursAfterSubscriptionOrderCreation = $subscriptionOrderCreatedAt->copy()->addHours(5);
        //             // Check if the last_check_at timestamp in the payment check is greater than or equal to 5 hours after subscription order creation
        //             $paymentCheckLastCheck = $paymentCheck->last_check_at;
        //             if ($paymentCheckLastCheck->greaterThanOrEqualTo($fiveHoursAfterSubscriptionOrderCreation)) {
        //                 // Last check is more than or equal to 5 hours after subscription order creation
        //                 // Your logic here
        //             } else {
        //                 // Last check is less than 5 hours after subscription order creation
        //                 $gateway = Gateway::find($latestMpesaSubscriptionOrder->gateway_id);
        //                 // Clear specific flash messages
        //                 Session::forget('success');
        //                 Session::forget('error');
        //                 handleSubscriptionPaymentConfirmation($latestMpesaSubscriptionOrder, null,$gateway->slug, $paymentCheck);
        //             }
        //         }
        //     }
        // }
        // Display the active plan, or fall back to the latest (expired) one so the card + its
        // Renew CTA stay on the page when the plan has lapsed (not only in the expiry notice).
        $data['userPlan'] = $this->subscriptionService->getPlanForDisplay();

        // Centresidence: the live monthly cost of this owner's subscription-billed
        // modules, plus what they actually pay for the plan — so the My
        // Subscription page can show package + modules = total transparently.
        // Guarded so the legacy page never breaks on non-Centresidence installs.
        // Show the CURRENT catalog price for the owner's plan band — not the historically-paid
        // order amount — so a price change reflects here and matches the renew checkout (no
        // "billed 5,700 but renew says 3,000" confusion on a repriced/legacy plan). Free and
        // transaction plans carry no monthly subscription price → 0.
        $displayPlan = $data['userPlan'];
        // Cadence comes from the paying order; a plan with no order (trial, admin edit, imported) had
        // none, so the header said "Yearly", the price used the yearly figure, yet Renew defaulted to
        // monthly. Infer it from the plan's own span so all three agree.
        if ($displayPlan && empty($displayPlan->duration_type) && $displayPlan->start_date && $displayPlan->end_date) {
            $spanDays = \Carbon\Carbon::parse($displayPlan->start_date)->diffInDays(\Carbon\Carbon::parse($displayPlan->end_date));
            $displayPlan->duration_type = $spanDays > 62 ? PACKAGE_DURATION_TYPE_YEARLY : PACKAGE_DURATION_TYPE_MONTHLY;
        }
        $catalogPkg  = ($displayPlan && $displayPlan->package_id) ? \App\Models\Package::find($displayPlan->package_id) : null;
        $data['packageAmount'] = $catalogPkg
            ? (float) (($displayPlan->duration_type == PACKAGE_DURATION_TYPE_MONTHLY) ? $catalogPkg->monthly_price : $catalogPkg->yearly_price)
            : 0.0;
        $data['moduleCosts'] = ['lines' => [], 'total' => '0.00', 'has_modules' => false];
        $data['moduleInvoiceStatus'] = null;
        $data['infraOutstanding'] = 0.0; // unpaid infra the owner can settle now
        $data['infraOutstandingCount'] = 0; // how many issued bills that spans
        $data['infraBundlesWithPlan'] = false; // monthly owners pay infra via renewal, not standalone

        // Transaction-mode owners pay NO monthly subscription — Centresidence
        // takes a per-rent-transaction fee instead, and their module infra is
        // recovered from rent (not billed alongside a plan). The billing card
        // branches on this so the numbers read honestly for each pricing model.
        $isTransactionMode = app(PaymentModeService::class)->isTransactionMode($ownerId);
        $data['isTransactionMode'] = $isTransactionMode;
        $data['rentCommissionRate'] = \App\Services\CommissionService::RENT_COMMISSION_RATE;

        if (\Illuminate\Support\Facades\Schema::hasTable('property_modules')) {
            // Subscription owners see subscription-billed modules; transaction
            // owners see their transaction-billed infra (recovered from rent).
            $billingModel = $isTransactionMode
                ? \App\Centresidence\Models\PropertyModule::BILLING_TRANSACTION
                : \App\Centresidence\Models\PropertyModule::BILLING_SUBSCRIPTION;
            $data['moduleCosts'] = app(\App\Centresidence\Services\OwnerModuleCostService::class)->currentMonthly($ownerId, $billingModel);

            if ($isTransactionMode) {
                // Worst status across this owner's current-month rent-recovered infra invoices.
                $statuses = \App\Centresidence\Models\OwnerInfrastructureInvoice::where('owner_id', $ownerId)
                    ->whereDate('billing_month', now()->startOfMonth()->toDateString())->pluck('status');
            } else {
                // Worst status across this owner's current-month subscription module invoices.
                $statuses = \App\Centresidence\Models\CentresidenceCommissionInvoice::where('owner_id', $ownerId)
                    ->whereDate('billing_month', now()->startOfMonth()->toDateString())->pluck('status');
            }
            $data['moduleInvoiceStatus'] = $statuses->contains('overdue') ? 'overdue'
                : ($statuses->contains('partially_paid') ? 'partially_paid'
                : ($statuses->contains('pending') ? 'pending'
                : ($statuses->isNotEmpty() ? 'paid' : null)));

            // Actual unpaid infra the owner can settle now (subscription owners only;
            // transaction owners recover infra from rent — nothing to pay here).
            if (! $isTransactionMode) {
                $out = app(\App\Centresidence\Services\InfraBillPaymentService::class)->outstanding($ownerId);
                $data['infraOutstanding'] = $out['total'];
                $data['infraOutstandingCount'] = $out['invoices']->count();
                // Monthly-plan owners settle infra WITH the plan renewal (bundled), so
                // the standalone infra Pay button is redundant — one pay path for them.
                // Yearly / plan-less owners pay infra standalone (keep the button).
                $renew = $this->subscriptionService->getSubscriptionState($ownerId)['renew'] ?? null;
                $data['infraBundlesWithPlan'] = ($renew['duration_type'] ?? 0) == PACKAGE_DURATION_TYPE_MONTHLY;
            }
        }

        // A switch to Free/Transaction the owner scheduled for when the paid period ends.
        $scheduled = app(\App\Services\Subscription\PlanChangeService::class)->scheduledFor((int) auth()->id());
        if ($scheduled) {
            $scheduled->package_name = optional(Package::find($scheduled->package_id))->name ?? __('new');
        }
        $data['scheduledChange'] = $scheduled;

        if (!is_null($request->id)) {
            // Renew/switch flow. Run the facility lock here so a blocked owner gets a clean
            // message — never the raw JSON error object rendered into a hidden input (which
            // leaked into the payment modal). $gateways only ever holds the gateway HTML.
            $targetPlan = Package::find($request->id);
            if ($lockMsg = $this->facilityLockMessage($targetPlan->pricing_model ?? null)) {
                $data['renewBlockedMessage'] = $lockMsg;
            } else {
                $gateways = $this->order($request);
                $data['gateways'] = is_string($gateways) ? $gateways : null;
                // A change that waits for renewal (or any other refusal) comes back as a JSON error:
                // show its message rather than silently opening nothing.
                if (! is_string($gateways) && $gateways instanceof \Illuminate\Http\JsonResponse) {
                    $data['renewBlockedMessage'] = $gateways->getData(true)['message'] ?? null;
                }
            }
        }
        return view('saas.owner.subscriptions.index', $data);
    }

    public function getPlan()
    {
        $data['plans'] = $this->subscriptionService->getAllPackages();
        $data['currentPlan'] = $this->subscriptionService->getCurrentPlan();
        // Plans smaller than the owner's unit count show as unavailable (the server refuses them too).
        $data['ownerUnits'] = ownerUnitCount((int) auth()->id());
        return view('saas.owner.subscriptions.partials.plan-list', $data)->render();
    }

    public function order(Request $request)
    {
        try {
            $user = User::where('role', USER_ROLE_ADMIN)->first();
            if (is_null($user)) {
                throw new Exception(__(SOMETHING_WENT_WRONG));
            }
            // Paid plans are non-transaction; block starting checkout while a
            // financing facility is active (the owner must stay on transaction).
            $targetPlan = Package::find($request->id);
            if ($msg = $this->facilityLockMessage($targetPlan->pricing_model ?? null)) {
                return $this->error([], $msg);
            }
            // The Transaction plan isn't bought for a period — it's switched to (and never lapses).
            if (($targetPlan->pricing_model ?? null) === 'transaction') {
                return $this->error([], __('The Transaction plan has no subscription to pay for — choose it from the plans page to switch to it.'));
            }
            if (! Package::isPurchasable($targetPlan)) {
                return $this->error([], __('This plan can’t be bought here. Choose a plan from the plans page.'));
            }
            // A plan smaller than the owner's unit count is never bought (PlanChangeService::unitCapRefusal).
            if ($msg = app(\App\Services\Subscription\PlanChangeService::class)->unitCapRefusal((int) auth()->id(), $targetPlan)) {
                return $this->error([], $msg);
            }

            // What this change costs now and which dates it covers (PlanChangeService): an upgrade pays
            // only the difference for the days left; a move to a cheaper plan waits for renewal.
            $durationType = (int) ($request->duration_type ?? PACKAGE_DURATION_TYPE_MONTHLY);
            $quote = app(\App\Services\Subscription\PlanChangeService::class)->quote((int) auth()->id(), $targetPlan, $durationType);
            if (! $quote->isPayableNow()) {
                return $this->error([], \App\Http\Controllers\PaymentSubscriptionController::atRenewalMessage($quote));
            }

            $gateWayService = new GatewayService;
            $data['gateways'] = $gateWayService->getActiveAll($user->id);
            $data['plan'] = $this->subscriptionService->getById($request->id);
            $data['durationType'] = $durationType;
            $data['quantity'] = $request->quantity ?? 1;
            $data['banks'] = Bank::where('owner_user_id', $user->id)->where('status', ACTIVE)->get();
            $data['mpesaAccounts'] = MpesaAccount::where('owner_user_id', $user->id)->where('status', ACTIVE)->get();
            $data['quote'] = $quote;
            $data['startDate'] = $quote->startsAt?->format('j M Y');
            $data['endDate'] = $quote->endsAt?->format('j M Y');
            // Outstanding module-infra bundled into this checkout (shown as a line so
            // the Total Due matches the actual KES charge; server-side placeOrder is
            // the source of truth and only bundles it on a KES transaction).
            $data['infraOutstanding'] = (float) app(\App\Centresidence\Services\InfraBillPaymentService::class)
                ->outstanding((int) auth()->id())['total'];
            return view('saas.owner.subscriptions.partials.gateway-list', $data)->render();
        } catch (Exception $e) {
            return $this->error([], $e->getMessage());
        }
    }

    public function getCurrencyByGateway(Request $request)
    {
        $data = $this->subscriptionService->getCurrencyByGatewayId($request->id);
        return $this->success($data);
    }

    public function cancel()
    {
        // Cancelling drops the owner off the transaction plan, which would break
        // at-source facility repayment. Block while a facility is active.
        if ($msg = $this->facilityLockMessage('free')) {
            return back()->with('error', $msg);
        }

        $this->subscriptionService->cancel();
        return back()->with('success', __('Canceled Successful!'));
    }

    /**
     * Centresidence guard: financing requires transaction mode and an owner may
     * not leave it while a facility is active (handbook §9). Returns a friendly
     * message if blocked, or null if the switch to $targetMode is allowed.
     */
    private function facilityLockMessage(?string $targetMode): ?string
    {
        try {
            app(PaymentModeService::class)->assertCanSwitchTo((int) auth()->id(), $targetMode ?? 'free');
            return null;
        } catch (FacilityActiveModeLockException $e) {
            return __('You have an active infrastructure financing facility, so you must stay on the transaction plan until it is fully repaid. Settle the facility first to change or cancel your plan.');
        }
    }

    /** Keep the current plan: drop a switch the owner scheduled for when the paid period ends. */
    public function cancelScheduledChange()
    {
        $n = app(\App\Services\Subscription\PlanChangeService::class)->cancelScheduled((int) auth()->id(), 'owner');

        return redirect()->route('owner.subscription.index')->with('success', $n
            ? __('Cancelled. You will stay on your current plan.')
            : __('There was no scheduled plan change to cancel.'));
    }

    public function confirmFreeView(Request $request)
    {
        $request->validate([
            'package_id' => ['required', 'integer', 'exists:packages,id'],
        ]);
 
        $package = Package::findOrFail($request->package_id);
 
        // Hard guard — refuse if someone calls this for a paid plan
        if (!in_array($package->pricing_model ?? '', ['free', 'transaction'])) {
            abort(403, 'Confirmation view only available for free and transaction plans.');
        }

        // Same facility lock as the paid flow — block switching to free while a financing facility
        // is active, HERE (at selection) rather than letting the owner click all the way through
        // only to be refused at the end. Surfaced as a clean message → shown in a cs-alert.
        if ($msg = $this->facilityLockMessage($package->pricing_model)) {
            return $this->error([], $msg);
        }

        // Free (or any capped plan) must cover the owner's units: refuse at selection, not at the end.
        if ($msg = app(\App\Services\Subscription\PlanChangeService::class)->unitCapRefusal((int) auth()->id(), $package)) {
            return $this->error([], $msg);
        }

        // Paid days left on a subscription → the owner chooses: switch now (those days are given up)
        // or when the paid period ends. Nothing is pre-chosen.
        $paid = app(\App\Services\Subscription\PlanChangeService::class)->livePaidPlan((int) auth()->id());

        return view('saas.owner.subscriptions.partials.confirm-free', [
            'paidPlan'     => $paid,
            'paidEnd'      => $paid ? Carbon::parse($paid->end_date) : null,
            'paidDaysLeft' => $paid ? (int) ceil(now()->diffInSeconds(Carbon::parse($paid->end_date), false) / 86400) : 0,
        ])->render();
    }
 
    /**
     * Directly activate a free or transaction plan — no payment involved.
     *
     * Security layers:
     *   1. CSRF (POST form with @csrf in the blade partial)
     *   2. `confirmed` checkbox must be accepted (value=1, user must tick it)
     *   3. pricing_model hard guard — abort(403) for any paid plan ID
     *   4. Auth middleware (already on owner route group)
     *   5. Rate limited via throttle:10,1 on the route definition
     */
    public function activateFree(Request $request)
    {
        $planChanges = app(\App\Services\Subscription\PlanChangeService::class);
        $paid        = $planChanges->livePaidPlan((int) auth()->id());

        $request->validate([
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'confirmed'  => ['required', 'accepted'],
            // With paid days left the owner must say WHEN (never assumed).
            'when'       => $paid ? ['required', 'in:now,renewal'] : ['nullable', 'in:now,renewal'],
        ], [
            'when.required' => __('Choose whether to switch now or when your paid period ends.'),
        ]);
 
        $package = Package::findOrFail($request->package_id);
 
        // Hard guard — only free/transaction plans allowed through this endpoint
        if (!in_array($package->pricing_model ?? '', ['free', 'transaction'])) {
            abort(403, 'This endpoint is only available for free and transaction plans.');
        }
 
        if ($package->status !== ACTIVE) {
            return back()->with('error', __('This plan is no longer available.'));
        }

        // Block leaving transaction mode while a financing facility is active.
        if ($msg = $this->facilityLockMessage($package->pricing_model)) {
            return back()->with('error', $msg);
        }

        // The authoritative check (the confirm screen refuses first): the plan must cover their units,
        // whether they switch now or schedule it for renewal.
        if ($msg = $planChanges->unitCapRefusal((int) auth()->id(), $package)) {
            return back()->with('error', $msg);
        }

        // Record the owner's consent to the Transaction money-path change (rent → wallet) as
        // durable legal evidence. The `confirmed` acknowledgement above is the UI gate; this logs it.
        if ($package->pricing_model === 'transaction') {
            \App\Models\TransactionModeConsent::record(
                (int) auth()->id(),
                \App\Models\TransactionModeConsent::SOURCE_SELF,
                $request,
                \App\Models\TransactionModeConsent::statement()
            );
        }

        // Chose to switch when the paid period ends: keep the current plan, schedule the change
        // (plans:apply-scheduled applies it). Buying a paid plan meanwhile cancels it.
        if ($paid && $request->input('when') === 'renewal') {
            $planChanges->scheduleNoFeeSwitch((int) auth()->id(), $package);

            return redirect()->route('owner.subscription.index')->with('success', __('Done. You stay on :current until :date, then move to the :target plan automatically. You can cancel this from your plan page.', [
                'current' => $paid->name,
                'date'    => Carbon::parse($paid->end_date)->format('j M Y'),
                'target'  => $package->name,
            ]));
        }

        // 50-year duration → effectively never expires; active until cancelled.
        // setUserPackage does Carbon::now()->addDays($duration) internally.
        $duration = 365 * 50;

        setUserPackage(auth()->id(), $package, $duration, 1, null);
        $planChanges->cancelScheduled((int) auth()->id(), 'superseded'); // switched now: any earlier choice is moot
 
        $message = $package->pricing_model === 'transaction'
            ? __('Transaction plan activated! Rent payments will be collected via the Centresidence M-Pesa account and held in your Centresidence Wallet.')
            : __('Free plan activated successfully!');
 
        return redirect()->route('owner.subscription.index')->with('success', $message);
    }
}