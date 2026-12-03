<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Property;
use App\Services\DepositPolicyService;
use App\Services\InstantBookService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

/**
 * Owner "Bookings & Deposits" (auto-booking G2). Holds the ONE deposit policy that every unit takes
 * (no unit-level drift), and — next — the instant-book readiness checklist + toggle.
 */
class BookingSettingsController extends Controller
{
    use ResponseTrait;

    public function __construct(private DepositPolicyService $policies, private InstantBookService $instant)
    {
    }

    public function index()
    {
        $ownerId = (int) auth()->id();
        $policy  = $this->policies->forOwner($ownerId);
        $owner   = Owner::where('user_id', $ownerId)->first();

        $properties = Property::where('owner_user_id', $ownerId)
            ->withCount('propertyUnits')
            ->orderBy('name')
            ->get(['id', 'name', 'instant_book']);

        return view('owner.bookings.index', [
            'pageTitle'      => __('Bookings & Deposits'),
            'policy'         => $policy,
            'policyLabel'    => $policy ? $this->policies->label($policy['policy'], $policy['value']) : null,
            'currentSummary' => $policy ? [] : $this->policies->currentSummary($ownerId),
            'exampleRent'    => $this->policies->exampleRent($ownerId),
            'currencySymbol' => trim((string) getCurrencySymbol()) ?: 'KES',
            'readiness'      => $this->instant->readiness($ownerId),
            'properties'     => $properties,
            'ibScreening'    => (bool) optional($owner)->instant_book_screening,
            'ibFirstMonth'   => optional($owner)->instant_book_first_month ?: 'prorate',
            'payDays'        => app(\App\Services\TenantApplicationService::class)->paymentDays(),
            'holdDays'       => app(\App\Services\TenantApplicationService::class)->holdDays(),
            'subNavBookingMMActiveClass' => 'mm-active',
            'subNavBookingActiveClass'   => 'active',
        ]);
    }

    public function saveInstantBookOptions(Request $request)
    {
        $request->validate(['first_month' => 'nullable|in:prorate,full']);
        $this->instant->saveOptions((int) auth()->id(), $request->boolean('screening'), (string) $request->input('first_month', 'prorate'));
        return $this->success([], __('Instant booking options saved.'));
    }

    public function toggleInstantBook(Request $request, int $property)
    {
        try {
            $p = $this->instant->setForProperty((int) auth()->id(), $property, $request->boolean('on'));
            return $this->success(['on' => (bool) $p->instant_book], $p->instant_book
                ? __('Instant booking is ON for :name.', ['name' => $p->name])
                : __('Instant booking is off for :name — applications wait for your approval.', ['name' => $p->name]));
        } catch (\Throwable $e) {
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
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
            return $this->success(['units' => $count], __('Deposit rule saved — :label, for all :n units.', [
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
