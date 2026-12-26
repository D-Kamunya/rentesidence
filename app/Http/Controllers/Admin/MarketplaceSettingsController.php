<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Admin settings for the marketplace escrow/settlement timing. Both values back the
 * escrow model: platform holds a paid order's proceeds and only releases the owner's
 * net once it's safe to. They read via getOption with sane defaults (2 / 7), so the
 * marketplace works before anything is set here (config-not-code).
 *
 *  - marketplace_return_window_days: after an order is marked DELIVERED, how long the
 *    buyer can still cancel/return AND how long we hold before releasing to the owner.
 *    Same value by design — we release exactly when the buyer can no longer pull out.
 *  - marketplace_auto_release_days: after how many days a paid order that is still not
 *    delivered gets a reminder to the owner and an alert to the admin. It is NEVER paid out
 *    automatically (user decision 2026-12-26: that paid sellers for goods never received).
 *    The key keeps its old name so existing settings carry over.
 */
class MarketplaceSettingsController extends Controller
{
    public function index()
    {
        $data['pageTitle']         = __('Marketplace Settings');
        $data['returnWindowDays']  = (int) getOption('marketplace_return_window_days', 2);
        $data['autoReleaseDays']   = (int) getOption('marketplace_auto_release_days', 7);
        $data['subMarketplaceSettingActiveClass'] = 'active'; // highlights the item in the settings internal sidebar

        return view('admin.marketplace.settings', $data);
    }

    public function update(Request $request)
    {
        $request->validate([
            'marketplace_return_window_days' => 'required|integer|min:0|max:60',
            'marketplace_auto_release_days'  => 'required|integer|min:1|max:120',
        ]);

        // (The two used to be tied — an undelivered order was paid out after the grace, so the grace had to
        // outlast the return window. Undelivered orders are never paid out now, so the reminder can be any
        // length.)
        $returnWindow = (int) $request->marketplace_return_window_days;
        $autoRelease  = (int) $request->marketplace_auto_release_days;

        setOption('marketplace_return_window_days', $returnWindow);
        setOption('marketplace_auto_release_days', $autoRelease);

        return back()->with('success', __('Marketplace settings saved.'));
    }
}
