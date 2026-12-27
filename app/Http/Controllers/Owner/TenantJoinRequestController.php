<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\AccountClaim;
use App\Services\AccountClaimService;
use App\Traits\ResponseTrait;

/**
 * The owner's side of an owner-add request to someone who already has an account (claim with consent):
 * resend the link, or withdraw the request. Strictly the owner's own requests.
 */
class TenantJoinRequestController extends Controller
{
    use ResponseTrait;

    public function __construct(private AccountClaimService $claims)
    {
    }

    private function own(int $claimId): ?AccountClaim
    {
        return AccountClaim::where('owner_user_id', auth()->id())
            ->where('kind', AccountClaim::KIND_OWNER_ADD)
            ->find($claimId);
    }

    public function resend(int $claim)
    {
        $c = $this->own($claim);
        if (! $c) {
            return $this->error([], __('Request not found.'));
        }
        try {
            return $this->claims->resend($c)
                ? $this->success([], __('We sent the request again to the email and phone on their account.'))
                : $this->error([], __('We couldn’t send the request just now. Try again later.'));
        } catch (\App\Exceptions\AccountClaimRefused $e) {
            return $this->error([], $e->getMessage());
        } catch (\Throwable $e) {
            \Log::error('Join-request resend failed', ['claim' => $c->id, 'error' => $e->getMessage()]);
            return $this->error([], __('We couldn’t send the request just now. Try again later.'));
        }
    }

    public function cancel(int $claim)
    {
        $c = $this->own($claim);
        if (! $c) {
            return $this->error([], __('Request not found.'));
        }
        if (! $c->isPending()) {
            return $this->error([], __('This request has already been answered.'));
        }
        $this->claims->cancel($c);

        return $this->success([], __('Request withdrawn. Their link no longer works.'));
    }
}
