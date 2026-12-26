@extends('layouts.app')

@push('title')
    {{ __('Payment link ended') }} -
@endpush

@section('content')
{{-- A pay link that no longer leads to anything payable (InvoiceController::instantRentPayShow): the invoice
     was cancelled or replaced, the link lapsed, or the tenancy ended. Says nothing about whose link it was. --}}
<style>
    .cs-ended-wrap { min-height: 100vh; display: flex; align-items: flex-start; justify-content: center; background: #f4f6f9; padding: 48px 16px; }
    .cs-ended { width: 100%; max-width: 440px; background: #fff; border-radius: 20px; overflow: hidden; box-shadow: 0 10px 30px rgba(20,23,28,.08); }
    .cs-ended__head { background: linear-gradient(135deg, #185FA5 0%, #0F4A84 100%); color: #fff; text-align: center; padding: 22px 20px; }
    .cs-ended__head h1 { color: #fff !important; font-size: 15px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 0; }
    .cs-ended__body { padding: 26px 24px 28px; text-align: center; }
    .cs-ended__icon { width: 58px; height: 58px; border-radius: 50%; background: #FEF3E2; color: #854F0B; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; }
    .cs-ended__title { color: #1B1E22; font-size: 19px; font-weight: 800; margin: 0 0 10px; }
    .cs-ended__text { color: #4B5563; font-size: 14.5px; line-height: 1.55; margin: 0 0 8px; }
    .cs-ended__btn { display: block; margin-top: 20px; background: #185FA5; color: #fff !important; font-weight: 700; border-radius: 12px; padding: 14px; text-decoration: none; }
    .cs-ended__btn:hover { background: #0F4A84; }
</style>

<div class="cs-ended-wrap">
    <div class="cs-ended" data-cs-link-ended>
        <div class="cs-ended__head"><h1>{{ getOption('app_name') ?: 'Centresidence' }}</h1></div>
        <div class="cs-ended__body">
            <div class="cs-ended__icon">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </div>
            @if ($reason === 'closed')
                <h2 class="cs-ended__title">{{ __('This tenancy has ended') }}</h2>
                <p class="cs-ended__text">{{ __('This payment link is no longer active because the tenancy it belongs to has ended. Nothing can be paid from it.') }}</p>
                <p class="cs-ended__text">{{ __('If you think you still owe something, contact your landlord directly.') }}</p>
            @else
                <h2 class="cs-ended__title">{{ __('This payment link has ended') }}</h2>
                <p class="cs-ended__text">{{ __('The invoice it was for may have been cancelled or replaced, or the link has expired. Nothing can be paid from it.') }}</p>
                <p class="cs-ended__text">{{ __('If you still need to pay, sign in to see your current invoices, or ask your landlord to send a new link.') }}</p>
                <a class="cs-ended__btn" href="{{ route('login') }}">{{ __('Sign in') }}</a>
            @endif
        </div>
    </div>
</div>
@endsection
