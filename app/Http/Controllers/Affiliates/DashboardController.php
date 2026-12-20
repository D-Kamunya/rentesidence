<?php

namespace App\Http\Controllers\Affiliates;
use App\Http\Controllers\Controller;
use App\Http\Requests\UserRequest;
use App\Services\AffiliateCommissionService;
use App\Services\AffiliateEngagementService;
use App\Models\User;
use App\Models\AcademyModule;
use App\Models\AffiliateCommission;
use App\Models\AffiliateCommissionPayment;
use App\Models\AffiliateWithdrawal;
use App\Models\Lead;
use App\Models\LeadSuggestion;
use App\Models\Owner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class DashboardController extends Controller
{

    protected $svc;

    public function __construct(AffiliateCommissionService $svc)
    {
        $this->svc = $svc;
    }

    /** Affiliate notifications page — marks all seen, then lists them. */
    public function notification()
    {
        \App\Models\Notification::where('user_id', auth()->id())->update(['is_seen' => ACTIVE]);

        return view('affiliate.notification', [
            'pageTitle'     => __('Notifications'),
            'notifications' => getNotification(auth()->id()),
        ]);
    }

    public function dashboard(Request $request)
    {
        $user = auth()->user();
        $affiliateId = $user->affiliate->id; // assume relation user->affiliate
        $leadsaffiliateId = auth()->id(); // affiliate system resolves the affiliate directly

        $month = $request->get('month', Carbon::now()->format('n'));
        $year = $request->get('year', Carbon::now()->format('Y'));

        $currentMonthPayment = AffiliateCommissionPayment::where('affiliate_id', $affiliateId)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->latest()
            ->first();
        // current month total (latest payment row)
        $currentMonthTotal = $this->svc->getLatestPeriodPayout($affiliateId, (int)$month, (int)$year);

        // lifetime earnings minus withdrawals
        $availableBalance = $this->svc->getAvailableBalance($affiliateId);

        // lifetime gross (sum latest per month, before withdrawals)
        // reuse service internals (slightly modified)
        $lifeTimeGross = $this->svc->getLifeTimeGrossCommissions($affiliateId);
        
        // Total withdrawals approved
        $totalWithdrawals = AffiliateWithdrawal::where('affiliate_id', $affiliateId)
            ->where('status', AFFILIATE_WITHDRAWAL_APPROVED)
            ->sum('amount');

        $totalReferrals = AffiliateCommission::where('affiliate_id', $affiliateId)
            ->distinct('owner_id')
            ->count('owner_id');

        $summary = [
            'current_monthly_earning' => $currentMonthTotal,
            'new_clients' => $currentMonthPayment?->total_new_clients ?? 0,
            'recurring_clients' => $currentMonthPayment?->total_recurring_clients ?? 0,
            'available_balance' => $availableBalance,
            'total_commissions' => $lifeTimeGross,
            'total_payouts' => $totalWithdrawals,
            'total_referrals' => $totalReferrals
            ];

        // "Your owners generated X this month" — every income line an affiliate earns from
        // their owners' ACTIVITY, not just the subscription. Surfacing the usage lines
        // (screening, agreements, gas tokens, financing) shows that even a free-tier owner
        // who never upgrades still earns the affiliate money — the antidote to dereliction.
        $activityEarnings = AffiliateCommission::where('affiliate_id', $affiliateId)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->select('source', \DB::raw('SUM(commission_amount) as total'))
            ->groupBy('source')
            ->pluck('total', 'source');

        // Gated to live verticals only (gas stays hidden until launch) — single source
        // of truth so wallet, dashboard and training never drift or advertise parked income.
        $sourceLabels = AffiliateCommissionService::surfacedStreams();
        $earningsBySource = [];
        foreach ($sourceLabels as $key => $label) {
            $earningsBySource[] = ['label' => $label, 'amount' => (float) ($activityEarnings[$key] ?? 0)];
        }
        $ownersGeneratedThisMonth = array_sum(array_column($earningsBySource, 'amount'));

         $commissionTrends = AffiliateCommissionPayment::select(
                'period_month',
                'period_year',
                'total_commission_payout'
            )
            ->where('affiliate_id', $affiliateId)
            ->orderBy('period_year', 'asc')
            ->orderBy('period_month', 'asc')
            ->get()
            ->groupBy(fn ($row) => Carbon::createFromDate($row->period_year, $row->period_month)->format('M'))
            ->map(fn ($rows, $month) => [
                'month' => $month,
                'amount' => $rows->last()->total_commission_payout
            ])
            ->take(6)
            ->values()
            ->toArray();

        // Latest 10 commissions for current month
        $recentCommissions = AffiliateCommission::with(['owner.user', 'plan', 'recruit.user'])
            ->where('affiliate_id', $affiliateId)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->latest()
            ->take(10)
            ->get()
            ->map(function ($commission) {
                // Team override rows have no owner — name the partner it came from instead.
                if ($commission->source === AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE) {
                    return [
                        'date'              => $commission->created_at->format('Y-m-d'),
                        'owner'             => __('Team · :n', ['n' => optional(optional($commission->recruit)->user)->first_name ?? __('partner')]),
                        'package'           => __('Team share'),
                        'type'              => 'team',
                        'amount'            => 0,
                        'rate'              => $commission->commission_rate,
                        'commission_amount' => $commission->commission_amount,
                    ];
                }
                return [
                    'date' => $commission->created_at->format('Y-m-d'),
                    // Owner has no 'name' of its own — it lives on the related user. This was
                    // reading $commission->owner->name (undefined → always "N/A") before.
                    'owner' => $commission->owner?->user?->name ?? 'N/A',
                    'package' => $commission->plan?->name ?? 'N/A',
                    'type' => $commission->type,
                    'amount' => $commission->subscription_amount,
                    'rate' => $commission->commission_rate,           // 👈 Add this
                    'commission_amount' => $commission->commission_amount, // 👈 Add this
                ];
            })
            ->toArray();
            // Academy Certification Status
            $totalModules = AcademyModule::where('is_active', true)->count();
            
            $completedModules = $user->affiliate->academyProgress()
                ->whereNotNull('completed_at')
                ->count();
            
            // Certification follows the STICKY academy_status flag, not a live module count — so a
            // graduate stays "certified" even after we add new modules. New content then shows as an
            // optional "new modules available" nudge (recommended, never a decertification).
            $isCertified = ($user->affiliate->academy_status === 'completed');
            $newModules  = $isCertified && $completedModules < $totalModules;
            $leadsFull   = app(\App\Services\AcademyAccess::class)->leadsLeft($user->affiliate) === 0; // certify to add more
            // Leads and Suggestions display
            $totalLeads = Lead::where('affiliate_id', $leadsaffiliateId)->count();
            $leadIds = Lead::where('affiliate_id', $leadsaffiliateId)->pluck('id');
            $suggestionCounts = LeadSuggestion::where('status', 'pending')
                ->whereIn('lead_id', $leadIds)
                ->select(
                    'lead_id',
                    \DB::raw('COUNT(*) as total'),
                    \DB::raw('SUM(CASE WHEN priority = "high" THEN 1 ELSE 0 END) as urgent_count')
                )
                ->groupBy('lead_id')
                ->get()
                ->keyBy('lead_id');
            $pendingWithdrawalsCount = AffiliateWithdrawal::where('affiliate_id', $affiliateId)
                ->where('status', AFFILIATE_WITHDRAWAL_PENDING)
                ->count();
    
            $totalSuggestions = $suggestionCounts->sum('total');
            $urgentSuggestions = $suggestionCounts->sum('urgent_count');
            $leadsWithSuggestions = $suggestionCounts->count();

        // ── Dashboard refresh (2026-12-18): stage-aware journey + 4-KPI money picture ──

        // Journey stage — the SAME single source of truth the engagement email cadence uses, so
        // the dashboard and the nudge emails never disagree ([[affiliate-dashboard-refresh-scope]]).
        $affiliateRow = $user->affiliate;
        $journeyStage = AffiliateEngagementService::currentStage($affiliateRow);

        // Referral link — identical construction to MarketingToolController, so "copy my link"
        // on the dashboard is always the same link the Marketing Tools page shows.
        $referralCode = $affiliateRow->referral_code ?? null;
        $referralUrl  = $referralCode ? route('frontend', ['referral' => $referralCode]) . '#contact-us' : null;

        // Pipeline — leads by their one canonical lifecycle state (Lead::displayState()).
        $allLeads = Lead::where('affiliate_id', $leadsaffiliateId)->get(['id', 'status', 'ownership_expires_at', 'created_at']);
        $wonLeadsCount = $allLeads->filter(fn ($l) => $l->displayState() === 'won')->count();
        $livePipelineCount = $allLeads->filter(fn ($l) => ! in_array($l->displayState(), ['won', 'rejected', 'lost', 'expired'], true))->count();

        // Network — owners referred, and how many are still active (same 30-day definition
        // ReferralsController already uses, so the two pages never disagree).
        $activeOwnersCount = Owner::where('affiliate_id', $affiliateId)
            ->whereHas('commissions', fn ($q) => $q->where('affiliate_id', $affiliateId)->where('created_at', '>=', now()->subDays(30)))
            ->count();

        // Runway — per [[affiliate-commission-model]], subscription commission runs for a bounded
        // window from the owner's FIRST subscription commission. Surface the owners whose window
        // closes soonest, so the affiliate can see who's about to need re-engaging.
        $recurringMonths = (int) (getOption('RECURRING_COMMISSION_MONTHS') ?: 12);
        $runway = AffiliateCommission::where('affiliate_id', $affiliateId)
            ->where('source', AFFILIATE_COMMISSION_SOURCE_SUBSCRIPTION)
            ->select('owner_id', \DB::raw('MIN(created_at) as first_at'))
            ->groupBy('owner_id')
            ->get()
            ->map(fn ($r) => ['owner_id' => $r->owner_id, 'ends_at' => Carbon::parse($r->first_at)->addMonths($recurringMonths)])
            ->filter(fn ($r) => $r['ends_at']->isFuture())
            ->sortBy('ends_at')
            ->take(3)
            ->values();
        if ($runway->isNotEmpty()) {
            $runwayOwners = Owner::with('user')->whereIn('id', $runway->pluck('owner_id'))->get()->keyBy('id');
            $runway = $runway->map(function ($r) use ($runwayOwners) {
                $r['name'] = optional(optional($runwayOwners->get($r['owner_id']))->user)->name ?? __('an owner');
                return $r;
            });
        }

        // Sparklines — trailing 6 months, oldest first (matches $commissionTrends' own order).
        $monthsBack = collect(range(5, 0))->map(fn ($i) => now()->subMonths($i));
        $earningsSpark = array_column($commissionTrends, 'amount');
        // Pad to 6 points if the payout history is shorter, so every KPI's spark is the same width.
        $earningsSpark = array_pad(array_slice($earningsSpark, -6), -6, 0);
        $pipelineSpark = $monthsBack->map(fn ($m) => Lead::where('affiliate_id', $leadsaffiliateId)
            ->whereYear('created_at', $m->year)->whereMonth('created_at', $m->month)->count())->toArray();
        $withdrawSpark = $monthsBack->map(fn ($m) => (float) AffiliateWithdrawal::where('affiliate_id', $affiliateId)
            ->where('status', AFFILIATE_WITHDRAWAL_APPROVED)
            ->whereYear('created_at', $m->year)->whereMonth('created_at', $m->month)->sum('amount'))->toArray();
        // Owners only — team override rows carry no owner (whereNotNull keeps a NULL from counting as one).
        $networkSpark = $monthsBack->map(fn ($m) => AffiliateCommission::where('affiliate_id', $affiliateId)
            ->whereNotNull('owner_id')
            ->select('owner_id')->distinct()
            ->whereYear('created_at', $m->year)->whereMonth('created_at', $m->month)->count())->toArray();

        // Leaderboard rank — only ever shown top-10 (never a discouraging low rank), per the
        // confirmed decision in [[affiliate-dashboard-refresh-scope]]. Ranks OWN sales only — team
        // income never enters a leaderboard (same rule as LeaderboardController).
        $myTotalEarned = AffiliateCommission::where('affiliate_id', $affiliateId)->ownSales()->sum('commission_amount');
        $leaderboardRank = $myTotalEarned > 0
            ? 1 + AffiliateCommission::ownSales()
                // Live affiliates only, matching the Leaderboard page (archived affiliates drop out of both).
                ->whereIn('affiliate_id', \App\Models\Affiliate::select('id'))
                ->select('affiliate_id')->groupBy('affiliate_id')
                ->havingRaw('SUM(commission_amount) > ?', [$myTotalEarned])->get()->count()
            : null;
        $showRank = $leaderboardRank !== null && $leaderboardRank <= 10;

        // Team program band — shown only while the program is switched on.
        $team = app(\App\Services\AffiliateTeamService::class);
        $teamCard = null;
        if ($team->enabled()) {
            $paying = $team->payingOwnerCount($affiliateId);
            $teamCard = [
                'unlocked'   => $paying >= $team->minPayingOwners(),
                'paying'     => $paying,
                'min'        => $team->minPayingOwners(),
                'rate'       => rtrim(rtrim(number_format($team->rate(), 2), '0'), '.'),
                'recruits'   => \App\Models\Affiliate::where('recruited_by_affiliate_id', $affiliateId)->count(),
                'this_month' => $team->teamEarnings($affiliateId)['this_month'],
            ];
        }

        // Pass the data to the view
        return view('affiliate.dashboard', compact(
            'summary', 'totalLeads', 'newModules', 'leadsFull', 'commissionTrends', 'recentCommissions', 'isCertified',
            'suggestionCounts', 'pendingWithdrawalsCount', 'totalSuggestions', 'urgentSuggestions', 'leadsWithSuggestions',
            'earningsBySource', 'ownersGeneratedThisMonth', 'journeyStage', 'referralUrl', 'wonLeadsCount',
            'livePipelineCount', 'activeOwnersCount', 'runway', 'earningsSpark', 'pipelineSpark', 'withdrawSpark',
            'networkSpark', 'leaderboardRank', 'showRank', 'teamCard'
        ));
    }
}
