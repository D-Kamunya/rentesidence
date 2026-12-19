<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Services\AffiliateTeamService;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Affiliates → Teams. READ-ONLY oversight of the team program: is it working (are the
 * partners leads bring on actually landing owners?), what does it cost us, and is anything
 * suspicious (payouts to a number tied to the same team)? No money logic lives here.
 */
class AffiliateTeamController extends Controller
{
    public function __construct(private AffiliateTeamService $team)
    {
    }

    public function index()
    {
        $month = (int) now()->format('n');
        $year  = (int) now()->format('Y');

        // Live leads only (an archived lead's row is hidden, so the count must match the rows). Program
        // cost below still sums every override ever paid, archived leads included: that money was paid.
        $leadIds    = Affiliate::whereIn('id', Affiliate::whereNotNull('recruited_by_affiliate_id')->select('recruited_by_affiliate_id'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $partnerIds = Affiliate::whereNotNull('recruited_by_affiliate_id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $producingPartners = collect($partnerIds)->filter(fn ($id) => $this->team->payingOwnerCount($id) > 0)->count();

        $teamSum = fn ($q) => (float) $q->where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)->sum('commission_amount');
        $teamThisMonth = $teamSum(AffiliateCommission::where('period_month', $month)->where('period_year', $year));
        $teamLifetime  = $teamSum(AffiliateCommission::query());
        $ownThisMonth  = (float) AffiliateCommission::ownSales()->where('period_month', $month)->where('period_year', $year)->sum('commission_amount');

        $flags = $this->flagsFor(array_merge($leadIds, $partnerIds));

        $summary = [
            'enabled'            => $this->team->enabled(),
            'rate'               => $this->team->rate(),
            'min'                => $this->team->minPayingOwners(),
            'leads'              => count($leadIds),
            'partners'           => count($partnerIds),
            'joined_this_month'  => Affiliate::whereNotNull('recruited_by_affiliate_id')->where('recruited_at', '>=', now()->startOfMonth())->count(),
            'producing_partners' => $producingPartners,
            'team_this_month'    => round($teamThisMonth, 2),
            'team_lifetime'      => round($teamLifetime, 2),
            // What the program costs relative to all affiliate commissions this month (≤ rate by design).
            'cost_share'         => $ownThisMonth > 0 ? round($teamThisMonth / $ownThisMonth * 100, 2) : null,
            'flags'              => array_sum(array_map('count', $flags)),
        ];

        $leads = Affiliate::with('user')->whereIn('id', $leadIds)->get()->map(function (Affiliate $lead) use ($flags, $month, $year) {
            $partners  = Affiliate::where('recruited_by_affiliate_id', $lead->id)->pluck('id')->all();
            $producing = collect($partners)->filter(fn ($id) => $this->team->payingOwnerCount($id) > 0)->count();
            $earned    = $this->team->teamEarnings($lead->id);
            $paying    = $this->team->payingOwnerCount($lead->id);

            return (object) [
                'id'          => $lead->id,
                'name'        => $lead->user->name ?? ('#' . $lead->id),
                'email'       => $lead->user->email ?? '',
                'paying'      => $paying,
                'unlocked'    => $paying >= $this->team->minPayingOwners(),
                'partners'    => count($partners),
                'producing'   => $producing,
                'this_month'  => $earned['this_month'],
                'lifetime'    => $earned['lifetime'],
                'flags'       => count($flags[$lead->id] ?? []) + collect($partners)->sum(fn ($id) => count($flags[$id] ?? [])),
            ];
        })->sortByDesc(fn ($l) => [$l->flags > 0 ? 1 : 0, $l->lifetime, $l->partners])->values();

        return view('admin.affiliates.teams.index', [
            'pageTitle' => __('Affiliate teams'),
            'summary'   => $summary,
            'leads'     => $leads,
        ]);
    }

    public function show(Affiliate $affiliate)
    {
        $lead = $affiliate->load('user');
        $partnerModels = Affiliate::with('user')->where('recruited_by_affiliate_id', $lead->id)->orderByDesc('recruited_at')->get();
        abort_if($partnerModels->isEmpty(), 404); // only team leads have a team page

        $flags = $this->flagsFor(array_merge([$lead->id], $partnerModels->pluck('id')->all()));

        $earnedFrom = AffiliateCommission::where('affiliate_id', $lead->id)
            ->where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)
            ->groupBy('recruit_affiliate_id')
            ->select('recruit_affiliate_id', DB::raw('SUM(commission_amount) as total'))
            ->pluck('total', 'recruit_affiliate_id');

        $partners = $partnerModels->map(fn (Affiliate $p) => (object) [
            'id'         => $p->id,
            'name'       => $p->user->name ?? ('#' . $p->id),
            'email'      => $p->user->email ?? '',
            'joined'     => $p->recruited_at ?? $p->created_at,
            'certified'  => ($p->academy_status ?? null) === 'completed',
            'paying'     => $this->team->payingOwnerCount($p->id),
            'own_sales'  => round((float) AffiliateCommission::where('affiliate_id', $p->id)->ownSales()->sum('commission_amount'), 2),
            'earned_lead'=> round((float) ($earnedFrom[$p->id] ?? 0), 2),
            'flags'      => $flags[$p->id] ?? [],
        ]);

        $paying = $this->team->payingOwnerCount($lead->id);

        return view('admin.affiliates.teams.show', [
            'pageTitle' => __('Team of :n', ['n' => $lead->user->name ?? ('#' . $lead->id)]),
            'lead'      => (object) [
                'id'        => $lead->id,
                'name'      => $lead->user->name ?? ('#' . $lead->id),
                'email'     => $lead->user->email ?? '',
                'paying'    => $paying,
                'unlocked'  => $paying >= $this->team->minPayingOwners(),
                'own_sales' => round((float) AffiliateCommission::where('affiliate_id', $lead->id)->ownSales()->sum('commission_amount'), 2),
                'earnings'  => $this->team->teamEarnings($lead->id),
                'flags'     => $flags[$lead->id] ?? [],
                'recruiter' => $lead->recruiter?->user?->name,
            ],
            'partners'  => $partners,
            'byLine'    => $this->team->teamEarningsByLine($lead->id),
            'min'       => $this->team->minPayingOwners(),
        ]);
    }

    /**
     * Pending / in-flight withdrawals of these affiliates whose payout number is tied to someone on
     * the same team. [affiliate_id => [reason, …]]
     */
    private function flagsFor(array $affiliateIds): array
    {
        if (empty($affiliateIds)) {
            return [];
        }
        $out = [];
        DB::table('affiliate_withdrawals')
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', [AFFILIATE_WITHDRAWAL_PENDING, AFFILIATE_WITHDRAWAL_PROCESSING])
            ->get(['affiliate_id', 'phone'])
            ->each(function ($wd) use (&$out) {
                $reason = $this->team->payoutMatch((int) $wd->affiliate_id, $wd->phone);
                if ($reason) {
                    $out[(int) $wd->affiliate_id][] = $reason;
                }
            });

        return $out;
    }
}
