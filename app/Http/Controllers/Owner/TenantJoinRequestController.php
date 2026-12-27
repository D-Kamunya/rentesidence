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
        $first = ! $c->sent_at;
        try {
            return $this->claims->resend($c)
                ? $this->success([], $first
                    ? __('We sent the request to the email and phone on their account.')
                    : __('We sent the request again to the email and phone on their account.'))
                : $this->error([], __('We couldn’t send the request just now. Try again later.'));
        } catch (\App\Exceptions\AccountClaimRefused $e) {
            return $this->error([], $e->getMessage());
        } catch (\Throwable $e) {
            \Log::error('Join-request resend failed', ['claim' => $c->id, 'error' => $e->getMessage()]);
            return $this->error([], __('We couldn’t send the request just now. Try again later.'));
        }
    }

    /** The move-in invoice modal for a held request: the figures, from the held unit and terms. */
    public function firstInvoicePreview(int $claim)
    {
        $c = $this->own($claim);
        if (! $c || ! $c->isPending()) {
            return $this->success(['context' => null], '');
        }

        return $this->success([
            'context'            => $this->claims->firstInvoicePreview($c),
            'currency_symbol'    => getCurrencySymbol(),
            'currency_placement' => getCurrencyPlacement(),
        ], '');
    }

    /** The owner's move-in invoice choice for a held request: raised the moment the holder accepts. */
    public function firstInvoiceStore(\Illuminate\Http\Request $request, int $claim)
    {
        $request->validate([
            'mode'            => 'required|in:full,prorate,custom,skip',
            'custom_amount'   => 'nullable|numeric|min:1',
            'include_deposit' => 'nullable|boolean',
            'deposit_amount'  => 'nullable|numeric|min:1',
        ]);
        $c = $this->own($claim);
        if (! $c) {
            return $this->error([], __('Request not found.'));
        }
        $deposit = $request->boolean('include_deposit') && $request->deposit_amount > 0 ? (float) $request->deposit_amount : null;
        $r = $this->claims->holdFirstInvoice($c, $request->mode, $request->mode === 'custom' ? (float) $request->custom_amount : null, $deposit);

        return $r['ok'] ? $this->success([], $r['message']) : $this->error([], $r['message']);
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
