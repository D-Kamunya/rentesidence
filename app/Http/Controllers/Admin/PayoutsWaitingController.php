<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Payment\B2CPayoutReconciler;
use Illuminate\Http\Request;

/**
 * Wallets & Withdrawals → "Waiting for M-Pesa": every B2C payout (owner + affiliate withdrawals, marketplace
 * refunds, referral rewards) still waiting for M-Pesa's answer, and the hand decision after checking the
 * statement. Before this (ledger 2026-12-26) the only way was the payouts:settle command on cPanel, so an
 * admin who saw the "not confirmed" alert had nothing to click. Same rules as the command
 * (B2CPayoutReconciler::settleByHand): admin-only (route group), in progress only, after the wait, code checked.
 */
class PayoutsWaitingController extends Controller
{
    public function index(B2CPayoutReconciler $reconciler)
    {
        return view('admin.wallet.payouts-waiting', [
            'pageTitle'   => __('Waiting for M-Pesa'),
            'rows'        => $reconciler->waiting(),
            'waitMinutes' => B2CPayoutReconciler::HAND_SETTLE_AFTER_MINUTES,
        ]);
    }

    public function settle(Request $request, string $kind, int $id, B2CPayoutReconciler $reconciler)
    {
        $class = B2CPayoutReconciler::KINDS[$kind] ?? abort(404);
        $data  = $request->validate([
            'outcome'    => ['required', 'in:paid,not_paid'],
            'mpesa_code' => ['required_if:outcome,paid', 'nullable', 'string', 'max:20'],
        ]);
        $payout = $class::findOrFail($id);

        $result = $reconciler->settleByHand($payout, $data['outcome'] === 'paid' ? (string) $data['mpesa_code'] : null, (int) auth()->id(), 'admin screen');

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }
}
