<?php

namespace App\Support;

use App\Http\Middleware\CaptureAffiliateReferral;
use App\Models\Affiliate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Who referred this visitor? The ?referral=CODE from an affiliate's link is remembered by
 * CaptureAffiliateReferral (session + 60-day cookie). Both ways a landlord can come in, the contact form
 * and the website sign-up, credit the affiliate through this one place, so they can never disagree
 * (2026-12-25: the sign-up used to ignore it and the affiliate lost the owner).
 */
class AffiliateReferral
{
    /** The ACTIVE affiliate behind this request's referral code, or null. */
    public static function resolve(Request $request): ?Affiliate
    {
        $code = $request->input('referral')
            ?: $request->session()->get(CaptureAffiliateReferral::KEY)
            ?: $request->cookie(CaptureAffiliateReferral::KEY);

        if (! is_string($code) || ! preg_match('/^[A-Za-z0-9]{4,32}$/', $code) || ! Schema::hasTable('affiliates')) {
            return null;
        }

        return Affiliate::where('referral_code', $code)->where('status', ACTIVE)->first();
    }

    /** Tell the affiliate their link just brought someone in (never blocks the caller). */
    public static function notify(Affiliate $affiliate, string $title, string $body): void
    {
        try {
            if (! $affiliate->user_id) {
                return;
            }
            $sender = \App\Models\User::where('role', USER_ROLE_ADMIN)->min('id') ?: (int) $affiliate->user_id;
            addNotification($title, $body, route('affiliate.dashboard'), null, (int) $affiliate->user_id, (int) $sender);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Referring-affiliate notify failed: ' . $e->getMessage());
        }
    }
}
