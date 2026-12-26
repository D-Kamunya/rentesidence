<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Maintainer;
use App\Models\Notification;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\Tenant;
use App\Models\Owner;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Models\Ticket;
use App\Models\HouseHuntApplication;
use App\Services\OwnerService;
use App\Services\PropertyService;
use App\Services\Sms\SmsCreditsService;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public $propertyService;
    public $ticketService;

    public function __construct()
    {
        $this->propertyService = new PropertyService;
        $this->ticketService   = new TicketService;
    }

    public function dashboard()
    {
        
        $owner   = Owner::where('user_id', Auth::id())->firstOrFail();
        $ownerId = auth()->id();
    
        $data['pageTitle']        = __('Dashboard');
        $data['totalProperties']  = Property::where('owner_user_id', auth()->id())->count();
        $data['totalUnitsdash']   = $this->propertyService->allUnit(false)->count();
        $data['totalTenants']     = Tenant::where('owner_user_id', auth()->id())
                                          ->where('status', TENANT_STATUS_ACTIVE)
                                          ->count();
        $data['properties']       = $this->propertyService->getAllCount()->take(6);
        $data['tickets']          = $this->ticketService->getAll();
        $data['totalMaintainers'] = Maintainer::where('owner_user_id', auth()->id())->count();
        $data['pendingTickets']   = Ticket::where('owner_user_id', auth()->id())
                                          ->whereIn('status', [1, 2])
                                          ->count();
    
        // Chart Rent overview
        $data['months'] = array_values(month());
        $invoices = Invoice::query()
            ->select(
                DB::raw('sum(amount) as `total`'),
                DB::raw('month'),
                DB::raw('max(created_at) as createdAt')
            )
            ->whereYear('created_at', date('Y'))
            ->groupBy('month')
            ->where('owner_user_id', auth()->id())
            ->where('status', INVOICE_STATUS_PAID)
            ->get();
        $data['yearlyTotalAmount'] = $invoices->sum('total');
    
        $invoiceMonthlyAmount = [];
        foreach ($data['months'] as $month) {
            $valueMonth = $invoices->where('month', $month)->first();
            $invoiceMonthlyAmount[] = $valueMonth ? $valueMonth->total : 0;
        }
        $data['invoiceMonthlyAmount'] = $invoiceMonthlyAmount;

        // ── The owner's money picture (expected / collected / outstanding + trend + photos + activity) ──
        $data += $this->moneyPicture($ownerId, request('property'));

        // ── Toolkit: screening + agreement credits, read the same way their own pages do
        //    (plan-included → "Included"; free tier → free allowance left + purchased) ──
        $data['toolkitCredits'] = [];
        foreach (['screening' => 'ri-shield-user-line', 'agreement' => 'ri-quill-pen-line'] as $bucket => $icon) {
            try {
                $cfg = \App\Services\Credit\CreditService::config($bucket);
                $unlimited = !empty($cfg['unlimited_resolver']) && call_user_func($cfg['unlimited_resolver'], $ownerId);
                $allow = (!$unlimited && !empty($cfg['allowance_resolver'])) ? call_user_func($cfg['allowance_resolver'], $ownerId) : null;
                $purchased = \App\Services\Credit\CreditService::balance($bucket, $ownerId);
                $data['toolkitCredits'][$bucket] = [
                    'label'     => $bucket === 'screening' ? __('Screening') : __('Agreements'),
                    'icon'      => $icon,
                    'route'     => $cfg['index_route'],
                    'unlimited' => $unlimited,
                    'count'     => $purchased + (int) ($allow['remaining'] ?? 0),
                    'free'      => (int) ($allow['remaining'] ?? 0),
                ];
            } catch (\Throwable $e) {
                Log::warning('dashboard toolkit credit read failed', ['bucket' => $bucket, 'e' => $e->getMessage()]);
            }
        }

        // Marketplace listed-products stat. The marketplace *nudge* is owned by the Owner Advisor
        // (try_marketplace rule) — a single, dismissible, config-aware card — so the old always-on
        // "Friendly tip" dashboard band was removed to avoid showing the same prompt twice.
        $data['listedProductsCount']   = Product::where('owner_user_id', $owner->id)->count();

        // ── Wallet balance (surfaced on the dashboard so the owner sees it at a glance) ──
        $data['walletBalance'] = (float) \App\Models\OwnerWallet::forUser(auth()->id())->balance;

        // ── SMS Credits ───────────────────────────────────────────
        $data['smsCredits']       = (int) $owner->sms_credits;
        $data['smsLowThreshold']  = (int) getOption('sms_low_credit_threshold', 30);
        // The OWNER's plan rate — the same number CreditTopUpController::checkout charges. This used to
        // read the global sms_credit_price option, so a Transaction-plan owner (0.90) saw "KSh 2.00 per
        // credit" and pack prices more than double what M-Pesa would actually ask for (user 2026-12-27).
        $data['smsPricePerCredit'] = \App\Services\Sms\SmsCreditsService::pricePerUnit((int) auth()->id());
    
        $data['smsFailedCount'] = \App\Models\SmsHistory::where('owner_user_id', auth()->id())
            ->where('status', SMS_STATUS_FAILED)
            ->where('error', 'Insufficient SMS credits')
            ->where('created_at', '>=', now()->subDays(30))
            ->count();
    
        // ── Pending Product Orders ────────────────────────────────
        $data['pendingProductOrdersCount'] = ProductOrder::whereHas('orderItems.product', function ($q) use ($owner) {
                $q->where('owner_user_id', $owner->id);
            })
            ->orderPending() // scope using order_status
            ->count();

        // ── Pending Applications ────────────────────────────────
        $data['pendingApplicationsCount'] = HouseHuntApplication::with(['propertyUnit.property'])
            ->whereHas('propertyUnit.property', function ($q) use ($ownerId) {
                $q->where('owner_user_id', $ownerId);
            })
            ->where('status', HOUSE_HUNT_APPLICATION_PENDING)
            ->count();

        // ── Notices to vacate (business-level — surfaced promptly) ──
        $data['pendingVacationNotices'] = \App\Models\VacationNotice::with(['tenant.user', 'unit'])
            ->where('owner_user_id', $ownerId)
            ->where('status', \App\Models\VacationNotice::STATUS_PENDING)
            ->orderBy('intended_move_out_date')
            ->get();

        // ── Reported deposit settlements awaiting the owner's response (outrank notices) ──
        $data['disputedSettlements'] = \App\Models\DepositSettlement::with(['tenant.user'])
            ->where('owner_user_id', $ownerId)
            ->where('status', \App\Models\DepositSettlement::STATUS_DISPUTED)
            ->whereNull('owner_responded_at')
            ->latest('id')
            ->get();

        // ── Acknowledged notices at/near move-out: prompt the owner to CLOSE (never auto-closed) ──
        $data['readyToClose'] = app(\App\Services\VacationNoticeService::class)->readyToCloseForOwner($ownerId);

        return view('owner.dashboard')->with($data);
    }

    /**
     * The owner's "money picture" — the questions an owner actually opens the dashboard for:
     * what's expected this month, what's in, what's outstanding — plus a 6-month collected vs
     * expected trend, the property photos (tangibilization: "yes, this is MY building") and a
     * merged recent-activity feed. Optional ?property=<id> scopes the money block to one property
     * (validated against the owner's own properties — never trusts the id).
     *
     * Invoices are binary (paid / pending), so "paid" = paid invoice amounts. Months are keyed on
     * due_date (the billing period), never on created_at — so "this month's rent paid" is NOT cash
     * received this month; that is mpReceived, keyed on paid_at.
     */
    private function moneyPicture(int $ownerId, $propertyParam): array
    {
        $props = Property::with('fileAttachThumbnail')
            ->where('owner_user_id', $ownerId)
            ->orderBy('id')
            ->get(['id', 'name', 'number_of_unit', 'thumbnail_image_id']);

        $scope = $propertyParam ? $props->firstWhere('id', (int) $propertyParam) : null;
        $scopeIds = $scope ? [$scope->id] : null;

        $inv = fn () => Invoice::query()
            ->where('owner_user_id', $ownerId)
            ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds));

        // 6-month trend (incl. this month), keyed on due_date.
        $start = now()->startOfMonth()->subMonths(5);
        // Aggregated in PHP (portable across MySQL + the sqlite test DB; ≤6 months per owner is small).
        $rows = $inv()
            ->whereBetween('due_date', [$start->toDateString(), now()->endOfMonth()->toDateString()])
            ->get(['due_date', 'amount', 'status'])
            ->groupBy(fn ($i) => Carbon::parse($i->due_date)->format('Y-m'))
            ->map(fn ($g) => (object) [
                'billed'    => $g->sum('amount'),
                'collected' => $g->where('status', INVOICE_STATUS_PAID)->sum('amount'),
                'cnt'       => $g->count(),
            ]);

        $trend = ['labels' => [], 'expected' => [], 'collected' => [], 'outstanding' => []];
        for ($i = 0; $i < 6; $i++) {
            $m = $start->copy()->addMonths($i);
            $r = $rows->get($m->format('Y-m'));
            $b = (float) ($r->billed ?? 0);
            $c = (float) ($r->collected ?? 0);
            $trend['labels'][]      = $m->format('M');
            $trend['expected'][]    = round($b, 2);
            $trend['collected'][]   = round($c, 2);
            $trend['outstanding'][] = round(max(0, $b - $c), 2);
        }

        $cur = $rows->get(now()->format('Y-m'));
        $billed    = (float) ($cur->billed ?? 0);
        $collected = (float) ($cur->collected ?? 0);
        $count     = (int) ($cur->cnt ?? 0);

        // Nothing raised yet this month → project from active leases (labelled as a projection).
        $projected = false;
        if ($billed <= 0) {
            $billed = (float) Tenant::where('owner_user_id', $ownerId)
                ->where('status', TENANT_STATUS_ACTIVE)
                ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds))
                ->sum('general_rent');
            $projected = $billed > 0;
        }

        // Cash actually RECEIVED this month (payment date), whatever month the invoice was for —
        // so arrears paid now count, and an early payment counts when the money arrived, not when
        // it falls due. Legacy rows without paid_at fall back to updated_at.
        $received = (float) $inv()
            ->where('status', INVOICE_STATUS_PAID)
            ->whereRaw('COALESCE(paid_at, updated_at) >= ?', [now()->startOfMonth()->toDateTimeString()])
            ->whereRaw('COALESCE(paid_at, updated_at) <= ?', [now()->endOfMonth()->toDateTimeString()])
            ->sum('amount');

        // Older arrears: pending invoices due before this month.
        $arrears = (float) $inv()
            ->where('status', '!=', INVOICE_STATUS_PAID)
            ->where('due_date', '<', now()->startOfMonth()->toDateString())
            ->sum('amount');

        // Occupancy (scoped).
        $units = $scope
            ? (int) PropertyUnit::where('property_id', $scope->id)->count()
            : (int) $this->propertyService->allUnit(false)->count();
        $occupied = (int) Tenant::where('owner_user_id', $ownerId)
            ->where('status', TENANT_STATUS_ACTIVE)
            ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds))
            ->count();

        // Property photos for the hero slideshow — only real uploads (skip the no-image placeholder).
        $photos = ($scope ? collect([$scope]) : $props)
            ->filter(fn ($p) => $p->fileAttachThumbnail)
            ->map(fn ($p) => ['name' => $p->name, 'url' => $p->thumbnail_image])
            ->values()
            ->take(8)
            ->all();

        return [
            'mpProperties'  => $props,
            'mpScope'       => $scope,
            'mpTrend'       => $trend,
            'mpExpected'    => $billed,
            'mpCollected'   => $collected,
            'mpReceived'    => $received,
            'mpOutstanding' => max(0, $billed - $collected),
            'mpArrears'     => $arrears,
            'mpInvoices'    => $count,
            'mpProjected'   => $projected,
            'mpUnits'       => $units,
            'mpOccupied'    => min($occupied, max($units, $occupied)),
            'mpPhotos'      => $photos,
            'mpActivity'    => $this->recentActivity($ownerId, $scopeIds),
        ];
    }

    /** Merged, newest-first feed of what just happened: payments, tickets, new tenants, applications. */
    private function recentActivity(int $ownerId, ?array $scopeIds): array
    {
        $feed = collect();

        Invoice::with(['tenant.user', 'propertyUnit'])
            ->where('owner_user_id', $ownerId)
            ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds))
            ->where('status', INVOICE_STATUS_PAID)
            ->latest('updated_at')->take(5)->get()
            ->each(function ($i) use ($feed) {
                $who = trim(optional(optional($i->tenant)->user)->first_name . ' ' . optional(optional($i->tenant)->user)->last_name);
                $feed->push([
                    'kind' => 'paid', 'at' => $i->updated_at,
                    'title' => __('Rent received') . ($i->propertyUnit ? ' — ' . $i->propertyUnit->unit_name : ''),
                    'sub' => currencyPrice($i->amount) . ($who ? ' · ' . $who : ''),
                    'badge' => __('Paid'), 'url' => route('owner.invoice.details', $i->id),
                ]);
            });

        Ticket::with(['unit', 'user'])
            ->where('owner_user_id', $ownerId)
            ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds))
            ->latest()->take(5)->get()
            ->each(function ($t) use ($feed) {
                $feed->push([
                    'kind' => 'ticket', 'at' => $t->created_at,
                    'title' => __('Maintenance request') . ' — ' . \Illuminate\Support\Str::limit($t->title, 28),
                    'sub' => trim(($t->unit->unit_name ?? '') . ($t->user ? ' · ' . $t->user->name : ''), ' ·'),
                    'badge' => in_array($t->status, [TICKET_STATUS_RESOLVED, TICKET_STATUS_CLOSE]) ? __('Done') : __('New'),
                    'url' => route('owner.ticket.details', $t->id),
                ]);
            });

        Tenant::with(['user', 'unit'])
            ->where('owner_user_id', $ownerId)
            ->when($scopeIds, fn ($q) => $q->whereIn('property_id', $scopeIds))
            ->where('status', TENANT_STATUS_ACTIVE)
            ->latest()->take(5)->get()
            ->each(function ($t) use ($feed) {
                $feed->push([
                    'kind' => 'tenant', 'at' => $t->created_at,
                    'title' => __('New tenant') . ($t->unit ? ' — ' . $t->unit->unit_name : ''),
                    'sub' => trim(optional($t->user)->first_name . ' ' . optional($t->user)->last_name),
                    'badge' => __('Added'), 'url' => route('owner.tenant.details', $t->id),
                ]);
            });

        return $feed->filter(fn ($e) => $e['at'])->sortByDesc('at')->take(5)->values()->all();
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
        return view('owner.notification')->with($data);
    }

    public function topSearch(Request $request)
    {
        $data['status'] = false;
        if ($request->keyword) {
            $ownerService  = new OwnerService;
            $searchContent = $ownerService->topSearch($request);
            $data['data']   = view('owner.top-search-append', $searchContent)->render();
            $data['status'] = $searchContent['status'];
        }
        return response()->json($data);
    }
}