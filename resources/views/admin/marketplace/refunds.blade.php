@extends('admin.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                @include('centresidence._design')

                <div class="row">
                    <div class="col-12">
                        <div class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                            <div class="page-title-left">
                                <h3 class="mb-sm-0">{{ __('Marketplace Refunds') }}</h3>
                            </div>
                            <div class="page-title-right">
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">{{ __('Dashboard') }}</a></li>
                                    <li class="breadcrumb-item active" aria-current="page">{{ __('Refunds') }}</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <div style="display:flex;gap:16px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;margin:0 0 18px;">
                    <p style="font-size:13px;color:#6b7280;margin:0;max-width:70ch;">
                        @if($payoutMode === 'auto_b2c')
                            {{ __('Buyers are paid back from the platform (which holds marketplace funds), so each refund needs your green-light. Approving sends an M-Pesa payout to the number that paid; if you sent one by hand instead, record its M-Pesa code. The owner/affiliate ledger is reversed only if the sale had already been released to the owner.') }}
                        @else
                            {{ __('Payouts are manual: send each refund by M-Pesa to the number shown (the one that paid), then record its M-Pesa code here. The buyer is told, and the owner/affiliate ledger is reversed only if the sale had already been released to the owner.') }}
                        @endif
                    </p>
                    @include('admin.partials.payout-mode-toggle')
                </div>

                <div class="cs-tablewrap">
                    <table class="cs-table" style="font-size:13px;">
                        <thead><tr>
                            <th>{{ __('Order') }}</th>
                            <th>{{ __('Buyer') }}</th>
                            <th style="text-align:right;">{{ __('Refund') }}</th>
                            <th>{{ __('Proceeds') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th style="text-align:right;">{{ __('Action') }}</th>
                        </tr></thead>
                        <tbody>
                            @forelse($refunds as $order)
                                @php
                                    $amount = (float) ($order->refund_amount ?: $order->transaction_amount);
                                    $rBadge = [
                                        REFUND_STATUS_REQUESTED  => ['is-pending', __('Awaiting approval')],
                                        REFUND_STATUS_PROCESSING => ['is-grey', __('Payout in flight')],
                                        REFUND_STATUS_FAILED     => ['is-danger', __('Payout failed')],
                                    ][$order->refund_status] ?? ['is-grey', $order->refund_status];
                                    $released = $order->settlement_status === SETTLEMENT_STATUS_RELEASED;
                                @endphp
                                <tr>
                                    <td style="font-weight:600;color:#0F3C7A;">#{{ $order->order_id }}</td>
                                    <td>
                                        {{ optional($order->user)->name ?: '—' }}
                                        <span style="display:block;color:#9ca3af;font-size:11.5px;">{{ __('Refund to: :phone', ['phone' => $refundTo($order) ?: __('no phone on file')]) }}</span>
                                    </td>
                                    <td style="text-align:right;font-variant-numeric:tabular-nums;">KES {{ number_format($amount, 2) }}</td>
                                    <td>
                                        <span class="cs-badge {{ $released ? 'is-paid' : 'is-grey' }}">
                                            {{ $released ? __('Released to owner') : __('Held (not released)') }}
                                        </span>
                                    </td>
                                    <td>
                                        <span class="cs-badge {{ $rBadge[0] }}">{{ $rBadge[1] }}</span>
                                        @if($order->refund_seller_agreed_at)
                                            <span class="cs-badge is-paid" style="margin-top:4px;" title="{{ __('The seller agreed the buyer should be refunded.') }}">{{ __('Seller agreed') }}</span>
                                        @endif
                                        @if((int) $order->order_status === ORDER_STATUS_CANCELLED)
                                            <span style="display:block;color:#9ca3af;font-size:11.5px;margin-top:3px;">{{ __('Order cancelled: refund it') }}</span>
                                        @endif
                                    </td>
                                    <td style="text-align:right;">
                                        @if(in_array($order->refund_status, [REFUND_STATUS_REQUESTED, REFUND_STATUS_FAILED], true))
                                            @php $isRetry = $order->refund_status === REFUND_STATUS_FAILED; @endphp
                                            @if($payoutMode === 'auto_b2c')
                                            {{-- cs-confirm binds to the FORM (the click handler deliberately skips submit
                                                 buttons), so the data-cs-confirm attributes must live here, not on the button. --}}
                                            <form method="POST" action="{{ route('admin.marketplace.refunds.approve', $order->id) }}" style="display:inline;"
                                                data-cs-confirm="{{ $isRetry
                                                    ? __('Retry the M-Pesa refund of KES :amt to :buyer for order #:id? This re-attempts a real-money payout and cannot be undone.', ['amt' => number_format($amount, 2), 'buyer' => optional($order->user)->name ?: __('the buyer'), 'id' => $order->order_id])
                                                    : __('Send an M-Pesa refund of KES :amt to :buyer for order #:id? This moves real money and cannot be undone.', ['amt' => number_format($amount, 2), 'buyer' => optional($order->user)->name ?: __('the buyer'), 'id' => $order->order_id]) }}"
                                                data-cs-confirm-title="{{ $isRetry ? __('Retry refund?') : __('Send refund?') }}"
                                                data-cs-confirm-ok="{{ $isRetry ? __('Yes, retry') : __('Yes, send refund') }}"
                                                data-cs-confirm-tone="danger">
                                                @csrf
                                                <button type="submit" class="cs-btn cs-btn--primary cs-btn--sm">
                                                    {{ $isRetry ? __('Retry refund') : __('Approve & Refund') }}
                                                </button>
                                            </form>
                                            @endif
                                            <form method="POST" action="{{ route('admin.marketplace.refunds.refunded', $order->id) }}" style="display:inline-flex;gap:6px;align-items:center;margin-top:6px;"
                                                data-cs-confirm="{{ __('Record that you sent KES :amt to :phone by M-Pesa for order #:id? The order closes as refunded and the buyer is told.', ['amt' => number_format($amount, 2), 'phone' => $refundTo($order) ?: __('the buyer'), 'id' => $order->order_id]) }}"
                                                data-cs-confirm-title="{{ __('Refunded by hand?') }}"
                                                data-cs-confirm-ok="{{ __('Yes, record it') }}">
                                                @csrf
                                                <input type="text" name="mpesa_code" required maxlength="20" placeholder="{{ __('M-Pesa code') }}" aria-label="{{ __('M-Pesa code of the refund you sent') }}"
                                                    style="width:120px;font-size:12px;padding:5px 8px;border:1px solid #d1d5db;border-radius:8px;text-transform:uppercase;">
                                                <button type="submit" class="cs-btn {{ $payoutMode === 'auto_b2c' ? 'cs-btn--ghost' : 'cs-btn--primary' }} cs-btn--sm">{{ __('Mark refunded') }}</button>
                                            </form>
                                            @if($order->refund_status === REFUND_STATUS_REQUESTED && (int) $order->order_status !== ORDER_STATUS_CANCELLED)
                                                <form method="POST" action="{{ route('admin.marketplace.refunds.decline', $order->id) }}" style="display:inline;"
                                                    data-cs-confirm="{{ __('Decline this refund request for order #:id? No money moves — the order returns to normal and the buyer is told.', ['id' => $order->order_id]) }}"
                                                    data-cs-confirm-title="{{ __('Decline refund?') }}"
                                                    data-cs-confirm-ok="{{ __('Yes, decline') }}">
                                                    @csrf
                                                    <button type="submit" class="cs-btn cs-btn--ghost cs-btn--sm">{{ __('Decline') }}</button>
                                                </form>
                                            @endif
                                        @else
                                            <span style="color:#9ca3af;font-size:12px;">{{ __('awaiting M-Pesa') }}</span>
                                            <span style="display:block;color:#9ca3af;font-size:11px;">{{ __('Ref :ref', ['ref' => $order->refund_reference ?: '—']) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="cs-empty" style="text-align:center;padding:26px;color:#9ca3af;">{{ __('No refunds awaiting action.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($refunds->hasPages())
                    <div style="margin-top:16px;">{!! $refunds->links() !!}</div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
