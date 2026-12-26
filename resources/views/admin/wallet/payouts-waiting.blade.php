@extends('admin.layouts.app')

{{-- Wallets & Withdrawals → Waiting for M-Pesa (ledger 2026-12-26). Every B2C payout still waiting for M-Pesa's
     answer, of all four kinds, and the hand decision after checking the M-Pesa statement. The decision runs
     B2CPayoutReconciler::settleByHand, the same path and refusals as `php artisan payouts:settle`. --}}
@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container-fluid">

                    @include('admin.wallet.partials.header', ['active' => 'waiting', 'sub' => __('M-Pesa payouts sent but not yet confirmed: withdrawals, marketplace refunds and referral rewards')])

                    <p style="font-size:13px;color:#4b5563;max-width:78ch;margin:0 0 16px;">
                        {{ __('These were sent to M-Pesa and no definite answer has come back (a queue timeout, or an answer that was lost). M-Pesa may or may not have paid, so each one stays in progress and can never be sent again. Most settle on their own when M-Pesa\'s result arrives. If one stays here, find its reference on the M-Pesa statement, then record what the statement shows.') }}
                    </p>

                    <div class="cm-panel">
                        <div style="overflow-x:auto;">
                            <table class="cm-table">
                                <thead><tr>
                                    <th>{{ __('Payout') }}</th>
                                    <th>{{ __('To') }}</th>
                                    <th>{{ __('Amount') }}</th>
                                    <th>{{ __('Reference on the statement') }}</th>
                                    <th>{{ __('Waiting since') }}</th>
                                    <th>{{ __('What the statement shows') }}</th>
                                </tr></thead>
                                <tbody>
                                @forelse ($rows as $row)
                                    @php $p = $row['payout']; $url = route('admin.wallet.payouts-waiting.settle', [$row['kind'], $p->getKey()]); @endphp
                                    <tr>
                                        <td><strong>{{ ucfirst($row['label']) }}</strong> #{{ $p->getKey() }}</td>
                                        <td>{{ $row['who'] }}<br><span style="color:#6b7280;">{{ $row['phone'] }}</span></td>
                                        <td>KES {{ number_format($row['amount'], 2) }}</td>
                                        <td style="font-family:ui-monospace,monospace;font-size:12px;word-break:break-all;">{{ $row['reference'] ?: '—' }}</td>
                                        <td>{{ $row['since']?->format('d M Y, H:i') ?? '—' }}<br><span style="color:#6b7280;">{{ $row['since']?->diffForHumans() }}</span></td>
                                        <td>
                                            @if ($row['settleable'])
                                                <form method="POST" action="{{ $url }}" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;"
                                                      data-cs-confirm="{{ __('Mark :what #:id as PAID? Only if the M-Pesa statement shows KES :amount went out to :phone.', ['what' => $row['label'], 'id' => $p->getKey(), 'amount' => number_format($row['amount'], 2), 'phone' => $row['phone']]) }}"
                                                      data-cs-confirm-ok="{{ __('Yes, it went out') }}">
                                                    @csrf
                                                    <input type="hidden" name="outcome" value="paid">
                                                    <input type="text" name="mpesa_code" required maxlength="10" placeholder="{{ __('M-Pesa code') }}"
                                                           style="width:120px;padding:5px 8px;border:1px solid #d1d5db;border-radius:7px;font-size:12px;text-transform:uppercase;">
                                                    <button type="submit" class="cm-btn cm-btn--approve">{{ __('It went out') }}</button>
                                                </form>
                                                <form method="POST" action="{{ $url }}"
                                                      data-cs-confirm="{{ __('Mark :what #:id as NOT paid? Only if the M-Pesa statement has no payment for it. The money goes back to the balance (or the refund can be sent again).', ['what' => $row['label'], 'id' => $p->getKey()]) }}"
                                                      data-cs-confirm-ok="{{ __('Yes, it did not go out') }}" data-cs-confirm-tone="danger">
                                                    @csrf
                                                    <input type="hidden" name="outcome" value="not_paid">
                                                    <button type="submit" class="cm-btn cm-btn--reject">{{ __('It did not go out') }}</button>
                                                </form>
                                            @else
                                                <span style="color:#6b7280;font-size:12px;">{{ __('Just sent: M-Pesa usually answers within a minute. You can decide it after :n minutes.', ['n' => $waitMinutes]) }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="cm-empty"><p>{{ __('Nothing is waiting for M-Pesa.') }}</p></td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('style')
@include('admin.wallet.partials.styles')
@endpush
