<?php

namespace App\Http\Controllers;

use App\Services\AffiliateEngagementService;
use App\Services\OwnerSetupFollowupService;

/**
 * Where a nudge email's button lands. The step is worked out when it's clicked, so an old email never
 * sends someone to a step they've already finished; with nothing left to do it's just their dashboard.
 */
class NextStepController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();

        return redirect()->to(match ((int) $user->role) {
            USER_ROLE_OWNER     => OwnerSetupFollowupService::nextStep((int) $user->id)['url'] ?? route('owner.dashboard'),
            USER_ROLE_AFFILIATE => AffiliateEngagementService::nextStepUrl($user),
            default             => url('/'),
        });
    }
}
