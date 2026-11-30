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
        $applications = HouseHuntApplication::with(['propertyUnit.property.propertyUnits', 'screeningLookup', 'agreement'])
            ->whereHas('propertyUnit.property', fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('status', [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE])
            ->orderByRaw('status = ? desc', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE])
            ->latest()
            ->get();

        $agreementsAvailable = $this->service->agreementsAvailable();
        $templates = $agreementsAvailable ? app(AgreementService::class)->templatesFor($ownerId) : collect();

        return view('owner.tenants.tenant-applications.index', [
            'pageTitle'           => __('Tenant Applications'),
            'applications'        => $applications,
            'agreementsAvailable' => $agreementsAvailable,
            'templates'           => $templates,
            'holdDays'            => $this->service->holdDays(),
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
                $request->filled('agreement_template_id') ? (int) $request->agreement_template_id : null
            );

            return $this->success(
                ['tenant_id' => $result['tenant']->id, 'awaiting' => $result['awaiting']],
                $result['awaiting']
                    ? __('Approved. The agreement was sent — the tenancy activates as soon as they sign.')
                    : __('Application approved. Tenant has been created and activated successfully.')
            );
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
                [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE]);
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

    /** Owner override — e.g. the agreement was signed on paper. */
    public function activate(int $id)
    {
        try {
            $app = $this->service->forOwner((int) auth()->id(), $id, [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE]);
            $tenant = $this->service->activate($app->id, 'owner');
            return $this->success(['tenant_id' => $tenant->id], __('Tenancy activated.'));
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

    /** Reject + remove (also unwinds an approved-not-signed application). */
    public function destroy(Request $request, int $id)
    {
        try {
            $this->service->drop((int) auth()->id(), $id);
            return $this->success([], __('Application rejected and removed successfully.'));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }
}
