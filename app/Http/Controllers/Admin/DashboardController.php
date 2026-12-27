<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\OwnerCreditTransaction;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\SubscriptionOrder;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Models\AffiliateWithdrawal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    public function dashboard()
    {
        $data['pageTitle'] = __('Dashboard');
        $data['totalOwner'] = User::where('role', USER_ROLE_OWNER)->count();
        $data['totalProperty'] = Property::count();
        $data['totalUnit'] = PropertyUnit::count();
        // Active TENANCIES only — Tenant::count() also counts moved-out (CLOSE) and the new
        // self-registered ownerless "Helper" rows (no unit), which inflated the figure ABOVE
        // total units. "Total tenants" should mean people currently occupying a unit.
        $data['totalTenant'] = Tenant::where('status', TENANT_STATUS_ACTIVE)->count();
        // Free "Tenant Helper" accounts — self-registered tenants with no landlord (owner_user_id null).
        $data['freeTenant'] = User::where('role', USER_ROLE_TENANT)->whereNull('owner_user_id')->count();
        // Standalone tenants — ownerless-with-lineage: a CLOSE tenancy that DID have a landlord
        // (moved-out / released from an owner). They use the same standalone experience as a Helper
        // but kept owner_user_id, so they're not in the "Helper" (self-registered) count above.
        $data['standaloneTenant'] = Tenant::where('status', TENANT_STATUS_CLOSE)->whereNotNull('owner_user_id')->count();
        // The rest of the user base, for uptake tracking across every account type.
        // Live affiliate records only — archived affiliates keep their login row but are not counted
        // (matches the Affiliates page coverage total).
        $data['totalAffiliate']      = User::where('role', USER_ROLE_AFFILIATE)->whereHas('affiliate')->count();
        $data['totalMaintainer']     = User::where('role', USER_ROLE_MAINTAINER)->count();
        $data['totalFinancePartner'] = User::where('role', USER_ROLE_FINANCE_PARTNER)->count();

        // ── Pipeline-at-a-glance cards: affiliates → owners → leads ────────────────────────────────
        // 1) Total leads in the system.
        $data['pipelineLeads'] = \App\Models\Lead::count();
        // 2) Affiliate academy progress — certified vs still in training (not completed).
        $data['academyCertified']  = \App\Models\Affiliate::where('academy_status', 'completed')->count();
        $data['academyInTraining'] = \App\Models\Affiliate::where('academy_status', '!=', 'completed')->count();
        // 3) Owners who have FULLY set up to collect rent — a property, a tenant, AND a way to get paid
        //    (an active M-Pesa Till/Paybill). Single aggregate query (EXISTS), so it stays cheap.
        $data['ownersFullySetup'] = User::where('role', USER_ROLE_OWNER)
            ->whereExists(fn ($q) => $q->from('properties')->whereColumn('properties.owner_user_id', 'users.id')->whereNull('properties.deleted_at'))
            ->whereExists(fn ($q) => $q->from('tenants')->whereColumn('tenants.owner_user_id', 'users.id')->whereNull('tenants.deleted_at'))
            ->whereExists(fn ($q) => $q->from('mpesa_accounts')->whereColumn('mpesa_accounts.owner_user_id', 'users.id')->where('mpesa_accounts.status', ACTIVE)->whereNull('mpesa_accounts.deleted_at'))
            ->count();

        // Owners by their CURRENT active plan (latest active owner_package per owner) — plan-mix uptake.
        // Restrict to REAL owners (a non-deleted owners row) so stale/old owner_packages for accounts
        // that no longer exist as owners don't inflate the chart (it was showing 42 "Trial pack" vs
        // 3 actual owners — those were orphaned packages).
        $data['ownersByPackage'] = \App\Models\OwnerPackage::query()
            ->whereIn('owner_packages.id', function ($q) {
                $q->selectRaw('MAX(id)')->from('owner_packages')->where('status', ACTIVE)->groupBy('user_id');
            })
            ->join('packages', 'owner_packages.package_id', '=', 'packages.id')
            ->join('owners', 'owner_packages.user_id', '=', 'owners.user_id')
            ->whereNull('owners.deleted_at')
            ->selectRaw('packages.name as name, COUNT(*) as c')
            ->groupBy('packages.name')
            ->orderByDesc('c')
            ->get();

        // Account growth over time — marketing-response signal.
        $data['signups'] = $this->signupGrowth();

        $data['affiliatePendingCount'] = AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PENDING)->count();
        $data['affiliatePendingAmount'] = AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PENDING)->sum('amount');

        $data['earnings'] = $this->platformEarnings();
        $data['earningsTrend'] = $this->earningsTrend();

        // Payouts waiting on the admin: owners' wallet withdrawals + affiliates' commission withdrawals.
        $data['ownerPendingCount']  = WithdrawalRequest::where('status', 'pending')->count();
        $data['ownerPendingAmount'] = (float) WithdrawalRequest::where('status', 'pending')->sum('amount');

        $data['attention'] = $this->attentionItems();
        $data['activity']  = $this->recentActivity();

        return view('admin.dashboard')->with($data);
    }

    /**
     * What's waiting on the admin, from the SAME counts as the sidebar badges (NavBadgeService::forAdmin), so the
     * dashboard and the menu never disagree. Only non-zero items, most money-critical first.
     */
    private function attentionItems(): array
    {
        $b = app(\App\Services\NavBadgeService::class)->forAdmin();
        $items = [
            ['key' => 'owner_withdrawals',      'icon' => 'ri-bank-card-line',     'tone' => 'warn', 'route' => 'admin.wallet.commissions',
             'label' => __('owner withdrawal(s) waiting to be paid')],
            ['key' => 'affiliate_withdrawals',  'icon' => 'ri-hand-coin-line',     'tone' => 'warn', 'route' => 'admin.affiliate.withdrawals',
             'label' => __('affiliate withdrawal(s) waiting')],
            ['key' => 'marketplace_refunds',    'icon' => 'ri-refund-2-line',      'tone' => 'warn', 'route' => 'admin.marketplace.refunds',
             'label' => __('marketplace refund(s) to approve')],
            ['key' => 'referral_payouts',       'icon' => 'ri-gift-line',          'tone' => 'warn', 'route' => 'admin.referral-payouts.index',
             'label' => __('referral item(s) to handle')],
            ['key' => 'incidents',              'icon' => 'ri-error-warning-line',         'tone' => 'bad',  'route' => 'admin.incidents.index',
             'label' => __('open system incident(s)')],
            ['key' => 'owner_check',            'icon' => 'ri-shield-star-line',  'tone' => 'info', 'route' => 'admin.owner.index',
             'label' => __('new owner(s) to check before going public')],
            ['key' => 'support',                'icon' => 'ri-customer-service-2-line', 'tone' => 'info', 'route' => 'admin.support.index',
             'label' => __('support ticket(s) awaiting a reply')],
            ['key' => 'affiliate_applications', 'icon' => 'ri-user-star-line',     'tone' => 'info', 'route' => 'admin.affiliates.applications.index',
             'label' => __('affiliate application(s) to review')],
            ['key' => 'blocked_affiliates',     'icon' => 'ri-lock-line',          'tone' => 'info', 'route' => 'admin.affiliates.performance',
             'label' => __('affiliate(s) blocked on the academy')],
            ['key' => 'enquiries',              'icon' => 'ri-mail-unread-line',   'tone' => 'info', 'route' => 'admin.message.index',
             'label' => __('unread enquiry(ies)')],
        ];
        $out = [];
        foreach ($items as $it) {
            $n = (int) ($b[$it['key']] ?? 0);
            if ($n > 0 && \Illuminate\Support\Facades\Route::has($it['route'])) {
                $out[] = $it + ['count' => $n, 'url' => route($it['route'])];
            }
        }

        return $out;
    }

    /**
     * The platform's latest moments: accounts joining, plans paid, withdrawals asked for. Newest first, 6 shown.
     * Kinds reuse the shared dashboard kit's icon styles (tenant = a person, paid = money, ticket = needs action).
     */
    private function recentActivity(): array
    {
        $roleLabel = [USER_ROLE_OWNER => __('owner'), USER_ROLE_TENANT => __('tenant'), USER_ROLE_AFFILIATE => __('affiliate'),
            USER_ROLE_MAINTAINER => __('caretaker'), USER_ROLE_FINANCE_PARTNER => __('finance partner')];
        $events = [];

        foreach (User::where('role', '!=', USER_ROLE_ADMIN)->latest('id')->limit(6)->get(['id', 'first_name', 'last_name', 'role', 'created_at']) as $u) {
            $events[] = [
                'kind' => 'tenant', 'icon' => 'ri-user-add-line', 'badge' => __('Joined'),
                'title' => __('New :role', ['role' => $roleLabel[(int) $u->role] ?? __('account')]),
                'sub' => trim($u->first_name . ' ' . $u->last_name),
                'at' => $u->created_at,
                'url' => match ((int) $u->role) {
                    USER_ROLE_OWNER => route('admin.owner.index'),
                    USER_ROLE_AFFILIATE => route('admin.affiliates.index'),
                    default => null,
                },
            ];
        }

        $paid = SubscriptionOrder::query()
            ->leftJoin('packages', 'subscription_orders.package_id', '=', 'packages.id')
            ->leftJoin('users', 'subscription_orders.user_id', '=', 'users.id')
            ->where('subscription_orders.payment_status', ORDER_PAYMENT_STATUS_PAID)
            ->latest('subscription_orders.id')->limit(6)
            ->get(['subscription_orders.total', 'subscription_orders.created_at', 'packages.name as packageName', 'users.first_name', 'users.last_name']);
        foreach ($paid as $o) {
            $events[] = [
                'kind' => 'paid', 'icon' => 'ri-vip-crown-2-line', 'badge' => __('Paid'),
                'title' => __(':plan plan paid', ['plan' => $o->packageName ?: __('A')]),
                'sub' => trim(currencyPrice($o->total) . ' · ' . trim($o->first_name . ' ' . $o->last_name), ' ·'),
                'at' => $o->created_at,
                'url' => route('admin.subscriptions.orders'),
            ];
        }

        foreach (WithdrawalRequest::where('status', 'pending')->latest('id')->limit(4)->get(['amount', 'created_at']) as $w) {
            $events[] = [
                'kind' => 'ticket', 'icon' => 'ri-bank-card-line', 'badge' => __('Waiting'),
                'title' => __('Owner withdrawal requested'),
                'sub' => currencyPrice($w->amount),
                'at' => $w->created_at,
                'url' => route('admin.wallet.commissions'),
            ];
        }

        usort($events, fn ($a, $b) => strtotime((string) $b['at']) <=> strtotime((string) $a['at']));

        return array_slice($events, 0, 6);
    }

    /** Platform earnings for each of the last six months (same streams and rules as platformEarnings). */
    private function earningsTrend(): array
    {
        $trend = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = now()->subMonthsNoOverflow($i)->startOfMonth();
            $trend[] = ['label' => $start->format('M'), 'total' => $this->earningsBetween($start, (clone $start)->endOfMonth())];
        }

        return $trend;
    }

    /** Every stream's earnings between two moments; missing tables count as zero (never errors). */
    public function earningsBetween(\Carbon\Carbon $from, \Carbon\Carbon $to): float
    {
        $sum = (float) SubscriptionOrder::where('payment_status', ORDER_PAYMENT_STATUS_PAID)->whereBetween('created_at', [$from, $to])->sum('total');
        if (Schema::hasTable('wallet_transactions')) {
            $sum += (float) WalletTransaction::marketplace()->whereBetween('created_at', [$from, $to])->sum('commission_amount');
            $sum += (float) WalletTransaction::where('transaction_source', 'token')->whereBetween('created_at', [$from, $to])->sum('commission_amount');
        }
        if (Schema::hasTable('centresidence_owner_infrastructure_invoices')
            && Schema::hasColumn('centresidence_owner_infrastructure_invoices', 'paid_total')) {
            $sum += (float) DB::table('centresidence_owner_infrastructure_invoices')->whereBetween('paid_at', [$from, $to])->sum('paid_total');
        }
        if (Schema::hasTable('partner_remittance_batches') && Schema::hasColumn('partner_remittance_batches', 'origination_fee')) {
            $b = DB::table('partner_remittance_batches')->whereBetween('created_at', [$from, $to]);
            $sum += (float) (clone $b)->sum('origination_fee') + (float) (clone $b)->sum('servicing_fee');
        }
        if (Schema::hasTable('owner_credit_transactions')) {
            foreach (array_keys((array) config('credits.buckets', [])) as $key) {
                $sum += (float) OwnerCreditTransaction::bucket($key)->where('type', 'purchase')->where('status', 'success')
                    ->whereBetween('created_at', [$from, $to])->sum('amount_paid');
            }
        }

        return $sum;
    }

    /**
     * New-account growth: this month vs last (a delta), a per-role split for the current month, and a
     * six-month trend — so uptake and marketing response are readable at a glance. Admins are excluded
     * (staff, not adoption). Uses created_at; degrades to zeros on an empty table, never errors.
     */
    private function signupGrowth(): array
    {
        $roles = [
            USER_ROLE_OWNER          => __('Owners'),
            USER_ROLE_TENANT         => __('Tenants'),
            USER_ROLE_AFFILIATE      => __('Affiliates'),
            USER_ROLE_MAINTAINER     => __('Caretakers'),
            USER_ROLE_FINANCE_PARTNER => __('Finance partners'),
        ];
        $monthStart     = now()->startOfMonth();
        $lastMonthStart = now()->subMonthNoOverflow()->startOfMonth();

        $notAdmin = fn ($q) => $q->where('role', '!=', USER_ROLE_ADMIN);

        $thisMonth = User::where($notAdmin)->where('created_at', '>=', $monthStart)->count();
        $lastMonth = User::where($notAdmin)->whereBetween('created_at', [$lastMonthStart, $monthStart])->count();

        $byRole = [];
        foreach ($roles as $role => $label) {
            $byRole[] = [
                'label' => $label,
                'count' => User::where('role', $role)->where('created_at', '>=', $monthStart)->count(),
            ];
        }

        $trend = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = now()->subMonthsNoOverflow($i)->startOfMonth();
            $end   = (clone $start)->endOfMonth();
            $trend[] = [
                'label' => $start->format('M'),
                'count' => User::where($notAdmin)->whereBetween('created_at', [$start, $end])->count(),
            ];
        }

        return [
            'this_month' => $thisMonth,
            'last_month' => $lastMonth,
            'by_role'    => $byRole,
            'trend'      => $trend,
        ];
    }

    /**
     * Platform earnings across every revenue stream we run — subscriptions, marketplace commission,
     * the tokenized infrastructure (Centresidence) commission + infrastructure invoices, financing
     * (origination + servicing fees netted from remittances), and the prepaid credit "token" buckets
     * (SMS / agreement / screening). Each figure is an actual table
     * sum; streams never overlap (marketplace, token and rent are distinct `transaction_source`s, and
     * the credit buckets live in a separate ledger). Missing tables degrade to zero, never error.
     */
    private function platformEarnings(): array
    {
        $monthStart = now()->startOfMonth();
        $streams = [];

        // ── Subscriptions (owner plan revenue) ───────────────────────────────
        $subsBase  = SubscriptionOrder::where('payment_status', ORDER_PAYMENT_STATUS_PAID);
        $streams['subscriptions'] = [
            'label' => __('Subscriptions'),
            'note'  => __('Owner plan payments'),
            'icon'  => 'ri-vip-crown-2-line',
            'accent' => 'blue',
            'all'   => (float) (clone $subsBase)->sum('total'),
            'month' => (float) (clone $subsBase)->where('created_at', '>=', $monthStart)->sum('total'),
        ];

        // ── Marketplace (our commission on sales; GMV shown as context) ───────
        $mpCommissionAll = $mpCommissionMonth = $mpGmv = 0.0;
        $tokenCommissionAll = $tokenCommissionMonth = 0.0;
        if (Schema::hasTable('wallet_transactions')) {
            $mpCommissionAll   = (float) WalletTransaction::marketplace()->sum('commission_amount');
            $mpCommissionMonth = (float) WalletTransaction::marketplace()->where('created_at', '>=', $monthStart)->sum('commission_amount');
            $mpGmv             = (float) WalletTransaction::marketplace()->sum('gross_amount');

            $tokenCommissionAll   = (float) WalletTransaction::where('transaction_source', 'token')->sum('commission_amount');
            $tokenCommissionMonth = (float) WalletTransaction::where('transaction_source', 'token')->where('created_at', '>=', $monthStart)->sum('commission_amount');
        }
        $streams['marketplace'] = [
            'label'  => __('Marketplace'),
            // currencyPrice(0) prints a bare "0" (it treats 0 as empty), so a zero GMV is formatted here.
            'note'   => __('Commission on :gmv in sales', ['gmv' => $mpGmv != 0 ? currencyPrice($mpGmv)
                : (getCurrencyPlacement() == 'after' ? '0.00 ' . getCurrencySymbol() : getCurrencySymbol() . '0.00')]),
            'icon'   => 'ri-store-2-line',
            'accent' => 'green',
            'all'    => $mpCommissionAll,
            'month'  => $mpCommissionMonth,
        ];

        // ── Tokenized infrastructure (Centresidence): token commission + infra invoices ──
        $infraAll = $infraMonth = 0.0;
        if (Schema::hasTable('centresidence_owner_infrastructure_invoices')
            && Schema::hasColumn('centresidence_owner_infrastructure_invoices', 'paid_total')) {
            $infraAll   = (float) DB::table('centresidence_owner_infrastructure_invoices')->sum('paid_total');
            $infraMonth = (float) DB::table('centresidence_owner_infrastructure_invoices')
                ->where('paid_at', '>=', $monthStart)->sum('paid_total');
        }
        $streams['infrastructure'] = [
            'label'  => __('Infrastructure & tokens'),
            'note'   => __('Gas token commission + infrastructure billing'),
            'icon'   => 'ri-flashlight-line',
            'accent' => 'amber',
            'all'    => $tokenCommissionAll + $infraAll,
            'month'  => $tokenCommissionMonth + $infraMonth,
        ];

        // ── Financing (our origination + servicing fees, netted from remittances) ──
        // Both realised fees are stored per remittance batch (with a timestamp), so all-time
        // and this-month attribute cleanly. Origination on the batch equals the sum of what
        // was collected into finance_facilities.origination_fee_collected.
        $finAll = $finMonth = 0.0;
        if (Schema::hasTable('partner_remittance_batches')
            && Schema::hasColumn('partner_remittance_batches', 'origination_fee')) {
            $finBase  = DB::table('partner_remittance_batches');
            $finAll   = (float) (clone $finBase)->sum('origination_fee')
                      + (float) (clone $finBase)->sum('servicing_fee');
            $finMonth = (float) (clone $finBase)->where('created_at', '>=', $monthStart)->sum('origination_fee')
                      + (float) (clone $finBase)->where('created_at', '>=', $monthStart)->sum('servicing_fee');
        }
        $streams['financing'] = [
            'label'  => __('Financing'),
            'note'   => __('Origination + servicing fees on facilities'),
            'icon'   => 'ri-bank-line',
            'accent' => 'teal',
            'all'    => $finAll,
            'month'  => $finMonth,
        ];

        // ── Prepaid credit "token" buckets (SMS / agreement / screening) ──────
        $bucketRows = [];
        $bucketsAll = $bucketsMonth = 0.0;
        if (Schema::hasTable('owner_credit_transactions')) {
            foreach ((array) config('credits.buckets', []) as $key => $cfg) {
                $base  = OwnerCreditTransaction::bucket($key)->where('type', 'purchase')->where('status', 'success');
                $all   = (float) (clone $base)->sum('amount_paid');
                $month = (float) (clone $base)->where('created_at', '>=', $monthStart)->sum('amount_paid');
                $bucketRows[] = [
                    'label' => $cfg['label'] ?? ucfirst($key),
                    'all'   => $all,
                    'month' => $month,
                ];
                $bucketsAll   += $all;
                $bucketsMonth += $month;
            }
        }
        $streams['credits'] = [
            'label'   => __('Prepaid credits'),
            'note'    => __('SMS, agreement & screening tokens'),
            'icon'    => 'ri-coin-line',
            'accent'  => 'violet',
            'all'     => $bucketsAll,
            'month'   => $bucketsMonth,
            'buckets' => $bucketRows,
        ];

        $totalAll   = array_sum(array_column($streams, 'all'));
        $totalMonth = array_sum(array_column($streams, 'month'));

        return [
            'streams'     => $streams,
            'total_all'   => $totalAll,
            'total_month' => $totalMonth,
        ];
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
        return view('admin.notification')->with($data);
    }
}
