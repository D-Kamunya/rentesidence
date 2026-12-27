<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AccountClaim;
use App\Services\AccountClaimService;

/**
 * A landlord's request, answered from the tenant's own dashboard (2026-12-28): the same Yes / "This wasn't me"
 * as the emailed link. Signed in to the account is the proof; only their own, already-sent, live requests.
 */
class AccountRequestController extends Controller
{
    public function __construct(private AccountClaimService $claims)
    {
    }

    public function accept(int $claim)
    {
        $kind = (string) AccountClaim::where('user_id', auth()->id())->whereKey($claim)->value('kind');
        $r = $this->claims->acceptForHolder($claim, auth()->user());
        if (! $r['ok']) {
            return redirect()->route('tenant.dashboard')->with('error', $this->ended($r['message'] ?? ''));
        }
        if ($kind === AccountClaim::KIND_HOUSE_HUNT) {
            $msg = __('Confirmed. The landlord can now approve your application.');
        } elseif (! empty($r['unit'])) {
            $msg = __('You’re now a tenant at :home.', ['home' => trim($r['unit'] . ($r['property'] ? ', ' . $r['property'] : ''))]);
        } else {
            $msg = __('Done. Your new landlord is finishing your tenancy.');
        }

        return redirect()->route('tenant.dashboard')->with('success', $msg);
    }

    public function decline(int $claim)
    {
        $r = $this->claims->declineForHolder($claim, auth()->user());

        return redirect()->route('tenant.dashboard')->with($r['ok'] ? 'success' : 'error',
            $r['ok'] ? __('Thanks. Nothing was linked, and the landlord has been told.') : __('This request has ended.'));
    }

    /** The service speaks of "this link"; on the dashboard it is a request. */
    private function ended(string $message): string
    {
        return $message === '' || $message === __('This link has ended.') ? __('This request has ended.') : $message;
    }
}
