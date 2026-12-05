{{-- Lapsed plan, over the Free cap: GRACE (countdown) or PAUSED (what's on hold + an honest value
     guide). Shown on the dashboard (the login nudge) and the subscription page. Nothing for active
     owners. No auto-renew exists, so the copy says "not renewed", never "payment failed". --}}
@php
    $csStanding = app(\App\Services\OwnerStandingService::class)->standing((int) auth()->id());
    $csState = $csStanding['state'];
@endphp
@if ($csState !== \App\Services\OwnerStandingService::ACTIVE)
    @once
    <style>
        .cs-standing-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:9px;font-size:13px;font-weight:600;text-decoration:none;border:1px solid #185FA5;background:#185FA5;color:#fff;cursor:pointer;line-height:1.2}
        .cs-standing-btn:hover,.cs-standing-btn:focus{background:#134d86;border-color:#134d86;color:#fff}
        .cs-standing-btn--ghost{background:#fff;color:#185FA5}
        .cs-standing-btn--ghost:hover,.cs-standing-btn--ghost:focus{background:#EEF4FB;color:#134d86}
        .cs-standing-btn--danger{background:#A32D2D;border-color:#A32D2D}
        .cs-standing-btn--danger:hover,.cs-standing-btn--danger:focus{background:#862222;border-color:#862222;color:#fff}
    </style>
    @endonce
    @php
        $csGuide = $csState === \App\Services\OwnerStandingService::PAUSED
            ? app(\App\Services\OwnerStandingService::class)->valueGuide((int) auth()->id()) : null;
        $csPlanName = $csStanding['plan']->name ?? __('your plan');
        $csUntil = optional($csStanding['grace_ends_at'])->format('j M');
        $kes = fn ($v) => 'KES ' . number_format((float) $v);
    @endphp
    <div class="cs-standing cs-standing--{{ $csState }}" role="status"
         style="border-radius:14px;padding:20px 22px;margin-bottom:22px;border:1px solid {{ $csState === 'paused' ? '#F2C6C6' : '#F3E2C0' }};background:{{ $csState === 'paused' ? '#FDF3F3' : '#FFF8EC' }};">
        @if ($csState === \App\Services\OwnerStandingService::GRACE)
            <h4 style="font-size:17px;font-weight:600;color:#854F0B;margin:0 0 6px;">
                {{ trans_choice('{1} Your :plan plan has ended — 1 day to renew|[2,*] Your :plan plan has ended — :count days to renew', $csStanding['days_left'], ['plan' => $csPlanName, 'count' => $csStanding['days_left']]) }}
            </h4>
            <p style="font-size:14px;color:#6b4a12;margin:0 0 14px;">
                {{ __('Everything keeps running until :date. After that your account pauses: auto-invoicing, new bookings and your marketplace stop until you renew or switch plan. Your homes stay on show and new applications wait for you. Tenants can always pay invoices already issued.', ['date' => $csUntil]) }}
            </p>
        @else
            <h4 style="font-size:17px;font-weight:600;color:#A32D2D;margin:0 0 6px;">{{ __('Your account is paused') }}</h4>
            <p style="font-size:14px;color:#6b2a2a;margin:0 0 10px;">
                {{ ($csStanding['reason'] ?? null) === \App\Services\OwnerStandingService::REASON_OVER_FREE_CAP
                    ? __('You have :u units and the Free plan covers :c, so new invoices, bookings and marketplace orders are on hold.', ['u' => ownerUnitCount((int) auth()->id()), 'c' => freeTierUnitCap()])
                    : __('Your plan wasn\'t renewed, so new invoices, bookings and marketplace orders are on hold.') }}
                {{ __('Your homes stay on show and new applications wait for you. Your data is safe and viewable; tenants can still pay invoices already issued; tickets, notices, utility tokens and withdrawals keep working. Nothing is back-billed for paused months.') }}
            </p>
            @php
                $csDemand = app(\App\Services\OwnerStandingService::class)
                    ->capturedDemand((int) auth()->id(), $csStanding['grace_ends_at'] ?? now());
            @endphp
            @if ($csDemand['applications'] > 0 || $csDemand['total'] > 0)
                <div class="cs-standing-demand" style="background:#fff;border:1px solid #F2C6C6;border-left:4px solid #A32D2D;border-radius:10px;padding:14px 16px;margin:0 0 12px;font-size:13.5px;color:#374151;">
                    @if ($csDemand['applications'] > 0)
                        <div style="font-weight:600;font-size:14.5px;color:#1f2937;margin-bottom:4px;">
                            {{ trans_choice('{1} 1 person applied for a home while you were paused|[2,*] :count people applied for homes while you were paused', $csDemand['applications'], ['count' => $csDemand['applications']]) }}
                        </div>
                        @if ($csDemand['total'] > 0)
                            <div style="margin-bottom:4px;">{{ trans_choice('{1} And 1 more person asked to hear when a home opens up.|[2,*] And :count more people asked to hear when a home opens up.', $csDemand['total'], ['count' => $csDemand['total']]) }}</div>
                        @endif
                    @else
                        <div style="font-weight:600;font-size:14.5px;color:#1f2937;margin-bottom:4px;">
                            {{ trans_choice('{1} 1 person asked about homes at your properties while you were paused|[2,*] :count people asked about homes at your properties while you were paused', $csDemand['total'], ['count' => $csDemand['total']]) }}
                        </div>
                    @endif
                    @if ($csDemand['total'] > 0 && count($csDemand['properties']))
                        <div style="margin-bottom:4px;">
                            @foreach ($csDemand['properties'] as $p)
                                <span style="white-space:nowrap;">{{ $p['name'] }} <strong>({{ $p['count'] }})</strong></span>@if (! $loop->last) · @endif
                            @endforeach
                        </div>
                    @endif
                    <div style="color:#6b7280;">
                        @if ($csDemand['applications'] > 0)
                            {{ __('Their details are kept safe until you renew. Then you can see who they are and book them in one click.') }}
                            <a href="{{ route('owner.tenant.applications.index') }}" style="color:#185FA5;font-weight:600;">{{ __('See what\'s waiting') }}</a>
                        @else
                            {{ __('They left their details to hear when a home opens up. Your homes stay on show while you\'re paused; renew to book applicants in one click.') }}
                        @endif
                    </div>
                </div>
            @endif
            @if ($csGuide)
                <div style="background:#fff;border:1px solid #eee;border-radius:10px;padding:14px 16px;margin:0 0 14px;font-size:13.5px;color:#374151;">
                    <div style="font-weight:600;margin-bottom:6px;">{{ __('Which plan costs you less?') }}</div>
                    <div>{{ __('With :u units and about :rent a month in active rent:', ['u' => $csGuide['units'], 'rent' => $kes($csGuide['rent_roll'])]) }}</div>
                    <ul style="margin:6px 0 6px 18px;padding:0;">
                        <li><strong>{{ __('Transaction') }}</strong> — {{ __('about :amt a month (:pct% of rent collected), nothing upfront. Rent is collected into your Centresidence wallet and you withdraw it.', ['amt' => $kes($csGuide['transaction']), 'pct' => rtrim(rtrim(number_format($csGuide['fee_percent'], 2), '0'), '.')]) }}</li>
                        @if ($csGuide['subscription'])
                            <li><strong>{{ $csGuide['subscription']['name'] }}</strong> — {{ __(':amt a month, paid upfront. Rent keeps going straight to your own M-Pesa.', ['amt' => $kes($csGuide['subscription']['price'])]) }}</li>
                        @endif
                    </ul>
                    <div style="color:#6b7280;">
                        @if ($csGuide['cheaper'] === 'transaction')
                            {{ __('At your size, Transaction is the cheaper way back.') }}
                        @elseif ($csGuide['cheaper'] === 'subscription')
                            {{ __('At your size, a subscription is cheaper than Transaction.') }}
                        @else
                            {{ __('At your size they cost about the same — pick by how you want rent to reach you.') }}
                        @endif
                        {{ __('Estimates from your current rent roll; Transaction moves with what you actually collect.') }}
                    </div>
                </div>
            @endif
        @endif
        <a href="{{ route('owner.subscription.index', ['current_plan' => 'no']) }}" class="cs-standing-btn">{{ __('Renew or switch plan') }}</a>
        <a href="{{ route('owner.kb.article', 'ow-plan-lapse') }}" class="cs-standing-btn cs-standing-btn--ghost ms-2">{{ __('What happens when a plan lapses') }}</a>
    </div>
@endif
