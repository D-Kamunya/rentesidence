@extends('layouts.app')

@push('title')
    {{ __('Confirm it’s you') }} -
@endpush

@section('content')
{{-- Claim with consent (AccountClaimController). The holder of an existing account says whether a landlord
     may link it. Shows only who is asking and for what: never the account's own details. --}}
<style>
    .cs-claim-wrap { min-height: 100vh; display: flex; align-items: flex-start; justify-content: center; background: #f4f6f9; padding: 48px 16px; }
    .cs-claim { width: 100%; max-width: 460px; background: #fff; border-radius: 20px; overflow: hidden; box-shadow: 0 10px 30px rgba(20,23,28,.08); }
    .cs-claim__head { background: linear-gradient(135deg, #185FA5 0%, #0F4A84 100%); color: #fff; text-align: center; padding: 22px 20px; }
    .cs-claim__head h1 { color: #fff !important; font-size: 15px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 0; }
    .cs-claim__body { padding: 26px 24px 28px; text-align: center; }
    .cs-claim__icon { width: 58px; height: 58px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; }
    .cs-claim__icon--ask { background: #E6F1FB; color: #185FA5; }
    .cs-claim__icon--ok { background: #E1F5EE; color: #0F6E56; }
    .cs-claim__icon--warn { background: #FEF3E2; color: #854F0B; }
    .cs-claim__title { color: #1B1E22; font-size: 19px; font-weight: 800; margin: 0 0 10px; }
    .cs-claim__text { color: #4B5563; font-size: 14.5px; line-height: 1.55; margin: 0 0 10px; }
    .cs-claim__facts { background: #F7F9FC; border-top: 1px solid #E5EAF1; border-bottom: 1px solid #E5EAF1; margin: 16px -24px; padding: 14px 24px; text-align: left; }
    .cs-claim__fact { display: flex; justify-content: space-between; gap: 12px; font-size: 14px; padding: 4px 0; }
    .cs-claim__fact span:first-child { color: #6B7280; }
    .cs-claim__fact span:last-child { color: #1B1E22; font-weight: 700; text-align: right; }
    .cs-claim__btn { display: block; width: 100%; margin-top: 18px; background: #185FA5; color: #fff !important; font-weight: 700; border: 0; border-radius: 12px; padding: 14px; font-size: 15px; text-decoration: none; cursor: pointer; }
    .cs-claim__btn:hover { background: #0F4A84; }
    .cs-claim__btn--ghost { background: #fff; color: #993C1D !important; border: 1px solid #E8C4B8; margin-top: 10px; }
    .cs-claim__btn--ghost:hover { background: #FAECE7; }
    .cs-claim__note { color: #6B7280; font-size: 12.5px; line-height: 1.5; margin: 16px 0 0; }
</style>

<div class="cs-claim-wrap">
    <div class="cs-claim" data-cs-claim="{{ $state }}">
        <div class="cs-claim__head"><h1>{{ getOption('app_name') ?: 'Centresidence' }}</h1></div>
        <div class="cs-claim__body">

            @if ($state === 'ask')
                <div class="cs-claim__icon cs-claim__icon--ask">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="8" r="4" stroke="currentColor" stroke-width="2"/><path d="M4 20c1.5-4 4.5-6 8-6s6.5 2 8 6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </div>
                <h2 class="cs-claim__title">{{ __('Confirm it’s you') }}</h2>
                @if ($kind === \App\Models\AccountClaim::KIND_HOUSE_HUNT)
                    <p class="cs-claim__text">{{ __('Someone applied for a home using the email or phone number on your account. If that was you, confirm so the landlord can process your application.') }}</p>
                    <div class="cs-claim__facts">
                        @if ($unit)<div class="cs-claim__fact"><span>{{ __('Home') }}</span><span>{{ $unit }}</span></div>@endif
                        @if ($property)<div class="cs-claim__fact"><span>{{ __('Property') }}</span><span>{{ $property }}</span></div>@endif
                        <div class="cs-claim__fact"><span>{{ __('Landlord') }}</span><span>{{ $ownerName }}</span></div>
                    </div>
                    <p class="cs-claim__text">{{ __('Nothing on your account changes. Your login, details and history stay yours.') }}</p>
                @else
                    <p class="cs-claim__text">{{ __(':owner wants to add you as their tenant, using the email or phone number on your account.', ['owner' => $ownerName]) }}</p>
                    <div class="cs-claim__facts">
                        <div class="cs-claim__fact"><span>{{ __('Landlord') }}</span><span>{{ $ownerName }}</span></div>
                        {{-- The setup the landlord finished: what the tenancy will be the moment they confirm. --}}
                        @if (!empty($unit))<div class="cs-claim__fact" data-claim-home><span>{{ __('Home') }}</span><span>{{ $unit }}@if (!empty($property)), {{ $property }}@endif</span></div>@endif
                        @if (!empty($terms['rent']))<div class="cs-claim__fact"><span>{{ __('Rent') }}</span><span>{{ $terms['rent'] }}</span></div>@endif
                        @if (!empty($terms['moveIn']))<div class="cs-claim__fact"><span>{{ __('Starts') }}</span><span>{{ $terms['moveIn'] }}</span></div>@endif
                        @if (!empty($terms['firstInvoice']))<div class="cs-claim__fact" data-claim-first-invoice><span>{{ __('First invoice') }}</span><span>{{ $terms['firstInvoice'] }}</span></div>
                        @elseif (!empty($terms['deposit']))<div class="cs-claim__fact"><span>{{ __('Deposit') }}</span><span>{{ $terms['deposit'] }}</span></div>@endif
                        @if (!empty($terms['openingBalance']))<div class="cs-claim__fact"><span>{{ __('Balance carried over') }}</span><span>{{ $terms['openingBalance'] }}</span></div>@endif
                        <div class="cs-claim__fact"><span>{{ __('They will see') }}</span><span>{{ __('Your name, email and phone') }}</span></div>
                        <div class="cs-claim__fact"><span>{{ __('Stays yours') }}</span><span>{{ __('Your login and history') }}</span></div>
                    </div>
                    <p class="cs-claim__text">{{ !empty($unit)
                        ? __('Only confirm if you know this landlord and are renting this home from them. Your tenancy starts as soon as you confirm.')
                        : __('Only confirm if you know this landlord and are renting from them.') }}</p>
                @endif

                <form method="POST" action="{{ route('account.confirm.accept', ['token' => $token]) }}">
                    @csrf
                    <button type="submit" class="cs-claim__btn" data-claim-accept>{{ __('Yes, this is me') }}</button>
                </form>
                <form method="POST" action="{{ route('account.confirm.decline', ['token' => $token]) }}">
                    @csrf
                    <button type="submit" class="cs-claim__btn cs-claim__btn--ghost" data-claim-decline>{{ __('This wasn’t me') }}</button>
                </form>
                <p class="cs-claim__note">{{ __('Nothing is linked unless you confirm. If you didn’t ask for this, choose “This wasn’t me” and the landlord will be told.') }}</p>

            @elseif ($state === 'accepted')
                <div class="cs-claim__icon cs-claim__icon--ok">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><path d="M5 12.5l4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </div>
                <h2 class="cs-claim__title">{{ __('Thanks, you’re confirmed') }}</h2>
                @if ($kind === \App\Models\AccountClaim::KIND_HOUSE_HUNT)
                    <p class="cs-claim__text">{{ __('Your application is now linked to your account. The landlord has been told, and we’ll message you about the next step.') }}</p>
                @else
                    @if (($outcome ?? null) === 'placed' && !empty($unit))
                        <p class="cs-claim__text" data-claim-placed>{{ __('You’re now a tenant at :home. Your rent and invoices are waiting when you sign in.', ['home' => $unit . (!empty($property) ? ', ' . $property : '')]) }}</p>
                    @else
                        <p class="cs-claim__text">{{ __('You’re now linked to your landlord. They will finish setting up your tenancy, and your rent will show when you sign in.') }}</p>
                    @endif
                @endif
                <a class="cs-claim__btn" href="{{ route('login') }}">{{ __('Sign in') }}</a>

            @elseif ($state === 'declined')
                <div class="cs-claim__icon cs-claim__icon--ok">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><path d="M5 12.5l4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </div>
                <h2 class="cs-claim__title">{{ __('Thanks for telling us') }}</h2>
                <p class="cs-claim__text">{{ __('Nothing was linked to your account, and the landlord has been told it wasn’t you.') }}</p>
                <p class="cs-claim__text">{{ __('If you think someone is using your details, change your password after you sign in.') }}</p>

            @elseif ($state === 'refused')
                <div class="cs-claim__icon cs-claim__icon--warn">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7.5v5.5M12 16.5h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </div>
                <h2 class="cs-claim__title">{{ __('This couldn’t be completed') }}</h2>
                <p class="cs-claim__text">{{ $message }}</p>
                <p class="cs-claim__text">{{ __('Nothing was linked to your account.') }}</p>

            @else
                <div class="cs-claim__icon cs-claim__icon--warn">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </div>
                <h2 class="cs-claim__title">{{ __('This link has ended') }}</h2>
                <p class="cs-claim__text">{{ __('It was already answered, withdrawn, or it expired. Nothing was linked to your account from it.') }}</p>
                <p class="cs-claim__text">{{ __('If you still need it, ask the landlord to send a new one.') }}</p>
            @endif

        </div>
    </div>
</div>
@endsection
