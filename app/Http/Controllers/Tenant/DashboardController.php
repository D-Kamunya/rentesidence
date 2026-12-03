<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\NoticeBoard;
use App\Models\Notification;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\Ticket;
use App\Models\Owner;
use App\Models\Product;



class DashboardController extends Controller
{
    public function dashboard()
    {
        $data['pageTitle'] = __('Dashboard');
        $tenantUser = auth()->user()->tenant;
        // find (not findOrFail): an ownerless/closed tenant may reference a unit/property that has
        // since been removed — the standalone dashboard doesn't render these, so null is fine.
        $data['property'] = Property::find($tenantUser->property_id);
        $data['unit'] = PropertyUnit::find($tenantUser->unit_id);
        $data['tenant'] = $tenantUser;
        // Terminal state: a closed tenancy should read cleanly ("ended") rather than showing stale
        // live surfaces (rent, meters, give-notice). The full no-owner experience is the Tenant Helper.
        // A self-registered Helper is ALSO a CLOSE row but never had a landlord (owner_user_id null) —
        // it must NOT read as "your tenancy has ended", so gate on having actually had an owner.
        $data['tenancyEnded'] = (int) $tenantUser->status === TENANT_STATUS_CLOSE
            && ! is_null(auth()->user()->owner_user_id);

        // Nudge the tenant to complete their own job/age/household — PII best authored by them, and
        // the data that gives the Global Tenant ID its value (an owner's guess would pollute it).
        // Only while the tenancy is live (an ended one shouldn't be asked to fill a profile).
        // Approved-from-application tenancy still a DRAFT → the agreement they must sign to move in.
        // Also while ACTIVE: an owner may have moved them in without the e-signature (paper override) —
        // the agreement is still open and they're still asked to sign it.
        $data['moveInAgreement'] = null;
        if (in_array((int) $tenantUser->status, [TENANT_STATUS_DRAFT, TENANT_STATUS_ACTIVE], true)) {
            $data['moveInAgreement'] = \App\Models\Agreement::where('tenant_user_id', auth()->id())
                ->whereIn('status', [\App\Models\Agreement::STATUS_SENT, \App\Models\Agreement::STATUS_VIEWED])
                ->whereIn('id', \App\Models\HouseHuntApplication::where('tenant_id', $tenantUser->id)->select('agreement_id'))
                ->latest('id')->first();
        }

        // Booking awaiting its move-in payment → "Pay to secure your unit" (payment, not the signature,
        // is what secures it). The pay link is refreshed if it lapsed, like scan-to-pay does.
        $data['moveInPayment']        = null;
        $data['moveInRequiresPayment'] = false;
        if ((int) $tenantUser->status === TENANT_STATUS_DRAFT) {
            try {
                $bookingApp = \App\Models\HouseHuntApplication::where('tenant_id', $tenantUser->id)
                    ->whereIn('status', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
                    ->latest('id')->first();
                $data['moveInRequiresPayment'] = (bool) optional($bookingApp)->require_payment;
                if ($bookingApp && $bookingApp->isAwaitingPayment() && $bookingApp->move_in_invoice_id) {
                    $inv = Invoice::where('id', $bookingApp->move_in_invoice_id)->where('tenant_id', $tenantUser->id)
                        ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])->first();
                    if ($inv) {
                        if (empty($inv->payment_token) || empty($inv->payment_token_expires_at)
                            || \Illuminate\Support\Carbon::parse($inv->payment_token_expires_at)->isPast()) {
                            $inv->payment_token = (string) \Illuminate\Support\Str::uuid();
                            $inv->payment_token_expires_at = invoicePayTokenExpiry(now()->addDays(3));
                            $inv->save();
                        }
                        $data['moveInPayment'] = ['invoice' => $inv, 'until' => $bookingApp->hold_expires_at];
                    }
                }
            } catch (\Throwable $e) {
                // Pre-migration or partial data — the dashboard must still render.
            }
        }

        $data['profileIncomplete'] = ! $data['tenancyEnded']
            && (empty($tenantUser->job) || empty($tenantUser->age) || empty($tenantUser->family_member));
        $data['invoices'] = Invoice::where('tenant_id', $tenantUser->id)
            ->with(['invoiceItems.invoiceType'])
            ->latest()
            ->get()
            ->each(function ($invoice) {
                $invoice->item_types_label = $invoice->invoiceItems
                    ->map(fn($item) => optional($item->invoiceType)->name)
                    ->filter()
                    ->unique()
                    ->implode(' · ');
            });
        $data['totalTickets'] = Ticket::query()->where('unit_id', $tenantUser->unit_id)->count();
        $data['today'] = date('Y-m-d');

        // Move-out lifecycle status the tenant is likely waiting on — surfaced up top for visibility.
        // Persists through completion so the dashboard keeps showing "Moving out" until the owner closes.
        $data['activeNotice'] = app(\App\Services\VacationNoticeService::class)->movingOutNotice((int) $tenantUser->id);

        // Pay-ahead quick-picks for the dashboard tile: the first 1 / 2 / 3 months the tenant can ACTUALLY
        // pay ahead (state 'available' — not already invoiced or paid), taken from the same list the
        // "Pay Upcoming Rent" modal shows, so the tile and the modal can never disagree. Same gate as the
        // modal: a live tenancy with a landlord and no pending move-out.
        $data['payAheadOptions'] = [];
        if ((int) $tenantUser->status === TENANT_STATUS_ACTIVE && empty($data['activeNotice']) && ! auth()->user()->isOwnerlessTenant()) {
            $avail = collect(app(\App\Services\InvoiceRecurringService::class)->upcomingRentMonths($tenantUser))
                ->where('state', 'available')->values();
            foreach ([1, 2, 3] as $n) {
                if ($avail->count() < $n) {
                    break;
                }
                $slice = $avail->take($n);
                $first = \Carbon\Carbon::parse($slice->first()['period']);
                $last  = \Carbon\Carbon::parse($slice->last()['period']);
                $data['payAheadOptions'][] = [
                    'months' => $n,
                    'range'  => $n === 1 ? $first->format('M') : $first->format('M') . ' – ' . $last->format('M'),
                    'total'  => (float) $slice->sum('amount'),
                ];
            }
        }
        $data['pendingSettlement'] = \App\Models\DepositSettlement::where('tenant_id', $tenantUser->id)
            ->where('status', \App\Models\DepositSettlement::STATUS_RECORDED)
            ->latest('id')->first();
        // A settlement the tenant has reported an issue on (awaiting resolution).
        $data['reportedSettlement'] = \App\Models\DepositSettlement::where('tenant_id', $tenantUser->id)
            ->where('status', \App\Models\DepositSettlement::STATUS_DISPUTED)
            ->latest('id')->first();
        // Documents the landlord requested that the tenant must act on — requested-not-submitted
        // OR rejected (re-submit). This is the tenant-facing half of the doc "request".
        $data['outstandingDocs'] = app(\App\Services\KycConfigService::class)
            ->outstandingRequestCountForTenant($tenantUser->id);
        $data['notices'] = NoticeBoard::with('userNotices')
            ->where(function ($q) use ($tenantUser) {
                $q->where('unit_id', $tenantUser->unit_id)
                    ->orWhere('unit_all', ACTIVE);
            })
            ->where('start_date', '<=', $data['today'])
            ->where('end_date', '>=', $data['today'])
            ->where('owner_user_id', auth()->user()->owner_user_id)
            ->latest()
            ->limit(10)
            ->get();
            
        $owner = Owner::where('user_id', auth()->user()->owner_user_id)->first();
        $data['featuredProducts'] = $owner
            ? Product::where('owner_user_id', $owner->id)
                ->latest()
                ->take(4)
                ->get()
            : collect();

        // Centresidence: surface the tenant's metered utilities (with live balances)
        // as dashboard cards — only when they actually have modules (guarded elsewhere).
        $data['utilityModules'] = \Illuminate\Support\Facades\Schema::hasTable('property_modules')
            ? app(\App\Centresidence\Services\TokenPurchaseCollectionService::class)->modulesFor((int) auth()->id())
            : collect();
        $data['hasUtilities'] = $data['utilityModules']->isNotEmpty();

        return view('tenant.dashboard')->with($data);
    }

    public function notification()
    {
        $data['pageTitle'] = __('Notification');
        Notification::query()
            ->where(function ($q) {
                $q->where('notifications.user_id', auth()->id())
                    ->orWhere('notifications.user_id', null);
            })
            ->update(['is_seen' => ACTIVE]);
        return view('tenant.notification')->with($data);
    }

    public function notices()
    {
        $data['pageTitle'] = __('Notices List');
        $data['today'] = date('Y-m-d');
        $tenantUser = auth()->user()->tenant;
        $data['notices'] = NoticeBoard::with('userNotices')
            ->where(function ($q) use ($tenantUser) {
                $q->where('unit_id', $tenantUser->unit_id)
                    ->orWhere('unit_all', ACTIVE);
            })
            ->where('start_date', '<=', $data['today'])
            ->where('owner_user_id', auth()->user()->owner_user_id)
            ->latest()
            ->get();
        return view('tenant.notice')->with($data);
    }
}
