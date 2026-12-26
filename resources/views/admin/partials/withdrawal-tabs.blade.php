{{-- Owners | Affiliates switch shared by the two admin withdrawal pages. Navigation only: each page
     keeps its own controller, queue and payout actions. Expects $active = 'owners' | 'affiliates' | 'waiting'.
     "Waiting for M-Pesa" = B2C payouts of every kind with no answer yet (ledger 2026-12-26). --}}
@php
    $pendingOwnerPayouts     = \App\Models\WithdrawalRequest::where('status', 'pending')->count();
    $pendingAffiliatePayouts = \App\Models\AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_PENDING)->count();
    $waitingPayouts          = app(\App\Services\Payment\B2CPayoutReconciler::class)->waitingCount();
@endphp
@include('admin.partials.page-tabs', [
    'ariaLabel' => __('Withdrawals by account type'),
    'tabs' => [
        ['label' => __('Owners'), 'url' => route('admin.wallet.commissions'), 'active' => $active === 'owners', 'alert' => $pendingOwnerPayouts],
        ['label' => __('Affiliates'), 'url' => route('admin.affiliate.withdrawals'), 'active' => $active === 'affiliates', 'alert' => $pendingAffiliatePayouts],
        ['label' => __('Waiting for M-Pesa'), 'url' => route('admin.wallet.payouts-waiting'), 'active' => $active === 'waiting', 'alert' => $waitingPayouts],
    ],
])
