<?php

namespace App\Http\Controllers\Affiliates;

use App\Http\Controllers\Controller;
use App\Services\AffiliateTeamService;

/**
 * "Your Team" — the affiliate team program page. Visible to EVERY affiliate (the explainer and the
 * calculator are the pull); the team link and the earning are gated on the affiliate having their
 * own paying owners (prove-it-first). The page states plainly that a team is one level.
 */
class TeamController extends Controller
{
    public function __construct(private AffiliateTeamService $team)
    {
    }

    public function index()
    {
        abort_unless($this->team->enabled(), 404);

        $affiliate = auth()->user()->affiliate;
        abort_unless($affiliate, 404);

        $paying   = $this->team->payingOwnerCount($affiliate->id);
        $min      = $this->team->minPayingOwners();
        $unlocked = $paying >= $min;

        return view('affiliate.team.index', [
            'pageTitle' => __('Your Team'),
            'rate'      => $this->team->rate(),
            'paying'    => $paying,
            'min'       => $min,
            'unlocked'  => $unlocked,
            'teamLink'  => $unlocked ? route('affiliate.apply', ['team' => $affiliate->referral_code]) : null,
            'recruits'  => $this->team->recruitsFor($affiliate->id),
            'earnings'  => $this->team->teamEarnings($affiliate->id),
            'byLine'    => $this->team->teamEarningsByLine($affiliate->id),
            'calcLines' => $this->team->calculatorLines(),
            'example'   => $this->team->workedExample(),
            'lead'      => $affiliate->recruiter?->user,
            'activeDays'=> $this->team->activeDays(),
        ]);
    }
}
