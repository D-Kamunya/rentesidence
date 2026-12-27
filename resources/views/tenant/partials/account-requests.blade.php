{{--
    A landlord's request waiting for this account (claim with consent), answered right here: the same
    Yes / "This wasn't me" as the emailed link (2026-12-28). Only requests already sent to them and still live
    (AccountClaimService::pendingForHolder); the buttons post to tenant.account-request.* (their own only).
--}}
@php
    $acClaims = app(\App\Services\AccountClaimService::class);
    $acPending = auth()->check() ? $acClaims->pendingForHolder(auth()->user()) : collect();
@endphp
@if ($acPending->isNotEmpty())
<style>
  .acr{border:1px solid #cfe0f3;background:#F5F9FD;border-radius:14px;padding:16px 18px;margin:0 0 14px;color:#1f2937}
  .acr__head{display:flex;gap:10px;align-items:flex-start;margin-bottom:10px}
  .acr__ic{flex:none;width:34px;height:34px;border-radius:10px;background:#185FA5;color:#fff;display:flex;align-items:center;justify-content:center;font-size:17px}
  .acr__title{font-weight:700;font-size:15px;color:#0C447C;line-height:1.35}
  .acr__sub{font-size:13px;color:#4b5563;line-height:1.45;margin-top:2px}
  .acr__facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px 16px;margin:8px 0 12px;padding:10px 12px;background:#fff;border:1px solid #e3ecf6;border-radius:10px}
  .acr__fact span:first-child{display:block;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#6b7280}
  .acr__fact span:last-child{font-size:13.5px;font-weight:600;color:#111827}
  .acr__actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
  .acr__actions form{margin:0}
  .acr__btn{border:0;border-radius:10px;padding:10px 16px;font-weight:650;font-size:14px;cursor:pointer;background:#185FA5;color:#fff}
  .acr__btn:hover{background:#134d87}
  .acr__btn--ghost{background:#fff;color:#374151;border:1px solid #d1d5db}
  .acr__btn--ghost:hover{background:#f9fafb}
  .acr__note{font-size:12px;color:#6b7280;margin-top:10px;line-height:1.45}
</style>
@foreach ($acPending as $acClaim)
    @php $d = $acClaims->describe($acClaim); $home = $d['unit'] ? $d['unit'] . ($d['property'] ? ', ' . $d['property'] : '') : null; @endphp
    <div class="acr" data-account-request="{{ $acClaim->id }}">
        <div class="acr__head">
            <span class="acr__ic"><i class="ri-user-shared-line"></i></span>
            <div>
                @if ($d['kind'] === \App\Models\AccountClaim::KIND_HOUSE_HUNT)
                    <div class="acr__title">{{ __('Did you apply for :home?', ['home' => $home ?: __('a home')]) }}</div>
                    <div class="acr__sub">{{ __('Someone applied using the email or phone number on your account. If that was you, confirm so :owner can process your application.', ['owner' => $d['ownerName']]) }}</div>
                @else
                    <div class="acr__title">{{ __(':owner wants to add you as their tenant', ['owner' => $d['ownerName']]) }}</div>
                    <div class="acr__sub">{{ $home ? __('Only confirm if you are renting this home from them. Your tenancy starts as soon as you confirm.') : __('Only confirm if you know this landlord and are renting from them.') }}</div>
                @endif
            </div>
        </div>
        <div class="acr__facts">
            <div class="acr__fact"><span>{{ __('Landlord') }}</span><span>{{ $d['ownerName'] }}</span></div>
            @if ($home)<div class="acr__fact"><span>{{ __('Home') }}</span><span>{{ $home }}</span></div>@endif
            @if (!empty($d['terms']['rent']))<div class="acr__fact"><span>{{ __('Rent') }}</span><span>{{ $d['terms']['rent'] }}</span></div>@endif
            @if (!empty($d['terms']['moveIn']))<div class="acr__fact"><span>{{ __('Starts') }}</span><span>{{ $d['terms']['moveIn'] }}</span></div>@endif
            @if (!empty($d['terms']['firstInvoice']))<div class="acr__fact"><span>{{ __('First invoice') }}</span><span>{{ $d['terms']['firstInvoice'] }}</span></div>
            @elseif (!empty($d['terms']['deposit']))<div class="acr__fact"><span>{{ __('Deposit') }}</span><span>{{ $d['terms']['deposit'] }}</span></div>@endif
            @if (!empty($d['terms']['openingBalance']))<div class="acr__fact"><span>{{ __('Balance carried over') }}</span><span>{{ $d['terms']['openingBalance'] }}</span></div>@endif
        </div>
        <div class="acr__actions">
            <form method="POST" action="{{ route('tenant.account-request.accept', $acClaim->id) }}">
                @csrf
                <button type="submit" class="acr__btn" data-account-request-accept
                    data-cs-confirm="{{ $d['kind'] === \App\Models\AccountClaim::KIND_HOUSE_HUNT ? __('Confirm this application is yours?') : __('Join :owner as your landlord?', ['owner' => $d['ownerName']]) }}">{{ __('Yes, this is me') }}</button>
            </form>
            <form method="POST" action="{{ route('tenant.account-request.decline', $acClaim->id) }}">
                @csrf
                <button type="submit" class="acr__btn acr__btn--ghost" data-account-request-decline>{{ __('This wasn’t me') }}</button>
            </form>
        </div>
        <div class="acr__note">{{ __('Your login, details and history stay yours. Nothing is linked unless you confirm; if you didn’t ask for this, choose “This wasn’t me” and the landlord will be told.') }}</div>
    </div>
@endforeach
@endif
