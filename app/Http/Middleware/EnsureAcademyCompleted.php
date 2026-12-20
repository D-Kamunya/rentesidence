<?php

namespace App\Http\Middleware;

use App\Models\AcademyModule;
use App\Services\AcademyAccess;
use Closure;
use Illuminate\Http\Request;

/**
 * Holds affiliate pages until the training that opens them is done (see AcademyAccess).
 *
 *   academy.completed          certified only
 *   academy.completed:starter  the opening modules are enough (dashboard, own leads)
 */
class EnsureAcademyCompleted
{
    public function __construct(private AcademyAccess $access)
    {
    }

    public function handle(Request $request, Closure $next, string $level = 'certified')
    {
        $affiliate = auth()->user()->affiliate;

        // If no modules exist at all, let them through
        if (! $affiliate || $this->access->isCertified($affiliate) || AcademyModule::count() === 0) {
            return $next($request);
        }

        $started = $this->access->hasStarted($affiliate);
        if ($level === 'starter' && $started) {
            return $next($request);
        }

        $redirect = redirect()->route('affiliate.academy.index');

        // Someone who can already use the dashboard clicked a page that's still closed: say why.
        return $started
            ? $redirect->with('info', __('That page opens when you\'re certified. Finish the remaining modules below to get there.'))
            : $redirect;
    }
}
