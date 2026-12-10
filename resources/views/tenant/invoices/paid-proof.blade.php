@php
    $typeLabel = $invoice->invoiceItems->map(fn ($i) => optional($i->invoiceType)->name)->filter()->unique()->implode(', ');
    $paidAt = optional($invoice->paidOrder)->created_at ?? $invoice->updated_at;
@endphp

@extends('layouts.app')

@push('title')
    {{ __('Payment confirmed') }} -
@endpush

@section('content')
{{-- Proof of payment for an old or moved-out link (InvoiceController::instantRentPayShow). Deliberately
     bare: enough to confirm "this invoice was paid on this date", nothing personal. --}}
<style>
    .cs-proof-wrap { min-height: 100vh; display: flex; align-items: flex-start; justify-content: center; background: #f4f6f9; padding: 48px 16px; }
    .cs-proof { width: 100%; max-width: 440px; background: #fff; border-radius: 20px; overflow: hidden; box-shadow: 0 10px 30px rgba(20,23,28,.08); }
    .cs-proof__head { background: linear-gradient(135deg, #185FA5 0%, #0F4A84 100%); border-bottom: 4px solid #3ab54a; color: #fff; text-align: center; padding: 22px 20px; }
    .cs-proof__head h1 { color: #fff !important; font-size: 15px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 0; }
    .cs-proof__head p { font-size: 12.5px; color: rgba(255,255,255,.7); margin: 4px 0 0; }
    .cs-proof__body { padding: 26px 24px 28px; }
    .cs-proof__check { width: 58px; height: 58px; border-radius: 50%; background: #E1F5EE; color: #0F6E56; display: flex; align-items: center; justify-content: center; margin: 0 auto 10px; }
    .cs-proof__title { text-align: center; color: #0F6E56; font-size: 19px; font-weight: 800; margin: 0 0 20px; }
    .cs-proof__rows { border: 1px solid #E6EAF0; border-radius: 12px; padding: 6px 14px; background: #FAFBFC; }
    .cs-proof__row { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; font-size: 14px; }
    .cs-proof__row + .cs-proof__row { border-top: 1px solid #EEF1F5; }
    .cs-proof__row span { color: #6B7280; }
    .cs-proof__row b { color: #1B1E22; text-align: right; }
    .cs-proof__amount b { color: #185FA5; font-size: 17px; }
    .cs-proof__btn { display: block; text-align: center; margin-top: 20px; background: #3ab54a; color: #fff; font-weight: 700; border-radius: 12px; padding: 14px; text-decoration: none; }
    .cs-proof__btn:hover { background: #2e8f3b; color: #fff; }
    .cs-proof__note { text-align: center; font-size: 12.5px; color: #9aa2ad; margin: 14px 0 0; }
    @media print { .cs-proof-wrap { background: #fff; padding: 0; } .cs-proof { box-shadow: none; border: 1px solid #ddd; } .cs-proof__btn, .cs-proof__note { display: none; } }
</style>

<div class="cs-proof-wrap">
    <div class="cs-proof">
        <div class="cs-proof__head">
            <h1>{{ __('Payment confirmation') }}</h1>
            <p>Centresidence Real Estate Technologies</p>
        </div>
        <div class="cs-proof__body">
            <div class="cs-proof__check">
                <svg width="30" height="30" viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </div>
            <p class="cs-proof__title">{{ __('Paid') }}</p>

            <div class="cs-proof__rows">
                <div class="cs-proof__row"><span>{{ __('Property') }}</span><b>{{ optional($invoice->property)->name }}</b></div>
                <div class="cs-proof__row"><span>{{ __('Invoice') }}</span><b>#{{ $invoice->invoice_no }}</b></div>
                @if ($typeLabel)
                    <div class="cs-proof__row"><span>{{ __('For') }}</span><b>{{ $typeLabel }}</b></div>
                @endif
                <div class="cs-proof__row"><span>{{ __('Billing month') }}</span><b>{{ $invoice->month }}</b></div>
                <div class="cs-proof__row cs-proof__amount"><span>{{ __('Amount') }}</span><b>KES {{ number_format($invoice->amount, 2) }}</b></div>
                <div class="cs-proof__row"><span>{{ __('Paid on') }}</span><b>{{ $paidAt ? \Carbon\Carbon::parse($paidAt)->format('d M Y H:i') : '—' }}</b></div>
            </div>

            <a class="cs-proof__btn" href="{{ route('instant.invoice.receipt', ['token' => $invoice->payment_token]) }}">{{ __('Download receipt (PDF)') }}</a>
            <p class="cs-proof__note">{{ __('This link no longer takes payments. It confirms the payment above.') }}</p>
        </div>
    </div>
</div>
@endsection
