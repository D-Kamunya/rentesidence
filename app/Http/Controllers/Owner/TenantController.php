<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\TenantCloseRequest;
use App\Http\Requests\TenantDeleteRequest;
use App\Http\Requests\TenantRequest;
use App\Http\Requests\TenantEditRequest;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\InvoiceRecurringService;
use App\Services\InvoiceTypeService;
use App\Services\LocationService;
use App\Services\PropertyService;
use App\Services\TenantService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

class TenantController extends Controller
{
    use ResponseTrait;
    public $tenantService, $propertyService, $locationService, $invoiceTypeService;

    public function __construct()
    {
        $this->tenantService = new TenantService;
        $this->propertyService = new PropertyService;
        $this->invoiceTypeService = new InvoiceTypeService;
        $this->locationService = new LocationService;
    }

    public function index(Request $request)
    {
        $data['navTenantMMShowClass'] = 'mm-show';
        if ($request->type == 'history') {
            $data['pageTitle'] = __('Tenants History');
            $data['subNavTenantHistoryMMActiveClass'] = 'mm-active';
            $data['subNavTenantHistoryActiveClass'] = 'active';
            if ($request->ajax()) {
                return $data['tenants'] = $this->tenantService->getAllHistoryData();
            }
            return view('owner.tenants.history', $data);
        } else {
            $data['subNavAllTenantMMActiveClass'] = 'mm-active';
            $data['subNavAllTenantActiveClass'] = 'active';
            $data['pageTitle'] = __('Tenants');
            $data['properties'] = $this->propertyService->getAll(false); // every property: a dropdown, not the 12-per-page card grid
            if (getOption('app_card_data_show', 1) == 1) {
            $data['tenants'] = $this->tenantService->getActiveAll($request); // pass $request
            }
            // "Needs attention" signals for the visible tenants — one batch (no N+1), for the cards.
            $data['attention'] = isset($data['tenants'])
                ? app(\App\Services\TenantAttentionService::class)->forTenants($data['tenants']->pluck('id')->all())
                : [];
            if ($request->ajax()) {
            return response()->json([
                    'cards'      => view('owner.tenants.partials.cards', $data)->render(),
                    'pagination' => (string) $data['tenants']->appends($request->query())->links(),
                ]);
            }
            return view('owner.tenants.index', $data);
        }
    }

    /**
     * Move-in "first invoice" modal — the amounts to offer for a just-assigned tenant's current
     * period (full / pro-rated / custom / skip). Owner-scoped; returns null context when move-in
     * invoicing doesn't apply (no monthly/yearly auto-setting), so the UI stays silent.
     */
    public function firstInvoicePreview(Request $request, $id)
    {
        $tenant = Tenant::with(['user', 'unit'])
            ->where('owner_user_id', auth()->id())
            ->find($id);
        if (!$tenant) {
            return $this->error([], __('Tenant not found.'));
        }

        $context = app(InvoiceRecurringService::class)->firstInvoiceContext($tenant);
        // Currency presentation so the modal renders amounts consistently with the rest of the app.
        $data = [
            'context'          => $context,        // null = not applicable → UI won't show the modal
            'currency_symbol'  => getCurrencySymbol(),
            'currency_placement' => getCurrencyPlacement(),
        ];
        return $this->success($data, '');
    }

    /**
     * Persist the owner's move-in invoice choice. Idempotent by billing period (never double-bills).
     * Interactive path only — bulk import keeps its own opening-balance flow.
     */
    public function firstInvoiceStore(Request $request, $id)
    {
        $request->validate([
            'mode'            => 'required|in:full,prorate,custom,skip',
            'custom_amount'   => 'nullable|numeric|min:1',
            'include_deposit' => 'nullable|boolean',
            'deposit_amount'  => 'nullable|numeric|min:1',
        ]);

        $tenant = Tenant::where('owner_user_id', auth()->id())->find($id);
        if (!$tenant) {
            return $this->error([], __('Tenant not found.'));
        }

        $depositAmount = $request->boolean('include_deposit') && $request->deposit_amount > 0
            ? (float) $request->deposit_amount
            : null;

        $res = app(InvoiceRecurringService::class)->generateFirstInvoice(
            $tenant,
            $request->mode,
            $request->mode === 'custom' ? (float) $request->custom_amount : null,
            $depositAmount
        );

        return $res['ok']
            ? $this->success(['invoice_id' => $res['invoice_id']], $res['message'])
            : $this->error([], $res['message']);
    }

    /**
     * Generate the FINAL pro-rated rent invoice at move-out, anchored to the tenant's active
     * notice-to-vacate date. Owner-scoped; the service guards against double-billing.
     */
    public function finalInvoiceStore(Request $request, $id)
    {
        $tenant = Tenant::where('owner_user_id', auth()->id())->find($id);
        if (!$tenant) {
            return $this->error([], __('Tenant not found.'));
        }
        $notice = app(\App\Services\VacationNoticeService::class)->activeNotice((int) $id);
        if (!$notice) {
            return $this->error([], __('This tenant has no active notice to vacate.'));
        }

        $request->validate([
            'mode'          => 'nullable|in:prorate,custom',
            'custom_amount' => 'nullable|numeric|min:1',
        ]);
        $custom = ($request->mode === 'custom' && $request->custom_amount > 0) ? (float) $request->custom_amount : null;

        $res = app(InvoiceRecurringService::class)->generateFinalInvoice($tenant, $notice->intended_move_out_date, $custom);

        return $res['ok']
            ? $this->success(['invoice_id' => $res['invoice_id'] ?? null], $res['message'])
            : $this->error([], $res['message']);
    }

    /** Reset one tenant's password and re-send their login details over email + SMS. */
    public function resendLogin(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $res = $this->tenantService->resendLogin($request->id);

        // DEV ONLY: reveal the generated password in the owner UI so the flow can be tested
        // locally before go-live. config('app.debug') is false in production, so this never leaks.
        $devSuffix = ($res['ok'] && config('app.debug') && ! empty($res['password']))
            ? ' — [DEV] ' . __('Password') . ': ' . $res['password']
            : '';

        if (! $res['ok']) {
            return back()->with('error', $res['message']);
        }

        // A "sent, but SMS couldn't go" outcome takes the warning channel, so it reads as
        // partially-done on the current page rather than a plain success.
        if (! empty($res['warning'])) {
            return back()->with('warning', $res['warning'] . $devSuffix);
        }

        return back()->with('success', $res['message'] . $devSuffix);
    }

    /** Send login details to every tenant who hasn't signed in yet (e.g. a bulk import that
     *  wasn't notified at import time). Regenerates each password since the original is hashed. */
    public function bulkResendLogins(Request $request)
    {
        $res = $this->tenantService->bulkResendLogins();

        if (($res['count'] ?? 0) === 0 && ($res['held'] ?? 0) > 0) {
            return back()->with('info', trans_choice(':count tenant\'s login will go out as soon as you confirm your email.|:count tenants\' logins will go out as soon as you confirm your email.', $res['held'], ['count' => $res['held']]));
        }
        if (($res['count'] ?? 0) === 0) {
            return back()->with('info', __('No tenants are waiting for login details — everyone has already signed in.'));
        }

        $message = trans_choice(
            '{1}Login details queued for 1 tenant.|[2,*]Login details queued for :count tenants.',
            $res['count'],
            ['count' => $res['count']]
        );

        // Surface the SMS-shortfall warning on this page instead of a clean success, so the
        // owner knows some texts were paused for lack of credits.
        if (! empty($res['warning'])) {
            return back()->with('warning', $message . ' ' . $res['warning']);
        }

        return back()->with('success', $message);
    }

    public function create()
    {
        if (getOwnerLimit(RULES_TENANT) < 1) {
            return back()->with('error', __('Your Tenant Limit is Finished. Choose or Renew Package Plan'));
        }
        $data['pageTitle'] = __('Add Tenant');
        $data['subNavAllTenantMMActiveClass'] = 'mm-active';
        $data['subNavAllTenantActiveClass'] = 'active';
        $data['countries'] = $this->locationService->getCountry()->getData()->data;
        $data['properties'] = Property::query()->with('propertyUnits')->where('owner_user_id', auth()->id())->get();
        return view('owner.tenants.add', $data);
    }

    public function edit($id)
    {
        $data['pageTitle'] = __('Edit Tenant');
        $data['subNavAllTenantMMActiveClass'] = 'mm-active';
        $data['subNavAllTenantActiveClass'] = 'active';
        $data['tenant'] = $this->tenantService->getDetailsById($id);
        $data['countries'] = $this->locationService->getCountry()->getData()->data;

        // $data['previousStates'] = $data['tenant']->previous_country_id
        //     ? $this->locationService->getStateByCountryId($data['tenant']->previous_country_id)->getData()->data->states
        //     : [];

        // $data['previousSities'] = $data['tenant']->previous_state_id
        //     ? $this->locationService->getCitiesByStateId($data['tenant']->previous_state_id)->getData()->data->cities
        //     : [];

        // $data['permanentStates'] = $data['tenant']->permanent_country_id
        //     ? $this->locationService->getStateByCountryId($data['tenant']->permanent_country_id)->getData()->data->states
        //     : [];

        // $data['permanentSities'] = $data['tenant']->permanent_state_id
        //     ? $this->locationService->getCitiesByStateId($data['tenant']->permanent_state_id)->getData()->data->cities
        //     : [];

        $data['properties'] = $this->propertyService->getAll(false); // every property (was the 12-per-page grid list: property 13+ couldn't be chosen)
        $data['units'] = $this->propertyService->getPropertyWithUnitsById($data['tenant']->property_id)->getData()->data->units ?? [];
        // The tenant's OWN account (joined with consent): its name, email and phone are theirs to change.
        $data['selfManaged'] = app(\App\Services\AccountClaimService::class)
            ->isPersonsOwnAccount((int) $data['tenant']->user_id, (int) auth()->id(), (int) $data['tenant']->id);

        return view('owner.tenants.edit', $data);
    }

    /** In-place unit transfer — pick a vacant unit in the same property; surface standing invoices. */
    public function transferForm($id)
    {
        $tenant = \App\Models\Tenant::where('owner_user_id', auth()->id())->findOrFail($id);
        if ((int) $tenant->status !== TENANT_STATUS_ACTIVE) {
            return redirect()->route('owner.tenant.details', ['id' => $id, 'tab' => 'profile'])->with('error', __('Only an active tenant can be transferred.'));
        }

        $occupiedUnitIds = \App\Models\Tenant::where('property_id', $tenant->property_id)
            ->where('status', TENANT_STATUS_ACTIVE)->pluck('unit_id')->all();

        $depSvc = app(\App\Services\DepositService::class);

        $data['tenant'] = $tenant->load('property', 'unit', 'user');
        $data['vacantUnits'] = \App\Models\PropertyUnit::where('property_id', $tenant->property_id)
            ->whereNotIn('id', $occupiedUnitIds)->orderBy('unit_name')
            ->get()
            // Resolve each unit's deposit the way the deposit register does (fixed vs %-of-rent),
            // so the form shows the real figure that would be collected, not the raw stored value.
            // Also precompute the pro-rated first-month rent (from today) so the toggle can show the
            // exact amount that would be billed — mirroring the move-in modal.
            ->each(function ($u) use ($depSvc) {
                $u->resolved_deposit = $depSvc->configuredDepositAmount($u, (float) $u->general_rent);
                // Soft hold: still choosable, but the option says who it is waiting for.
                $held = app(\App\Services\AccountClaimService::class)->heldClaimForUnit((int) $u->id, (int) auth()->id());
                $u->held_for = $held ? ($held->typedName() ?: __('a tenant')) : null;

                $isMonthly = (int) $u->rent_type === PROPERTY_UNIT_RENT_TYPE_MONTHLY;
                $u->prorate_applies = $isMonthly;
                // Match generateFirstInvoice's move-in anchor: the unit's lease start if it falls in
                // this month, else today. Pro-rate only differs from a full month past the 1st.
                $lease  = $u->lease_start_date ? \Carbon\Carbon::parse($u->lease_start_date) : null;
                $moveIn = ($lease && $lease->isSameMonth(now())) ? $lease : now();
                if ($isMonthly && $moveIn->day > 1) {
                    $pr = app(\App\Services\InvoiceRecurringService::class)->proratedRent((float) $u->general_rent, $moveIn);
                    $u->prorate_amount = $pr['amount'];
                    $u->prorate_days   = $pr['days_remaining'];
                } else {
                    // Day 1 (or non-monthly) → a pro-rate equals the full month.
                    $u->prorate_amount = (float) $u->general_rent;
                    $u->prorate_days   = $moveIn->daysInMonth;
                }
            });
        $data['standingInvoices'] = \App\Models\Invoice::where('tenant_id', $tenant->id)
            ->where('status', INVOICE_STATUS_PENDING)->latest()->get();
        // Invoices store the due figure in `amount` (there is no `total` column) — summing the
        // wrong field silently returned 0 while the rows below showed real amounts.
        $data['outstandingTotal'] = (float) $data['standingInvoices']->sum('amount');
        // ACTUAL deposit held for this tenancy (genuinely collected, from the held-deposit
        // register) — not the configured `security_deposit` term, which implies money is held
        // even when none was ever collected.
        $data['depositHeld'] = $depSvc->totalHeldForTenant((int) $tenant->id);
        // Deposit invoiced to this tenant but not yet paid — surfaced next to the held figure so the
        // owner sees it here too (it shows on the Deposits page as "Awaiting payment").
        $data['depositPending'] = $depSvc->pendingDepositForTenant((int) $tenant->id);
        // Whether a deposit is already in play (held OR on a pending line) — the same guard
        // generateFirstInvoice uses; when true the "also collect deposit" option is hidden so we
        // never offer to charge a deposit that would be silently skipped.
        $data['depositInPlay'] = $depSvc->tenantHasDeposit((int) $tenant->id);
        $data['pageTitle'] = __('Transfer Tenant');

        return view('owner.tenants.transfer', $data);
    }

    public function transferStore(Request $request, $id)
    {
        $request->validate([
            'to_unit_id'      => 'required|integer',
            'note'            => 'nullable|string|max:1000',
            // Optional: bill the new unit's first rent now (mirrors the move-in modal). 'skip'
            // (default) leaves it to the recurring cron next cycle.
            'bill_mode'       => 'nullable|in:skip,full,prorate',
            'include_deposit' => 'nullable|boolean',
        ]);

        $tenant = \App\Models\Tenant::where('owner_user_id', auth()->id())->findOrFail($id);
        // The target unit must belong to one of the owner's properties (scoped via the tenant's property).
        $newUnit = \App\Models\PropertyUnit::where('property_id', $tenant->property_id)
            ->findOrFail($request->to_unit_id);

        try {
            $this->tenantService->transferUnit($tenant, $newUnit, $request->input('note'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
        // Soft hold: the option named who the unit was waiting for; moving a tenant in withdraws that request.
        $released = app(\App\Services\AccountClaimService::class)->releaseUnitHold((int) $newUnit->id, (int) auth()->id());

        $flash = __('Tenant transferred to :unit. Any standing invoices remain on their account.', ['unit' => $newUnit->unit_name ?? ('#' . $newUnit->id)]);
        if ($released) {
            $flash .= ' ' . __('The request to :name for this unit was withdrawn.', ['name' => implode(', ', $released)]);
        }

        // Optional upfront billing for the new unit — reuses the move-in SSOT so the rent line,
        // one-time deposit guard, period idempotency and tenant notification are all identical to
        // add-tenant. The transfer above has already re-pointed the recurring setting to the new unit.
        $mode           = $request->input('bill_mode', 'skip');
        $wantsDeposit   = $request->boolean('include_deposit');
        if ($mode !== 'skip' || $wantsDeposit) {
            $fresh   = $tenant->fresh();
            $depSvc  = app(\App\Services\DepositService::class);
            $deposit = $wantsDeposit ? $depSvc->configuredDepositAmount($fresh, (float) $fresh->general_rent) : null;

            $res = app(\App\Services\InvoiceRecurringService::class)->generateFirstInvoice($fresh, $mode, null, $deposit);
            $flash .= ' ' . $res['message'];
        }

        return redirect()->route('owner.tenant.details', ['id' => $id, 'tab' => 'profile'])
            ->with('success', $flash);
    }

    public function store(Request $request)
    {
         // Determine which validation rules to apply
        if ($request->has('edit_form')) {
            // Editing an existing tenant
            $validated = app(TenantEditRequest::class)->validated();
        } else {
            // Creating a new tenant
            $validated = app(TenantRequest::class)->validated();
        }

        // Now replace original $request with validated data
        $request->merge($validated);

        if ($request->step == FORM_STEP_ONE) {
            return $this->tenantService->step1($request);
        } elseif ($request->step == FORM_STEP_TWO) {
            return $this->tenantService->step2($request);
        } elseif ($request->step == FORM_STEP_THREE) {
            return $this->tenantService->step3($request);
        }
        return $this->error();
    }

    public function details(Request $request, $id)
    {
        // The view is dispatched by ?tab=; a link without one (e.g. "Back to tenant") would
        // otherwise fall through every branch and return a blank response. Default to profile.
        if (! $request->filled('tab')) {
            return redirect()->route('owner.tenant.details', ['id' => $id, 'tab' => 'profile']);
        }

        $data['navTenantMMShowClass'] = 'mm-show';
        $data['subNavAllTenantMMActiveClass'] = 'mm-active';
        $data['subNavAllTenantActiveClass'] = 'active';

        if ($request->tab == 'profile') {
            $data['pageTitle'] = __('Profile');
            $data['navTenantProfileActiveClass'] = 'active';
            $data['tenant'] = $this->tenantService->getDetailsById($id);
            $data['paymentDueInvoiceCount'] = count($this->tenantService->paymentDue($id));
            // Pre-fill the Close-Tenant modal's refund/charge from a recorded deposit settlement (if any),
            // so closing reflects the real ledger-backed figures instead of hand-typed guesses.
            $data['depositSettlement'] = \App\Models\DepositSettlement::where('tenant_id', (int) $id)
                ->where('owner_user_id', auth()->id())->latest('id')->first();
            // "Ready to close" reminder for owners who arrived via the view channel (where the close
            // dialog is NOT auto-opened) — a persistent banner pointing them at Close Tenant.
            $data['readyToClose'] = app(\App\Services\TenantAttentionService::class)->forTenant($id)['ready_close'];
            // Held deposit still unsettled (held drops out once settled) — drives a soft, non-blocking
            // warning in the Close Tenant dialog so a deposit isn't accidentally orphaned on close.
            $data['depositHeld'] = app(\App\Services\DepositService::class)->totalHeldForTenant((int) $id);
            return view('owner.tenants.details.profile', $data);
        } elseif ($request->tab == 'home') {
            $data['pageTitle'] = __('Home Details');
            $data['navTenantHomeActiveClass'] = 'active';
            $data['tenant'] = $this->tenantService->getDetailsById($id);
            return view('owner.tenants.details.home', $data);
        } elseif ($request->tab == 'payment') {
            $data['pageTitle'] = __('Payments & Deposit');
            $data['navTenantPaymentActiveClass'] = 'active';
            $data['tenant'] = $this->tenantService->getById($id);
            $data['invoiceTypes'] = $this->invoiceTypeService->getAll();
            // Security deposit currently held for THIS tenancy (refundable — surfaced, not income).
            $data['depositHeld'] = app(\App\Services\DepositService::class)->totalHeldForTenant((int) $id);
            // The latest recorded deposit settlement (if any), so a settled deposit shows its outcome.
            $data['depositSettlement'] = \App\Models\DepositSettlement::with('items')
                ->where('tenant_id', (int) $id)->where('owner_user_id', auth()->id())
                ->latest('id')->first();
            // Any live notice-to-vacate the tenant has filed (surfaced for the owner to acknowledge).
            $data['activeNotice'] = app(\App\Services\VacationNoticeService::class)->activeNotice((int) $id);
            // Final-invoice preview (pro-rated to the notice's move-out date) — drives the modal + the
            // "generate final invoice first" nudge in the settle modal.
            $data['finalCtx'] = ($data['activeNotice'] && $data['tenant'])
                ? app(InvoiceRecurringService::class)->finalInvoiceContext($data['tenant'], $data['activeNotice']->intended_move_out_date)
                : null;
            if ($request->ajax()) {
                return $this->tenantService->payment($id);
            }
            return view('owner.tenants.details.payment', $data);
        } elseif ($request->tab == 'document') {
            $data['pageTitle'] = __('Document');
            $data['navTenantDocumentActiveClass'] = 'active';
            $data['tenant'] = $this->tenantService->getById($id);
            $data['requests'] = app(\App\Services\KycConfigService::class)->getTenantRequests($id);
            return view('owner.tenants.details.document', $data);
        } elseif ($request->tab == 'closing-history') {
            $data['pageTitle'] = __('Closing History');
            $data['navTenantClosingHistoryActiveClass'] = 'active';
            $data['tenant'] = $this->tenantService->closingStatusHistory($id);
            return view('owner.tenants.details.closing-history', $data);
        }
    }

    public function closeHistoryStore(TenantCloseRequest $request, $id)
    {
        return $this->tenantService->closeHistoryStore($request, $id);
    }

    public function documentDestroy($id)
    {
        return $this->tenantService->documentDestroy($id);
    }

    public function delete(TenantDeleteRequest $request)
    {
        return $this->tenantService->delete($request);
    }

    /** Discard a half-built draft (owner decided not to proceed, e.g. after screening). */
    public function discardDraft(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $this->tenantService->discardDraft($request->id);

        return redirect()->route('owner.tenant.index', ['type' => 'all'])
            ->with('success', __('Tenant discarded. You can start again whenever you\'re ready.'));
    }
}
