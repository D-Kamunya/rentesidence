<?php

namespace App\Http\Middleware;

use App\Services\OwnerStandingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * PAUSED owners (plan lapsed, over the Free cap, grace over): every write is blocked EXCEPT the
 * allow-list below. An allow-list, not a block-list, so anything built later halts by default
 * instead of quietly running for a paused account.
 *
 * Kept running (decided 2026-12-05): tickets, notices and maintenance (never locked); everything that
 * lets already-issued invoices be paid and confirmed; withdrawals and deposit refunds (never trap
 * money); utility devices (tenants' power and water); in-flight marketplace orders (complete/refund);
 * paying us (infra bill, financing repayments, credit top-ups); the gateway settings tenants pay
 * through; and renewing / switching plan (those routes sit outside this middleware).
 *
 * Reads (GET/HEAD/OPTIONS) always pass — a paused owner can see everything.
 */
class EnforceOwnerStanding
{
    /** Route names (exact, or prefix when ending in '.') that stay open while paused. */
    public const ALLOWED = [
        'owner.terms.', 'owner.advisor.dismiss',
        // money out / money owed to us
        'owner.wallet.withdraw', 'owner.infra-bill.pay',
        'owner.financing.accelerate', 'owner.financing.settle-early',
        'owner.sms.credits.checkout', 'owner.sms.credits.verify',
        'owner.screening.credits.checkout', 'owner.screening.credits.verify',
        'owner.agreement.credits.',
        // already-issued invoices stay payable (approve a cash/bank/code payment)
        'owner.invoice.payment.status', 'owner.setting.gateway.',
        // never locked
        'owner.ticket.', 'owner.noticeboard.', 'owner.maintenance-request.',
        // tenants' utilities
        'owner.devices.',
        // a tenant leaving: close, final bill, deposit refund
        'owner.tenant.close.history.store', 'owner.tenant.vacation-notice.acknowledge',
        'owner.tenant.final-invoice.store', 'owner.tenant.deposit-settlement.',
        // in-flight marketplace orders finish or refund
        'owner.productOrder.markComplete', 'owner.productOrder.cancel', 'owner.productOrder.confirmRefund',
        // remind a tenant about an invoice already issued (helps money already owed come in)
        'owner.invoice.send.notification',
        // past tax reports: marking one filed/unfiled is compliance record-keeping, not new activity
        'owner.tax.mri.filed', 'owner.tax.mri.unfiled',
        // taking things AWAY is never new activity — and removing units is one way back under the
        // Free cap (Free terms reopen the account straight away)
        'owner.property.destroy', 'owner.property.unit.delete', 'owner.unit.image.delete',
        'owner.tenant.delete', 'owner.tenant.draft.discard', 'owner.tenant.applications.destroy',
        'owner.products.destroy',
        // keeping the public page honest: hide a unit that was filled offline (can't add the tenant while paused)
        'owner.vacancy.unit-listing', 'owner.vacancy.page.update',
        // the public page stays live while paused, so the owner may keep enriching it: photos (building
        // + units, room tags, captions) and nearby places. More applications → more reason to renew.
        'owner.property.unit-image.store', 'owner.property.unit-image.category', 'owner.property.unit-image.caption',
        'owner.property.thumbnailImage.update', 'owner.information.store',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();

        if ($user
            && (int) ($user->role ?? 0) === (int) USER_ROLE_OWNER
            && ! $request->isMethodSafe()
            && ! self::allowed($request->route()?->getName())
            && app(OwnerStandingService::class)->isPaused((int) $user->id)
        ) {
            $message = __('Your account is paused because your plan wasn\'t renewed. Renew or switch plan to carry on — everything you have is safe and viewable, and tenants can still pay existing invoices.');

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => false, 'success' => false, 'message' => $message, 'error' => $message,
                    'renew_url' => route('owner.subscription.index'),
                ], 423); // Locked
            }

            return redirect()->back()->with('error', $message);
        }

        return $next($request);
    }

    public static function allowed(?string $routeName): bool
    {
        if ($routeName === null) {
            return false; // unnamed owner writes halt too
        }
        foreach (self::ALLOWED as $rule) {
            if (Str::endsWith($rule, '.') ? Str::startsWith($routeName, $rule) : $routeName === $rule) {
                return true;
            }
        }
        return false;
    }
}
