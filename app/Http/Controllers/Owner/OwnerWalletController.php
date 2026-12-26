<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller; 
use App\Models\OwnerWallet;
use App\Models\Owner;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\Payment\MpesaB2CService;
use App\Jobs\SendWalletNotificationJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OwnerWalletController extends Controller
{
    // ──────────────────────────────────────────────────────────
    // OWNER SIDE
    // ──────────────────────────────────────────────────────────

    /**
     * Owner wallet dashboard.
     */

    public function index()
    {
        $wallet = OwnerWallet::forUser(auth()->id());
        $owner = Owner::where('user_id', auth()->id())->first();
 
        // Paginated per tab, each with its own query key so the paginators work independently.
        $marketplaceTransactions = WalletTransaction::where('owner_wallet_id', $wallet->id)
            ->marketplace()->whereNotNull('gross_amount') // sales and refunded sales, not withdrawals
            ->latest()
            ->paginate(20, ['*'], 'mp_page');

        $tokenTransactions = $wallet->transactions()->where('transaction_source', 'token')
            ->latest()
            ->paginate(20, ['*'], 'tk_page');

        $withdrawalTransactions = $wallet->transactions()->withdrawals()
            ->latest()->latest('id')
            ->paginate(20, ['*'], 'wd_page');
 
        $rentTransactions = WalletTransaction::where('owner_wallet_id', $wallet->id)
            ->where('transaction_source', 'rent')
            ->latest()
            ->paginate(20, ['*'], 'rent_page');
 
        // Summary stats across all sources
        $totalEarned = $wallet->earnedTotal();
 
        $totalCommission = WalletTransaction::where('owner_wallet_id', $wallet->id)
            ->sum('commission_amount');
 
        $totalWithdrawn      = $wallet->withdrawnTotal();
        $withdrawalsInFlight = $wallet->inProgressTotal();

        // Deposits the owner is currently HOLDING. This money is INCLUDED in the wallet balance
        // above (the owner received it) but it is the tenant's — refundable, not income. Surfaced
        // as a labelled set-aside so the balance is never mistaken for spendable earnings.
        $depositsHeld = app(\App\Services\DepositService::class)->totalHeldForOwner(auth()->id());

        $subscription = null;
        $isTransactionModel = false;
        
        if ($owner) {
            $subscription = \DB::table('owner_packages')
                ->where('user_id', $owner->user_id)
                ->where('status', 1)
                ->latest()
                ->first();
        
            $pricingModel = $subscription?->pricing_model ?? 'free';
            $isTransactionModel = $pricingModel === 'transaction';
        }
 
        return view('owner.wallet.index', compact(
            'wallet',
            'marketplaceTransactions',
            'rentTransactions',
            'tokenTransactions',
            'withdrawalTransactions',
            'totalEarned',
            'totalCommission',
            'totalWithdrawn',
            'withdrawalsInFlight',
            'depositsHeld',
            'isTransactionModel'
        ));
    }

    public function rentTransaction(WalletTransaction $transaction)
    {
        // Security: ensure this transaction belongs to this owner's wallet
        $wallet = OwnerWallet::forUser(auth()->id());
        if ($transaction->owner_wallet_id !== $wallet->id) {
            return response()->json([
                'success' => false,
                'message' => __('Transaction not found.'),
            ], 403);
        }

        // Must be a rent transaction with a linked order
        if (!$transaction->invoice_order_id) {
            return response()->json([
                'success' => false,
                'message' => __('No order linked to this transaction.'),
            ], 404);
        }

        try {
            // Resolve order → invoice → tenant → propertyUnit → property
            $order = \App\Models\Order::with([
                'invoice.tenant.user',
                'invoice.propertyUnit.property',
                'invoice.invoiceItems.invoiceType', // <-- added
                'gateway',
            ])->find($transaction->invoice_order_id);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => __('Order not found.'),
                ], 404);
            }

            $invoice      = $order->invoice;
            $tenant       = $invoice?->tenant;
            $tenantUser   = $tenant?->user;
            $propertyUnit = $invoice?->propertyUnit;
            $property     = $propertyUnit?->property;
            $gateway      = $order->gateway;

            // Collect all invoice types from items
            $types = $invoice?->invoiceItems
                ?->map(fn($item) => $item->invoiceType?->name)
                ->filter()
                ->unique()
                ->values()
                ->join(', ');

            // The deposit portion of this payment (never commissioned).
            $depositPortion = $invoice
                ? round((float) $invoice->invoiceItems
                    ->filter(fn ($it) => strtolower(optional($it->invoiceType)->name ?? '') === 'deposit')
                    ->sum('amount'), 2)
                : 0.0;

            return response()->json([
                'success' => true,
                'data'    => [
                    // Tenant
                    'tenant_name'       => $tenantUser?->name ?? $tenant?->name ?? '—',
                    'tenant_email'      => $tenantUser?->email ?? '—',

                    // Property / unit
                    'unit_name'         => $propertyUnit?->unit_name ?? '—',
                    'property_name'     => $property?->name ?? $property?->title ?? '—',

                    // Invoice
                    'invoice_no'        => $invoice?->invoice_no ?? '—',
                    'invoice_type'      => $types ?: 'Rent', // fallback if none
                    'issue_date'        => $invoice?->created_at?->format('d M Y') ?? '—',
                    'due_date'          => $invoice?->due_date
                                            ? \Carbon\Carbon::parse($invoice->due_date)->format('d M Y')
                                            : '—',
                    'paid_on'           => $order->updated_at?->format('d M Y, H:i') ?? '—',
                    'payment_method'    => $gateway ? ucfirst($gateway->slug) : 'M-Pesa',

                    // Amounts
                    'gross_amount'      => $transaction->gross_amount,
                    'commission_rate'   => $transaction->commission_rate,
                    'commission_amount' => $transaction->commission_amount,
                    'net_amount'        => $transaction->net_amount,

                    // Commission BASIS — the platform fee is charged on the RENT portion only;
                    // any deposit collected in the same payment is NOT commissioned. Surfaced so
                    // the % never looks "wrong" against the gross when rent + deposit are combined.
                    'rent_portion'      => $invoice ? round((float) $invoice->rentPortion(), 2) : (float) $transaction->gross_amount,
                    'deposit_portion'   => $depositPortion,
                    'has_deposit'       => $depositPortion > 0,

                    // Centresidence deduct-at-source (folded into net) — itemised from
                    // the settlement so the modal shows every deduction for this one
                    // payment event in a single place.
                ] + $this->settlementBreakdown((int) $transaction->invoice_order_id),
            ]);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('rentTransaction detail failed', [
                'transaction_id' => $transaction->id,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('Could not load payment details.'),
            ], 500);
        }
    }

    /**
     * Centresidence deduct-at-source breakdown for one rent payment, itemised from
     * the settlement transactions so the payment's modal can show every deduction
     * (infrastructure, financing, overdue recovery) that was folded into its net.
     *
     * @return array{infra_amount:float, financing_amount:float, overdue_amount:float, total_deduction:float}
     */
    private function settlementBreakdown(int $orderId): array
    {
        $infra = 0.0; $financing = 0.0; $overdue = 0.0;
        if ($orderId && \Illuminate\Support\Facades\Schema::hasTable('settlement_transactions')) {
            $txns = \App\Centresidence\Models\SettlementTransaction::where('rent_transaction_id', $orderId)->get();
            $infra     = (float) $txns->where('transaction_type', 'infrastructure_recovery')->sum('amount');
            $financing = (float) $txns->whereIn('transaction_type', ['rent_deduction_principal', 'rent_deduction_interest', 'rent_deduction_penalty'])->sum('amount');
            $overdue   = (float) $txns->where('transaction_type', 'commission_recovery')->sum('amount');
        }

        return [
            'infra_amount'     => round($infra, 2),
            'financing_amount' => round($financing, 2),
            'overdue_amount'   => round($overdue, 2),
            'total_deduction'  => round($infra + $financing + $overdue, 2),
        ];
    }

    

    /**
     * Submit a withdrawal request (M-Pesa B2C).
     * Records a pending WithdrawalRequest; admin approves → triggers B2C.
     */
  
    public function withdraw(Request $request)
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'phone'  => ['required', 'string', 'regex:/^[71]\d{8}$/'],
        ]);
 
        $confirm = app(\App\Services\UserEmailVerifyService::class);
        if ($confirm->needsConfirming(auth()->user())) {
            return response()->json(['success' => false, 'error' => $confirm->withdrawalMessage(auth()->user())]);
        }

        $wallet = OwnerWallet::forUser(auth()->id());
        $amount = round((float) $request->amount, 2); // wallet money is whole cents
 
        // Fast, friendly pre-check (non-authoritative — the atomic reserve below is the guard).
        if ($amount > $wallet->balance) {
            return response()->json([
                'success' => false,
                'error'   => __('Amount exceeds your available balance.'),
            ]);
        }

        DB::beginTransaction();
        try {
            // Reserve the balance ATOMICALLY: the decrement only applies while the balance
            // still covers it, so two concurrent withdrawals can't both pass the check and
            // over-draw the wallet (TOCTOU). 0 rows affected → insufficient funds now.
            $reserved = OwnerWallet::whereKey($wallet->id)
                ->where('balance', '>=', $amount)
                ->decrement('balance', $amount);

            if (! $reserved) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'error'   => __('Amount exceeds your available balance.'),
                ]);
            }

            // Create a pending withdrawal request
            $withdrawal = WithdrawalRequest::create([
                'owner_wallet_id' => $wallet->id,
                'amount'          => $amount,
                'phone'           => '+254' . $request->phone,
                'status'          => 'pending',
            ]);
 
            // Debit transaction record (net_amount = amount requested)
            WalletTransaction::create([

                'owner_wallet_id'    => $wallet->id,
                'product_order_id'   => null,
                'invoice_order_id'   => null,
                'transaction_source' => 'marketplace',
                'gross_amount'       => null,
                'commission_rate'    => null,
                'commission_amount'  => null,
                'net_amount'         => $amount,
                'type'               => 'debit',
                'description'        => "Withdrawal request #{$withdrawal->id} — pending",
            ]);
 
            DB::commit();
 
            // ── Notify owner: request received ───────────────────────
            $recipient = auth()->user();
            $emailData = (object) [
                'subject' => __('Withdrawal Request Received — KSh ') . number_format($amount, 2),
                'message' => __('Your withdrawal request of KSh ') . number_format($amount, 2) .
                             __(' to ') . '+254' . $request->phone .
                             __(' has been received and is pending approval. You will be notified once it is processed.'),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal Request Received'),
                'body'  => __('KSh ') . number_format($amount, 2) . __(' withdrawal is pending approval.'),
                'url'   => route('owner.wallet.index'),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
 
            // ── Notify all admins: action required ───────────────────
            $ownerName         = auth()->user()->name;
            $adminEmailData    = (object) [
                'subject' => __('Withdrawal Request Pending Approval — KSh ') . number_format($amount, 2),
                'message' => $ownerName . __(' has requested a withdrawal of KSh ') . number_format($amount, 2) .
                             __(' to ') . '+254' . $request->phone .
                             __(' and is awaiting your approval. Please review and process this request promptly.'),
            ];
            $adminNotification = (object) [
                'title' => __('Withdrawal Needs Approval'),
                'body'  => $ownerName . __(' requested KSh ') . number_format($amount, 2) . __(' — action required.'),
                'url'   => route('admin.wallet.commissions'),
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
            DB::rollBack();
            Log::error('Withdrawal request failed: ' . $e->getMessage());
 
            return response()->json([
                'success' => false,
                'error'   => __('Withdrawal request failed. Please try again.'),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────
    // ADMIN SIDE
    // ──────────────────────────────────────────────────────────

    /**
     * Admin commissions dashboard.
     */
    public function adminDashboard()
    {
        $totalGmv         = WalletTransaction::sum('gross_amount');
        $totalCommission  = WalletTransaction::sum('commission_amount');
        $totalOwnerBalance= OwnerWallet::sum('balance');
        $totalWithdrawn   = WithdrawalRequest::where('status', 'approved')->sum('amount'); // really paid out, not just requested

        // Searchable, paginated balances (which wallets are listed: see AdminWalletAccountsService).
        // The totals above stay unfiltered so money is never hidden.
        $accountSearch     = is_string(request('q')) ? trim(request('q')) : '';
        $accounts          = app(\App\Services\AdminWalletAccountsService::class)->owners($accountSearch);
        $pendingWithdrawals= WithdrawalRequest::with('wallet.user')
            ->where('status', 'pending')
            ->latest()
            ->get();

        $allTransactions   = WalletTransaction::with('wallet.user')
            ->latest()
            ->paginate(30);

        $pageTitle = __('Wallets & Withdrawals');

        // Payout mode: 'manual' = admin pays by M-Pesa and marks the request paid (automated B2C is
        // slow/unreliable right now); 'auto_b2c' = admin approve fires the M-Pesa B2C payout. Flip the
        // option to switch over with zero code change once B2C is dependable.
        $payoutMode = getOption('withdrawal_payout_mode', 'manual');

        return view('admin.wallet.commissions', compact(
            'pageTitle',
            'totalGmv',
            'totalCommission',
            'totalOwnerBalance',
            'totalWithdrawn',
            'accounts',
            'accountSearch',
            'pendingWithdrawals',
            'allTransactions',
            'payoutMode'
        ));
    }

    /** Admin: the owner side drawer on Wallets & Withdrawals (JSON, read-only). */
    public function adminOwnerSummary(OwnerWallet $wallet)
    {
        return response()->json(['success' => true, 'data' => app(\App\Services\AdminWalletAccountsService::class)->ownerDrawer($wallet)]);
    }

    /**
     * Admin: view a single owner wallet detail.
     */
    public function adminOwnerWallet(OwnerWallet $wallet)
    {
        $transactions = WalletTransaction::where('owner_wallet_id', $wallet->id)
            ->latest()
            ->paginate(20);

        $totalEarned     = $wallet->earnedTotal();

        $totalCommission = WalletTransaction::where('owner_wallet_id', $wallet->id)
            ->sum('commission_amount');

        $totalWithdrawn      = $wallet->withdrawnTotal();
        $withdrawalsInFlight = $wallet->inProgressTotal();

        $pageTitle = __('Wallets & Withdrawals');

        return view('admin.wallet.owner-detail', compact(
            'pageTitle',
            'wallet', 'transactions', 'totalEarned', 'totalCommission', 'totalWithdrawn', 'withdrawalsInFlight'
        ));
    }

    /**
     * Admin: Approve a withdrawal → trigger M-Pesa B2C.
     */
    public function approveWithdrawal(WithdrawalRequest $withdrawal)
    {
        // Claim it as 'processing' BEFORE sending, so a second click or a second admin can't send the
        // money twice. Sent OUTSIDE any transaction: an accepted request must never be lost to a
        // rollback. Daraja's sync response only confirms the request was accepted, so the payout stays
        // 'processing' until the ResultURL (MpesaController::B2CResult) confirms delivery or failure;
        // on failure the balance is refunded there.
        if (! b2cPayoutsAutomated()) {
            return response()->json(['success' => false, 'error' => __('Payouts are manual right now: pay by M-Pesa, then mark the request paid.')]);
        }

        // Our reference is stored WITH the claim, before anything is sent: whatever happens to M-Pesa's
        // answer, its result callback can be matched to this request.
        $reference = MpesaB2CService::newReference();
        if (! $withdrawal->claimStatus('pending', ['status' => 'processing', 'mpesa_reference' => $reference])) {
            return response()->json(['success' => false, 'error' => __('Already processed.')]);
        }

        $result = app(MpesaB2CService::class)->send($withdrawal->phone, $withdrawal->amount, 'Owner wallet withdrawal', 'OwnerWithdrawal', $reference);
        $outcome = $result['outcome'] ?? MpesaB2CService::UNKNOWN;

        if (in_array($outcome, [MpesaB2CService::REJECTED, MpesaB2CService::NOT_SENT], true)) {
            // No money moved — back to 'pending', balance still reserved, safe to retry.
            $withdrawal->claimStatus('processing', ['status' => 'pending', 'mpesa_reference' => null]);
            Log::warning('Owner B2C not sent', ['withdrawal_id' => $withdrawal->id, 'outcome' => $outcome, 'message' => $result['message'] ?? null]);
            return response()->json(['success' => false, 'error' => $outcome === MpesaB2CService::REJECTED
                ? __('M-Pesa rejected the payout: ') . ($result['message'] ?? __('unknown error'))
                : __('M-Pesa payout could not be initiated. Please try again.')]);
        }

        if ($outcome === MpesaB2CService::UNKNOWN) {
            // M-Pesa may have taken it: held in progress (never sent again) until its result or a person decides.
            app(\App\Services\Payment\B2CPayoutReconciler::class)->markUnconfirmed($withdrawal, 'the answer to the payout request was lost (' . mb_substr((string) ($result['message'] ?? ''), 0, 120) . ')');
            WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
                ->where('description', "Withdrawal request #{$withdrawal->id} — pending")
                ->update(['description' => "Withdrawal request #{$withdrawal->id} — processing"]);
            return response()->json(['success' => false, 'error' => __('M-Pesa did not answer clearly, so we cannot tell whether the money went out. The request is held as in progress and will not be sent again. Check the M-Pesa statement; Incidents explains how to settle it.')]);
        }

        if (($result['reference'] ?? null) && $result['reference'] !== $reference) {
            $withdrawal->update(['mpesa_reference' => $result['reference']]);
        }

        WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
            ->where('description', "Withdrawal request #{$withdrawal->id} — pending")
            ->update(['description' => "Withdrawal request #{$withdrawal->id} — processing"]);

        // ── Notify owner: payout is on its way ───────────────────
        $recipient = $withdrawal->wallet->user;
        if ($recipient) {
            $emailData = (object) [
                'subject' => __('Withdrawal Processing — KSh ') . number_format($withdrawal->amount, 2),
                'message' => __('Your withdrawal of KSh ') . number_format($withdrawal->amount, 2) .
                             __(' is being sent to ') . $withdrawal->phone .
                             __(' via M-Pesa. You will be notified once it is confirmed.'),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal Processing'),
                'body'  => __('KSh ') . number_format($withdrawal->amount, 2) .
                           __(' is being sent to ') . $withdrawal->phone . '.',
                'url'   => route('owner.wallet.index'),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
        }

        return response()->json([
            'success' => true,
            'message' => __('M-Pesa payout initiated. It will be confirmed once M-Pesa completes the transfer.'),
        ]);
    }

    /**
     * Admin: Reject a withdrawal → refund balance to wallet.
     */
    public function rejectWithdrawal(WithdrawalRequest $withdrawal)
    {
        DB::beginTransaction();
        try {
            // Only the request that flips pending → rejected may refund: a double click, or a second
            // admin marking it paid at the same moment, must never put the money back twice.
            if (! $withdrawal->claimStatus('pending', ['status' => 'rejected', 'processed_at' => now()])) {
                DB::rollBack();
                return response()->json(['success' => false, 'error' => __('Already processed.')]);
            }

            // Refund balance
            $withdrawal->wallet->increment('balance', $withdrawal->amount);

            WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
                ->where('description', "Withdrawal request #{$withdrawal->id} — pending")
                ->update(['description' => "Withdrawal #{$withdrawal->id} — rejected (refunded)"]);

            // Credit reversal entry for audit trail
            WalletTransaction::create([
                'owner_wallet_id'   => $withdrawal->owner_wallet_id,
                'product_order_id'  => null,
                'gross_amount'      => null,
                'commission_rate'   => null,
                'commission_amount' => null,
                'net_amount'        => $withdrawal->amount,
                'type'              => 'credit',
                'description'       => "Refund — rejected withdrawal #{$withdrawal->id}",
            ]);

            DB::commit();

            // ── Notify owner: withdrawal rejected, balance restored ───
            $recipient = $withdrawal->wallet->user;
            if ($recipient) {
                $emailData = (object) [
                    'subject' => __('Withdrawal Rejected — KSh ') . number_format($withdrawal->amount, 2) . __(' Returned'),
                    'message' => __('Your withdrawal request of KSh ') . number_format($withdrawal->amount, 2) .
                                 __(' has been rejected. The full amount has been returned to your wallet balance.') .
                                 __(' If you have questions, please contact support.'),
                ];
                $notificationData = (object) [
                    'title' => __('Withdrawal Rejected'),
                    'body'  => __('KSh ') . number_format($withdrawal->amount, 2) .
                               __(' has been returned to your wallet.'),
                    'url'   => route('owner.wallet.index'),
                ];
                SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
            }

            return response()->json([
                'success' => true,
                'message' => __('Withdrawal rejected and balance refunded.'),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Withdrawal rejection failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'error'   => __('Rejection failed. Please try again.'),
            ]);
        }
    }

    /**
     * Admin (MANUAL payout leg): the admin has already sent the money via M-Pesa themselves, so this
     * just FINALIZES the request as paid — no B2C is fired. The balance was reserved (debited) at
     * request time, so there is NO balance change here; this only flips the status and records an
     * optional M-Pesa reference. The terminal state is 'approved', identical to a confirmed B2C payout,
     * so reporting treats a manual and an automated payout the same. When B2C becomes dependable, flip
     * withdrawal_payout_mode to 'auto_b2c' and admins use approveWithdrawal instead — no rework.
     */
    public function markPaidWithdrawal(Request $request, WithdrawalRequest $withdrawal)
    {
        $data = $request->validate([
            'mpesa_reference' => ['nullable', 'string', 'max:50'],
        ]);
        $ref = $data['mpesa_reference'] ?? null;

        $paid = DB::transaction(function () use ($withdrawal, $ref) {
            $claimed = $withdrawal->claimStatus('pending', [
                'status'          => 'approved',   // same terminal success state as a confirmed B2C payout
                'processed_at'    => now(),
                'mpesa_reference' => $ref ?: $withdrawal->mpesa_reference,
            ]);
            if (! $claimed) {
                return false;
            }

            WalletTransaction::where('owner_wallet_id', $withdrawal->owner_wallet_id)
                ->where('description', "Withdrawal request #{$withdrawal->id} — pending")
                ->update(['description' => "Withdrawal #{$withdrawal->id} — paid (manual)"]);

            return true;
        });

        if (! $paid) {
            return response()->json(['success' => false, 'error' => __('Already processed.')]);
        }

        // ── Notify owner: paid ───────────────────────────────────
        $recipient = $withdrawal->wallet->user;
        if ($recipient) {
            $emailData = (object) [
                'subject' => __('Withdrawal Paid — KSh ') . number_format($withdrawal->amount, 2),
                'message' => __('Your withdrawal of KSh ') . number_format($withdrawal->amount, 2) .
                             __(' to ') . $withdrawal->phone . __(' has been paid via M-Pesa.') .
                             ($ref ? __(' Reference: ') . $ref . '.' : ''),
            ];
            $notificationData = (object) [
                'title' => __('Withdrawal Paid'),
                'body'  => __('KSh ') . number_format($withdrawal->amount, 2) . __(' has been sent to ') . $withdrawal->phone . '.',
                'url'   => route('owner.wallet.index'),
            ];
            SendWalletNotificationJob::notify($recipient, $emailData, $notificationData, $withdrawal);
        }

        return response()->json([
            'success' => true,
            'message' => __('Marked as paid — the owner has been notified.'),
        ]);
    }

    /**
     * Admin: flip the payout mode (manual ⇄ auto_b2c) — the one switch that routes withdrawals to the
     * manual "mark paid" leg or the automated M-Pesa B2C leg, with no code change.
     */
    public function setWithdrawalMode(Request $request)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:manual,auto_b2c'],
        ]);
        setOption('withdrawal_payout_mode', $data['mode']);

        return back()->with('success', $data['mode'] === 'auto_b2c'
            ? __('Payouts now run through automated M-Pesa B2C on approval.')
            : __('Payouts are now manual — pay by M-Pesa, then mark each request paid.'));
    }
}
