{{-- A website sign-up waiting for its check: say plainly what works now and what waits (OwnerPublicCheck).
     Shown only to that owner; gone the moment an admin checks them (they get a bell + email then). --}}
@php
    $pcUser = auth()->user();
    $pcWaiting = $pcUser && ! session('demo_mode')
        && ! app(\App\Services\OwnerPublicCheck::class)->isPublic((int) $pcUser->id);
@endphp
@if ($pcWaiting)
    <div class="mb-4" id="csPublicCheck" style="background:#EEF5FC;border:1px solid #C9DDF2;color:#0F4A84;border-radius:10px;padding:13px 16px;font-size:13.5px;line-height:1.55;">
        <strong>{{ __('Your homes go public after a quick check') }}</strong>
        <div>{{ __('Everything else works now: add properties, tenants, invoices and reminders. Our team checks every new landlord before their homes show on House Hunt and their storefront, usually within a few hours. We\'ll tell you when it\'s done.') }}</div>
    </div>
@endif
