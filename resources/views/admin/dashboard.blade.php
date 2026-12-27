@extends('admin.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container">

@php
    // currencyPrice(0) returns a bare 0 (it treats 0 as null): keep money looking like money here.
    $cp = fn ($v) => (float) $v != 0 ? currencyPrice($v) : (getCurrencyPlacement() == 'after' ? '0.00 ' . getCurrencySymbol() : getCurrencySymbol() . '0.00');
    $adUser  = auth()->user();
    $adFirst = trim($adUser->first_name ?? '');
    if ($adFirst === '' || in_array(strtolower(rtrim($adFirst, '.')), ['mr','mrs','ms','miss','dr','eng','prof','rev','hon','sir','madam','mx'], true)) {
        $adFirst = trim(($adUser->first_name ?? '') . ' ' . ($adUser->last_name ?? '')) ?: __('there');
    }
    $adHour  = (int) now()->format('G');
    $adGreet = $adHour < 12 ? __('Good morning') : ($adHour < 17 ? __('Good afternoon') : __('Good evening'));
    $adOcc   = $totalUnit > 0 ? (int) min(100, round(($totalTenant / $totalUnit) * 100)) : 0;
    $adWaiting = count($attention);

    $spark = function (array $vals) {
        $n = count($vals); $max = max($vals ?: [0]) ?: 1;
        $pts = [];
        foreach ($vals as $i => $v) {
            $x = $n > 1 ? round($i * (120 / ($n - 1)), 1) : 0;
            $y = round(30 - ($v / $max) * 26, 1);
            $pts[] = "$x,$y";
        }
        return ['line' => implode(' ', $pts), 'area' => '0,34 ' . implode(' ', $pts) . ' 120,34'];
    };

    $signDelta   = $signups['this_month'] - $signups['last_month'];
    $setupPct    = $totalOwner > 0 ? (int) min(100, round(($ownersFullySetup / $totalOwner) * 100)) : 0;
    $payoutTotal = $ownerPendingAmount + (float) $affiliatePendingAmount;
    $payoutCount = $ownerPendingCount + (int) $affiliatePendingCount;

    $kpis = [
        ['key' => 'exp', 'icon' => 'ri-money-dollar-circle-fill', 'label' => __('Earned this month'),
         'value' => $cp($earnings['total_month']),
         'sub' => __(':a all-time across every stream', ['a' => $cp($earnings['total_all'])]),
         'spark' => $spark(array_column($earningsTrend, 'total'))],
        ['key' => 'col', 'icon' => 'ri-user-add-fill', 'label' => __('New accounts'),
         'value' => number_format($signups['this_month']),
         'sub' => $signDelta === 0 ? __('Same as last month') : ($signDelta > 0 ? __('+:n vs last month', ['n' => $signDelta]) : __(':n vs last month', ['n' => $signDelta])),
         'warn' => $signDelta < 0,
         'spark' => $spark(array_column($signups['trend'], 'count'))],
        ['key' => 'occ', 'icon' => 'ri-checkbox-circle-fill', 'label' => __('Owners collecting rent'),
         'value' => $setupPct . '%',
         'sub' => __(':n of :t owners fully set up', ['n' => $ownersFullySetup, 't' => $totalOwner]),
         'dots' => [$ownersFullySetup, $totalOwner]],
        ['key' => 'out', 'icon' => 'ri-bank-card-fill', 'label' => __('Payouts waiting'),
         'value' => $cp($payoutTotal),
         'sub' => $payoutCount > 0
             ? __(':o owner · :a affiliate', ['o' => $ownerPendingCount, 'a' => (int) $affiliatePendingCount])
             : __('Nothing waiting'),
         'warn' => $payoutCount > 0,
         'ok' => $payoutCount === 0,
         'link' => $payoutCount > 0 ? route('admin.wallet.commissions') : null],
    ];

    $streamMax = max(array_map(fn ($s) => (float) $s['all'], $earnings['streams']) ?: [0]) ?: 1;
    $signMax   = max(array_column($signups['trend'], 'count') ?: [0]) ?: 1;
    $planMax   = (int) ($ownersByPackage->max('c') ?: 1);
@endphp

{{-- ══ Personal hero: greeting + the platform at a glance, earnings on the glass panel ══ --}}
<div class="dh-hero has-photo mb-4">
    <div class="dh-slide is-on" style="background-image:url('{{ asset('assets/images/storefront-cover.jpg') }}');"></div>
    <div class="dh-hero__shade"></div>
    <div class="dh-hero__body">
        <div class="dh-hero__main">
            <div class="dh-hero__eyebrow">{{ __('Welcome back, :n', ['n' => $adFirst]) }} · {{ now()->format('l, j F') }}</div>
            <h2 class="dh-hero__title">{{ $adGreet }}, {{ $adFirst }}</h2>
            <p class="dh-hero__sub">
                @if ($adWaiting)
                    {{ trans_choice('Here’s the platform today. :n thing is waiting on you.|Here’s the platform today. :n things are waiting on you.', $adWaiting, ['n' => $adWaiting]) }}
                @else
                    {{ __('Here’s the platform today. Nothing is waiting on you.') }}
                @endif
            </p>
            <div class="dh-hero__chips">
                <span class="dh-chip"><i class="ri-user-star-line"></i> {{ number_format($totalOwner) }} {{ Str::plural(__('owner'), $totalOwner) }}</span>
                <span class="dh-chip"><i class="ri-home-4-line"></i> {{ number_format($totalUnit) }} {{ Str::plural(__('home'), $totalUnit) }}</span>
                <span class="dh-chip"><i class="ri-group-line"></i> {{ number_format($totalTenant) }} {{ __('active tenants') }}</span>
                <span class="dh-chip dh-chip--{{ $adOcc >= 90 ? 'good' : ($adOcc >= 70 ? 'mid' : 'low') }}"><i class="ri-user-smile-line"></i> {{ $adOcc }}% {{ __('occupied') }}</span>
            </div>
        </div>
        <div class="dh-hero__side">
            <div class="dh-hero__wallet">
                <div class="dh-hero__label"><i class="ri-line-chart-line"></i> {{ __('Platform earnings · :m', ['m' => now()->format('F')]) }}</div>
                <div class="dh-hero__money">{{ $cp($earnings['total_month']) }}</div>
                <div class="dh-hero__fine">{{ __(':a all-time', ['a' => $cp($earnings['total_all'])]) }}</div>
            </div>
        </div>
    </div>
</div>

{{-- ══ The four questions an admin opens the dashboard for ══ --}}
<div class="kpi-scope">
    <span><i class="ri-global-line"></i> {{ __('The whole platform') }}</span>
    <em>{{ now()->format('F Y') }}</em>
</div>
<div class="row g-3 mb-4">
    @foreach ($kpis as $k)
        <div class="col-12 col-sm-6 col-xl-3">
            @if (!empty($k['link']))<a href="{{ $k['link'] }}" class="dh-btn text-decoration-none d-block h-100">@endif
            <div class="kpi kpi--{{ $k['key'] }} h-100">
                <div class="kpi__top">
                    <span class="kpi__icon"><i class="{{ $k['icon'] }}"></i></span>
                    <div style="min-width:0;">
                        <div class="kpi__label">{{ $k['label'] }}</div>
                        <div class="kpi__value">{{ $k['value'] }}</div>
                        <div class="kpi__sub {{ !empty($k['warn']) ? 'is-warn' : '' }} {{ !empty($k['ok']) ? 'is-ok' : '' }}">{{ $k['sub'] }}</div>
                    </div>
                </div>
                @if (!empty($k['spark']))
                    <svg class="kpi__spark" viewBox="0 0 120 34" preserveAspectRatio="none" aria-hidden="true">
                        <polygon points="{{ $k['spark']['area'] }}" class="kpi__area"/>
                        <polyline points="{{ $k['spark']['line'] }}" class="kpi__line"/>
                    </svg>
                @elseif (!empty($k['dots']))
                    @php [$on, $all] = $k['dots']; $shown = min($all, 40); @endphp
                    <div class="kpi__units" title="{{ $on }}/{{ $all }}">
                        @for ($u = 0; $u < $shown; $u++)
                            <span class="{{ $u < round($on * $shown / max($all, 1)) ? 'on' : '' }}"></span>
                        @endfor
                    </div>
                @endif
            </div>
            @if (!empty($k['link']))</a>@endif
        </div>
    @endforeach
</div>

{{-- ══ Waiting on you: the sidebar's own counts, as square bands ══ --}}
@if ($adWaiting)
    <div class="ad-attn mb-4">
        <div class="ad-attn__head"><i class="ri-notification-3-line"></i> {{ __('Waiting on you') }}</div>
        @foreach ($attention as $a)
            <a href="{{ $a['url'] }}" class="ad-attn__row ad-attn__row--{{ $a['tone'] }} dh-btn">
                <i class="{{ $a['icon'] }}"></i>
                <span><b>{{ number_format($a['count']) }}</b> {{ $a['label'] }}</span>
                @if ($a['key'] === 'affiliate_withdrawals' && $affiliatePendingAmount > 0)
                    <em>{{ $cp($affiliatePendingAmount) }}</em>
                @elseif ($a['key'] === 'owner_withdrawals' && $ownerPendingAmount > 0)
                    <em>{{ $cp($ownerPendingAmount) }}</em>
                @endif
                <span class="ad-attn__go">{{ __('Open') }} ›</span>
            </a>
        @endforeach
    </div>
@endif

{{-- ══ Revenue streams · New accounts · Quick actions ══ --}}
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="dash-card h-100">
            <div class="dash-card__head d-flex align-items-center justify-content-between">
                <span>{{ __('Revenue streams') }}</span>
                <span class="dash-card__meta">{{ now()->format('F') }} · {{ __('all-time') }}</span>
            </div>
            @foreach ($earnings['streams'] as $key => $st)
                <div class="ad-stream ad-stream--{{ $st['accent'] }}">
                    <span class="ad-stream__ic"><i class="{{ $st['icon'] }}"></i></span>
                    <span class="ad-stream__body">
                        <span class="ad-stream__top"><b>{{ $st['label'] }}</b><strong>{{ $cp($st['month']) }}</strong></span>
                        <span class="ad-stream__bar"><span style="width: {{ $st['all'] > 0 ? max(2, round($st['all'] / $streamMax * 100)) : 0 }}%;"></span></span>
                        <span class="ad-stream__note">{{ $st['note'] }}<em>{{ $cp($st['all']) }}</em></span>
                    </span>
                </div>
            @endforeach
        </div>
    </div>

    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="dash-card__head d-flex align-items-center justify-content-between">
                <span>{{ __('New accounts') }}</span>
                <span class="dash-card__meta">{{ __('Last 6 months') }}</span>
            </div>
            <div class="p-3 p-xl-4">
                <div class="ad-big">{{ number_format($signups['this_month']) }} <em>{{ __('this month') }}</em>
                    @if ($signDelta !== 0)
                        <span class="ad-delta {{ $signDelta > 0 ? 'is-up' : 'is-down' }}">{{ $signDelta > 0 ? '▲ +' . $signDelta : '▼ ' . $signDelta }} {{ __('vs last month') }}</span>
                    @endif
                </div>
                <div class="ad-bars">
                    @foreach ($signups['trend'] as $i => $t)
                        <div class="ad-bars__col {{ $loop->last ? 'is-now' : '' }}">
                            <b>{{ $t['count'] }}</b>
                            <span class="ad-bars__bar" style="height: {{ $t['count'] > 0 ? max(4, round($t['count'] / $signMax * 100)) : 2 }}%;"></span>
                            <small>{{ $t['label'] }}</small>
                        </div>
                    @endforeach
                </div>
                <div class="ad-key">
                    <span><i class="is-now"></i>{{ __(':m so far', ['m' => now()->format('F')]) }}</span>
                    <span><i></i>{{ __('Earlier months') }}</span>
                </div>
                <div class="ad-roles__title">{{ __(':m by account type', ['m' => now()->format('F')]) }}</div>
                <div class="ad-roles">
                    @foreach ($signups['by_role'] as $r)
                        <span>{{ $r['label'] }} <b>{{ $r['count'] }}</b></span>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3">
        <div class="qa h-100">
            <div class="qa__title">{{ __('Quick actions') }}</div>
            <div class="qa__grid">
                <a href="{{ route('admin.owner.index') }}" class="qa__tile dh-btn"><i class="ri-user-star-line"></i>{{ __('Owners') }}</a>
                <a href="{{ route('admin.wallet.commissions') }}" class="qa__tile dh-btn"><i class="ri-bank-card-line"></i>{{ __('Withdrawals') }}</a>
                <a href="{{ route('admin.subscriptions.orders') }}" class="qa__tile dh-btn"><i class="ri-file-list-3-line"></i>{{ __('All orders') }}</a>
                <a href="{{ route('admin.packages.index') }}" class="qa__tile dh-btn"><i class="ri-vip-crown-2-line"></i>{{ __('Packages') }}</a>
                <a href="{{ route('admin.support.index') }}" class="qa__tile dh-btn"><i class="ri-customer-service-2-line"></i>{{ __('Support') }}</a>
                <a href="{{ route('admin.feature-announcements.index') }}" class="qa__tile dh-btn"><i class="ri-volume-up-line"></i>{{ __('Announce') }}</a>
                <a href="{{ route('admin.incidents.index') }}" class="qa__tile dh-btn"><i class="ri-error-warning-line"></i>{{ __('System health') }}</a>
                <a href="{{ route('admin.setting.general-setting') }}" class="qa__tile dh-btn"><i class="ri-settings-3-line"></i>{{ __('Settings') }}</a>
            </div>
        </div>
    </div>
</div>

{{-- ══ Recent activity · Pipeline & plans · Platform toolkit ══ --}}
<div class="row g-3">
    <div class="col-lg-4">
        <div class="dash-card h-100">
            <div class="dash-card__head d-flex align-items-center justify-content-between">
                <span>{{ __('Recent activity') }}</span>
            </div>
            @forelse ($activity as $ev)
                @if ($ev['url'])<a href="{{ $ev['url'] }}" class="act dh-btn text-decoration-none">@else<div class="act">@endif
                    <span class="act__ic act__ic--{{ $ev['kind'] }}"><i class="{{ $ev['icon'] }}"></i></span>
                    <span class="act__body">
                        <span class="act__t">{{ $ev['title'] }}</span>
                        <span class="act__s">{{ $ev['sub'] }}{{ $ev['sub'] ? ' · ' : '' }}{{ \Carbon\Carbon::parse($ev['at'])->diffForHumans() }}</span>
                    </span>
                    <span class="act__b act__b--{{ $ev['kind'] }}">{{ $ev['badge'] }}</span>
                @if ($ev['url'])</a>@else</div>@endif
            @empty
                <div class="text-center py-5" style="color:#9ca3af;font-size:14px;">{{ __('Nothing yet: activity shows up here as accounts join and plans are paid.') }}</div>
            @endforelse
        </div>
    </div>

    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="dash-card__head d-flex align-items-center justify-content-between">
                <span>{{ __('Pipeline & plans') }}</span>
                <span class="dash-card__meta">{{ __('Affiliates → owners → leads') }}</span>
            </div>
            <div class="p-3 p-xl-4">
                <div class="pc__stats ad-pipe">
                    <a href="{{ route('admin.academy.index') }}" class="dh-btn"><b>{{ $academyCertified }}</b>{{ __('Affiliates certified') }}<small>{{ __(':n in training', ['n' => $academyInTraining]) }}</small></a>
                    <a href="{{ route('admin.owner.index') }}" class="dh-btn"><b>{{ $ownersFullySetup }}</b>{{ __('Owners set up') }}<small>{{ __('of :n', ['n' => $totalOwner]) }}</small></a>
                    <a href="{{ route('admin.leads.index') }}" class="dh-btn"><b>{{ $pipelineLeads }}</b>{{ __('Leads') }}<small>{{ __('in the pipeline') }}</small></a>
                </div>
                <div class="ad-plans">
                    <div class="ad-plans__title">{{ __('Owners by plan') }}</div>
                    @forelse ($ownersByPackage as $pk)
                        <div class="ad-plan">
                            <span>{{ $pk->name }}</span><b>{{ $pk->c }}</b>
                            <span class="pc__bar"><span style="width: {{ round($pk->c / $planMax * 100) }}%;"></span></span>
                        </div>
                    @empty
                        <div style="color:#9ca3af;font-size:13px;">{{ __('No active plans yet.') }}</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3">
        <div class="tk h-100">
            <div class="tk__title">{{ __('Platform toolkit') }}</div>
            <a href="{{ route('admin.owner.index') }}" class="tk__row dh-btn"><i class="ri-building-2-line"></i>{{ __('Properties') }}<b>{{ number_format($totalProperty) }}</b></a>
            <div class="tk__row"><i class="ri-home-4-line"></i>{{ __('Units') }}<b>{{ number_format($totalUnit) }}</b></div>
            <div class="tk__row" title="{{ __('Self-registered tenants with no landlord') }}"><i class="ri-user-heart-line"></i>{{ __('Tenant Helpers') }}<b>{{ number_format($freeTenant) }}</b></div>
            <div class="tk__row" title="{{ __('Moved out or released from a landlord') }}"><i class="ri-user-shared-line"></i>{{ __('Standalone tenants') }}<b>{{ number_format($standaloneTenant) }}</b></div>
            <a href="{{ route('admin.affiliates.index') }}" class="tk__row dh-btn"><i class="ri-team-line"></i>{{ __('Affiliates') }}<b>{{ number_format($totalAffiliate) }}</b></a>
            <div class="tk__row"><i class="ri-user-settings-line"></i>{{ __('Caretakers') }}<b>{{ number_format($totalMaintainer) }}</b></div>
            <a href="{{ route('admin.centresidence.partners') }}" class="tk__row dh-btn"><i class="ri-bank-line"></i>{{ __('Finance partners') }}<b>{{ number_format($totalFinancePartner) }}</b></a>
            <button type="button" id="cleanup-btn" class="tk__cta border-0 w-100"><i class="ri-refresh-line"></i> {{ __('Clear caches') }}</button>
        </div>
    </div>
</div>

                </div>{{-- /.container --}}
            </div>{{-- /.page-content-wrapper --}}
        </div>{{-- /.container-fluid --}}
    </div>{{-- /.page-content --}}
</div>{{-- /.main-content --}}
@endsection

@push('style')
<style>
    /* Base card (the owner page defines it in its own styles; the kit adds the polish). */
    .dash-card { background: #fff; overflow: hidden; }
    .dash-card__meta { font-size: 12px; color: #64748b; }
</style>
@include('common.partials.dash-kit-style')
<style>
    /* ══ Admin-only pieces on the dashboard kit ══ */
    .kpi .kpi__sub.is-ok { color: #0F6E56; }
    /* Waiting on you: one card, square full-width bands inside it (sections, not cards in cards). */
    .ad-attn { border: 1px solid #F3D9B1; border-radius: 16px; overflow: hidden; background: #fff; }
    .ad-attn__head { padding: .75rem 1.1rem; font-weight: 800; font-size: 14px; color: #854F0B; background: #FDF4E7; display: flex; align-items: center; gap: 8px; }
    .ad-attn__row, .ad-attn__row:hover { display: flex; align-items: center; gap: 12px; padding: .7rem 1.1rem; border-top: 1px solid #f1f5f9; font-size: 13.5px; color: #10294D; text-decoration: none; }
    .ad-attn__row:hover { background: #F8FAFC; }
    .ad-attn__row > i { font-size: 18px; width: 22px; text-align: center; }
    .ad-attn__row--warn > i { color: #C2410C; }
    .ad-attn__row--bad > i { color: #B91C1C; }
    .ad-attn__row--info > i { color: #185FA5; }
    .ad-attn__row b { font-weight: 800; }
    .ad-attn__row em { font-style: normal; font-weight: 700; color: #854F0B; }
    .ad-attn__go { margin-left: auto; font-size: 12.5px; font-weight: 700; color: #185FA5; white-space: nowrap; }

    /* Revenue streams */
    .ad-stream { display: flex; gap: 12px; padding: .8rem 1.1rem; border-bottom: 1px solid #f1f5f9; }
    .ad-stream:last-child { border-bottom: 0; }
    .ad-stream__ic { flex: 0 0 34px; height: 34px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 17px; background: var(--st-bg); color: var(--st); }
    .ad-stream--blue   { --st: #185FA5; --st-bg: #E6F1FB; }
    .ad-stream--green  { --st: #0F6E56; --st-bg: #E1F5EE; }
    .ad-stream--amber  { --st: #B45309; --st-bg: #FDF0DC; }
    .ad-stream--teal   { --st: #0E7490; --st-bg: #E0F4F7; }
    .ad-stream--violet { --st: #534AB7; --st-bg: #EEEDFB; }
    .ad-stream__body { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 5px; }
    .ad-stream__top { display: flex; justify-content: space-between; gap: 8px; font-size: 13.5px; }
    .ad-stream__top b { color: #10294D; font-weight: 700; }
    .ad-stream__top strong { color: #0B1E3A; font-weight: 800; white-space: nowrap; }
    .ad-stream__bar { height: 5px; border-radius: 5px; background: #f1f5f9; overflow: hidden; }
    .ad-stream__bar span { display: block; height: 100%; border-radius: 5px; background: var(--st); }
    .ad-stream__note { display: flex; justify-content: space-between; gap: 8px; font-size: 11.5px; color: #64748b; }
    .ad-stream__note em { font-style: normal; font-weight: 600; color: #334155; white-space: nowrap; }

    /* New accounts */
    .ad-big { font-size: 30px; font-weight: 800; color: #0B1E3A; line-height: 1.1; display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px; }
    .ad-big em { font-style: normal; font-size: 12px; font-weight: 600; color: #94a3b8; text-transform: uppercase; letter-spacing: .04em; }
    .ad-delta { margin-left: auto; font-size: 12px; font-weight: 700; padding: 3px 9px; border-radius: 20px; }
    .ad-delta.is-up { color: #0F6E56; background: #E1F5EE; }
    .ad-delta.is-down { color: #993C1D; background: #FAECE7; }
    .ad-bars { display: flex; align-items: flex-end; gap: 10px; height: 150px; margin: 18px 0 14px; }
    .ad-bars__col { flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px; }
    .ad-bars__col b { font-size: 12px; color: #334155; }
    .ad-bars__bar { width: 100%; max-width: 44px; border-radius: 8px 8px 3px 3px; background: #C9DDF2; }
    .ad-bars__col.is-now .ad-bars__bar { background: linear-gradient(180deg, #185FA5 0%, #3B82C4 100%); }
    .ad-bars__col small { font-size: 11px; color: #94a3b8; text-transform: uppercase; }
    .ad-key { display: flex; gap: 16px; font-size: 12px; color: #64748b; margin-bottom: 14px; }
    .ad-key span { display: inline-flex; align-items: center; gap: 6px; }
    .ad-key i { width: 12px; height: 12px; border-radius: 3px; background: #C9DDF2; }
    .ad-key i.is-now { background: #185FA5; }
    .ad-roles__title { font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .05em; margin-bottom: 8px; }
    .ad-roles { display: flex; flex-wrap: wrap; gap: 6px; }
    .ad-roles span { font-size: 12px; color: #475569; background: #F8FAFC; border: 1px solid #e8edf3; border-radius: 20px; padding: 4px 10px; }
    .ad-roles b { color: #10294D; margin-left: 3px; }

    /* Pipeline & plans */
    .ad-pipe > a, .ad-pipe > a:hover { flex: 1; background: #F5F8FC; border-radius: 12px; padding: 10px 12px; font-size: 12px; text-decoration: none; color: #64748b; display: flex; flex-direction: column; }
    .ad-pipe > a:hover { background: #EAF2FB; }
    .ad-pipe b { font-size: 20px; }
    .ad-pipe small { font-size: 11px; color: #94a3b8; margin-top: 2px; }
    .ad-plans { margin-top: 18px; }
    .ad-plans__title { font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .05em; margin-bottom: 8px; }
    .ad-plan { display: grid; grid-template-columns: 1fr auto; gap: 4px 8px; font-size: 13px; color: #10294D; margin-bottom: 10px; }
    .ad-plan b { font-weight: 800; }
    .ad-plan .pc__bar { grid-column: 1 / -1; margin: 0; }
</style>
@endpush

@push('script')
<script>
    document.getElementById('cleanup-btn').addEventListener('click', function () {
        csConfirm({
            title: @json(__('Clear the system caches?')),
            message: @json(__('Clears the config, cache, view and route caches and restarts the queue workers. Safe to run; pages may be a little slower for a moment.')),
            confirmText: @json(__('Clear caches')),
            tone: 'warning',
        }).then(function (ok) {
            if (!ok) return;
            fetch(@json(route('admin.cleanup')))
                .then(function (r) { return r.json(); })
                .then(function () { toastr.success(@json(__('Caches cleared.'))); })
                .catch(function (err) { toastr.error(String(err)); });
        });
    });
</script>
@endpush
