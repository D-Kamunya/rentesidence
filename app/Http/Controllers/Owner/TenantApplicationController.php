<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\TenantApplicationAssignRequest;
use App\Models\HouseHuntApplication;
use App\Services\Agreement\AgreementService;
use App\Services\TenantApplicationService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

/**
 * Owner side of the application pipeline. All logic lives in TenantApplicationService —
 * see its docblock for the PENDING → AWAITING_SIGNATURE → ACCEPTED state machine.
 */
class TenantApplicationController extends Controller
{
    use ResponseTrait;

    public function __construct(private TenantApplicationService $service)
    {
    }

    public function index()
    {
        $ownerId = auth()->id();

        // Pending + approved-awaiting-signature. Once accepted the person is a real tenant and
        // lives on the Tenants page, so accepted ones stay off this list.
        // In-pipeline first (awaiting payment, then signature), then pending.
        $applications = HouseHuntApplication::with(['propertyUnit.property.propertyUnits', 'screeningLookup', 'agreement', 'moveInInvoice'])
            ->whereHas('propertyUnit.property', fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('status', [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
            ->orderByRaw('status = ? desc', [HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
            ->orderByRaw('status = ? desc', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE])
            ->latest()
            ->get();

        // Paused: applications that arrived after the pause began are LOCKED. They never reach the
        // view as models (no name/phone can leak through a card or a modal); the owner gets a
        // summary — unit, property, date — and a renew button. Renewal shows them all at once.
        $standing = app(\App\Services\OwnerStandingService::class);
        [$locked, $applications] = $applications->partition(fn ($a) => $standing->isApplicationLocked($a, (int) $ownerId));
        $lockedSummary = $locked->map(fn ($a) => [
            'unit'       => $a->propertyUnit?->unit_name ?? __('Unit'),
            'property'   => $a->propertyUnit?->property?->name ?? '',
            'applied_at' => $a->created_at,
        ])->values();
        $applications = $applications->values();

        // Claim with consent: applications whose details belong to an account wait for its holder.
        $accountClaims = ! app(\App\Services\AccountClaimService::class)->ready() ? collect() : \App\Models\AccountClaim::whereIn('house_hunt_application_id', $applications->pluck('id'))
            ->where('owner_user_id', $ownerId)
            ->whereIn('status', [\App\Models\AccountClaim::STATUS_PENDING, \App\Models\AccountClaim::STATUS_DECLINED])
            ->orderBy('id')->get()->keyBy('house_hunt_application_id');

        // Soft holds: units this owner is holding for someone who still has to confirm (keyed by unit id).
        $unitHolds = ! app(\App\Services\AccountClaimService::class)->ready() ? collect() : \App\Models\AccountClaim::pending()
            ->where('kind', \App\Models\AccountClaim::KIND_OWNER_ADD)->where('owner_user_id', $ownerId)
            ->whereIn('unit_id', $applications->pluck('property_unit_id')->filter())
            ->where('expires_at', '>', now())->get()->keyBy('unit_id');

        $agreementsAvailable = $this->service->agreementsAvailable();
        $templates = $agreementsAvailable ? app(AgreementService::class)->templatesFor($ownerId) : collect();

        return view('owner.tenants.tenant-applications.index', [
            'pageTitle'           => __('Tenant Applications'),
            'applications'        => $applications,
            'accountClaims'       => $accountClaims,
            'unitHolds'           => $unitHolds,
            'lockedSummary'       => $lockedSummary,
            'agreementsAvailable' => $agreementsAvailable,
            'templates'           => $templates,
            'holdDays'            => $this->service->holdDays(),
            'depositPolicyLabel'  => ($dp = app(\App\Services\DepositPolicyService::class)->forOwner((int) $ownerId))
                ? app(\App\Services\DepositPolicyService::class)->label($dp['policy'], $dp['value']) : null,
            // Its OWN active vars so it doesn't share Tenant History's (which lit both links up).
            'subNavTenantApplicationMMActiveClass' => 'mm-active',
            'subNavTenantApplicationActiveClass'   => 'active',
        ]);
    }

    /** Approve: immediate activation, or DRAFT + agreement + hold when "require agreement" is ticked. */
    public function assign(TenantApplicationAssignRequest $request)
    {
        try {
            $result = $this->service->approve(
                (int) auth()->id(),
                (int) $request->application_id,
                $request->only([
                    'unit_id', 'lease_start_date', 'lease_end_date', 'general_rent', 'due_date',
                    'security_deposit_type', 'security_deposit', 'late_fee_type', 'late_fee', 'incident_receipt',
                ]),
                $request->boolean('require_agreement'),
                $request->filled('agreement_template_id') ? (int) $request->agreement_template_id : null,
                $request->boolean('require_payment'),
                (string) $request->input('first_month', 'prorate')
            );

            $message = match ($result['stage']) {
                'signature' => $request->boolean('require_payment')
                    ? __('Approved. The agreement was sent — once they sign, they get the move-in invoice, and the tenancy activates when it is paid.')
                    : __('Approved. The agreement was sent — the tenancy activates as soon as they sign.'),
                'payment'   => __('Approved. The move-in invoice was sent — the tenancy activates the moment it is paid.'),
                default     => __('Application approved. Tenant has been created and activated successfully.'),
            };

            return $this->success(['tenant_id' => $result['tenant']->id, 'awaiting' => $result['awaiting']], $message);
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /** Screen the applicant (metered; cached on the application so it never re-charges). */
    public function screen(int $id)
    {
        try {
            $ownerId = (int) auth()->id();
            $app = $this->service->forOwner($ownerId, $id,
                [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT]);
            $r = $this->service->screen($ownerId, $app);
            $l = $r['lookup'];

            return $this->success([
                'status'     => $r['status'],
                'cached'     => $r['cached'],
                'score'      => $l->score,
                'band'       => $l->score_band,
                'grade'      => $l->score_grade,
                'thin_file'  => (bool) $l->was_thin_file,
                'claimed'    => (bool) $l->was_activated,
                'screened_at'=> optional($app->screened_at)->format('d M Y'),
            ], $r['status'] === 'ok' ? __('Screening complete.') : __('No rental record found for this phone — you were not charged.'));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /**
     * Owner override. Awaiting signature → "signed on paper": moves on to the payment stage when the
     * owner required payment, else activates. Awaiting payment → "move in without payment": activates
     * (the move-in invoice stays open for the tenant to pay).
     */
    public function activate(int $id)
    {
        try {
            $app = $this->service->forOwner((int) auth()->id(), $id,
                [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT]);

            if ($app->isAwaitingSignature()) {
                $r = $this->service->afterSignature($app->id, 'owner');
                if ($r['stage'] === 'payment') {
                    // No tenant_id → the page reloads in place (it's still an application).
                    return $this->success([], __('Marked as signed. The move-in invoice was sent — the tenancy activates when it is paid.'));
                }
                return $this->success(['tenant_id' => $r['tenant']->id], __('Tenancy activated.'));
            }

            $tenant = $this->service->activate($app->id, 'owner');
            return $this->success(['tenant_id' => $tenant->id, 'paid_flow' => true], __('Tenancy activated. The move-in invoice stays open for them to pay.'));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    public function resend(int $id)
    {
        try {
            $this->service->resendAgreement((int) auth()->id(), $id);
            return $this->success([], __('A fresh agreement was sent and the unit hold renewed.'));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    public function extendHold(int $id)
    {
        try {
            $app = $this->service->extendHold((int) auth()->id(), $id);
            return $this->success([], __('Hold extended to :date.', ['date' => $app->hold_expires_at->format('d M Y')]));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /** Resend the "confirm it's you" link for an application waiting on its account holder. */
    public function resendConfirmation(int $id)
    {
        try {
            // Owner-scoped: another owner's application id is a 404.
            $app = $this->service->forOwner((int) auth()->id(), $id, [HOUSE_HUNT_APPLICATION_PENDING]);
            $claims = app(\App\Services\AccountClaimService::class);
            $claim = \App\Models\AccountClaim::pending()->where('house_hunt_application_id', $app->id)
                ->where('owner_user_id', auth()->id())->latest('id')->first();
            if (! $claim) {
                return $this->error([], __('There is no confirmation waiting for this application.'));
            }
            return $claims->resend($claim)
                ? $this->success([], __('We sent the link again to the email and phone on their account.'))
                : $this->error([], __('We couldn’t send the link just now. Try again later.'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error([], __('Application not found.'));
        } catch (\App\Exceptions\AccountClaimRefused $e) {
            return $this->error([], $e->getMessage());
        } catch (\Throwable $e) {
            \Log::error('Application confirmation resend failed', ['application' => $id, 'error' => $e->getMessage()]);
            return $this->error([], __('We couldn’t send the link just now. Try again later.'));
        }
    }

    /** Reject + remove (also unwinds an approved-not-signed application). */
    public function destroy(Request $request, int $id)
    {
        try {
            // Rejecting is allowed while paused, but never blind: a locked applicant can't be
            // rejected by an owner who can't see who they are.
            $app = HouseHuntApplication::find($id);
            if ($app && app(\App\Services\OwnerStandingService::class)->isApplicationLocked($app, (int) auth()->id())) {
                return $this->error([], __('Renew or switch plan to see this application before deciding on it.'));
            }
            $this->service->drop((int) auth()->id(), $id);
            return $this->success([], __('Application rejected and removed successfully.'));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }
}
