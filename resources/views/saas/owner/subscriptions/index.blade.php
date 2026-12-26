@extends('owner.layouts.app')

@section('content')

{{-- M-PESA Preloader (unchanged, hidden by default) --}}

<style>
/* ─── Design Tokens ─────────────────────────────── */
:root {
    --blue:          #185FA5;
    --blue-hover:    #0F4A84;
    --blue-light:    #E6F1FB;
    --blue-border:   #B5D4F4;
    --blue-faint:    #185ea56e;
    --blue-ghost:    #185ea51c;
    --green:         #1D9E75;
    --green-dark:    #0F6E56;
    --green-light:   #E1F5EE;
    --amber:         #854F0B;
    --amber-light:   #FAEEDA;
    --amber-border:  #F5D9A8;
    --red:           #993C1D;
    --red-light:     #FAECE7;
    --purple:        #534AB7;
    --purple-hover:  #3C3489;
    --gray-900:      #111827;
    --gray-800:      #1f2937;
    --gray-700:      #374151;
    --gray-500:      #6b7280;
    --gray-400:      #9ca3af;
    --gray-200:      #e5e7eb;
    --gray-100:      #f3f4f6;
    --gray-50:       #fafafa;
    --white:         #ffffff;
}

/* ─── Page Shell ─────────────────────────────────── */
.sub-page { padding: 0; }

.sub-page-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-bottom: 16px;
    margin-bottom: 28px;
    border-bottom: 0.5px solid var(--gray-200);
}

.sub-page-header h1 {
    font-size: 22px;
    font-weight: 500;
    color: var(--gray-900);
    margin: 0 0 4px;
}

.sub-breadcrumb {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: var(--gray-400);
    list-style: none;
    margin: 0;
    padding: 0;
}

.sub-breadcrumb a {
    color: var(--blue);
    font-weight: 500;
    text-decoration: none;
}

.sub-breadcrumb-sep {
    display: inline-flex;
    opacity: .5;
}

/* ─── Layout Grid ─────────────────────────────────── */
.sub-layout {
    display: grid;
    grid-template-columns: 1fr 320px;
    gap: 20px;
    align-items: start;
}

@media (max-width: 1024px) {
    .sub-layout { grid-template-columns: 1fr; }
}
/* Phones: the app-wide gutter trim zeroes .page-content, so give the cards a little room
   from the screen edges rather than sitting flush against them. */
@media (max-width: 640px) {
    .sub-page { padding-left: 12px; padding-right: 12px; }
    /* Plan-card header: stack the name block above the status badge and shrink the band name so
       it doesn't break mid-phrase ("31 - 60 / units") at the large desktop size. */
    .sub-plan-head { flex-direction: column; align-items: flex-start; gap: 10px; }
    .sub-plan-name { font-size: 19px; flex-wrap: wrap; }
}

/* ─── Card Base ───────────────────────────────────── */
.sub-card {
    background: var(--white);
    border: 0.5px solid var(--blue-faint);
    border-radius: 12px;
    overflow: hidden;
    box-shadow:
        0 4px 12px rgba(0,0,0,.04),
        0 0 0 1px rgba(24,95,165,.05),
        0 6px 18px rgba(24,95,165,.06);
    transition: all .25s ease;
}

.sub-card:hover {
    border-color: var(--blue);
    transform: translateY(-2px);
    box-shadow:
        0 10px 25px rgba(0,0,0,.06),
        0 0 0 1px rgba(24,95,165,.12),
        0 12px 30px rgba(24,95,165,.18);
}

/* ─── Current Plan Card ───────────────────────────── */
.sub-plan-head {
    padding: 20px 20px 0;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
}

.sub-plan-eyebrow {
    font-size: 10px;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--gray-400);
    margin: 0 0 5px;
}

.sub-plan-name {
    font-size: 22px;
    font-weight: 600;
    color: var(--gray-900);
    margin: 0;
    display: flex;
    align-items: baseline;
    gap: 6px;
}

.sub-plan-cadence {
    font-size: 12px;
    font-weight: 400;
    color: var(--gray-500);
}

/* Status badge */
.sub-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    font-weight: 500;
    padding: 3px 9px;
    border-radius: 99px;
    white-space: nowrap;
}

.sub-badge--active  { background: var(--green-light); color: var(--green-dark); }
.sub-badge--free    { background: var(--blue-light);  color: #0C447C; border: 0.5px solid var(--blue-border); }
.sub-badge--expired { background: var(--red-light);   color: var(--red); }

/* ─── Progress Bars (Usage) ─────────────────────────── */
.sub-divider {
    border: none;
    border-top: 0.5px solid var(--gray-200);
    margin: 16px 0 0;
}

.sub-usage {
    padding: 20px;
}

.sub-usage-title {
    font-size: 10px;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--gray-400);
    margin: 0 0 16px;
}

.sub-usage-list {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.sub-usage-row {}

.sub-usage-row-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 5px;
}

.sub-usage-label {
    font-size: 12px;
    font-weight: 500;
    color: var(--gray-700);
}

.sub-usage-count {
    font-size: 11px;
    font-weight: 500;
    color: var(--gray-500);
    font-family: monospace;
}

.sub-progress {
    height: 5px;
    background: var(--gray-100);
    border-radius: 99px;
    overflow: hidden;
}

.sub-progress-bar {
    height: 100%;
    border-radius: 99px;
    background: var(--blue);
    transition: width .6s ease;
}

.sub-progress-bar--warn  { background: #F59E0B; }
.sub-progress-bar--full  { background: var(--red); }
.sub-progress-bar--unlim { background: var(--green); width: 100% !important; }

/* Text items (no bar — ticket support, notice support) */
.sub-feature-row {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 12px;
    font-weight: 500;
    color: var(--gray-700);
    padding: 5px 0;
}

.sub-feature-row svg {
    flex-shrink: 0;
    color: var(--green);
}

/* Dates strip */
.sub-dates {
    display: flex;
    gap: 0;
    border-top: 0.5px solid var(--gray-200);
}

.sub-date-item {
    flex: 1;
    padding: 14px 20px;
    border-right: 0.5px solid var(--gray-200);
}

.sub-date-item:last-child { border-right: none; }

.sub-date-label {
    font-size: 10px;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--gray-400);
    margin: 0 0 3px;
}

.sub-date-value {
    font-size: 13px;
    font-weight: 500;
    color: var(--gray-800);
}

/* ─── Card Footer / Actions ─────────────────────────── */
.sub-card-footer {
    padding: 16px 20px;
    background: var(--gray-50);
    border-top: 0.5px solid var(--gray-200);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

/* ─── Buttons ─────────────────────────────────────── */
.sub-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 500;
    padding: 7px 15px;
    border-radius: 7px;
    border: none;
    cursor: pointer;
    transition: all .13s;
    text-decoration: none;
}

.sub-btn--primary {
    background: var(--blue);
    color: var(--white);
}

.sub-btn--primary:hover {
    background: var(--blue-hover);
    transform: translateY(-1px);
    color: var(--white);
}

.sub-btn--ghost {
    background: var(--gray-100);
    color: var(--gray-700);
    border: 0.5px solid var(--gray-200);
}

.sub-btn--ghost:hover {
    background: var(--gray-200);
}

.sub-btn--danger {
    background: var(--red-light);
    color: var(--red);
    border: 0.5px solid #f5c6b8;
}

.sub-btn--danger:hover {
    background: #f5d5cc;
}

/* ─── Billing card (structured) ──────────────────────── */
.sb { margin-top: 20px; padding: 0; }
.sb-head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; padding:22px 24px 18px; border-bottom:1px solid var(--gray-100); }
.sb-eyebrow { font-size:11px; font-weight:600; letter-spacing:.08em; text-transform:uppercase; color:var(--gray-400); margin:0 0 4px; }
.sb-title { font-size:17px; font-weight:700; color:var(--gray-900); margin:0; letter-spacing:-.01em; }
.sb-sub { font-size:12.5px; color:var(--gray-500); margin:6px 0 0; max-width:60ch; line-height:1.55; }
.sb-pill { font-size:11px; font-weight:600; padding:4px 10px; border-radius:99px; background:var(--gray-100); color:var(--gray-500); white-space:nowrap; }
.sb-hero { display:flex; justify-content:space-between; align-items:center; gap:16px 24px; flex-wrap:wrap; padding:22px 24px; background:linear-gradient(135deg, #F2F8FE 0%, #FFFFFF 75%); border-bottom:1px solid var(--gray-100); }
.sb-hero-label { font-size:12px; font-weight:500; color:var(--gray-500); margin:0 0 6px; }
.sb-amount { font-size:32px; font-weight:800; letter-spacing:-.02em; color:var(--gray-900); line-height:1.05; font-variant-numeric:tabular-nums; }
.sb-cur { font-size:14px; font-weight:700; color:var(--gray-500); margin-right:5px; vertical-align:6px; letter-spacing:0; }
.sb-cents { font-size:.55em; font-weight:700; color:var(--gray-500); }
.sb-per { font-size:13px; font-weight:500; color:var(--gray-500); margin-left:6px; letter-spacing:0; }
.sb-hero-meta { font-size:12.5px; color:var(--gray-500); margin-top:8px; }
.sb-hero-cta { display:flex; gap:8px; flex-wrap:wrap; }
.sb-lines { padding:4px 24px 6px; }
.sb-group { font-size:10.5px; font-weight:600; letter-spacing:.08em; text-transform:uppercase; color:var(--gray-400); margin:14px 0 0; }
.sb-line { display:flex; align-items:center; gap:12px; padding:13px 0; border-bottom:1px dashed var(--gray-200); }
.sb-line:last-child { border-bottom:0; }
.sb-ico { width:34px; height:34px; border-radius:9px; background:var(--blue-light); color:var(--blue); display:flex; align-items:center; justify-content:center; flex:0 0 auto; }
.sb-ico--mod { background:var(--green-light); color:var(--green-dark); }
.sb-line-text { flex:1; min-width:0; display:flex; flex-direction:column; gap:2px; }
.sb-line-text b { font-size:13.5px; font-weight:600; color:var(--gray-800); }
.sb-line-text small { font-size:12px; color:var(--gray-500); }
.sb-line-amt { font-size:14px; font-weight:600; color:var(--gray-900); font-variant-numeric:tabular-nums; white-space:nowrap; }
.sb-line-amt .sb-cur { font-size:11px; vertical-align:1px; margin-right:3px; }
.sb-total { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:14px 24px; background:var(--gray-50); border-top:1px solid var(--gray-100); }
.sb-total span { font-size:13.5px; font-weight:600; color:var(--gray-700); }
.sb-total b { font-size:17px; font-weight:800; color:var(--gray-900); font-variant-numeric:tabular-nums; }
.sb-total b .sb-cur { font-size:11px; vertical-align:2px; }
.sb-note { display:flex; gap:8px; align-items:flex-start; font-size:12px; color:var(--gray-500); line-height:1.55; margin:0; padding:12px 24px 18px; background:var(--gray-50); border-top:1px solid var(--gray-100); }
.sb-total + .sb-note { border-top:0; padding-top:0; }
.sb-note svg { flex:0 0 auto; margin-top:2px; color:var(--gray-400); }
.sb-note a { color:var(--blue); font-weight:600; }
.sb-infra { margin:16px 24px 20px; }
@media (max-width: 576px) {
    .sb-head, .sb-hero, .sb-lines, .sb-total, .sb-note { padding-left:16px; padding-right:16px; }
    .sb-infra { margin-left:16px; margin-right:16px; }
    .sb-amount { font-size:26px; }
    .sb-hero-cta { width:100%; }
}

/* ─── What a lapsed plan falls back to ────────────── */
.sub-freeterms {
    margin: 14px 0 0;
    padding: 11px 14px;
    border-radius: 10px;
    background: var(--blue-light);
    border: 1px solid var(--blue-border);
    color: var(--gray-700, #374151);
    font-size: 13px;
    line-height: 1.55;
}
.sub-freeterms strong { color: var(--blue); }
.sub-standing { margin: 16px 0 0; }
/* Edge to edge inside the plan card: a band of the card, not a rounded card within a card. */
.sub-standing .cs-standing { margin-bottom: 0 !important; border-radius: 0 !important; border-left: 0 !important; border-right: 0 !important; padding-left: 20px !important; padding-right: 20px !important; } /* aligns with the card's 20px gutter */

/* ─── No Plan State ───────────────────────────────── */
.sub-empty {
    padding: 48px 20px;
    text-align: center;
}

.sub-empty-icon {
    width: 52px;
    height: 52px;
    background: var(--blue-light);
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 16px;
    color: var(--blue);
}

.sub-empty h3 {
    font-size: 16px;
    font-weight: 600;
    color: var(--gray-900);
    margin: 0 0 6px;
}

.sub-empty p {
    font-size: 13px;
    color: var(--gray-500);
    margin: 0 0 20px;
    line-height: 1.6;
}

/* ─── Side Info Card ──────────────────────────────── */
.sub-info-card {
    background: var(--white);
    border: 0.5px solid var(--gray-200);
    border-radius: 12px;
    overflow: hidden;
}

.sub-info-head {
    padding: 14px 20px;
    background: var(--gray-50);
    border-bottom: 0.5px solid var(--gray-200);
}

.sub-info-head-title {
    font-size: 12px;
    font-weight: 600;
    color: var(--gray-800);
    margin: 0;
}

.sub-info-body {
    padding: 20px;
}

.sub-info-row {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px 0;
    border-bottom: 0.5px solid var(--gray-100);
    font-size: 12px;
    color: var(--gray-700);
    line-height: 1.5;
}

.sub-info-row:last-child { border-bottom: none; }

.sub-info-row svg {
    flex-shrink: 0;
    margin-top: 1px;
    color: var(--blue);
}

/* ─── Cancel Zone ─────────────────────────────────── */
.sub-cancel-zone {
    margin-top: 12px;
    background: var(--white);
    border: 0.5px solid #f5c6b8;
    border-radius: 12px;
    padding: 20px;
}

.sub-cancel-zone-head {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: var(--red);
    margin: 0 0 8px;
}

.sub-cancel-zone p {
    font-size: 12px;
    color: var(--gray-500);
    margin: 0 0 16px;
    line-height: 1.6;
}
</style>

<div class="main-content">
    <div class="page-content">
        <div class="container-fluid sub-page">
            @if (!empty($renewBlockedMessage ?? null))
                <script>
                    document.addEventListener('DOMContentLoaded', function () {
                        var msg = @json($renewBlockedMessage);
                        if (window.csAlert) {
                            csAlert({ title: @json(__('Can’t change plan')), message: msg, tone: 'primary' });
                        } else {
                            var d = document.createElement('div');
                            d.className = 'alert alert-warning';
                            d.style.cssText = 'border-radius:12px;margin-bottom:18px;';
                            d.textContent = msg;
                            var host = document.querySelector('.sub-page');
                            if (host) host.prepend(d);
                        }
                    });
                </script>
            @endif

            {{-- ── Page Header ── --}}
            <div class="sub-page-header">
                <div>
                    <h1>{{ $pageTitle }}</h1>
                    <ol class="sub-breadcrumb">
                        <li><a href="{{ route('owner.dashboard') }}">Dashboard</a></li>
                        <li class="sub-breadcrumb-sep">
                            <svg width="8" height="8" viewBox="0 0 8 8" fill="none">
                                <path d="M2.5 1.5L5.5 4L2.5 6.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </li>
                        <li>{{ $pageTitle }}</li>
                    </ol>
                </div>
            </div>

            <div class="sub-layout">

                {{-- ── LEFT: Main Plan Card ── --}}
                <div>
                    @if (!is_null($userPlan))

                        {{-- ── Active Plan Card ── --}}
                        <div class="sub-card">

                            {{-- Head --}}
                            <div class="sub-plan-head">
                                <div>
                                    @php
                                        $planExpired = !empty($userPlan->end_date)
                                            && \Carbon\Carbon::parse($userPlan->end_date)->endOfDay()->isPast();
                                        $planIsTrial = (int) ($userPlan->is_trail ?? 0) === ACTIVE;
                                        $pmFlag      = $userPlan->pricing_model ?? 'subscription';
                                        // Free & Transaction plans are open-ended (stored with a far-off end date).
                                        $planOpenEnded = in_array($pmFlag, ['free', 'transaction'], true) && ! $planIsTrial;
                                        // "Unlimited" is stored as -1 or a huge sentinel (Transaction: 1,000,000).
                                        $unlim = fn ($n) => (int) $n < 0 || (int) $n >= 100000;
                                        $ftCard = $planExpired ? app(\App\Services\SubscriptionService::class)->freeTerms() : null;
                                    @endphp
                                    <p class="sub-plan-eyebrow">{{ $planExpired ? ($planIsTrial ? __('Trial ended') : __('Expired Plan')) : ($planIsTrial ? __('Free trial') : __('Current Plan')) }}</p>
                                    @php $pm = $userPlan->pricing_model ?? 'subscription'; @endphp
                                    <h2 class="sub-plan-name">
                                        {{ $userPlan->name }}
                                        {{-- Cadence only applies to a subscription tier; free & transaction plans
                                             are open-ended, so no misleading "/ Monthly". --}}
                                        @if ($pm === 'subscription' && ! $planIsTrial)
                                            <span class="sub-plan-cadence">
                                                / {{ $userPlan->duration_type == PACKAGE_DURATION_TYPE_MONTHLY ? 'Monthly' : 'Yearly' }}
                                            </span>
                                        @endif
                                    </h2>
                                </div>
                                @if ($planExpired)
                                    <span class="sub-badge sub-badge--expired">{{ __('Expired') }}</span>
                                @else
                                    <span class="sub-badge sub-badge--active">
                                        <svg width="7" height="7" viewBox="0 0 7 7" fill="currentColor">
                                            <circle cx="3.5" cy="3.5" r="3.5"/>
                                        </svg>
                                        {{ __('Active') }}
                                    </span>
                                @endif
                            </div>

                            @if ($planExpired)
                                @php $ft = app(\App\Services\SubscriptionService::class)->freeTerms(); @endphp
                                @if ($ft['on'] && $ft['over'])
                                    {{-- Over the Free cap: grace, then paused (OwnerStandingService). The card is its
                                         own box — not wrapped in the Free-terms note, which made a box inside a box. --}}
                                    <div class="sub-standing">@include('owner.partials.standing-card')</div>
                                @elseif ($ft['on'])
                                    <div class="sub-freeterms">
                                        <strong>{{ __('Since it ended, you’re on Free terms.') }}</strong>
                                        @if ($planIsTrial)
                                            {{ $ft['cap'] ? __('Up to :c units (you have :u). Rent keeps coming straight to your own account. Choose a plan when you need more.', ['c' => $ft['cap'], 'u' => $ft['units']]) : __('Rent keeps coming straight to your own account. Choose a plan when you need more.') }}
                                        @else
                                            {{ $ft['cap'] ? __('Up to :c units (you have :u). Rent keeps coming straight to your own account. Renew to get this plan’s rates and limits back.', ['c' => $ft['cap'], 'u' => $ft['units']]) : __('Rent keeps coming straight to your own account. Renew to get this plan’s rates and limits back.') }}
                                        @endif
                                    </div>
                                @endif
                            @endif

                            <hr class="sub-divider">

                            {{-- Usage --}}
                            <div class="sub-usage">
                                <p class="sub-usage-title">{{ __('Usage') }}</p>
                                <div class="sub-usage-list">

                                    @if ($userPlan->package_type == PACKAGE_TYPE_PROPERTY)
                                        @php $used = getExistingProperty(auth()->id()); $max = $userPlan->quantity; $pct = $max > 0 ? min(100, round($used/$max*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Properties</span>
                                                <span class="sub-usage-count">{{ $used }} / {{ $unlim($max) ? '∞' : $max }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pct >= 100 ? 'sub-progress-bar--full' : ($pct >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pct }}%"></div>
                                            </div>
                                        </div>

                                    @elseif ($userPlan->package_type == PACKAGE_TYPE_UNIT)
                                        @php
                                            $used = getExistingUnit(auth()->id()); $max = $userPlan->max_unit; $unitLabel = __('Units');
                                            // Which limit applies after the plan ended: during GRACE the lapsed plan still runs
                                            // (its own limit, e.g. 100); once PAUSED or on Free terms it's the Free cap — so a
                                            // paused owner sees why (e.g. 31 / 30).
                                            $inGrace = app(\App\Services\OwnerStandingService::class)->state((int) auth()->id()) === \App\Services\OwnerStandingService::GRACE;
                                            if (! $inGrace && $ftCard && $ftCard['on'] && $ftCard['cap'] && $ftCard['cap'] !== PHP_INT_MAX) { $max = $ftCard['cap']; $unitLabel = __('Units (Free limit)'); }
                                            $pct = (! $unlim($max) && $max > 0) ? min(100, round($used/$max*100)) : 0;
                                        @endphp
                                        @if ($unlim($max))
                                            <div class="sub-usage-row">
                                                <div class="sub-usage-row-head">
                                                    <span class="sub-usage-label">{{ $unitLabel }}</span>
                                                    <span class="sub-usage-count">{{ $used }} / ∞</span>
                                                </div>
                                                <div class="sub-progress"><div class="sub-progress-bar sub-progress-bar--unlim"></div></div>
                                            </div>
                                        @else
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">{{ $unitLabel }}</span>
                                                <span class="sub-usage-count">{{ $used }} / {{ $unlim($max) ? '∞' : $max }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pct >= 100 ? 'sub-progress-bar--full' : ($pct >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pct }}%"></div>
                                            </div>
                                        </div>
                                        @endif

                                    @elseif ($userPlan->package_type == PACKAGE_TYPE_TENANT)
                                        @php $used = getExistingTenant(auth()->id()); $max = $userPlan->quantity; $pct = $max > 0 ? min(100, round($used/$max*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Tenants</span>
                                                <span class="sub-usage-count">{{ $used }} / {{ $unlim($max) ? '∞' : $max }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pct >= 100 ? 'sub-progress-bar--full' : ($pct >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pct }}%"></div>
                                            </div>
                                        </div>

                                    @else
                                        @php $usedProp = getExistingProperty(auth()->id()); $maxProp = $userPlan->max_property; $pctProp = $maxProp > 0 ? min(100, round($usedProp/$maxProp*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Properties</span>
                                                <span class="sub-usage-count">{{ $usedProp }} / {{ $unlim($maxProp) ? '∞' : $maxProp }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctProp >= 100 ? 'sub-progress-bar--full' : ($pctProp >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctProp }}%"></div>
                                            </div>
                                        </div>
                                        @php $usedTen = getExistingTenant(auth()->id()); $maxTen = $userPlan->max_tenant; $pctTen = $maxTen > 0 ? min(100, round($usedTen/$maxTen*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Tenants</span>
                                                <span class="sub-usage-count">{{ $usedTen }} / {{ $unlim($maxTen) ? '∞' : $maxTen }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctTen >= 100 ? 'sub-progress-bar--full' : ($pctTen >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctTen }}%"></div>
                                            </div>
                                        </div>
                                    @endif

                                    {{-- Maintainers --}}
                                    @if ($userPlan->max_maintainer == -1)
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">{{ __('Caretakers') }}</span>
                                                <span class="sub-usage-count">{{ getExistingMaintainers(auth()->id()) }} / ∞</span>
                                            </div>
                                            <div class="sub-progress"><div class="sub-progress-bar sub-progress-bar--unlim"></div></div>
                                        </div>
                                    @else
                                        @php $usedM = getExistingMaintainers(auth()->id()); $maxM = $userPlan->max_maintainer; $pctM = $maxM > 0 ? min(100, round($usedM/$maxM*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">{{ __('Caretakers') }}</span>
                                                <span class="sub-usage-count">{{ $usedM }} / {{ $maxM }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctM >= 100 ? 'sub-progress-bar--full' : ($pctM >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctM }}%"></div>
                                            </div>
                                        </div>
                                    @endif

                                    {{-- Invoices --}}
                                    @if ($userPlan->max_invoice == -1)
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Invoices</span>
                                                <span class="sub-usage-count">{{ getExistingInvoice(auth()->id()) }} / ∞</span>
                                            </div>
                                            <div class="sub-progress"><div class="sub-progress-bar sub-progress-bar--unlim"></div></div>
                                        </div>
                                    @else
                                        @php $usedI = getExistingInvoice(auth()->id()); $maxI = $userPlan->max_invoice; $pctI = $maxI > 0 ? min(100, round($usedI/$maxI*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Invoices</span>
                                                <span class="sub-usage-count">{{ $usedI }} / {{ $maxI }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctI >= 100 ? 'sub-progress-bar--full' : ($pctI >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctI }}%"></div>
                                            </div>
                                        </div>
                                    @endif

                                    {{-- Auto Invoices --}}
                                    @if ($userPlan->max_auto_invoice == -1)
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Auto Invoices</span>
                                                <span class="sub-usage-count">{{ getExistingAutoInvoice(auth()->id()) }} / ∞</span>
                                            </div>
                                            <div class="sub-progress"><div class="sub-progress-bar sub-progress-bar--unlim"></div></div>
                                        </div>
                                    @else
                                        @php $usedA = getExistingAutoInvoice(auth()->id()); $maxA = $userPlan->max_auto_invoice; $pctA = $maxA > 0 ? min(100, round($usedA/$maxA*100)) : 0; @endphp
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">Auto Invoices</span>
                                                <span class="sub-usage-count">{{ $usedA }} / {{ $maxA }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctA >= 100 ? 'sub-progress-bar--full' : ($pctA >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctA }}%"></div>
                                            </div>
                                        </div>
                                    @endif
                                    {{-- Marketplace Listings --}}
                                    @php
                                        $owner = \App\Models\Owner::where('user_id', Auth::id())->firstOrFail();
                                        $usedProds = \App\Models\Product::where('owner_user_id', $owner->id)->count(); $maxProds = $userPlan->max_marketplace_listings; $pctProds = $maxProds > 0 ? min(100, round($usedProds/$maxProds*100)) : 0; 
                                    @endphp
                                    @if ($userPlan->max_marketplace_listings== 0)
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">{{ __('Marketplace listings') }}</span>
                                                <span class="sub-usage-count"> {{ $usedProds }} / ∞</span>
                                            </div>
                                            <div class="sub-progress"><div class="sub-progress-bar sub-progress-bar--unlim"></div></div>
                                        </div>
                                    @else
                                        <div class="sub-usage-row">
                                            <div class="sub-usage-row-head">
                                                <span class="sub-usage-label">{{ __('Marketplace listings') }}</span>
                                                <span class="sub-usage-count">{{ $usedProds }} / {{ $maxProds }}</span>
                                            </div>
                                            <div class="sub-progress">
                                                <div class="sub-progress-bar {{ $pctProds >= 100 ? 'sub-progress-bar--full' : ($pctProds >= 80 ? 'sub-progress-bar--warn' : '') }}" style="width:{{ $pctProds }}%"></div>
                                            </div>
                                        </div>
                                    @endif
                                    {{-- Feature flags --}}
                                    @if ($userPlan->ticket_support == ACTIVE)
                                        <div class="sub-feature-row">
                                            <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                                <path d="M2.5 6.5L5.2 9.5L10.5 3.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            </svg>
                                            {{ __('Ticket support included') }}
                                        </div>
                                    @endif

                                    @if ($userPlan->notice_support == ACTIVE)
                                        <div class="sub-feature-row">
                                            <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                                <path d="M2.5 6.5L5.2 9.5L10.5 3.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            </svg>
                                            {{ __('Notice support included') }}
                                        </div>
                                    @endif

                                </div>
                            </div>

                            {{-- Dates --}}
                            <div class="sub-dates">
                                <div class="sub-date-item">
                                    <p class="sub-date-label">{{ __('Plan started') }}</p>
                                    <span class="sub-date-value">{{ $userPlan->start_date ? \Carbon\Carbon::parse($userPlan->start_date)->format('j M Y') : '—' }}</span>
                                </div>
                                <div class="sub-date-item">
                                    <p class="sub-date-label">{{ $planOpenEnded ? __('Ends') : ($planExpired ? __('Plan ended') : __('Plan expires')) }}</p>
                                    <span class="sub-date-value">{{ $planOpenEnded ? __('No end date — runs until you switch') : ($userPlan->end_date ? \Carbon\Carbon::parse($userPlan->end_date)->format('j M Y') : '—') }}</span>
                                </div>
                            </div>

                            {{-- A switch the owner scheduled for when the paid period ends (PlanChangeService). --}}
                            @if (!empty($scheduledChange))
                                <div style="margin:0 20px 14px; padding:12px 14px; border-radius:10px; background:#FFFBEB; border:0.5px solid #FDE68A; display:flex; gap:12px; align-items:center; justify-content:space-between; flex-wrap:wrap;">
                                    <span style="font-size:12px; color:#92400E; line-height:1.5;">
                                        {{ __('Scheduled: you move to the :plan plan on :date, when this paid period ends.', ['plan' => $scheduledChange->package_name, 'date' => \Carbon\Carbon::parse($scheduledChange->effective_at)->format('j M Y')]) }}
                                    </span>
                                    <form method="POST" action="{{ route('owner.subscription.scheduled.cancel') }}" style="margin:0;"
                                          data-cs-confirm="{{ __('Your current plan stays, and the switch on that date is cancelled.') }}"
                                          data-cs-confirm-title="{{ __('Keep your current plan?') }}"
                                          data-cs-confirm-ok="{{ __('Yes, keep it') }}">
                                        @csrf
                                        <button type="submit" class="sub-btn sub-btn--ghost">{{ __('Keep my current plan') }}</button>
                                    </form>
                                </div>
                            @endif

                            {{-- Footer --}}
                            <div class="sub-card-footer">
                                @php $canOfferRenew = ($userPlan->pricing_model ?? '') === 'subscription' && ! $planIsTrial; @endphp
                                <span style="font-size:12px; color:var(--gray-500);">
                                    {{ $canOfferRenew ? __('Renew your plan, or switch to another.') : ($planIsTrial ? __('Choose a plan to carry on after your trial.') : __('Switch plan anytime.')) }}
                                </span>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    {{-- Renew: reuse the current plan → straight to the (bundled) checkout,
                                         skipping plan selection. Only for paid subscription plans, and only
                                         enabled once the plan is close to / past expiry (greyed while there's
                                         still plenty of time — nothing to renew yet). --}}
                                    @if ($canOfferRenew)
                                        @php
                                            $renewExpiry   = \Carbon\Carbon::parse($userPlan->end_date)->startOfDay();
                                            $renewDaysLeft = now()->startOfDay()->diffInDays($renewExpiry, false);
                                            $canRenew      = $renewDaysLeft <= (int) getOption('plan_expiry_notice_days', 3);
                                        @endphp
                                        @if ($canRenew)
                                            <a href="{{ route('owner.subscription.index', ['id' => $userPlan->package_id, 'duration_type' => $userPlan->duration_type ?? 1, 'quantity' => $userPlan->quantity ?? 1]) }}"
                                               class="sub-btn sub-btn--primary" style="text-decoration:none;">
                                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                    <polyline points="23 4 23 10 17 10"/>
                                                    <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
                                                </svg>
                                                {{ __('Renew') }}
                                            </a>
                                        @else
                                            <button type="button" class="sub-btn sub-btn--primary" disabled
                                                    style="opacity:.45; cursor:not-allowed;"
                                                    title="{{ __('Available when your plan is close to expiring.') }}">
                                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                    <polyline points="23 4 23 10 17 10"/>
                                                    <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
                                                </svg>
                                                {{ __('Renew') }}
                                            </button>
                                        @endif
                                    @endif
                                    <button type="button" class="sub-btn sub-btn--ghost" id="chooseAPlan">
                                        <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                            <path d="M6.5 2V11M2 6.5H11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                        </svg>
                                        {{ $planIsTrial ? __('Choose a plan') : __('Choose another plan') }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- ── Billing breakdown — branches on the owner's pricing model ── --}}
                        @php
                            $isTx = $isTransactionMode ?? false;
                            $st = $moduleInvoiceStatus ?? null;
                            $stMap = [
                                'overdue' => ['Overdue', '#fef2f2', '#b91c1c'],
                                'partially_paid' => ['Partially recovered', '#fffbeb', '#b45309'],
                                'pending' => [$isTx ? 'Recovers from rent' : 'Due this month', '#eff6ff', '#1d4ed8'],
                                'paid' => [$isTx ? 'Recovered' : 'Paid', '#f0fdf4', '#15803d'],
                            ];
                            $rate = rtrim(rtrim(number_format($rentCommissionRate ?? 1, 2), '0'), '.');
                        @endphp
                        @php $billingIdle = ! $isTx && $planExpired; @endphp
                        @unless (! $isTx && $planIsTrial)
                        @php
                            // Shared numbers for the billing card.
                            $planYearly  = $userPlan->duration_type != PACKAGE_DURATION_TYPE_MONTHLY;
                            // A yearly plan's price is for 12 months; this card is a MONTHLY picture.
                            $planMonthly = $planYearly ? round($packageAmount / 12, 2) : $packageAmount;
                            $sbTotal     = $planMonthly + (float) $moduleCosts['total'];
                            $sbRenewUrl  = ($billingIdle && $canOfferRenew)
                                ? route('owner.subscription.index', ['id' => $userPlan->package_id, 'duration_type' => $userPlan->duration_type ?? 1, 'quantity' => $userPlan->quantity ?? 1])
                                : null;
                            // Icon by module type (water / gas / lock; a chip for anything else).
                            $sbModIcon = function ($name) {
                                $n = strtolower((string) $name);
                                $path = str_contains($n, 'gas') ? '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.07-2.14-.22-4.05 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.43-2.29 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>'
                                    : (str_contains($n, 'lock') ? '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>'
                                    : (str_contains($n, 'water') ? '<path d="M12 2.7c3.5 4 6 7.4 6 10.3a6 6 0 0 1-12 0c0-2.9 2.5-6.3 6-10.3z"/>'
                                    : '<rect x="5" y="5" width="14" height="14" rx="2"/><path d="M9 1v4M15 1v4M9 19v4M15 19v4M1 9h4M1 15h4M19 9h4M19 15h4"/>'));
                                return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
                            };
                            $sbMoney = function ($n) {
                                [$w, $c] = explode('.', number_format((float) $n, 2));
                                return '<span class="sb-cur">KES</span>' . e($w) . '<span class="sb-cents">.' . e($c) . '</span>';
                            };
                        @endphp
                        <div class="sub-card sb">
                            {{-- Head --}}
                            <div class="sb-head">
                                <div>
                                    <p class="sb-eyebrow">{{ $isTx ? __('Transaction pricing') : ($billingIdle ? __('Renewal') : __('Billing')) }}</p>
                                    <h3 class="sb-title">{{ $isTx ? __('How you’re billed') : ($billingIdle ? __('If you renew') : __('Monthly billing')) }}</h3>
                                    <p class="sb-sub">
                                        @if ($isTx)
                                            {{ __('No fixed subscription — Centresidence takes a small fee from each rent payment you collect.') }}
                                        @elseif ($billingIdle)
                                            {{ __('Your plan has ended, so nothing is being billed. This is what renewing it costs each month.') }}
                                        @else
                                            {{ __('Your plan plus any smart modules deployed on your properties.') }}
                                        @endif
                                    </p>
                                </div>
                                @if ($st && isset($stMap[$st]))
                                    <span class="sb-pill" style="background:{{ $stMap[$st][1] }};color:{{ $stMap[$st][2] }};">{{ __($stMap[$st][0]) }}</span>
                                @else
                                    <span class="sb-pill">{{ now()->translatedFormat('F Y') }}</span>
                                @endif
                            </div>

                            @if ($isTx)
                                {{-- Summary --}}
                                <div class="sb-hero">
                                    <div>
                                        <p class="sb-hero-label">{{ __('Platform fee') }}</p>
                                        <div class="sb-amount">{{ $rate }}%<span class="sb-per">{{ __('of each rent payment') }}</span></div>
                                        <div class="sb-hero-meta">{{ __('Rent is collected into your Centresidence wallet; you withdraw it.') }}</div>
                                    </div>
                                </div>
                                {{-- Breakdown --}}
                                <div class="sb-lines">
                                    <div class="sb-line">
                                        <span class="sb-ico"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg></span>
                                        <div class="sb-line-text"><b>{{ __('Transaction fee') }}</b><small>{{ __('Per rent payment collected') }}</small></div>
                                        <span class="sb-line-amt">{{ $rate }}%</span>
                                    </div>
                                    @if ($moduleCosts['has_modules'])
                                        <p class="sb-group">{{ __('Infrastructure · recovered from rent') }}</p>
                                        @foreach ($moduleCosts['lines'] as $line)
                                            <div class="sb-line">
                                                <span class="sb-ico sb-ico--mod">{!! $sbModIcon($line['module_name']) !!}</span>
                                                <div class="sb-line-text"><b>{{ $line['module_name'] }}</b><small>{{ ucwords(str_replace('_', ' ', $line['component_name'])) }} · × {{ $line['device_count'] }}</small></div>
                                                <span class="sb-line-amt">{!! $sbMoney($line['subtotal']) !!}</span>
                                            </div>
                                        @endforeach
                                    @endif
                                </div>
                                @if ($moduleCosts['has_modules'])
                                    <div class="sb-total"><span>{{ __('Recovered from rent / month') }}</span><b>{!! $sbMoney($moduleCosts['total']) !!}</b></div>
                                    <p class="sb-note"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>{{ __('Deducted from your rent within your deduction cap — never billed as a separate monthly fee.') }} <a href="{{ route('owner.financing.deductions') }}">{{ __('See Rent & deductions') }}</a></span></p>
                                @else
                                    <p class="sb-note"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>{{ __('No smart modules deployed yet. When you add them, their infrastructure cost is recovered from rent — shown here and on Rent & deductions.') }}</span></p>
                                @endif
                            @else
                                {{-- Summary: the monthly figure, with the way back when the plan has ended --}}
                                <div class="sb-hero">
                                    <div>
                                        <p class="sb-hero-label">{{ $billingIdle ? __('Monthly total if you renew') : __('Estimated monthly total') }}</p>
                                        <div class="sb-amount">{!! $sbMoney($sbTotal) !!}<span class="sb-per">/ {{ __('month') }}</span></div>
                                        <div class="sb-hero-meta">
                                            {{ $userPlan->name }} ·
                                            {{ $planYearly ? __('KES :y billed yearly', ['y' => number_format($packageAmount, 2)]) : __('billed monthly') }}
                                        </div>
                                    </div>
                                    @if ($sbRenewUrl)
                                        <div class="sb-hero-cta">
                                            <a href="{{ $sbRenewUrl }}" class="sub-btn sub-btn--primary" style="text-decoration:none;">{{ __('Renew this plan') }}</a>
                                            <a href="{{ route('owner.subscription.index', ['current_plan' => 'no']) }}" class="sub-btn sub-btn--ghost" style="text-decoration:none;">{{ __('Compare plans') }}</a>
                                        </div>
                                    @endif
                                </div>
                                {{-- Breakdown --}}
                                <div class="sb-lines">
                                    <div class="sb-line">
                                        <span class="sb-ico"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V8l7-5 7 5v13"/><path d="M9 21v-6h6v6"/></svg></span>
                                        <div class="sb-line-text"><b>{{ __('Subscription plan') }}</b><small>{{ $userPlan->name }} · {{ $planYearly ? __('yearly, shown per month') : __('monthly') }}</small></div>
                                        <span class="sb-line-amt">{!! $sbMoney($planMonthly) !!}</span>
                                    </div>
                                    @if ($moduleCosts['has_modules'])
                                        <p class="sb-group">{{ __('Smart modules') }}</p>
                                        @foreach ($moduleCosts['lines'] as $line)
                                            <div class="sb-line">
                                                <span class="sb-ico sb-ico--mod">{!! $sbModIcon($line['module_name']) !!}</span>
                                                <div class="sb-line-text"><b>{{ $line['module_name'] }}</b><small>{{ ucwords(str_replace('_', ' ', $line['component_name'])) }} · × {{ $line['device_count'] }}</small></div>
                                                <span class="sb-line-amt">{!! $sbMoney($line['subtotal']) !!}</span>
                                            </div>
                                        @endforeach
                                    @endif
                                </div>
                                <p class="sb-note"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>
                                    @if ($moduleCosts['has_modules'])
                                        {{ __('A projection of your current setup’s monthly cost — it moves with the number of active devices. It isn’t a charge; issued bills appear below.') }}
                                    @else
                                        {{ __('Deploy smart modules (water, gas, locks) to earn more from your units — any subscription-billed module costs will appear here.') }}
                                    @endif
                                </span></p>

                                {{-- Outstanding module-infrastructure bill — payable now via M-Pesa. --}}
                                @if (($infraOutstanding ?? 0) > 0)
                                    @php $ovd = ($moduleInvoiceStatus ?? null) === 'overdue'; $cnt = (int) ($infraOutstandingCount ?? 0); @endphp
                                    <div class="sb-infra" style="padding:14px;border:0.5px solid {{ $ovd ? '#F5C4B3' : '#FAD9A0' }};background:{{ $ovd ? '#FCEBEB' : '#FEF9EE' }};border-radius:10px;">
                                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                                            <div style="min-width:0;">
                                                <div style="font-size:13px;font-weight:600;color:{{ $ovd ? '#A32D2D' : '#854F0B' }};">
                                                    {{ $ovd ? __('Infrastructure bill overdue') : __('Infrastructure bill due') }}
                                                </div>
                                                <p style="font-size:11.5px;color:#6b7280;margin:4px 0 0;max-width:50ch;">
                                                    @if($cnt > 0){{ __('Outstanding from') }} {{ $cnt }} {{ $cnt === 1 ? __('issued bill') : __('issued bills') }} — @endif{{ __('payable now. This is your deployed smart-module infrastructure, billed separately from your plan; it can differ from the estimate above, which reflects your current devices.') }}
                                                    {{ $ovd ? __('Settle to restore full access.') : __('Settle to keep full access.') }}
                                                </p>
                                            </div>
                                            <div style="font-size:16px;font-weight:700;color:{{ $ovd ? '#A32D2D' : '#854F0B' }};white-space:nowrap;">KES {{ number_format((float) $infraOutstanding, 2) }}</div>
                                        </div>
                                        @if (empty($infraBundlesWithPlan))
                                            {{-- Yearly / plan-less owners pay infra standalone. --}}
                                            <form method="POST" action="{{ route('owner.infra-bill.pay') }}" style="margin-top:12px;">
                                                @csrf
                                                <button type="submit" style="display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border:none;border-radius:7px;background:{{ $ovd ? '#A32D2D' : '#854F0B' }};color:#fff;font-size:13px;font-weight:600;cursor:pointer;">
                                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
                                                    {{ __('Pay via M-Pesa') }}
                                                </button>
                                            </form>
                                        @else
                                            {{-- Monthly owners: this is bundled into the plan renewal — one payment. --}}
                                            <p style="font-size:11.5px;color:#6b7280;margin:12px 0 0;display:inline-flex;align-items:center;gap:6px;">
                                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="{{ $ovd ? '#A32D2D' : '#854F0B' }}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
                                                {{ __('Included automatically when you renew your plan — no separate payment needed.') }}
                                            </p>
                                        @endif
                                    </div>
                                @endif
                            @endif
                        </div>

                        @endunless

                        {{-- ── Cancel Zone ── only while there's a live plan to cancel (cancel() only ends an
                             unexpired plan; on an ended plan the button did nothing). Copy says what really
                             happens — nothing is deleted. --}}
                        @unless ($planExpired || $planIsTrial || ($userPlan->pricing_model ?? '') === 'free')
                        @php
                            $czCap = freeTierUnitCap(); $czTx = ($userPlan->pricing_model ?? '') === 'transaction';
                            // An active financing facility locks the owner on Transaction (repaid from rent at source).
                            $czLocked = $czTx && app(\App\Centresidence\Services\PaymentModeService::class)->hasActiveFacility((int) auth()->id());
                        @endphp
                        <div class="sub-cancel-zone">
                            <p class="sub-cancel-zone-head">
                                <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
                                    <path d="M7 1L13 12H1L7 1Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                                    <path d="M7 5.5V8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                                    <circle cx="7" cy="10" r=".6" fill="currentColor"/>
                                </svg>
                                {{ $czTx ? __('Leave the Transaction plan') : __('Cancel subscription') }}
                            </p>
                            @unless ($czLocked)
                            <p>
                                {{ __('Cancelling ends this plan today. Nothing is deleted — your properties, tenants, invoices and history stay.') }}
                                @if ($czCap !== null && $czCap !== PHP_INT_MAX)
                                    {{ __('Within the Free plan’s :c units you carry on under Free terms; above that you get :g days’ grace, then the account pauses until you choose a plan.', ['c' => $czCap, 'g' => app(\App\Services\OwnerStandingService::class)->graceDays()]) }}
                                @else
                                    {{ __('You carry on under Free terms.') }}
                                @endif
                            </p>
                            @endunless
@if ($czLocked)
                                <p style="margin:0;font-weight:500;color:var(--gray-700,#374151);">{{ __('You have an active financing facility, so you stay on the Transaction plan until it’s repaid — repayments come from your rent at source.') }} <a href="{{ route('owner.financing.deductions') }}" style="color:#1d4ed8;font-weight:500;">{{ __('See Rent & deductions') }}</a></p>
                            @else
                                                        <form action="{{ route('owner.subscription.cancel') }}" method="post">
                                @csrf
                                <button type="button" class="sub-btn sub-btn--danger subscriptionCancel">
                                    {{ $czTx ? __('Leave the Transaction plan') : __('Cancel my subscription') }}
                                </button>
                            </form>
                            @endif
                        </div>
                        @endunless

                    @else

                        {{-- ── No Plan State ── --}}
                        <div class="sub-card">
                            <div class="sub-empty">
                                <div class="sub-empty-icon">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
                                        <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z" fill="currentColor"/>
                                    </svg>
                                </div>
                                @php $ft = app(\App\Services\SubscriptionService::class)->freeTerms(); @endphp
                                @if ($ft['on'] && ! $ft['over'])
                                    <h3>{{ __('You’re on Free terms') }}</h3>
                                    <p>{{ $ft['cap'] ? __('Up to :c units — you have :u.', ['c' => $ft['cap'], 'u' => $ft['units']]) : __('No unit limit.') }}<br>{{ __('Rent comes straight to your own account. Choose a plan when you need more.') }}</p>
                                @elseif ($ft['on'])
                                    <h3>{{ __('Over the Free plan’s limit') }}</h3>
                                    <p>{{ __('You have :u units; Free covers :c.', ['u' => $ft['units'], 'c' => $ft['cap']]) }}<br>{{ __('Choose a plan, or the Transaction plan (no upfront payment), to keep adding units.') }}</p>
                                @else
                                    <h3>{{ __('No Active Subscription') }}</h3>
                                    <p>{{ __('Choose a plan to unlock properties, tenants, invoicing, and more.') }}</p>
                                @endif
                                <button type="button" class="sub-btn sub-btn--primary" id="chooseAPlan">
                                    <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                        <path d="M6.5 2V11M2 6.5H11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                    {{ ($ft['on'] && ! $ft['over']) ? __('See plans') : __('Choose a Plan') }}
                                </button>
                            </div>
                        </div>

                    @endif
                </div>

                {{-- ── RIGHT: Help/Info Sidebar ── --}}
                <div>
                    <div class="sub-info-card">
                        <div class="sub-info-head">
                            <p class="sub-info-head-title">About Your Subscription</p>
                        </div>
                        <div class="sub-info-body">
                            <div class="sub-info-row">
                                <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                    <circle cx="6.5" cy="6.5" r="5.5" stroke="currentColor" stroke-width="1.5"/>
                                    <path d="M6.5 5.5V9.5M6.5 3.5V4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                                </svg>
                                <span>Progress bars turn <strong style="color:#F59E0B">amber</strong> at 80% and <strong style="color:var(--red)">red</strong> when a limit is reached.</span>
                            </div>
                            <div class="sub-info-row">
                                <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                    <path d="M1.5 6.5L4.5 9.5L11.5 2.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                <span>Unlimited items (∞) are shown with a solid green bar.</span>
                            </div>
                            <div class="sub-info-row">
                                <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                    <rect x="1.5" y="3" width="10" height="7.5" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                                    <path d="M1.5 5.5H11.5" stroke="currentColor" stroke-width="1.5"/>
                                </svg>
                                <span>Upgrades take effect immediately. Your billing date stays the same.</span>
                            </div>
                            <div class="sub-info-row">
                                <svg width="13" height="13" viewBox="0 0 13 13" fill="none">
                                    <path d="M6.5 1.5v2M6.5 9.5v2M1.5 6.5h2M9.5 6.5h2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                                    <circle cx="6.5" cy="6.5" r="3" stroke="currentColor" stroke-width="1.5"/>
                                </svg>
                                <span>Need help choosing? Contact support and we'll recommend the right plan for your portfolio size.</span>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            {{-- /sub-layout --}}

        </div>
    </div>
</div>

@if (!is_null(request()->id) && !empty($gateways ?? null))
    <input type="hidden" id="requestPlanId" value="{{ request()->id }}">
    <input type="hidden" id="gatewayResponse" value="{{ $gateways }}">
@endif
<input type="hidden" id="requestCurrentPlan" value="{{ request()->current_plan }}">

@endsection

@push('script')
    <script src="{{ asset('assets/js/custom/owner-subscription.js') }}?v={{ @filemtime(public_path('assets/js/custom/owner-subscription.js')) }}"></script>
@endpush