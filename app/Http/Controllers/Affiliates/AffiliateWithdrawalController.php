<?php

namespace App\Http\Controllers\Affiliates;

use App\Http\Controllers\Controller;
use App\Models\AffiliateWithdrawal;
use App\Models\Affiliate;
use App\Services\AffiliateCommissionService;
use App\Services\Payment\MpesaB2CService;
use App\Jobs\SendWalletNotificationJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AffiliateWithdrawalController extends Controller
{
    public function adminIndex()
    {
        $withdrawals = AffiliateWithdrawal::with(['affiliate.user'])
            ->latest()
            ->paginate(30);

        $pendingCount   = AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PENDING)->count();
        $pendingAmount  = AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PENDING)->sum('amount');

        // Searchable, paginated balances + money totals (same list and drawer as the owner tab).
        $wallets       = app(\App\Services\AdminWalletAccountsService::class);
        $accountSearch = is_string(request('q')) ? trim(request('q')) : '';
        $accounts      = $wallets->affiliates($accountSearch);
        $totals        = $wallets->affiliateTotals();
        $pageTitle     = __('Wallets & Withdrawals');

        // Global payout mode (shared with owner withdrawals): 'manual' = pay by M-Pesa + mark paid;
        // 'auto_b2c' = approve fires B2C. One switch governs both channels.
        $payoutMode = getOption('withdrawal_payout_mode', 'manual');

        // Team program self-recruit signal per row (only computed for pending/in-flight rows — the
        // ones an admin still has to act on).
        $team = app(\App\Services\AffiliateTeamService::class);
        $teamFlags = [];
        foreach ($withdrawals as $wd) {
            if (in_array((int) $wd->status, [AFFILIATE_WITHDRAWAL_PENDING, AFFILIATE_WITHDRAWAL_PROCESSING], true)) {
                $flag = $team->payoutMatch((int) $wd->affiliate_id, $wd->phone);
                if ($flag) {
                    $teamFlags[$wd->id] = $flag;
                }
            }
        }

        return view('admin.affiliates.withdrawals', compact(
            'pageTitle', 'withdrawals', 'pendingCount', 'pendingAmount',
            'accounts', 'accountSearch', 'totals', 'payoutMode', 'teamFlags'
        ));
    }

    /** Admin: the affiliate side drawer on Wallets & Withdrawals (JSON, read-only). */
    public function affiliateEarnings($affiliateId)
    {
        // withTrashed: the admin withdrawals list shows ARCHIVED affiliates' past payouts too.
        $affiliate = Affiliate::withTrashed()->with('user')->findOrFail($affiliateId);

        return response()->json(['success' => true, 'data' => app(\App\Services\AdminWalletAccountsService::class)->affiliateDrawer($affiliate)]);
    }

    // ── Affiliate: request withdrawal ─────────────────────────

    public function withdraw(Request $request)
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'phone'  => ['required', 'string', 'regex:/^[71]\d{8}$/'],
        ]);

        $affiliate = auth()->user()->affiliate;
        if (!$affiliate) {
            return response()->json(['success' => false, 'error' => __('Affiliate account not found.')]);
        }

        $confirm = app(\App\Services\UserEmailVerifyService::class);
        if ($confirm->needsConfirming(auth()->user())) {
            return response()->json(['success' => false, 'error' => $confirm->withdrawalMessage(auth()->user())]);
        }

        $svc    = app(AffiliateCommissionService::class);
        $amount = round((float) $request->amount, 2);
        $phone  = '+254' . $request->phone;

        try {
            // Balance check + create happen INSIDE the transaction, after locking the
            // affiliate row, so two concurrent requests can't both pass the check and
            // over-draw. Available balance already reserves pending withdrawals.
            $outcome = DB::transaction(function () use ($affiliate, $amount, $phone, $svc) {
                Affiliate::whereKey($affiliate->id)->lockForUpdate()->first();

                $hasInFlight = AffiliateWithdrawal::where('affiliate_id', $affiliate->id)
                    ->whereIn('status', [AFFILIATE_WITHDRAWAL_PENDING, AFFILIATE_WITHDRAWAL_PROCESSING])
                    ->exists();
                if ($hasInFlight) {
                    return ['error' => __('You already have a withdrawal in progress. Please wait for it to complete.')];
                }

                $available = $svc->getAvailableBalance($affiliate->id);
                if ($amount < 1 || $amount > $available) {
                    return ['error' => __('Amount exceeds your available balance.')];
                }

                return ['withdrawal' => AffiliateWithdrawal::create([
                    'affiliate_id'      => $affiliate->id,
                    'amount'            => $amount,
                    'phone'             => $phone,
                    'status'            => AFFILIATE_WITHDRAWAL_PENDING,
                    'settlement_method' => 'b2c',
                ])];
            });

            if (isset($outcome['error'])) {
                return response()->json(['success' => false, 'error' => $outcome['error']]);
            }
            $withdrawal = $outcome['withdrawal'];

            // Notify admins. Team program self-recruit signal: if this payout number is tied to the
            // affiliate's own team lead or one of their recruits, say so up front (never auto-blocks).
            $teamFlag = null;
            try {
                $teamFlag = app(\App\Services\AffiliateTeamService::class)->payoutMatch($affiliate->id, $phone);
            } catch (\Throwable $e) {
                Log::warning('Team payout check failed: ' . $e->getMessage(), ['withdrawal' => $withdrawal->id]);
            }
            $ownerName = auth()->user()->name;
            $adminEmailData = (object) [
                'subject' => ($teamFlag ? '⚠ ' : '') . __('Affiliate withdrawal request — :amount', ['amount' => currencyPrice($amount)]),
                'message' => __(':name has requested a withdrawal of :amount to :phone and is awaiting your approval.', [
                    'name' => $ownerName, 'amount' => currencyPrice($amount), 'phone' => '+254' . $request->phone,
                ]) . ($teamFlag ? ' ' . $teamFlag : ''),
            ];
            $adminNotification = (object) [
                'title' => $teamFlag ? __('Affiliate withdrawal needs review: team payout number') : __('Affiliate withdrawal needs approval'),
                'body'  => __(':name requested :amount.', ['name' => $ownerName, 'amount' => currencyPrice($amount)]) . ($teamFlag ? ' ' . $teamFlag : ''),
                'url'   => route('admin.affiliate.withdrawals'),
            ];
            \App\Models\User::where('role', USER_ROLE_ADMIN)
                ->each(function ($admin) use ($adminEmailData, $adminNotification, $withdrawal) {
                    SendWalletNotificationJob::notify($admin, $adminEmailData, $adminNotification, $withdrawal);
                });

            return response()->json([
                'success' => true,
                'message' => __('Withdrawal request submitted. You will receive funds once approved.'),
            ]);

        } catch (\Exception $e) {
            // DB::transaction() already rolled back on failure — no manual rollback here.
            Log::error('Affiliate withdrawal request failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error'   => __('Withdrawal request failed. Please try again.'),
            ]);
        }
    }

    // ── Admin: approve (B2C or manual) ────────────────────────

    public function approve(Request $request, AffiliateWithdrawal $withdrawal)
    {
        $request->validate([
            'method' => ['required', 'in:b2c,manual'],
            'notes'  => ['nullable', 'string', 'max:500'],
        ]);

        if ($withdrawal->status !== AFFILIATE_WITHDRAWAL_PENDING) {
            return response()->json(['success' => false, 'error' => __('Already processed.')]);
        }

        // ── B2C: initiate, then hand off to the async ResultURL ───────────────
        // Daraja's synchronous response only confirms the request was ACCEPTED for
        // processing — not that the money reached the affiliate. So a B2C payout is
        // marked PROCESSING here and only flips to APPROVED (or FAILED) once the
        // ResultURL callback lands. See MpesaController::B2CResult.
        if ($request->method === 'b2c') {
            if (! $withdrawal->phone) {
                return response()->json(['success' => false, 'error' => __('This withdrawal has no phone number for M-Pesa payout. Settle it manually.')]);
            }

            // Claim it as PROCESSING before sending, so a second click or a second admin can't send
            // the money twice. Sent OUTSIDE a wrapping transaction: an accepted request must never be
            // lost to a rollback (that would pay the affiliate with no record).
            if (! b2cPayoutsAutomated()) {
                return response()->json(['success' => false, 'error' => __('Payouts are manual right now: pay by M-Pesa, then mark the request paid.')]);
            }

            // Our reference goes on WITH the claim, before anything is sent, so its result can always be matched.
            $reference = MpesaB2CService::newReference();
            if (! $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PENDING, [
                'status'            => AFFILIATE_WITHDRAWAL_PROCESSING,
                'settlement_method' => 'b2c',
                'mpesa_reference'   => $reference,
            ])) {
                return response()->json(['success' => false, 'error' => __('Already processed.')]);
            }

            $result  = app(MpesaB2CService::class)->send($withdrawal->phone, $withdrawal->amount, 'Affiliate withdrawal', 'AffiliateWithdrawal', $reference);
            $outcome = $result['outcome'] ?? MpesaB2CService::UNKNOWN;

            if (in_array($outcome, [MpesaB2CService::REJECTED, MpesaB2CService::NOT_SENT], true)) {
                // No money moved — back to PENDING, safe to retry or settle manually.
                $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PROCESSING, ['status' => AFFILIATE_WITHDRAWAL_PENDING, 'settlement_method' => null, 'mpesa_reference' => null]);
                Log::warning('Affiliate B2C not sent', ['withdrawal_id' => $withdrawal->id, 'outcome' => $outcome, 'message' => $result['message'] ?? null]);
                return response()->json(['success' => false, 'error' => $outcome === MpesaB2CService::REJECTED
                    ? __('M-Pesa rejected the payout: ') . ($result['message'] ?? __('unknown error'))
                    : __('M-Pesa payout could not be initiated. Please try again.')]);
            }

            $withdrawal->update(array_filter([
                'notes'           => $request->notes,
                'mpesa_reference' => ($result['reference'] ?? null) !== $reference ? ($result['reference'] ?? null) : null,
            ], fn ($v) => $v !== null));

            if ($outcome === MpesaB2CService::UNKNOWN) {
                // M-Pesa may have taken it: held in progress (never sent again) until its result or a person decides.
                app(\App\Services\Payment\B2CPayoutReconciler::class)->markUnconfirmed($withdrawal, 'the answer to the payout request was lost (' . mb_substr((string) ($result['message'] ?? ''), 0, 120) . ')');
                return response()->json(['success' => false, 'error' => __('M-Pesa did not answer clearly, so we cannot tell whether the money went out. The request is held as in progress and will not be sent again. Check the M-Pesa statement; Incidents explains how to settle it.')]);
            }

            $recipient = $withdrawal->affiliate?->user;
            if ($recipient) {
                $emailData = (object) [
                    'subject' => __('Withdrawal is being processed — :amount', ['amount' => currencyPrice($withdrawal->amount)]),
                    'message' => __('Your withdrawal of :amount is being sent to M-Pesa :phone. You will be notified once it is confirmed.', ['amount' => currencyPrice($withdrawal->amount), 'phone' => $withdrawal->phone]),
                ];
                $notificationData = (object) [
                    'title' => __('Withdrawal processing'),
                    'body'  => __(':amount is being sent to your M-Pesa.', ['amount' => currencyPrice($withdrawal->amount)]),
                    'url'   => route('affiliate.commissions.index', ['tab' => 'withdrawals']),
                ];
                SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal, false);
            }

            return response()->json([
                'success' => true,
                'message' => __('M-Pesa payout initiated. It will be confirmed once M-Pesa completes the transfer.'),
            ]);
        }

        // ── Manual: admin confirms an out-of-band transfer → APPROVED now ─────
        DB::beginTransaction();
        try {
            $claimed = $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PENDING, [
                'status'            => AFFILIATE_WITHDRAWAL_APPROVED,
                'settlement_method' => 'manual',
                'processed_at'      => now(),
                'notes'             => $request->notes,
            ]);
            if (! $claimed) {
                DB::rollBack();
                return response()->json(['success' => false, 'error' => __('Already processed.')]);
            }

            DB::commit();

            $recipient = $withdrawal->affiliate?->user;
            if ($recipient) {
                $emailData = (object) [
                    'subject' => __('Withdrawal approved — :amount', ['amount' => currencyPrice($withdrawal->amount)]),
                    'message' => __('Your withdrawal of :amount has been approved via :method.', ['amount' => currencyPrice($withdrawal->amount), 'method' => __('manual transfer')]),
                ];
                $notificationData = (object) [
                    'title' => __('Withdrawal approved'),
                    'body'  => __(':amount approved via :method.', ['amount' => currencyPrice($withdrawal->amount), 'method' => __('manual transfer')]),
                    'url'   => route('affiliate.commissions.index', ['tab' => 'withdrawals']),
                ];
                // SMS the affiliate too on the PAID event (parity with owners) — "your money is sent"
                // is exactly what an SMS is for; interim statuses stay email-only for cost discipline.
                SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal, true);
            }

            return response()->json([
                'success' => true,
                'message' => __('Withdrawal approved successfully.'),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Affiliate withdrawal approval failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error'   => __('Approval failed: ') . $e->getMessage(),
            ]);
        }
    }

    // ── Admin: reject ──────────────────────────────────────────

    public function reject(Request $request, AffiliateWithdrawal $withdrawal)
    {
        $claimed = $withdrawal->claimStatus(AFFILIATE_WITHDRAWAL_PENDING, [
            'status'       => AFFILIATE_WITHDRAWAL_REJECTED,
            'processed_at' => now(),
            'notes'        => $request->notes,
        ]);
        if (! $claimed) {
            return response()->json(['success' => false, 'error' => __('Already processed.')]);
        }

        // Notify affiliate
        $recipient = $withdrawal->affiliate?->user;
        if ($recipient) {
            $reasonText = $request->notes ? ' ' . __('Reason: :notes', ['notes' => $request->notes]) : '';
            $emailData = (object) [
                'subject' => __('Withdrawal rejected — :amount', ['amount' => currencyPrice($withdrawal->amount)]),
                'message' => __('Your withdrawal request of :amount has been rejected.', ['amount' => currencyPrice($withdrawal->amount)])
                           . $reasonText . ' ' . __('Please contact support if you have any questions.'),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal rejected'),
                'body'  => __(':amount withdrawal was rejected.', ['amount' => currencyPrice($withdrawal->amount)]),
                'url'   => route('affiliate.commissions.index', ['tab' => 'withdrawals']),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal, false);
        }

        return response()->json([
            'success' => true,
            'message' => __('Withdrawal rejected.'),
        ]);
    }
}