@extends('owner.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container">

                    @include('common.partials.confirm-email')
                    @include('owner.partials.public-check-note')
                    {{-- Lapsed plan over the Free cap: grace countdown or the paused screen (login nudge). --}}
                    @unless(session('demo_mode'))
                        @include('owner.partials.standing-card')
                    @endunless

                    @unless(session('demo_mode'))
                        {{-- Owner setup checklist — live "get set up to collect rent" tracker for new owners
                             (auto-hides once complete or dismissed). --}}
                        @include('owner.partials.setup-checklist')

                        {{-- Thin public property pages (page-strength prompt). --}}
                        @include('owner.partials.page-strength-card')

                        {{-- First-login owner walk-around (desktop spotlight / mobile carousel); replay via "How it works". --}}
                        @include('owner.partials.welcome-tour')
                    @else
                        {{-- Guided DEMO sales walkthrough — replaces the owner-onboarding chrome inside the
                             read-only sandbox, so a prospect sees one tour (the demo), not two. --}}
                        @include('owner.partials.guided-demo-tour')
                    @endunless

                    {{-- Owner Upgrade Advisor — the top personalised nudge (subsumes the old static
                         financing banner; now targeted + server-side dismiss). --}}
                    @unless(session('demo_mode'))
                        @include('owner.partials.upgrade-advisor')
                    @endunless

                    {{-- ══ Personal hero — the owner's own building(s), greeting, wallet (tangibilization:
                         "yes, this is MY property", not a spreadsheet). Photos crossfade for multi-property owners. ══ --}}
                    @php
                        // currencyPrice(0) returns a bare 0 (it treats 0 as null) — keep money looking like money here.
                        $cp = fn ($v) => (float) $v != 0 ? currencyPrice($v) : (getCurrencyPlacement() == 'after' ? '0.00 ' . getCurrencySymbol() : getCurrencySymbol() . '0.00');
                        $dhUser  = auth()->user();
                        $dhFirst = trim($dhUser->first_name ?? '');
                        // A salutation stored as the first name ("Mr", "Dr"…) → greet with the full name instead.
                        if ($dhFirst === '' || in_array(strtolower(rtrim($dhFirst, '.')), ['mr','mrs','ms','miss','dr','eng','prof','rev','hon','sir','madam','mx'], true)) {
                            $dhFirst = trim(($dhUser->first_name ?? '') . ' ' . ($dhUser->last_name ?? '')) ?: __('there');
                        }
                        $dhHour  = (int) now()->format('G');
                        $dhGreet = $dhHour < 12 ? __('Good morning') : ($dhHour < 17 ? __('Good afternoon') : __('Good evening'));
                        $dhPropCount = $mpProperties->count();
                        if ($mpScope) {
                            $dhLine = __('Here\'s how :p is doing today.', ['p' => $mpScope->name]);
                        } elseif ($dhPropCount === 1) {
                            $dhLine = __('Here\'s how :p is doing today.', ['p' => $mpProperties->first()->name]);
                        } elseif ($dhPropCount > 1) {
                            $dhLine = __('Here\'s how your :n properties are doing today.', ['n' => $dhPropCount]);
                        } else {
                            $dhLine = __('Let\'s get your first property set up.');
                        }
                        $dhOcc = $mpUnits > 0 ? (int) min(100, round(($mpOccupied / $mpUnits) * 100)) : 0;

                        $subscriptionService = app(\App\Services\SubscriptionService::class);
                        $unitLimit = $subscriptionService->getUnitLimit();
                        $remainingUnits = $unitLimit['remaining'] ?? 0;
                        $totalUnits = $unitLimit['total'] ?? 0;
                        $hasReachedLimit = $remainingUnits <= 0 && $totalUnits > 0;
                        $isNearLimit = $remainingUnits > 0 && $remainingUnits <= 3;
                    @endphp
                    <div class="dh-hero mb-4 {{ count($mpPhotos) ? 'has-photo' : '' }}">
                        @foreach ($mpPhotos as $i => $ph)
                            <div class="dh-slide {{ $i === 0 ? 'is-on' : '' }}" style="background-image:url('{{ $ph['url'] }}');" data-name="{{ $ph['name'] }}"></div>
                        @endforeach
                        @unless (count($mpPhotos))
                            {{-- No photos yet: a calm skyline so the hero still feels like a place. --}}
                            <svg class="dh-skyline" viewBox="0 0 520 180" preserveAspectRatio="xMaxYMax meet" aria-hidden="true">
                                <g fill="rgba(255,255,255,.08)">
                                    <rect x="40" y="70" width="70" height="110" rx="3"/><rect x="120" y="30" width="90" height="150" rx="3"/>
                                    <rect x="220" y="90" width="60" height="90" rx="3"/><rect x="290" y="50" width="100" height="130" rx="3"/>
                                    <rect x="400" y="100" width="80" height="80" rx="3"/>
                                </g>
                                <g fill="rgba(255,208,138,.55)">
                                    @foreach ([[135,45],[160,45],[185,45],[135,75],[185,75],[160,105],[135,135],[305,65],[330,65],[355,65],[305,95],[355,95],[330,125],[55,85],[80,115],[415,115],[445,145],[235,105],[255,135]] as [$wx, $wy])
                                        <rect x="{{ $wx }}" y="{{ $wy }}" width="12" height="14" rx="1.5"/>
                                    @endforeach
                                </g>
                            </svg>
                        @endunless
                        <div class="dh-hero__shade"></div>

                        <div class="dh-hero__body">
                            <div class="dh-hero__main">
                                <div class="dh-hero__eyebrow">{{ __('Welcome back, :n', ['n' => $dhFirst]) }} · {{ now()->format('l, j F') }}</div>
                                <h2 class="dh-hero__title">{{ $dhGreet }}, {{ $dhFirst }}</h2>
                                <p class="dh-hero__sub">
                                    {{ $dhLine }}
                                    <a href="javascript:void(0)" onclick="if(window.csOpenTour)csOpenTour()" class="dh-hero__link dh-btn">{{ __('How it works') }} ›</a>
                                </p>
                                <div class="dh-hero__chips">
                                    @unless ($mpScope)
                                        <span class="dh-chip"><i class="ri-building-2-line"></i> {{ $dhPropCount }} {{ Str::plural(__('property'), $dhPropCount) }}</span>
                                    @endunless
                                    <span class="dh-chip"><i class="ri-home-4-line"></i> {{ $mpUnits }} {{ Str::plural(__('home'), $mpUnits) }}</span>
                                    <span class="dh-chip dh-chip--{{ $dhOcc >= 90 ? 'good' : ($dhOcc >= 70 ? 'mid' : 'low') }}"><i class="ri-user-smile-line"></i> {{ $dhOcc }}% {{ __('occupied') }}</span>
                                </div>
                            </div>

                            <div class="dh-hero__side">
                                @if ($dhPropCount > 1)
                                    <label class="dh-switch">
                                        <i class="ri-building-4-line"></i>
                                        <select onchange="window.location='{{ route('owner.dashboard') }}' + (this.value ? '?property=' + this.value : '')" aria-label="{{ __('Choose property') }}">
                                            <option value="">{{ __('All properties') }}</option>
                                            @foreach ($mpProperties as $pp)
                                                <option value="{{ $pp->id }}" @selected($mpScope && $mpScope->id === $pp->id)>{{ $pp->name }}</option>
                                            @endforeach
                                        </select>
                                        <i class="ri-arrow-down-s-line"></i>
                                    </label>
                                @endif
                                <div class="dh-hero__wallet">
                                    <div class="dh-hero__label"><i class="ri-wallet-3-line"></i> {{ __('Wallet balance') }}</div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span id="walletBalanceValue" class="dh-hero__money" style="transition:filter .15s;">{{ $cp($walletBalance) }}</span>
                                        <button type="button" id="walletBalanceToggle" aria-label="{{ __('Show or hide balance') }}" class="dh-eye">
                                            <i class="ri-eye-line" style="font-size:18px;"></i>
                                        </button>
                                    </div>
                                    <a href="{{ route('owner.wallet.index') }}" class="dh-hero__fine dh-hero__link dh-btn">{{ __('View wallet') }} ›</a>
                                </div>
                                @if (count($mpPhotos))
                                    <div class="dh-caption"><i class="ri-map-pin-2-line"></i> <span id="dhCaption">{{ $mpPhotos[0]['name'] }}</span></div>
                                @elseif ($dhPropCount > 0)
                                    <a href="{{ route('owner.property.show', ($mpScope ?: $mpProperties->first())->id) }}" class="dh-caption dh-caption--nudge dh-btn"><i class="ri-camera-line"></i> {{ __('Add a photo of your building') }}</a>
                                @endif
                            </div>
                        </div>
                    </div>

                    {{-- ══ The four questions an owner opens the dashboard for ══ --}}
                    @php
                        $mpPct = $mpExpected > 0 ? (int) min(100, round(($mpCollected / $mpExpected) * 100)) : 0;
                        // Tiny sparkline: values → SVG polyline + area in a 120×34 box.
                        $spark = function (array $vals) {
                            $n = count($vals); $max = max($vals) ?: 1;
                            $pts = [];
                            foreach ($vals as $i => $v) {
                                $x = $n > 1 ? round($i * (120 / ($n - 1)), 1) : 0;
                                $y = round(30 - ($v / $max) * 26, 1);
                                $pts[] = "$x,$y";
                            }
                            return ['line' => implode(' ', $pts), 'area' => '0,34 ' . implode(' ', $pts) . ' 120,34'];
                        };
                        $kpis = [
                            ['key' => 'exp', 'icon' => 'ri-home-4-fill', 'label' => __('Rent expected'),
                             'value' => $cp($mpExpected),
                             'sub' => $mpProjected ? __('Projected from active leases') : __(':n :inv due this month', ['n' => $mpInvoices, 'inv' => Str::plural(__('invoice'), $mpInvoices)]),
                             'spark' => $spark($mpTrend['expected'])],
                            ['key' => 'col', 'icon' => 'ri-checkbox-circle-fill', 'label' => __('This month\'s rent paid'),
                             'value' => $cp($mpCollected),
                             'sub' => $mpExpected > 0 ? __(':p% of expected', ['p' => $mpPct]) : __('Nothing due yet'),
                             'note' => __(':r received in :m', ['r' => $cp($mpReceived), 'm' => now()->format('F')]),
                             'spark' => $spark($mpTrend['collected'])],
                            ['key' => 'occ', 'icon' => 'ri-group-fill', 'label' => __('Occupancy'),
                             'value' => $dhOcc . '%',
                             'sub' => __(':o of :u homes occupied', ['o' => $mpOccupied, 'u' => $mpUnits]),
                             'spark' => null],
                            ['key' => 'out', 'icon' => 'ri-error-warning-fill', 'label' => __('Outstanding'),
                             'value' => $cp($mpOutstanding),
                             'sub' => $mpArrears > 0 ? __('+ :a older arrears', ['a' => $cp($mpArrears)]) : __('No older arrears'),
                             'spark' => $spark($mpTrend['outstanding'])],
                        ];
                    @endphp
                    <div class="kpi-scope">
                        <span><i class="ri-{{ $mpScope ? 'building-4' : 'stack' }}-line"></i> {{ $mpScope ? $mpScope->name : __('All :n properties', ['n' => $dhPropCount]) }}</span>
                        <em>{{ now()->format('F Y') }}{{ $mpScope ? '' : ' · ' . __('combined across your portfolio') }}</em>
                        @if ($mpScope)<a href="{{ route('owner.dashboard') }}" class="dh-btn">{{ __('Show all properties') }} ›</a>@endif
                    </div>
                    <div class="row g-3 mb-4">
                        @foreach ($kpis as $k)
                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="kpi kpi--{{ $k['key'] }}">
                                    <div class="kpi__top">
                                        <span class="kpi__icon"><i class="{{ $k['icon'] }}"></i></span>
                                        <div style="min-width:0;">
                                            <div class="kpi__label">{{ $k['label'] }}</div>
                                            <div class="kpi__value">{{ $k['value'] }}</div>
                                            <div class="kpi__sub {{ $k['key'] === 'out' && $mpArrears > 0 ? 'is-warn' : '' }}">{{ $k['sub'] }}</div>
                                            @if (!empty($k['note']))<div class="kpi__note" title="{{ __('Payments that came in this month, for any month\'s invoice') }}">{{ $k['note'] }}</div>@endif
                                        </div>
                                    </div>
                                    @if ($k['spark'])
                                        <svg class="kpi__spark" viewBox="0 0 120 34" preserveAspectRatio="none" aria-hidden="true">
                                            <polygon points="{{ $k['spark']['area'] }}" class="kpi__area"/>
                                            <polyline points="{{ $k['spark']['line'] }}" class="kpi__line"/>
                                        </svg>
                                    @else
                                        <div class="kpi__units" title="{{ $mpOccupied }}/{{ $mpUnits }}">
                                            @for ($u = 0; $u < min($mpUnits, 40); $u++)
                                                <span class="{{ $u < round($mpOccupied * min($mpUnits, 40) / max($mpUnits, 1)) ? 'on' : '' }}"></span>
                                            @endfor
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- Reported deposit settlements — highest priority (money + relationship) --}}
                    @if (!empty($disputedSettlements) && $disputedSettlements->count() > 0)
                        <div class="notice-bar notice-bar--warning mb-4" style="background:#FAECE7;border-color:#F3C4BC;">
                            <div class="notice-bar__left">
                                <div class="notice-bar__icon" style="color:#993C1D;">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <div>
                                    <div class="notice-bar__text">
                                        <strong>{{ $disputedSettlements->count() }} {{ Str::plural('deposit settlement', $disputedSettlements->count()) }} reported</strong>
                                        — {{ __('a tenant hasn\'t received their refund or flagged an issue') }}
                                    </div>
                                    <div class="notice-bar__sub">
                                        @foreach ($disputedSettlements->take(4) as $dss)
                                            @php $dssName = trim(optional(optional($dss->tenant)->user)->first_name . ' ' . optional(optional($dss->tenant)->user)->last_name) ?: __('Tenant'); @endphp
                                            <a href="{{ route('owner.tenant.details', [$dss->tenant_id, 'tab' => 'payment']) }}" style="color:inherit;text-decoration:underline;margin-right:14px;white-space:nowrap;display:inline-block;">
                                                {{ $dssName }} — {{ currencyPrice($dss->refund_amount) }}
                                            </a>
                                        @endforeach
                                        @if ($disputedSettlements->count() > 4)
                                            <span>+{{ $disputedSettlements->count() - 4 }} {{ __('more') }}</span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @if ($disputedSettlements->count() === 1)
                                <a href="{{ route('owner.tenant.details', [$disputedSettlements->first()->tenant_id, 'tab' => 'payment']) }}" class="notice-bar__action">
                                    <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ __('Respond') }}
                                </a>
                            @endif
                        </div>
                    @endif

                    {{-- Notices to vacate — business-level, surfaced first --}}
                    @if (!empty($pendingVacationNotices) && $pendingVacationNotices->count() > 0)
                        <div class="notice-bar notice-bar--warning mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__icon">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none">
                                        <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </div>
                                <div>
                                    <div class="notice-bar__text">
                                        <strong>{{ $pendingVacationNotices->count() }} {{ Str::plural('notice', $pendingVacationNotices->count()) }} to vacate</strong>
                                        {{ __('awaiting your acknowledgement') }}
                                    </div>
                                    <div class="notice-bar__sub">
                                        @foreach ($pendingVacationNotices->take(4) as $vn)
                                            @php $vnName = trim(optional(optional($vn->tenant)->user)->first_name . ' ' . optional(optional($vn->tenant)->user)->last_name) ?: __('Tenant'); @endphp
                                            <a href="{{ route('owner.tenant.details', [$vn->tenant_id, 'tab' => 'payment']) }}"
                                               style="color:inherit;text-decoration:underline;margin-right:14px;white-space:nowrap;display:inline-block;">
                                                {{ $vnName }} — {{ \Carbon\Carbon::parse($vn->intended_move_out_date)->format('d M Y') }}@if (!$vn->meets_notice) ({{ __('short notice') }})@endif
                                            </a>
                                        @endforeach
                                        @if ($pendingVacationNotices->count() > 4)
                                            <span>+{{ $pendingVacationNotices->count() - 4 }} {{ __('more') }}</span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @if ($pendingVacationNotices->count() === 1)
                                <a href="{{ route('owner.tenant.details', [$pendingVacationNotices->first()->tenant_id, 'tab' => 'payment']) }}" class="notice-bar__action">
                                    <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ __('Review') }}
                                </a>
                            @endif
                        </div>
                    @endif

                    {{-- Ready to close: acknowledged notices at/past move-out — finalize the tenancy --}}
                    @if (!empty($readyToClose) && $readyToClose->count() > 0)
                        <div class="notice-bar notice-bar--warning mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__icon">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none">
                                        <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </div>
                                <div>
                                    <div class="notice-bar__text">
                                        <strong>{{ $readyToClose->count() }} {{ Str::plural('tenancy', $readyToClose->count()) }} ready to close</strong>
                                        {{ __('— move-out date reached; finalize to free the unit') }}
                                    </div>
                                    <div class="notice-bar__sub">
                                        @foreach ($readyToClose->take(4) as $rc)
                                            @php
                                                $rcName = trim(optional(optional($rc->tenant)->user)->first_name . ' ' . optional(optional($rc->tenant)->user)->last_name) ?: __('Tenant');
                                                $rcDate = \Carbon\Carbon::parse($rc->intended_move_out_date);
                                                $rcPast = $rcDate->isPast();
                                            @endphp
                                            <a href="{{ route('owner.tenant.details', [$rc->tenant_id, 'tab' => 'profile', 'close' => 1]) }}"
                                               style="color:inherit;text-decoration:underline;margin-right:14px;white-space:nowrap;display:inline-block;">
                                                {{ $rcName }} — {{ $rcDate->format('d M Y') }}@if ($rcPast) ({{ __('date passed') }})@endif
                                            </a>
                                        @endforeach
                                        @if ($readyToClose->count() > 4)
                                            <span>+{{ $readyToClose->count() - 4 }} {{ __('more') }}</span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @if ($readyToClose->count() === 1)
                                <a href="{{ route('owner.tenant.details', [$readyToClose->first()->tenant_id, 'tab' => 'profile', 'close' => 1]) }}" class="notice-bar__action">
                                    <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ __('Close tenant') }}
                                </a>
                            @endif
                        </div>
                    @endif

                    {{-- Pending Tickets Nudge --}}
                    @if (isset($pendingTickets) && $pendingTickets > 0)
                        <div class="notice-bar notice-bar--warning mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__icon">
                                    <svg width="14" height="14" viewBox="0 0 16 16" fill="none">
                                        <path d="M8 1.5a6.5 6.5 0 100 13 6.5 6.5 0 000-13z" stroke="currentColor" stroke-width="1.4" />
                                        <path d="M8 7v4M8 5v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                                    </svg>
                                </div>
                                <div>
                                    <div class="notice-bar__text">
                                        You have <strong>{{ $pendingTickets }} pending {{ Str::plural('ticket', $pendingTickets) }}</strong>
                                        requiring attention
                                    </div>
                                    <div class="notice-bar__sub">Respond quickly to maintain tenant satisfaction</div>
                                </div>
                            </div>
                            <a href="{{ route('owner.ticket.index') }}" class="notice-bar__action">
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                    <path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"
                                        stroke-linejoin="round" />
                                </svg>
                                View Tickets
                            </a>
                        </div>
                    @endif

                    {{-- Marketplace nudge is owned by the Owner Advisor (try_marketplace card above) —
                         a config-aware, persistently-dismissible rule that rotates with the other value
                         nudges. The old always-on "Friendly tip" band was removed to stop the duplicate. --}}

                    {{-- Pending Product Orders --}}
                    @if($pendingProductOrdersCount > 0)
                        <div class="notice-bar notice-bar--orderpending mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__orderpendingicon">
                                    <svg width="14" height="14" viewBox="0 0 16 16" fill="none">
                                        <path d="M8 1.5a6.5 6.5 0 100 13 6.5 6.5 0 000-13z" stroke="currentColor" stroke-width="1.4" />
                                        <path d="M8 7v4M8 5v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                                    </svg>
                                </div>
                                <div>
                                    <div>
                                        <div class="notice-bar__text">
                                            You have <strong>{{ $pendingProductOrdersCount }} new pending {{ Str::plural('order', $pendingProductOrdersCount) }}</strong> awaiting dispatch
                                        </div>
                                        <div class="notice-bar__sub">Process these orders promptly to maintain tenant satisfaction</div>
                                    </div>
                                </div>
                            </div>
                            <a href="{{ route('owner.order.index') }}" class="notice-bar__action">
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                    <path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"
                                        stroke-linejoin="round" />
                                </svg>
                                View Orders
                            </a>
                        </div>
                    @endif

                    {{-- Pending Tenant Appplications --}}
                    @if($pendingApplicationsCount > 0)
                        <div class="notice-bar notice-bar--orderpending mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__orderpendingicon">
                                    <svg width="14" height="14" viewBox="0 0 16 16" fill="none">
                                        <path d="M8 1.5a6.5 6.5 0 100 13 6.5 6.5 0 000-13z" stroke="currentColor" stroke-width="1.4" />
                                        <path d="M8 7v4M8 5v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                                    </svg>
                                </div>
                                <div>
                                    <div>
                                        <div class="notice-bar__text">
                                        You have <strong>{{ $pendingApplicationsCount }} pending tenant {{ Str::plural('application', $pendingApplicationsCount) }}</strong>.
                                        </div>
                                        <div class="notice-bar__sub">Review pending applications to welcome new tenants sooner.</div>
                                    </div>
                                </div>
                            </div>
                            <a href="{{ route('owner.tenant.applications.index') }}" class="notice-bar__action">
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                    <path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"
                                        stroke-linejoin="round" />
                                </svg>
                                Review
                            </a>
                        </div>
                    @endif

                    {{-- SMS Credits Nudge --}}
                    @if($smsCredits <= $smsLowThreshold || $smsFailedCount > 0)
                        <div class="notice-bar notice-bar--warning mb-4">
                            <div class="notice-bar__left">
                                <div class="notice-bar__icon">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none">
                                        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"
                                            stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </div>
                                <div>
                                    @if($smsCredits === 0)
                                        <div class="notice-bar__text">
                                            <strong>{{ __('SMS paused') }}</strong> — {{ __('you have 0 credits remaining. SMS Tenant notifications are on hold.') }}
                                        </div>
                                    @else
                                        <div class="notice-bar__text">
                                            <strong>{{ __('SMS credits running low') }}</strong> — {{ number_format($smsCredits) }} {{ __('credits remaining.') }}
                                        </div>
                                    @endif
                                    @if($smsFailedCount > 0)
                                        <div class="notice-bar__sub">
                                            {{ $smsFailedCount }} {{ __('message(s) unsent in the last 30 days.') }}
                                            <a href="{{ route('owner.sms.credits.index') }}" class="theme-link" style="font-size:12px;">
                                                {{ __('View & retry') }}
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            </div>
                            <div class="notice-bar__actions">
                                <a href="#" data-bs-toggle="modal" data-bs-target="#smsTopupModal"
                                class="notice-bar__action notice-bar--warning">
                                    {{ __('Top Up Credits') }}
                                </a>
                                <a href="{{ route('owner.sms.credits.index') }}" class="notice-bar__action notice-bar--warning">
                                    {{ __('Manage SMS') }}
                                </a>
                            </div>
                        </div>
                    @endif

                    {{-- Wallet balance now lives in the personal hero (same IDs → same blur toggle). --}}
                    @push('script')
                    <script>
                        (function () {
                            var val = document.getElementById('walletBalanceValue');
                            var btn = document.getElementById('walletBalanceToggle');
                            if (!val || !btn) return;
                            var icon = btn.querySelector('i');
                            var KEY = 'cs_wallet_hidden';
                            function apply(hidden) {
                                val.style.filter = hidden ? 'blur(8px)' : 'none';
                                val.style.userSelect = hidden ? 'none' : 'auto';
                                if (icon) icon.className = hidden ? 'ri-eye-off-line' : 'ri-eye-line';
                                if (icon) icon.style.fontSize = '18px';
                            }
                            var hidden = false;
                            try { hidden = localStorage.getItem(KEY) === '1'; } catch (e) {}
                            apply(hidden);
                            btn.addEventListener('click', function () {
                                hidden = !hidden;
                                try { localStorage.setItem(KEY, hidden ? '1' : '0'); } catch (e) {}
                                apply(hidden);
                            });
                        })();
                    </script>
                    @endpush

                    {{-- ══ Collection progress · Portfolio performance · Quick actions ══ --}}
                    @php
                        $ringC = 2 * M_PI * 54;
                        if ($mpProjected) {
                            [$stTone, $stIcon, $stMsg] = ['info', 'ri-information-fill', __('No invoices raised yet this month.')];
                        } elseif ($mpExpected <= 0) {
                            [$stTone, $stIcon, $stMsg] = ['info', 'ri-information-fill', __('Nothing due this month yet.')];
                        } elseif ($mpPct >= 90) {
                            [$stTone, $stIcon, $stMsg] = ['good', 'ri-checkbox-circle-fill', __('On track — most of this month\'s rent is in.')];
                        } elseif ($mpPct >= 50) {
                            [$stTone, $stIcon, $stMsg] = ['mid', 'ri-time-fill', __(':a still to come in this month.', ['a' => $cp($mpOutstanding)])];
                        } else {
                            [$stTone, $stIcon, $stMsg] = ['low', 'ri-alarm-warning-fill', __('Collections are behind — follow up on :a.', ['a' => $cp($mpOutstanding)])];
                        }
                    @endphp
                    <div class="row g-3 mb-4">
                        <div class="col-lg-4">
                            <div class="dash-card h-100">
                                <div class="dash-card__head d-flex align-items-center justify-content-between">
                                    <span>{{ __('Rent collection') }}</span>
                                    <span class="dash-card__meta">{{ now()->format('F Y') }}</span>
                                </div>
                                <div class="dash-card__body p-3 p-xl-4">
                                    <div class="d-flex align-items-center gap-3 flex-wrap">
                                        <div class="cp-ring">
                                            <svg viewBox="0 0 128 128">
                                                <circle cx="64" cy="64" r="54" class="cp-ring__bg"/>
                                                <circle cx="64" cy="64" r="54" class="cp-ring__fg"
                                                        stroke-dasharray="{{ round($ringC * $mpPct / 100, 1) }} {{ round($ringC, 1) }}"/>
                                            </svg>
                                            <div class="cp-ring__txt">
                                                <strong>{{ $mpExpected > 0 && ! $mpProjected ? $mpPct . '%' : '—' }}</strong>
                                                <span>{{ __('paid') }}</span>
                                            </div>
                                        </div>
                                        <div class="cp-legend flex-grow-1">
                                            <div><i class="dot dot--col"></i>{{ __('Paid') }}<b>{{ $cp($mpCollected) }}</b></div>
                                            <div><i class="dot dot--out"></i>{{ __('Outstanding') }}<b>{{ $cp($mpOutstanding) }}</b></div>
                                            <div class="cp-legend__total">{{ $mpProjected ? __('Projected') : __('Expected') }}<b>{{ $cp($mpExpected) }}</b></div>
                                            <div class="cp-legend__cash" title="{{ __('Payments that came in this month, for any month\'s invoice') }}"><i class="ri-wallet-3-line"></i>{{ __('Received in :m', ['m' => now()->format('F')]) }}<b>{{ $cp($mpReceived) }}</b></div>
                                        </div>
                                    </div>
                                    <div class="cp-status cp-status--{{ $stTone }}">
                                        <i class="{{ $stIcon }}"></i>
                                        <span>{{ $stMsg }}</span>
                                        <a href="{{ route('owner.invoice.index') }}" class="dh-btn">{{ $mpProjected ? __('Generate') : __('Invoices') }} ›</a>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-5">
                            <div class="dash-card h-100">
                                <div class="dash-card__head d-flex align-items-center justify-content-between">
                                    <span>{{ __('Paid vs expected') }}</span>
                                    <span class="dash-card__meta">{{ __('This year') }}: <b style="color:#10294D;">{{ $cp($yearlyTotalAmount) }}</b></span>
                                </div>
                                <div class="dash-card__body" style="padding:.5rem 1rem 0;">
                                    <div id="perfChart"></div>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-3">
                            <div class="qa h-100">
                                <div class="qa__title">{{ __('Quick actions') }}</div>
                                <div class="qa__grid">
                                    <a href="{{ route('owner.invoice.index') }}" class="qa__tile dh-btn"><i class="ri-file-list-3-line"></i>{{ __('Generate invoices') }}</a>
                                    <a href="{{ route('owner.ticket.index') }}" class="qa__tile dh-btn"><i class="ri-tools-line"></i>{{ __('Maintenance') }}</a>
                                    <a href="{{ route('owner.tenant.create') }}" class="qa__tile dh-btn"><i class="ri-user-add-line"></i>{{ __('Add tenant') }}</a>
                                    <a href="{{ route('owner.vacancy.share') }}" class="qa__tile dh-btn"><i class="ri-qr-code-line"></i>{{ __('Property pages') }}</a>
                                    <a href="{{ route('owner.noticeboard.index') }}" class="qa__tile dh-btn"><i class="ri-pushpin-line"></i>{{ __('Notice board') }}</a>
                                    @if ($hasReachedLimit)
                                        <a href="{{ route('owner.subscription.index', ['current_plan' => 'no']) }}" class="qa__tile qa__tile--up dh-btn" title="{{ __('You\'ve used all :total units. Upgrade to add more.', ['total' => $totalUnits]) }}"><i class="ri-flashlight-line"></i>{{ __('Upgrade to add') }}</a>
                                    @else
                                        <a href="{{ route('owner.property.add') }}" class="qa__tile dh-btn"><i class="ri-building-2-line"></i>{{ __('Add property') }}@if ($isNearLimit)<small>{{ $remainingUnits }} {{ __('units left') }}</small>@endif</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- ══ Recent activity · Your properties (pictures) · Toolkit ══ --}}
                    <div class="row g-3">
                        <div class="col-lg-4">
                            <div class="dash-card h-100">
                                <div class="dash-card__head d-flex align-items-center justify-content-between">
                                    <span>{{ __('Recent activity') }}</span>
                                </div>
                                @forelse ($mpActivity as $ev)
                                    <a href="{{ $ev['url'] }}" class="act dh-btn text-decoration-none">
                                        <span class="act__ic act__ic--{{ $ev['kind'] }}">
                                            <i class="{{ ['paid' => 'ri-money-dollar-circle-line', 'ticket' => 'ri-tools-line', 'tenant' => 'ri-user-add-line'][$ev['kind']] }}"></i>
                                        </span>
                                        <span class="act__body">
                                            <span class="act__t">{{ $ev['title'] }}</span>
                                            <span class="act__s">{{ $ev['sub'] }}{{ $ev['sub'] ? ' · ' : '' }}{{ \Carbon\Carbon::parse($ev['at'])->diffForHumans() }}</span>
                                        </span>
                                        <span class="act__b act__b--{{ $ev['kind'] }}">{{ $ev['badge'] }}</span>
                                    </a>
                                @empty
                                    <div class="text-center py-5" style="color:#9ca3af;font-size:14px;">{{ __('Nothing yet — activity shows up here as rent comes in.') }}</div>
                                @endforelse
                            </div>
                        </div>

                        <div class="col-lg-5">
                            <div class="dash-card h-100">
                                <div class="dash-card__head d-flex align-items-center justify-content-between">
                                    <span>{{ __('Your properties') }}</span>
                                    <span class="d-flex align-items-center gap-2">
                                        @if ($properties->count() > 2)
                                            <button type="button" class="pc-nav" data-dir="-1" aria-label="{{ __('Previous') }}"><i class="ri-arrow-left-s-line"></i></button>
                                            <button type="button" class="pc-nav" data-dir="1" aria-label="{{ __('Next') }}"><i class="ri-arrow-right-s-line"></i></button>
                                        @endif
                                        <a href="{{ route('owner.property.allProperty') }}" class="theme-link" style="font-size:12px;text-decoration:none;">{{ __('View all') }} ›</a>
                                    </span>
                                </div>
                                <div class="pc-track" id="pcTrack">
                                    @forelse ($properties->chunk(2) as $pair)
                                      <div class="pc-page">
                                      @foreach ($pair as $property)
                                        @php
                                            $pUnits = (int) $property->number_of_unit;
                                            $pTen = (int) $property->total_tenant;
                                            $pVac = max(0, $pUnits - $pTen);
                                            $pOcc = $pUnits > 0 ? (int) min(100, round(($pTen / $pUnits) * 100)) : 0;
                                            $pHues = ['#185FA5', '#E07B2D', '#1D9E75', '#534AB7', '#C2410C', '#0E7490'];
                                            $pHue = $pHues[crc32((string) $property->name) % count($pHues)];
                                            $pInit = collect(preg_split('/\s+/', trim((string) $property->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
                                            $pPhoto = $property->thumbnail_image_id ? $property->thumbnail_image : null;
                                        @endphp
                                        <a href="{{ route('owner.property.show', $property->id) }}" class="pc dh-btn text-decoration-none">
                                            <span class="pc__img" style="--hue: {{ $pHue }};{{ $pPhoto ? "background-image:url('".$pPhoto."');" : '' }}">
                                                @unless ($pPhoto)<b>{{ $pInit ?: 'P' }}</b>@endunless
                                            </span>
                                            <span class="pc__body">
                                                <span class="pc__name">{{ $property->name }}</span>
                                                <span class="pc__meta">{{ $pUnits }} {{ Str::plural(__('unit'), $pUnits) }} · {{ $pOcc }}% {{ __('occupied') }}</span>
                                                <span class="pc__bar"><span style="width: {{ $pOcc }}%;"></span></span>
                                                <span class="pc__stats">
                                                    <span><b>{{ $pUnits }}</b>{{ __('Units') }}</span>
                                                    <span><b>{{ $pTen }}</b>{{ __('Occupied') }}</span>
                                                    <span class="{{ $pVac > 0 ? 'is-vac' : '' }}"><b>{{ $pVac }}</b>{{ __('Vacant') }}</span>
                                                </span>
                                            </span>
                                        </a>
                                      @endforeach
                                      </div>
                                    @empty
                                        <div class="text-center py-5 w-100" style="color:#9ca3af;font-size:14px;">
                                            {{ __('No properties yet.') }}
                                            <a href="{{ route('owner.property.add') }}" class="theme-link">{{ __('Add your first property') }}</a>
                                        </div>
                                    @endforelse
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-3">
                            <div class="tk h-100">
                                <div class="tk__title">{{ __('Your toolkit') }}</div>
                                <a href="{{ route('owner.ticket.index') }}" class="tk__row dh-btn"><i class="ri-coupon-3-line"></i>{{ __('Open tickets') }}<b>{{ $pendingTickets }}</b></a>
                                <a href="{{ route('owner.maintainer.index') }}" class="tk__row dh-btn"><i class="ri-user-settings-line"></i>{{ __('Caretakers') }}<b>{{ $totalMaintainers }}</b></a>
                                <a href="{{ $listedProductsCount > 0 ? route('owner.products.index') : route('owner.products.create') }}" class="tk__row dh-btn"><i class="ri-store-2-line"></i>{{ $listedProductsCount > 0 ? __('Shop products') : __('Open your shop') }}<b>{{ $listedProductsCount ?: '+' }}</b></a>
                                @foreach ($toolkitCredits as $tc)
                                    <a href="{{ route($tc['route']) }}" class="tk__row dh-btn" title="{{ $tc['free'] > 0 ? __(':n free this month', ['n' => $tc['free']]) : '' }}">
                                        <i class="{{ $tc['icon'] }}"></i>{{ $tc['label'] }}
                                        @if ($tc['unlimited'])
                                            <span class="tk__inc">{{ __('Included') }}</span>
                                        @else
                                            <b>{{ number_format($tc['count']) }}</b>
                                        @endif
                                    </a>
                                @endforeach
                                <a href="#" data-bs-toggle="modal" data-bs-target="#smsTopupModal" class="tk__row dh-btn {{ $smsCredits <= $smsLowThreshold ? 'is-low' : '' }}"><i class="ri-message-3-line"></i>{{ __('SMS credits') }}<b>{{ number_format($smsCredits) }}</b></a>
                                <a href="#" data-bs-toggle="modal" data-bs-target="#smsTopupModal" class="tk__cta">{{ $smsCredits <= $smsLowThreshold ? __('Top up SMS now') : __('Buy SMS credits') }} <i class="ri-arrow-right-line"></i></a>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>

{{-- ══ SMS Top-Up Modal ═══════════════════════════════════════════════ --}}
<div class="modal fade" id="smsTopupModal" tabindex="-1" aria-labelledby="smsTopupModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width:460px;">
        <div class="modal-content" style="padding:0;border-radius:14px;border:0.5px solid #B5D4F4;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,.18);">

            {{-- Header — CS modal chrome (grey band, eyebrow + title + rate), same as the wallet's payout
                 modal. Replaced the blue→green gradient banner (user 2026-12-27: off-style). --}}
            <div class="sms-mh">
                <img src="{{ asset('assets/images/gateway-icon/mpesa.jpg') }}" alt="M-Pesa" class="sms-mh__icon">
                <div style="min-width:0;">
                    <p class="sms-mh__eyebrow">{{ __('SMS credits') }}</p>
                    <h5 class="sms-mh__title" id="smsTopupModalLabel">{{ __('Buy SMS credits') }}</h5>
                    <p class="sms-mh__sub">
                        <span class="sms-mh__rate">KSh {{ number_format($smsPricePerCredit, 2) }} {{ __('per credit') }}</span>
                        {{ __('your plan\'s rate') }}
                    </p>
                </div>
                <button type="button" class="sms-mh__close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}">&times;</button>
            </div>

            {{-- Body --}}
            <div style="padding:1.25rem 1.5rem 1.5rem;">

                {{-- Current balance — tinted band with the key figure --}}
                <div class="sms-mh__balance">
                    <span>{{ __('Current balance') }}</span>
                    <strong style="color:{{ $smsCredits <= $smsLowThreshold ? '#993C1D' : '#185FA5' }};">
                        {{ number_format($smsCredits) }} {{ __('credits') }}
                    </strong>
                </div>

                {{-- Quick-pick packs --}}
                <p style="font-size:12px;font-weight:500;color:#374151;margin-bottom:8px;">{{ __('Select a pack') }}</p>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:1rem;">
                    @foreach([50, 100, 250, 500, 1000] as $pack)
                        <button type="button" class="sms-pack-btn" data-qty="{{ $pack }}">
                            <span style="font-size:16px;font-weight:700;color:#111827;display:block;">{{ $pack }}</span>
                            <span style="font-size:10px;color:#9ca3af;display:block;">credits</span>
                            <span style="font-size:11px;font-weight:600;color:#185FA5;display:block;margin-top:2px;">
                                KSh {{ number_format(mpesaWholeShillings($pack * $smsPricePerCredit), 2) }}
                            </span>
                        </button>
                    @endforeach
                </div>

                {{-- Custom qty --}}
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:1.25rem;">
                    <input type="number" id="modalCustomQty" min="10"
                           placeholder="{{ __('Custom qty (min 10)') }}"
                           style="flex:1;padding:9px 12px;border:1.5px solid #e5e7eb;border-radius:8px;font-size:13px;outline:none;">
                    <span style="font-size:13px;font-weight:600;color:#185FA5;white-space:nowrap;">
                        KSh <span id="modalCustomTotal">0.00</span>
                    </span>
                </div>

                {{-- Phone number --}}
                <div style="margin-bottom:1.25rem;">
                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:5px;">
                        {{ __('M-Pesa Phone Number') }}
                        <span style="color:#9ca3af;font-weight:400;"> — {{ __('edit if different from account') }}</span>
                    </label>
                    <div style="display:flex;align-items:center;border:1.5px solid #e5e7eb;border-radius:8px;overflow:hidden;">
                        <span style="padding:0 10px;font-size:13px;color:#6b7280;background:#f9fafb;border-right:1.5px solid #e5e7eb;height:40px;display:flex;align-items:center;">🇰🇪</span>
                        <input type="tel" id="modalPhone"
                               value="{{ auth()->user()->contact_number ?? '' }}"
                               style="flex:1;padding:9px 12px;border:none;outline:none;font-size:13px;">
                    </div>
                </div>

                {{-- Info note --}}
                <div style="background:#FFFBEB;border:0.5px solid #FDE68A;border-radius:8px;padding:9px 12px;font-size:12px;color:#92400E;display:flex;gap:8px;margin-bottom:1.25rem;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" style="flex-shrink:0;margin-top:1px;">
                        <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/>
                        <line x1="12" y1="8" x2="12" y2="12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        <line x1="12" y1="16" x2="12.01" y2="16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                    <span>{{ __('Ensure your Safaricom line is active and your phone is unlocked. The STK push will arrive within seconds.') }}</span>
                </div>

                {{-- Close button (mobile-friendly) --}}
                <button type="button" class="btn w-100 mb-3" data-bs-dismiss="modal"
                        style="background:#f3f4f6;color:#6b7280;font-size:13px;font-weight:500;border-radius:10px;padding:10px;border:none;">
                    {{ __('Cancel') }}
                </button>

                {{-- Pay button --}}
                <button type="button" id="modalBuyBtn" disabled
                        style="display:flex;align-items:center;justify-content:center;gap:10px;width:100%;padding:12px;background:#185FA5;color:#fff;font-size:14px;font-weight:600;border:none;border-radius:10px;cursor:pointer;opacity:.5;transition:all .15s;">
                    <img src="{{ asset('assets/images/gateway-icon/mpesa.jpg') }}"
                         alt="" style="width:20px;height:20px;border-radius:4px;object-fit:cover;">
                    {{ __('Pay') }}
                    <span id="modalBuyAmount"></span>
                    {{ __('via M-Pesa') }}
                </button>

            </div>

        </div>
    </div>
</div>
{{-- STK waiting overlay is now the shared common.partials.mpesa-stk-waiting component. --}}

@push('style')
<style>
/* The .cs-fin-nudge* styles that used to live here now ship INSIDE the advisor partial
   (owner/partials/upgrade-advisor.blade.php), which is the only thing that uses them — the card
   reuses those class names. Keeping the CSS next to its markup prevents the "advisor renders as
   raw text" regression that a stray strip here would cause. */

/* ── SMS top-up modal chrome (CS tokens; the dashboard doesn't load the cs vars) ── */
.sms-mh{display:flex;align-items:center;gap:12px;padding:18px 20px 14px;border-bottom:0.5px solid #e5e7eb;background:#fafafa}
.sms-mh__icon{width:36px;height:36px;border-radius:8px;object-fit:cover;flex-shrink:0}
.sms-mh__eyebrow{font-size:10px;font-weight:500;text-transform:uppercase;letter-spacing:.07em;color:#9ca3af;margin:0 0 2px}
.sms-mh__title{font-size:15px;font-weight:600;color:#111827;margin:0 0 3px}
.sms-mh__sub{font-size:12px;color:#6b7280;margin:0;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.sms-mh__rate{display:inline-flex;align-items:center;padding:1px 8px;border-radius:99px;background:#E6F1FB;color:#185FA5;border:0.5px solid #B5D4F4;font-size:11px;font-weight:600}
.sms-mh__close{margin-left:auto;align-self:flex-start;background:#f3f4f6;border:0.5px solid #e5e7eb;font-size:18px;color:#6b7280;cursor:pointer;width:30px;height:30px;border-radius:7px;display:flex;align-items:center;justify-content:center;line-height:1;flex-shrink:0;transition:all .13s}
.sms-mh__close:hover{background:#e5e7eb;color:#111827}
.sms-mh__balance{display:flex;align-items:center;justify-content:space-between;background:#E6F1FB;border:0.5px solid #B5D4F4;border-radius:10px;padding:10px 14px;margin-bottom:1.25rem;font-size:13px;color:#374151}
.sms-mh__balance strong{font-size:16px;font-weight:700}

/* ── SMS pack buttons (in modal) ─────────────────────────── */
.sms-pack-btn {
    display:flex; flex-direction:column; align-items:center;
    padding:9px 14px; border:1.5px solid #e5e7eb; border-radius:10px;
    background:#fff; cursor:pointer; transition:all .15s; gap:1px;
}
.sms-pack-btn:hover, .sms-pack-btn.active {
    border-color:#185FA5; background:#E6F1FB;
}
/* STK waiting overlay is now the shared common.partials.mpesa-stk-waiting component. */
</style>
@endpush

@push('script')
<script>
(function () {
    'use strict';

    const pricePerSms = {{ $smsPricePerCredit }};
    // What M-Pesa charges: whole shillings, rounded up (the server records the same).
    const mpesaTotal = q => Math.ceil(Math.round(q * pricePerSms * 100) / 100);
    let selectedQty   = 0;

    const customQtyEl   = document.getElementById('modalCustomQty');
    const customTotalEl = document.getElementById('modalCustomTotal');
    const buyBtn        = document.getElementById('modalBuyBtn');
    const buyAmountEl   = document.getElementById('modalBuyAmount');
    const phoneEl       = document.getElementById('modalPhone');

    function updateBuyBtn() {
        const valid = selectedQty >= 10 && phoneEl.value.trim().length >= 9;
        buyBtn.disabled = !valid;
        buyBtn.style.opacity = valid ? '1' : '.5';
        buyBtn.style.cursor  = valid ? 'pointer' : 'not-allowed';
        const total = mpesaTotal(selectedQty).toFixed(2);
        const amtEl = document.getElementById('modalBuyAmount'); // re-query (button html may have been swapped)
        if (amtEl) amtEl.textContent = selectedQty >= 10 ? 'KSh ' + total : '';
    }

    // Money-safety: a second, amount-showing tap is required before charging; any change to
    // the quantity cancels a pending confirm.
    let confirming = false, confirmReset;
    const origBtnHtml = buyBtn ? buyBtn.innerHTML : '';
    function resetConfirm(){ confirming = false; clearTimeout(confirmReset); if (buyBtn){ buyBtn.style.background = '#185FA5'; buyBtn.innerHTML = origBtnHtml; updateBuyBtn(); } }

    // Quick-pick
    document.querySelectorAll('.sms-pack-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.sms-pack-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            selectedQty = parseInt(this.dataset.qty);
            customQtyEl.value = selectedQty;
            customTotalEl.textContent = mpesaTotal(selectedQty).toFixed(2);
            updateBuyBtn(); resetConfirm();
        });
    });

    // Custom qty
    customQtyEl.addEventListener('focus', function(){ this.select(); }); // avoid fat-fingering an existing value
    customQtyEl.addEventListener('input', function () {
        selectedQty = parseInt(this.value) || 0;
        customTotalEl.textContent = mpesaTotal(selectedQty).toFixed(2);
        document.querySelectorAll('.sms-pack-btn').forEach(b => b.classList.remove('active'));
        updateBuyBtn(); resetConfirm();
    });

    // Phone change
    phoneEl.addEventListener('input', function(){ updateBuyBtn(); resetConfirm(); });

    // ── STK waiting overlay (shared common.partials.mpesa-stk-waiting) ──
    function showModalWait(amount) { mpesaWait.show(amount ? { amount: amount } : {}); }
    function hideModalWait() { mpesaWait.hide(); }
    function showPagePreloader() { mpesaWait.show(); }

    // ── Pay button ────────────────────────────────────────────
    buyBtn.addEventListener('click', function () {
        if (selectedQty < 10 || phoneEl.value.trim().length < 9) return;

        const total = mpesaTotal(selectedQty).toFixed(2);

        // First tap arms an explicit confirmation of the exact total; only the second charges.
        if (!confirming) {
            confirming = true;
            buyBtn.style.background = '#B45309';
            buyBtn.innerHTML = '<span style="font-weight:700;white-space:nowrap;">{{ __("Confirm") }} KSh ' + total + ' &rarr;</span>';
            confirmReset = setTimeout(resetConfirm, 8000);
            return;
        }
        clearTimeout(confirmReset); confirming = false;

        showModalWait('KSh ' + Number(total).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

        const formData = new FormData();
        formData.append('_token',    '{{ csrf_token() }}');
        formData.append('quantity',   selectedQty);
        formData.append('cartTotal',  total);
        formData.append('phone',      phoneEl.value.trim());

        fetch('{{ route("owner.sms.credits.checkout") }}', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const pusher  = new Pusher(window.Laravel.pusher_key, { cluster: window.Laravel.pusher_cluster });
                    const channel = pusher.subscribe('transaction.' + data.transaction_id);

                    const redirectTimeout = setTimeout(() => {
                        hideModalWait();
                        showPagePreloader();
                        window.location.href = data.redirect_url;
                    }, 120000);

                    channel.bind('MpesaTransactionProcessed', function () {
                        clearTimeout(redirectTimeout);
                        hideModalWait();
                        showPagePreloader();
                        window.location.href = data.redirect_url + '&callback=true&stk_success=true';
                    });

                    channel.bind('MpesaTransactionDeclined', function () {
                        clearTimeout(redirectTimeout);
                        hideModalWait(); resetConfirm();
                        if (typeof toastr !== 'undefined') {
                            toastr.error('{{ __("Payment was declined. Please try again.") }}');
                        }
                    });

                } else {
                    hideModalWait(); resetConfirm();
                    if (typeof toastr !== 'undefined') {
                        toastr.error(data.error || '{{ __("Payment failed. Please try again.") }}');
                    }
                }
            })
            .catch(() => {
                hideModalWait(); resetConfirm();
                if (typeof toastr !== 'undefined') {
                    toastr.error('{{ __("Something went wrong. Please try again.") }}');
                }
            });
    });

    // Reset modal state when closed
    document.getElementById('smsTopupModal').addEventListener('hidden.bs.modal', function () {
        hideModalWait(); resetConfirm();
        document.querySelectorAll('.sms-pack-btn').forEach(b => b.classList.remove('active'));
        customQtyEl.value = '';
        customTotalEl.textContent = '0.00';
        selectedQty = 0;
        updateBuyBtn();
    });

})();
</script>
@endpush

@push('style')
<style>
    /* ── Page header ──────────────────────────────────────── */
    .dash-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 1rem;
    }
    .dash-title   { font-size: 22px; font-weight: 500; color: #111827; margin: 0 0 4px; }
    .dash-subtitle { font-size: 14px; color: #6b7280; margin: 0; }

    /* ── Primary button ───────────────────────────────────── */
    .theme-btn-primary {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: #185FA5;
        color: #fff;
        padding: 10px 18px;
        border-radius: 8px;
        font-weight: 500;
        font-size: 13px;
        text-decoration: none;
        transition: background .15s, transform .15s, box-shadow .15s;
    }
    .theme-btn-primary:hover {
        background: #0F4A84;
        color: #fff;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(24,95,165,.25);
    }

    /* Upgrade button */
    .upgrade-btn {
        background: linear-gradient(135deg, #F59E0B 0%, #D97706 100%) !important;
        border: 0.5px solid #D97706 !important;
        position: relative;
        overflow: hidden;
    }
    
    .upgrade-btn:hover {
        background: linear-gradient(135deg, #D97706 0%, #B45309 100%) !important;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(245, 158, 11, 0.3);
    }
    
    .upgrade-btn::before {
        content: '';
        position: absolute;
        top: -2px;
        right: -2px;
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #FEF3C7;
        animation: upgradePulse 1.5s infinite;
    }
    
    @keyframes upgradePulse {
        0%, 100% { opacity: 0.6; transform: scale(1); }
        50% { opacity: 1; transform: scale(1.3); }
    }
    
    /* Near limit button */
    .near-limit-btn {
        position: relative;
    }
    
    .remaining-badge {
        display: inline-flex;
        align-items: center;
        font-size: 10px;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 99px;
        background: rgba(255,255,255,0.25);
        margin-left: 6px;
        letter-spacing: 0.02em;
    }

    /* ── Illustrated stat cards ───────────────────────────── */
    .stat-card {
        background: #fff;
        border: 0.5px solid #e5e7eb;
        border-radius: 12px;
        overflow: hidden;
        height: 100%;
        display: flex;
        flex-direction: column;
        transition: box-shadow .2s, transform .2s;
    }
    .stat-card:hover {
        box-shadow: 0 6px 18px rgba(0,0,0,.07);
        transform: translateY(-2px);
    }
    .stat-card__illustration {
        height: 64px;
        display: flex;
        align-items: flex-end;
        justify-content: center;
        overflow: hidden;
    }
    .stat-card__illustration svg { width: 120px; height: 72px; flex-shrink: 0; }
    .stat-card__illustration--coral  { background: #FAECE7; }
    .stat-card__illustration--blue   { background: #E6F1FB; }
    .stat-card__illustration--teal   { background: #E1F5EE; }
    .stat-card__illustration--purple { background: #EEEDFE; }
    .stat-card__illustration--amber  { background: #FAEEDA; }
    .stat-card__illustration--green  { background: #E1F5EE; }

    .stat-card__content { padding: .75rem 1.1rem 1rem; }
    .stat-card__label {
        font-size: 11px;
        font-weight: 500;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #9ca3af;
        margin: 0 0 4px;
    }
    .stat-card__value {
        font-size: 22px;
        font-weight: 500;
        margin: 0;
        line-height: 1.2;
    }
    .stat-card__value--coral  { color: #993C1D; }
    .stat-card__value--blue   { color: #185FA5; }
    .stat-card__value--teal   { color: #1D9E75; }
    .stat-card__value--purple { color: #534AB7; }
    .stat-card__value--amber  { color: #854F0B; }
    .stat-card__value--green  { color: #0F6E56; }

    /* ── Shared card ──────────────────────────────────────── */
    .dash-card {
        background: #fff;
        border: 0.5px solid #e5e7eb;
        border-radius: 12px;
        overflow: hidden;
    }
    .dash-card__head {
        padding: .85rem 1.25rem;
        border-bottom: 0.5px solid #e5e7eb;
        background: #fafafa;
    }
    .stat-card__cta {
    display: inline-block;
    margin-top: .5rem;
    padding: .35rem .75rem;
    font-size: 10px;
    font-weight: 500;
    border-radius: 6px;
    background: #E7F0FA;   /* matches illustration background */
    border: 1px solid #B3D1F5;
    color: #1D3C99;
    transition: background .2s ease, color .2s ease;
    }
    .stat-card__cta:hover {
        background: #B3D1F5;
        color: #132B71;
        text-decoration: none;
    }

    /* ── Table ────────────────────────────────────────────── */
    .dash-th {
        padding: .75rem 1.1rem;
        font-size: 11px;
        font-weight: 500;
        color: #6b7280;
        text-transform: uppercase;
        letter-spacing: .06em;
        border: none;
        white-space: nowrap;
    }
    .dash-td { padding: .8rem 1.1rem; border: none; vertical-align: middle; }

    /* ── Property table pills ─────────────────────────────── */
    .prop-pill {
        display: inline-block;
        font-size: 12px;
        font-weight: 500;
        padding: 2px 10px;
        border-radius: 99px;
        min-width: 32px;
        text-align: center;
    }
    .prop-pill--unit   { background: #E6F1FB; color: #185FA5; }
    .prop-pill--tenant { background: #E1F5EE; color: #0F6E56; }
    .prop-pill--maint  { background: #EEEDFE; color: #534AB7; }
    .prop-pill--vacant { background: #FAEEDA; color: #854F0B; }
    .prop-pill--full   { background: #f3f4f6; color: #6b7280; }

    /* ── Theme link ───────────────────────────────────────── */
    .theme-link { color: #185FA5; font-weight: 500; transition: color .15s; }
    .theme-link:hover { color: #0F4A84; }

    /* ── Notice bar ───────────────────────────────────────── */
    .notice-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        background: #F0F9F4;
        border: 0.5px solid #9FE1CB;
        border-radius: 10px;
        padding: 10px 16px;
    }
    .notice-bar--warning { background: #FDF4F1; border-color: #F5C4B3; }
    .notice-bar--orderpending .notice-bar-orderpending__icon {
        background: #E8EEF6;       /* soft blue-gray icon background */
        color: #2F5D9A;            /* calm blue icon color */
    }
    .notice-bar__left { display: flex; align-items: center; gap: 12px; }
    .notice-bar__icon {
        width: 30px; height: 30px; border-radius: 8px;
        background: #E1F5EE; color: #0F6E56;
        display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .notice-bar--warning .notice-bar__icon { background: #FAECE7; color: #993C1D; }
    .notice-bar__text  { font-size: 13px; font-weight: 500; color: #085041; }
    .notice-bar--warning .notice-bar__text { color: #712B13; }
    .notice-bar__sub   { font-size: 12px; color: #0F6E56; margin-top: 2px; }
    .notice-bar--warning .notice-bar__sub  { color: #993C1D; }
    .notice-bar__action {
        display: inline-flex; align-items: center; gap: 5px;
        background: #E1F5EE; border: 0.5px solid #9FE1CB;
        color: #0F6E56; border-radius: 99px;
        font-size: 11px; font-weight: 500; padding: 4px 11px;
        white-space: nowrap; text-decoration: none; transition: background .15s;
    }
    .notice-bar--warning .notice-bar__action { background: #FAECE7; border-color: #F5C4B3; color: #993C1D; }
    .notice-bar__action:hover { background: #9FE1CB; }
    .notice-bar--warning .notice-bar__action:hover { background: #F5C4B3; }

        .notice-bar__dismiss {
            background: transparent; 
            border: none; 
            color: #0F4C81; 
            font-size: 11px; 
            font-weight: 500; 
            cursor: pointer; 
        }
        .notice-bar__actions { 
            display: flex; 
            gap: 8px; 
        }


    /* ── Ticket items ─────────────────────────────────────── */
    .ticket-item {
        display: block;
        padding: .95rem 1.25rem;
        border-bottom: 0.5px solid #f3f4f6;
        transition: background .15s;
    }
    .ticket-item:last-child { border-bottom: none; }
    .ticket-item:hover { background: #fafafa; }
    .ticket-avatar {
        width: 38px; height: 38px;
        border-radius: 50%;
        overflow: hidden;
        border: 0.5px solid #e5e7eb;
        flex-shrink: 0;
    }
    .ticket-avatar--initials {
        background: #E6F1FB;
        color: #185FA5;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 12px;
        font-weight: 500;
        letter-spacing: .02em;
    }
    .ticket-title {
        font-size: 13px;
        font-weight: 500;
        color: #111827;
        margin: 0;
        transition: color .15s;
        line-height: 1.4;
    }
    .ticket-item:hover .ticket-title { color: #185FA5; }
    .ticket-badge {
        display: inline-flex;
        align-items: center;
        font-size: 10px;
        font-weight: 500;
        padding: 2px 8px;
        border-radius: 99px;
        white-space: nowrap;
    }
    .ticket-badge--cat  { background: #f3f4f6; color: #6b7280; }
    .ticket-badge--open { background: #FAEEDA; color: #854F0B; }
    .ticket-badge--inprogress { background:#E6F1FB; color:#0C447C; }
    .ticket-badge--resolved   { background:#E1F5EE; color:#0F6E56; }
    .ticket-badge--reopen     { background:#FAECE7; color:#993C1D; }
    .ticket-badge--closed     { background:#f3f4f6; color:#6b7280; }
    .ticket-src { font-size:11px; color:#9ca3af; margin:2px 0 0; line-height:1.4;
        white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

    /* ══ Personal hero — the owner's own building behind a dusk shade ══ */
    .dh-hero {
        position: relative; overflow: hidden; border-radius: 20px; min-height: 232px; color: #E6EEF8;
        background:
            radial-gradient(70% 120% at 100% 110%, rgba(239, 140, 52, .42) 0%, rgba(239, 140, 52, 0) 60%),
            radial-gradient(60% 90% at 0% -20%, rgba(56, 189, 248, .20) 0%, rgba(56, 189, 248, 0) 60%),
            linear-gradient(135deg, #0B1E3A 0%, #10294D 50%, #185FA5 130%);
        box-shadow: 0 18px 40px -22px rgba(11, 30, 58, .7);
    }
    .dh-slide {
        position: absolute; inset: 0; background-size: cover; background-position: center;
        opacity: 0; transform: scale(1.04); transition: opacity 1.2s ease, transform 7s ease;
    }
    .dh-slide.is-on { opacity: 1; transform: scale(1); }
    .dh-skyline { position: absolute; right: 0; bottom: 0; height: 88%; width: 60%; }
    .dh-hero__shade { position: absolute; inset: 0; pointer-events: none; }
    .dh-hero.has-photo .dh-hero__shade {
        background:
            linear-gradient(90deg, rgba(11, 30, 58, .94) 0%, rgba(11, 30, 58, .78) 38%, rgba(11, 30, 58, .25) 70%, rgba(11, 30, 58, .45) 100%),
            linear-gradient(0deg, rgba(239, 123, 45, .22) 0%, rgba(239, 123, 45, 0) 45%);
    }
    .dh-hero__body {
        position: relative; z-index: 1; padding: 26px 28px; min-height: 232px;
        display: flex; justify-content: space-between; align-items: stretch; gap: 20px; flex-wrap: wrap;
    }
    .dh-hero__main { max-width: 560px; align-self: center; }
    .dh-hero__eyebrow { font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: #FFD08A; font-weight: 700; }
    .dh-hero__title { font-size: 32px; font-weight: 800; color: #fff; margin: 8px 0 6px; letter-spacing: -.015em; line-height: 1.15; text-shadow: 0 2px 14px rgba(0, 0, 0, .25); }
    .dh-hero__sub { font-size: 14.5px; color: rgba(230, 238, 248, .85); margin: 0 0 14px; }
    .dh-hero__link, .dh-hero__link:hover { color: #FFD08A !important; font-weight: 600; text-decoration: none; margin-left: 6px; white-space: nowrap; }
    .dh-hero__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .dh-chip {
        display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600;
        padding: 5px 11px; border-radius: 99px; color: #fff;
        background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .2); backdrop-filter: blur(6px);
    }
    .dh-chip--good { background: rgba(52, 211, 153, .22); border-color: rgba(52, 211, 153, .5); }
    .dh-chip--mid  { background: rgba(251, 191, 36, .2); border-color: rgba(251, 191, 36, .5); }
    .dh-chip--low  { background: rgba(251, 146, 60, .22); border-color: rgba(251, 146, 60, .55); }
    .dh-hero__side { display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between; gap: 10px; min-width: 220px; }
    .dh-switch {
        display: inline-flex; align-items: center; gap: 6px; margin: 0; cursor: pointer;
        background: rgba(255, 255, 255, .95); color: #10294D; border-radius: 11px; padding: 7px 10px;
        box-shadow: 0 6px 16px -8px rgba(0, 0, 0, .5); font-weight: 700; font-size: 13px;
    }
    .dh-switch select { border: 0; background: transparent; font-weight: 700; color: #10294D; appearance: none; -webkit-appearance: none; padding-right: 2px; max-width: 190px; cursor: pointer; outline: none; }
    .dh-hero__wallet {
        background: rgba(11, 30, 58, .45); border: 1px solid rgba(255, 255, 255, .16);
        border-radius: 14px; padding: 12px 16px; backdrop-filter: blur(8px); min-width: 220px;
    }
    .dh-hero__label { font-size: 11.5px; color: rgba(230, 238, 248, .75); letter-spacing: .03em; display: flex; align-items: center; gap: 5px; }
    .dh-hero__money { font-size: 21px; font-weight: 800; color: #fff; line-height: 1.25; }
    .dh-hero__fine { font-size: 11.5px; color: rgba(230, 238, 248, .65); display: inline-block; margin-top: 2px; }
    .dh-hero__fine.dh-hero__link { margin-left: 0; }
    .dh-eye { background: transparent; border: 0; cursor: pointer; color: rgba(255, 255, 255, .7); padding: 2px; line-height: 0; }
    .dh-caption {
        display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #fff;
        background: rgba(0, 0, 0, .35); border-radius: 99px; padding: 5px 12px; backdrop-filter: blur(6px);
        text-decoration: none;
    }
    .dh-caption--nudge, .dh-caption--nudge:hover { color: #FFD08A !important; border: 1px dashed rgba(255, 208, 138, .55); background: rgba(11, 30, 58, .4); }
    @media (max-width: 767px) {
        .dh-hero__body { padding: 20px; }
        .dh-hero__title { font-size: 24px; }
        .dh-hero__side { align-items: stretch; width: 100%; }
        .dh-hero.has-photo .dh-hero__shade { background: linear-gradient(180deg, rgba(11, 30, 58, .9) 0%, rgba(11, 30, 58, .7) 60%, rgba(11, 30, 58, .85) 100%); }
    }

    /* ══ KPI cards — expected / collected / occupancy / outstanding ══ */
    .kpi {
        --c: #185FA5; --c2: #E6F1FB;
        position: relative; height: 100%; background: #fff; border: 1px solid #e8edf3; border-radius: 16px;
        padding: 16px 16px 10px; overflow: hidden; box-shadow: 0 1px 2px rgba(16, 41, 77, .04);
        transition: transform .2s, box-shadow .2s;
    }
    .kpi:hover { transform: translateY(-2px); box-shadow: 0 12px 26px -14px rgba(16, 41, 77, .3); }
    .kpi--col { --c: #16A34A; --c2: #DCFCE7; }
    .kpi--occ { --c: #7C3AED; --c2: #EDE9FE; }
    .kpi--out { --c: #EA580C; --c2: #FFEDD5; }
    .kpi__top { display: flex; gap: 12px; align-items: flex-start; }
    .kpi__icon {
        width: 44px; height: 44px; border-radius: 50%; flex-shrink: 0; display: grid; place-items: center;
        background: var(--c); color: #fff; font-size: 21px; box-shadow: 0 8px 16px -8px var(--c);
    }
    .kpi__label { font-size: 13px; font-weight: 700; color: #10294D; }
    .kpi__value { font-size: 22px; font-weight: 800; color: #0B1E3A; letter-spacing: -.01em; line-height: 1.25; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kpi__sub { font-size: 12px; font-weight: 600; color: var(--c); margin-top: 2px; }
    .kpi__sub.is-warn { color: #B91C1C; }
    .kpi__note { font-size: 11.5px; font-weight: 500; color: #64748B; margin-top: 2px; }
    .kpi__spark { display: block; width: 100%; height: 38px; margin-top: 8px; }
    .kpi__line { fill: none; stroke: var(--c); stroke-width: 2; vector-effect: non-scaling-stroke; stroke-linejoin: round; stroke-linecap: round; }
    .kpi__area { fill: var(--c2); opacity: .9; }
    .kpi__units { display: flex; flex-wrap: wrap; gap: 3px; margin-top: 12px; }
    .kpi__units span { width: 9px; height: 9px; border-radius: 3px; background: var(--c2); }
    .kpi__units span.on { background: var(--c); }
    @media (max-width: 575px) { .kpi__value { font-size: 17px; } .kpi__icon { width: 36px; height: 36px; font-size: 17px; } }

    /* ══ Collection progress ══ */
    .dash-card__meta { font-size: 12px; color: #64748b; }
    .cp-ring { position: relative; width: 132px; height: 132px; flex-shrink: 0; }
    .cp-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    .cp-ring__bg { fill: none; stroke: #E6F1FB; stroke-width: 13; }
    .cp-ring__fg { fill: none; stroke: #185FA5; stroke-width: 13; stroke-linecap: round; transition: stroke-dasharray 1s ease; }
    .cp-ring__txt { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .cp-ring__txt strong { font-size: 28px; font-weight: 800; color: #0B1E3A; line-height: 1; }
    .cp-ring__txt span { font-size: 11.5px; color: #64748b; margin-top: 3px; }
    .cp-legend { font-size: 13px; color: #475569; min-width: 170px; }
    .cp-legend > div { display: flex; align-items: center; gap: 8px; padding: 5px 0; }
    .cp-legend b { margin-left: auto; color: #0B1E3A; font-weight: 700; white-space: nowrap; }
    .cp-legend__total { border-top: 1px dashed #e2e8f0; margin-top: 4px; padding-top: 8px !important; font-weight: 700; color: #10294D !important; }
    .cp-legend__cash { font-size: 12px; color: #64748B; }
    .cp-legend__cash i { font-size: 13px; color: #185FA5; }
    .cp-legend__cash b { font-weight: 600 !important; color: #334155 !important; }
    .dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
    .dot--col { background: #185FA5; } .dot--out { background: #FDBA74; }
    .cp-status { display: flex; align-items: center; gap: 8px; margin-top: 14px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; font-weight: 600; }
    .cp-status a { margin-left: auto; font-weight: 700; text-decoration: none; white-space: nowrap; color: inherit !important; }
    .cp-status i { font-size: 16px; }
    .cp-status--good { background: #DCFCE7; color: #166534; }
    .cp-status--mid  { background: #FEF3C7; color: #92400E; }
    .cp-status--low  { background: #FFEDD5; color: #9A3412; }
    .cp-status--info { background: #E6F1FB; color: #0C447C; }

    /* ══ Quick actions — dark brand panel ══ */
    .qa {
        border-radius: 16px; padding: 18px; color: #fff;
        background:
            radial-gradient(90% 70% at 100% 100%, rgba(239, 140, 52, .35) 0%, rgba(239, 140, 52, 0) 60%),
            linear-gradient(150deg, #0B1E3A 0%, #10294D 55%, #185FA5 140%);
        box-shadow: 0 14px 30px -18px rgba(11, 30, 58, .7);
    }
    .qa__title { font-size: 17px; font-weight: 800; margin-bottom: 14px; }
    .qa__grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .qa__tile, .qa__tile:hover {
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 7px; text-align: center;
        min-height: 92px; padding: 10px 6px; border-radius: 12px; color: #fff !important; text-decoration: none;
        font-size: 12.5px; font-weight: 700; line-height: 1.25;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .14);
        transition: background .15s, transform .15s;
    }
    .qa__tile:hover { background: rgba(255, 255, 255, .16); transform: translateY(-2px); }
    .qa__tile i { font-size: 24px; color: #FFD08A; }
    .qa__tile small { font-size: 10.5px; font-weight: 600; color: rgba(255, 255, 255, .7); }
    .qa__tile--up, .qa__tile--up:hover { background: linear-gradient(100deg, #FFD08A 0%, #E7A339 40%, #EF7B2D 100%); color: #1A1206 !important; border: 0; }
    .qa__tile--up i { color: #1A1206; }

    /* ══ Recent activity ══ */
    .act { display: flex; align-items: center; gap: 12px; padding: 11px 1.1rem; border-bottom: 1px solid #f1f5f9; transition: background .15s; }
    .act:last-child { border-bottom: 0; }
    .act:hover { background: #F8FAFD; }
    .act__ic { width: 36px; height: 36px; border-radius: 10px; display: grid; place-items: center; font-size: 18px; flex-shrink: 0; }
    .act__ic--paid { background: #DCFCE7; color: #16A34A; }
    .act__ic--ticket { background: #FFEDD5; color: #EA580C; }
    .act__ic--tenant { background: #E6F1FB; color: #185FA5; }
    .act__body { min-width: 0; flex: 1; display: flex; flex-direction: column; }
    .act__t { font-size: 13px; font-weight: 700; color: #0B1E3A; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act__s { font-size: 11.5px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act__b { font-size: 10.5px; font-weight: 700; padding: 3px 9px; border-radius: 99px; flex-shrink: 0; }
    .act__b--paid { background: #DCFCE7; color: #166534; }
    .act__b--ticket { background: #FFEDD5; color: #9A3412; }
    .act__b--tenant { background: #E6F1FB; color: #0C447C; }

    /* ══ Your properties — picture cards that slide ══ */
    .pc-track { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; scroll-behavior: smooth; }
    .pc-track::-webkit-scrollbar { display: none; }
    .pc { display: flex; gap: 16px; padding: 16px 1.1rem; align-items: center; }
    .pc__img {
        width: 132px; height: 112px; border-radius: 14px; flex-shrink: 0; background-size: cover; background-position: center;
        background-color: var(--hue);
        background-image: linear-gradient(140deg, var(--hue) 0%, color-mix(in srgb, var(--hue) 65%, #000) 100%);
        display: grid; place-items: center; box-shadow: 0 10px 20px -12px rgba(11, 30, 58, .6);
    }
    .pc__img b { font-size: 30px; font-weight: 800; color: rgba(255, 255, 255, .92); letter-spacing: .02em; }
    .pc__body { min-width: 0; flex: 1; display: flex; flex-direction: column; }
    .pc__name { font-size: 16px; font-weight: 800; color: #0B1E3A; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .pc__meta { font-size: 12.5px; color: #64748b; margin-top: 1px; }
    .pc__bar { height: 7px; border-radius: 7px; background: #eef2f7; margin: 9px 0 10px; overflow: hidden; }
    .pc__bar span { display: block; height: 100%; border-radius: 7px; background: linear-gradient(90deg, #16A34A, #34D399); }
    .pc__stats { display: flex; gap: 8px; }
    .pc__stats > span { flex: 1; background: #F5F8FC; border-radius: 10px; padding: 6px 8px; font-size: 11px; color: #64748b; display: flex; flex-direction: column; }
    .pc__stats b { font-size: 15px; color: #0B1E3A; }
    .pc__stats .is-vac b { color: #EA580C; }
    .pc-nav { width: 26px; height: 26px; border-radius: 8px; border: 1px solid #e2e8f0; background: #fff; color: #10294D; display: grid; place-items: center; cursor: pointer; padding: 0; }
    .pc-nav:hover { background: #E6F1FB; }
    @media (max-width: 575px) { .pc__img { width: 96px; height: 96px; } }

    .pc-page { flex: 0 0 100%; scroll-snap-align: start; display: flex; flex-direction: column; }
    .pc-page .pc + .pc { border-top: 1px solid #f1f5f9; }
    .kpi-scope { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: -6px 0 10px; }
    .kpi-scope span { font-size: 13px; font-weight: 800; color: #10294D; display: inline-flex; align-items: center; gap: 6px; }
    .kpi-scope span i { color: #EF7B2D; font-size: 16px; }
    .kpi-scope em { font-style: normal; font-size: 12px; color: #64748b; }
    .kpi-scope a, .kpi-scope a:hover { margin-left: auto; font-size: 12px; font-weight: 700; color: #185FA5 !important; text-decoration: none; }
    .tk__inc { margin-left: auto; font-size: 10.5px; font-weight: 700; padding: 3px 9px; border-radius: 99px; background: #DCFCE7; color: #166534; }
    /* ══ Toolkit ══ */
    .tk {
        border-radius: 16px; padding: 18px; border: 1px solid #e8edf3;
        background: linear-gradient(160deg, #F4F8FD 0%, #FFF7EE 100%);
    }
    .tk__title { font-size: 15px; font-weight: 800; color: #10294D; margin-bottom: 8px; }
    .tk__row, .tk__row:hover {
        display: flex; align-items: center; gap: 10px; padding: 9px 2px; border-bottom: 1px dashed #dbe4ef;
        font-size: 13px; font-weight: 600; color: #334155 !important; text-decoration: none;
    }
    .tk__row i { font-size: 17px; color: #185FA5; }
    .tk__row b { margin-left: auto; font-size: 15px; color: #0B1E3A; }
    .tk__row.is-low i, .tk__row.is-low b { color: #C2410C; }
    .tk__cta, .tk__cta:hover {
        display: flex; align-items: center; justify-content: center; gap: 6px; margin-top: 14px; padding: 9px 12px;
        border-radius: 10px; font-size: 12.5px; font-weight: 700; color: #fff !important; text-decoration: none;
        background: #10294D; box-shadow: 0 8px 16px -10px rgba(11, 30, 58, .8);
    }

    /* ══ Shared card polish ══ */
    .dash-card { border: 1px solid #e8edf3; border-radius: 16px; box-shadow: 0 1px 2px rgba(16, 41, 77, .04); }
    .dash-card__head { background: #fff; border-bottom: 1px solid #f1f5f9; padding: .95rem 1.1rem; }
    .dash-card__head > span:first-child { font-weight: 800; font-size: 15px; color: #10294D; position: relative; padding-left: 12px; }
    .dash-card__head > span:first-child::before {
        content: ''; position: absolute; left: 0; top: 3px; bottom: 3px; width: 4px; border-radius: 4px;
        background: linear-gradient(180deg, #185FA5 0%, #EF7B2D 100%);
    }

    /* ── Responsive ───────────────────────────────────────── */
    @media (max-width: 768px) {
        .stat-card__illustration { height: 52px; }
        .stat-card__illustration svg { width: 100px; height: 60px; }
        .stat-card__value { font-size: 20px; }
    }
</style>
@endpush

@push('script')
    <script>
        const MP_TREND = @json($mpTrend);
    </script>
    <script src="{{ asset('assets/libs/apexcharts/apexcharts.min.js') }}"></script>
    <script>
    (function () {
        // Paid vs expected — last 6 months (due-date months).
        var el = document.getElementById('perfChart');
        if (el && window.ApexCharts) {
            new ApexCharts(el, {
                chart: { type: 'bar', height: 250, toolbar: { show: false }, fontFamily: 'inherit' },
                series: [
                    { name: @json(__('Paid')), data: MP_TREND.collected },
                    { name: @json(__('Expected')),  data: MP_TREND.expected }
                ],
                colors: ['#185FA5', '#9CC7F0'],
                plotOptions: { bar: { columnWidth: '58%', borderRadius: 5, borderRadiusApplication: 'end' } },
                dataLabels: { enabled: false },
                stroke: { show: true, width: 3, colors: ['transparent'] },
                xaxis: { categories: MP_TREND.labels, axisBorder: { show: false }, axisTicks: { show: false },
                         labels: { style: { fontSize: '12px', colors: '#64748b' } } },
                yaxis: { labels: { style: { fontSize: '11px', colors: '#94a3b8' },
                         formatter: function (v) { return v >= 1e6 ? (v / 1e6).toFixed(1) + 'M' : v >= 1e3 ? Math.round(v / 1e3) + 'k' : v; } } },
                grid: { borderColor: '#f1f5f9', strokeDashArray: 4 },
                legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px', markers: { radius: 12 } },
                tooltip: { y: { formatter: function (v) { return 'KSh ' + Number(v).toLocaleString(); } } }
            }).render();
        }

        // Hero: crossfade the owner's property photos.
        var slides = document.querySelectorAll('.dh-slide'), cap = document.getElementById('dhCaption'), k = 0;
        if (slides.length > 1) {
            setInterval(function () {
                slides[k].classList.remove('is-on');
                k = (k + 1) % slides.length;
                slides[k].classList.add('is-on');
                if (cap) cap.textContent = slides[k].getAttribute('data-name');
            }, 6000);
        }

        // Your properties: arrows slide the picture cards.
        var track = document.getElementById('pcTrack');
        document.querySelectorAll('.pc-nav').forEach(function (b) {
            b.addEventListener('click', function () {
                if (track) track.scrollBy({ left: track.clientWidth * parseInt(b.dataset.dir, 10), behavior: 'smooth' });
            });
        });
    })();
    </script>
@endpush
@endsection