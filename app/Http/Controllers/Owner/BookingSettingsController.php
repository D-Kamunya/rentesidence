<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Services\DepositPolicyService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

/**
 * Owner "Bookings & Deposits" (auto-booking G2). Holds the ONE deposit policy that every unit takes
 * (no unit-level drift), and — next — the instant-book readiness checklist + toggle.
 */
class BookingSettingsController extends Controller
{
    use ResponseTrait;

    public function __construct(private DepositPolicyService $policies)
    {
    }

    public function index()
    {
        $ownerId = (int) auth()->id();
        $policy  = $this->policies->forOwner($ownerId);

        return view('owner.bookings.index', [
            'pageTitle'      => __('Bookings & Deposits'),
            'policy'         => $policy,
            'policyLabel'    => $policy ? $this->policies->label($policy['policy'], $policy['value']) : null,
            'currentSummary' => $this->policies->currentSummary($ownerId),
            'subNavBookingMMActiveClass' => 'mm-active',
            'subNavBookingActiveClass'   => 'active',
        ]);
    }

    /** What saving would change, unit by unit — shown before the owner confirms. */
    public function previewDepositPolicy(Request $request)
    {
        try {
            $p = $this->policies->normalise((string) $request->input('policy'), $request->input('value'));
            $preview = $this->policies->preview((int) auth()->id(), $p['policy'], $p['value']);
            $preview['label'] = $this->policies->label($p['policy'], $p['value']);
            $preview['units'] = array_map(function ($u) {
                $u['before_fmt'] = $this->money($u['before']);
                $u['after_fmt']  = $this->money($u['after']);
                $u['rent_fmt']   = $this->money($u['rent']);
                return $u;
            }, $preview['units']);
            return $this->success($preview);
        } catch (\InvalidArgumentException $e) {
            return $this->error([], $e->getMessage());
        }
    }

    public function saveDepositPolicy(Request $request)
    {
        try {
            $count = $this->policies->apply((int) auth()->id(), (string) $request->input('policy'), $request->input('value'));
            $p = $this->policies->forOwner((int) auth()->id());
            return $this->success(['units' => $count], __('Deposit policy saved — :label, applied to :n units.', [
                'label' => $this->policies->label($p['policy'], $p['value']), 'n' => $count,
            ]));
        } catch (\InvalidArgumentException $e) {
            return $this->error([], $e->getMessage());
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    private function money(float $v): string
    {
        try {
            return (string) currencyPrice($v);
        } catch (\Throwable $e) {
            return 'KES ' . number_format($v, 2);
        }
    }
}
