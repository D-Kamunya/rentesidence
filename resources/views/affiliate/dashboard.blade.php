@extends('affiliate.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container">

                    @php
                        $cp = fn ($v) => 'Ksh ' . number_format((float) $v, 2);
                        $afUser  = auth()->user();
                        $afFirst = trim($afUser->first_name ?? '') ?: __('there');
                        $afHour  = (int) now()->format('G');
                        $afGreet = $afHour < 12 ? __('Good morning') : ($afHour < 17 ? __('Good afternoon') : __('Good evening'));

                        // Stage-aware headline — mirrors the journey strip below, so the hero and the
                        // strip never tell a different story.
                        $afHeadlines = [
                            'academy'    => __('Finish the academy to start earning.'),
                            'first_lead' => __('Add your first landlord to get started.'),
                            'certify'    => __('Finish the academy to withdraw what you earn and add more landlords.'),
                            'convert'    => __('Turn a lead into your first signed owner.'),
                        ];
                        $afLine = $afHeadlines[$journeyStage] ?? __('You\'re earning from your owners\' real estate business.');

                        // Tiny sparkline: values → SVG polyline + area in a 120×34 box (same helper the
                        // owner dashboard KPI cards use).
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
                    @endphp

                    @include('common.partials.confirm-email')
                    {{-- ══ Personal hero — same brand photo (storefront-cover.jpg) the twin pages fall back to
                         when there's no user photo, so every "no photo available" surface reads as one system ══ --}}
                    <div class="afd-hero mb-4">
                        <div class="afd-hero__shade"></div>

                        <div class="afd-hero__body">
                            <div class="afd-hero__main">
                                <div class="afd-hero__eyebrow">{{ __('Welcome back, :n', ['n' => $afFirst]) }} · {{ now()->format('l, j F') }}</div>
                                <h2 class="afd-hero__title">{{ $afGreet }}, {{ $afFirst }}</h2>
                                <p class="afd-hero__sub">{{ $afLine }}</p>
                                <div class="afd-hero__chips">
                                    @if($isCertified)
                                        <a href="{{ route('affiliate.academy.certificate') }}" class="afd-chip afd-chip--cert"><i class="ri-award-fill"></i> {{ __('Certified Partner') }}</a>
                                    @endif
                                    @if($showRank)
                                        <span class="afd-chip afd-chip--good"><i class="ri-trophy-fill"></i> {{ __('#:n on the leaderboard', ['n' => $leaderboardRank]) }}</span>
                                    @endif
                                    @if($referralUrl && $isCertified)
                                        <button type="button" id="afdCopyLink" class="afd-chip afd-chip--action" data-link="{{ $referralUrl }}">
                                            <i class="ri-link"></i> <span id="afdCopyLinkLabel">{{ __('Copy my referral link') }}</span>
                                        </button>
                                    @endif
                                </div>
                            </div>

                            <div class="afd-hero__side">
                                <div class="afd-hero__wallet">
                                    <div class="afd-hero__label"><i class="ri-wallet-3-line"></i> {{ __('Available to withdraw') }}</div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span id="afdBalanceValue" class="afd-hero__money afd-money">{{ $cp($summary['available_balance']) }}</span>
                                        <button type="button" id="afdBalanceToggle" aria-label="{{ __('Show or hide balance') }}" class="afd-eye">
                                            <i class="ri-eye-line" style="font-size:18px;"></i>
                                        </button>
                                    </div>
                                    @if($isCertified)
                                        <a href="{{ route('affiliate.commissions.index') }}" class="afd-hero__fine afd-hero__link">{{ __('Withdraw') }} ›</a>
                                    @else
                                        <a href="{{ route('affiliate.academy.index') }}" class="afd-hero__fine afd-hero__link">{{ __('Get certified to withdraw') }} ›</a>
                                    @endif
                                </div>
                                @if($leadsFull)
                                    <a href="{{ route('affiliate.academy.index') }}" class="afd-hero__cta">{{ __('Finish the academy') }}</a>
                                @else
                                    <a href="{{ route('affiliate.leads.create') }}" class="afd-hero__cta">
                                        <i class="ri-add-line"></i> {{ __('Register a lead') }}
                                    </a>
                                @endif
                            </div>
                        </div>
                    </div>

                    {{-- ══ Journey strip — hides once the affiliate has a real win (an attributed owner) ══ --}}
                    @if($journeyStage)
                        @php
                            $afSteps = $isCertified ? [
                                ['key' => 'academy',    'label' => __('Certify')],
                                ['key' => 'first_lead', 'label' => __('First lead')],
                                ['key' => 'convert',    'label' => __('Convert')],
                                ['key' => 'earning',    'label' => __('Earning')],
                            ] : [ // started, not certified: leads come first, certification after
                                ['key' => 'academy',    'label' => __('First modules')],
                                ['key' => 'first_lead', 'label' => __('First lead')],
                                ['key' => 'certify',    'label' => __('Certify')],
                                ['key' => 'earning',    'label' => __('Withdraw')],
                            ];
                            $afStepOrder = array_search($journeyStage, array_column($afSteps, 'key'));
                            $afCtas = [
                                'academy'    => ['label' => __('Finish academy'), 'route' => route('affiliate.academy.index')],
                                'first_lead' => ['label' => __('Add my first lead'), 'route' => route('affiliate.leads.create')],
                                'certify'    => ['label' => __('Finish academy'), 'route' => route('affiliate.academy.index')],
                                'convert'    => ['label' => __('View my leads'), 'route' => route('affiliate.leads')],
                            ];
                            $afCta = $afCtas[$journeyStage] ?? null;
                        @endphp
                        <div class="afd-journey mb-4">
                            <div class="afd-journey__steps">
                                @foreach ($afSteps as $i => $s)
                                    <div class="afd-journey__step {{ $i < $afStepOrder ? 'is-done' : ($i === $afStepOrder ? 'is-current' : '') }}">
                                        <span class="afd-journey__dot">{{ $i < $afStepOrder ? '✓' : $i + 1 }}</span>
                                        <span class="afd-journey__label">{{ $s['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                            @if($afCta)
                                <a href="{{ $afCta['route'] }}" class="afd-journey__cta">{{ $afCta['label'] }} ›</a>
                            @endif
                        </div>
                    @endif

                    {{-- ══ The four questions an affiliate opens the dashboard for ══ --}}
                    @php
                        $afKpis = [
                            ['key' => 'earn', 'icon' => 'ri-money-dollar-circle-fill', 'label' => __('Total earned'),
                             'value' => $cp($summary['total_commissions']),
                             'sub' => __(':a this month', ['a' => $cp($summary['current_monthly_earning'])]),
                             'spark' => $spark($earningsSpark)],
                            ['key' => 'pipe', 'icon' => 'ri-flashlight-fill', 'label' => __('In the pipeline'),
                             'value' => (string) $livePipelineCount,
                             'sub' => __(':n converted all-time', ['n' => $wonLeadsCount]),
                             'spark' => $spark($pipelineSpark)],
                            ['key' => 'wd', 'icon' => 'ri-bank-card-fill', 'label' => __('Can withdraw'),
                             'value' => $cp($summary['available_balance']),
                             'sub' => $pendingWithdrawalsCount > 0 ? __(':n pending', ['n' => $pendingWithdrawalsCount]) : __('Nothing pending'),
                             'spark' => $spark($withdrawSpark), 'blur' => true],
                            ['key' => 'net', 'icon' => 'ri-group-fill', 'label' => __('My network'),
                             'value' => (string) $summary['total_referrals'],
                             'sub' => __(':n active (paid in 30 days)', ['n' => $activeOwnersCount]),
                             'spark' => $spark($networkSpark)],
                        ];
                    @endphp
                    <div class="row g-3 mb-4">
                        @foreach ($afKpis as $k)
                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="kpi kpi--{{ $k['key'] }}">
                                    <div class="kpi__top">
                                        <span class="kpi__icon"><i class="{{ $k['icon'] }}"></i></span>
                                        <div style="min-width:0;">
                                            <div class="kpi__label">{{ $k['label'] }}</div>
                                            <div class="kpi__value {{ !empty($k['blur']) ? 'afd-money' : '' }}">{{ $k['value'] }}</div>
                                            <div class="kpi__sub">{{ $k['sub'] }}</div>
                                        </div>
                                    </div>
                                    <svg class="kpi__spark" viewBox="0 0 120 34" preserveAspectRatio="none" aria-hidden="true">
                                        <polygon points="{{ $k['spark']['area'] }}" class="kpi__area"/>
                                        <polyline points="{{ $k['spark']['line'] }}" class="kpi__line"/>
                                    </svg>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- ══ Needs you — merges suggested actions + pending withdrawal + new academy content ══ --}}
                    @php
                        $afNeeds = [];
                        if (($totalSuggestions ?? 0) > 0) {
                            $afNeeds[] = [
                                'text' => __(':n suggested :action across :l :lead', ['n' => $totalSuggestions, 'action' => Str::plural('action', $totalSuggestions), 'l' => $leadsWithSuggestions, 'lead' => Str::plural('lead', $leadsWithSuggestions)]),
                                'sub' => $urgentSuggestions > 0 ? __(':n urgent — act now to move these leads forward', ['n' => $urgentSuggestions]) : null,
                                'route' => route('affiliate.leads'), 'cta' => __('View'),
                            ];
                        }
                        if (($pendingWithdrawalsCount ?? 0) > 0) {
                            $afNeeds[] = [
                                'text' => __(':n pending withdrawal(s) being processed', ['n' => $pendingWithdrawalsCount]),
                                'sub' => __('We\'ll notify you once approved'),
                                'route' => route('affiliate.commissions.index'), 'cta' => __('View status'),
                            ];
                        }
                        if ($newModules ?? false) {
                            $afNeeds[] = [
                                'text' => __('New academy content has been added'),
                                'sub' => __('Stay up to date to make the most of your leads'),
                                'route' => route('affiliate.academy.index'), 'cta' => __('Go to academy'),
                            ];
                        }
                        if (($isCertified ?? false) && (int) ($totalLeads ?? 0) === 0) {
                            $afNeeds[] = [
                                'text' => __('You\'re certified but haven\'t added a lead yet'),
                                'sub' => __('The fastest first win is a landlord you already know — even your own.'),
                                'route' => route('affiliate.leads.create'), 'cta' => __('Add my first lead'),
                            ];
                        }
                    @endphp
                    @if(count($afNeeds))
                        <div class="dash-card mb-4">
                            <div class="dash-card__head">
                                <span style="font-weight:500;font-size:14px;">{{ __('Needs your attention') }}</span>
                            </div>
                            <div class="dash-card__body" style="padding:0;">
                                @foreach ($afNeeds as $n)
                                    <div class="afd-need">
                                        <div>
                                            <div class="afd-need__text">{{ $n['text'] }}</div>
                                            @if($n['sub'])<div class="afd-need__sub">{{ $n['sub'] }}</div>@endif
                                        </div>
                                        <a href="{{ $n['route'] }}" class="afd-need__cta">{{ $n['cta'] }} ›</a>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- ══ Money picture — what owners generate + the recurring-commission runway ══ --}}
                    <div class="dash-card mb-4">
                        <div class="dash-card__head d-flex align-items-center justify-content-between">
                            <span style="font-weight:500;font-size:14px;">{{ __('What your owners generated for you') }}</span>
                            <span style="font-size:12px;color:#9ca3af;">{{ __('This month') }}</span>
                        </div>
                        <div class="dash-card__body" style="padding:1.25rem 1.5rem;">
                            <div style="background:#EEF4FB;border:1px solid #D6E6F5;border-radius:12px;padding:16px 18px;margin-bottom:16px;display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                                <div>
                                    <p style="margin:0 0 4px;font-size:13px;color:#4a6b8a;">{{ __('Your owners generated') }}</p>
                                    <p style="margin:0 0 2px;font-weight:800;font-size:28px;color:#0F2A4A;line-height:1.1;">{{ $cp($ownersGeneratedThisMonth) }}</p>
                                    <p style="margin:0;font-size:12px;color:#6b8bab;">{{ __('for you this month — you earn from what your owners do, not just their plan. Keep them active and this grows.') }}</p>
                                </div>
                                @if($isCertified)
                                <a href="{{ route('affiliate.commissions.index') }}" class="btn"
                                   style="flex-shrink:0;display:inline-flex;align-items:center;gap:5px;background:#185FA5;color:#fff !important;font-size:12.5px;font-weight:600;padding:8px 14px;border-radius:8px;text-decoration:none;white-space:nowrap;">
                                    {{ __('View breakdown') }} <i class="ri-arrow-right-line"></i>
                                </a>
                                @endif
                            </div>
                            <div style="display:flex;flex-direction:column;gap:8px;">
                                @foreach($earningsBySource as $line)
                                    @php $active = $line['amount'] > 0; @endphp
                                    <div class="d-flex align-items-center justify-content-between" style="padding:8px 0;border-bottom:0.5px solid #f3f4f6;">
                                        <span style="font-size:13px;{{ $active ? 'color:#374151;font-weight:500;' : 'color:#9ca3af;' }}">{{ $line['label'] }}</span>
                                        <span style="font-size:13px;font-variant-numeric:tabular-nums;{{ $active ? 'color:#111827;font-weight:600;' : 'color:#c5c9d1;' }}">{{ $cp($line['amount']) }}</span>
                                    </div>
                                @endforeach
                            </div>
                            @if($runway->isNotEmpty())
                                <div style="margin-top:16px;padding-top:14px;border-top:0.5px solid #f3f4f6;">
                                    <p style="margin:0 0 8px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#9ca3af;">{{ __('Recurring commission ends soonest') }}</p>
                                    @foreach($runway as $r)
                                        <div class="d-flex align-items-center justify-content-between" style="padding:5px 0;font-size:13px;">
                                            <span style="color:#374151;">{{ $r['name'] }}</span>
                                            <span style="color:#6b7280;">{{ __('earning until :d', ['d' => $r['ends_at']->format('M Y')]) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- ══ Team program — a doorway to the Team page (explainer + calculator for everyone) ══ --}}
                    @if(!empty($teamCard) && $isCertified)
                        <div class="dash-card mb-4">
                            <div class="afd-team">
                                <div>
                                    @if($teamCard['unlocked'])
                                        <p class="afd-team__title">{{ __('Your team') }} · {{ trans_choice('{0} no partners yet|{1} :count partner|[2,*] :count partners', $teamCard['recruits'], ['count' => $teamCard['recruits']]) }}</p>
                                        <p class="afd-team__sub">{{ __('Earned you :a this month, on top. Share your team link with people who can land owners.', ['a' => $cp($teamCard['this_month'])]) }}</p>
                                    @else
                                        <p class="afd-team__title">{{ __('Build your team') }}</p>
                                        <p class="afd-team__sub">{{ __('Earn :r% on top of what the partners you bring on earn, paid by Centresidence. Unlocks at :n paying owner(s); you have :p.', ['r' => $teamCard['rate'], 'n' => $teamCard['min'], 'p' => $teamCard['paying']]) }}</p>
                                    @endif
                                </div>
                                <a href="{{ route('affiliate.team.index') }}" class="afd-team__cta">{{ $teamCard['unlocked'] ? __('Open your team') : __('See how it works') }} ›</a>
                            </div>
                        </div>
                    @endif

                    {{-- Recent Commissions --}}
                    <div class="dash-card">
                        <div class="dash-card__head d-flex align-items-center justify-content-between">
                            <span style="font-weight:500;font-size:14px;">{{ __('Recent Commissions') }}</span>
                            <span style="font-size:12px;color:#9ca3af;">{{ count($recentCommissions) }} {{ __('records') }}</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr style="border-bottom:0.5px solid #e5e7eb;background:#fafafa;">
                                        <th class="dash-th">{{ __('Date') }}</th>
                                        <th class="dash-th">{{ __('Owner') }}</th>
                                        <th class="dash-th">{{ __('Subscription') }}</th>
                                        <th class="dash-th">{{ __('Type') }}</th>
                                        <th class="dash-th">{{ __('Amount') }}</th>
                                        <th class="dash-th">{{ __('Rate') }}</th>
                                        <th class="dash-th">{{ __('Commission') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($recentCommissions as $commission)
                                        <tr style="border-bottom:0.5px solid #f3f4f6;">
                                            <td class="dash-td" style="color:#6b7280;font-size:13px;">{{ $commission['date'] }}</td>
                                            <td class="dash-td" style="font-weight:500;font-size:14px;">{{ $commission['owner'] }}</td>
                                            <td class="dash-td" style="font-size:13px;color:#374151;">{{ $commission['package'] }}</td>
                                            <td class="dash-td">
                                                @if($commission['type'] === 'team')
                                                    <span class="comm-badge comm-badge--team">{{ __('Team') }}</span>
                                                @elseif($commission['type'] == NEW_CLIENT)
                                                    <span class="comm-badge comm-badge--new">{{ __('New') }}</span>
                                                @else
                                                    <span class="comm-badge comm-badge--recurring">{{ __('Recurring') }}</span>
                                                @endif
                                            </td>
                                            <td class="dash-td" style="font-size:13px;">{{ $commission['type'] === 'team' ? '—' : $cp($commission['amount']) }}</td>
                                            <td class="dash-td" style="font-size:13px;color:#6b7280;">{{ $commission['rate'] }}%</td>
                                            <td class="dash-td" style="font-weight:500;font-size:13px;color:#0F6E56;">{{ $cp($commission['commission_amount']) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="text-center py-5" style="color:#9ca3af;font-size:14px;">{{ __('No commissions yet.') }}</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>
                {{-- Floating Register Lead Button — mobile only; the hero's own button covers desktop. --}}
                @unless($leadsFull)
                <a href="{{ route('affiliate.leads.create') }}" class="fab-register-lead" id="fabBtn">
                    <span class="fab-register-lead__icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                            <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                        </svg>
                    </span>
                    <span class="fab-register-lead__label">{{ __('Register Lead') }}</span>
                </a>
                @endunless
            </div>
        </div>
    </div>
</div>

@push('style')
<style>
    /* ══ Personal hero — the same storefront-cover.jpg used as the fallback scene on the shareable
         twin pages (property/unit hero + brand card), so every brand surface with no user photo looks
         like one system rather than each inventing its own placeholder. ══ */
    .afd-hero {
        position: relative; overflow: hidden; border-radius: 20px; min-height: 200px; color: #E6EEF8;
        background: #06101F url('{{ asset('assets/images/storefront-cover.jpg') }}') center center/cover no-repeat;
        box-shadow: 0 18px 40px -22px rgba(11, 30, 58, .7);
    }
    /* Left-weighted scrim — text sits on the left, the wallet card on the right stays legible too. */
    .afd-hero__shade {
        position: absolute; inset: 0; pointer-events: none;
        background:
            linear-gradient(90deg, rgba(5,11,22,.90) 0%, rgba(5,11,22,.72) 32%, rgba(5,11,22,.30) 62%, rgba(5,11,22,.14) 100%),
            linear-gradient(180deg, rgba(5,11,22,.20) 0%, rgba(5,11,22,0) 30%, rgba(5,11,22,0) 70%, rgba(5,11,22,.40) 100%);
    }
    .afd-hero__body {
        position: relative; z-index: 1; padding: 26px 28px; min-height: 200px;
        display: flex; justify-content: space-between; align-items: center; gap: 20px; flex-wrap: wrap;
    }
    .afd-hero__main { max-width: 560px; }
    .afd-hero__eyebrow { font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: #FFD08A; font-weight: 700; }
    .afd-hero__title { font-size: 30px; font-weight: 800; color: #fff; margin: 8px 0 6px; letter-spacing: -.015em; line-height: 1.15; text-shadow: 0 2px 14px rgba(0, 0, 0, .25); }
    .afd-hero__sub { font-size: 14.5px; color: rgba(230, 238, 248, .85); margin: 0 0 14px; }
    .afd-hero__chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .afd-chip {
        display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600;
        padding: 5px 11px; border-radius: 99px; color: #fff; border: 0; cursor: pointer;
        background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .2); backdrop-filter: blur(6px);
        text-decoration: none;
    }
    .afd-chip:hover { color: #fff; background: rgba(255, 255, 255, .2); }
    .afd-chip--cert { background: rgba(255, 208, 138, .22); border-color: rgba(255, 208, 138, .5); color: #FFD08A; }
    .afd-chip--good { background: rgba(52, 211, 153, .22); border-color: rgba(52, 211, 153, .5); }
    .afd-chip--action { }
    .afd-hero__side { display: flex; flex-direction: column; align-items: flex-end; gap: 10px; min-width: 220px; }
    .afd-hero__wallet {
        background: rgba(11, 30, 58, .45); border: 1px solid rgba(255, 255, 255, .16);
        border-radius: 14px; padding: 12px 16px; backdrop-filter: blur(8px); min-width: 220px;
    }
    .afd-hero__label { font-size: 11.5px; color: rgba(230, 238, 248, .75); letter-spacing: .03em; display: flex; align-items: center; gap: 5px; }
    .afd-hero__money { font-size: 21px; font-weight: 800; color: #fff; line-height: 1.25; transition: filter .15s; }
    .afd-hero__fine, .afd-hero__link { font-size: 11.5px; color: #FFD08A !important; font-weight: 600; text-decoration: none; display: inline-block; margin-top: 2px; }
    .afd-eye { background: transparent; border: 0; cursor: pointer; color: rgba(255, 255, 255, .7); padding: 2px; line-height: 0; }
    .afd-hero__cta {
        display: inline-flex; align-items: center; gap: 7px; background: #fff; color: #10294D !important;
        font-weight: 700; font-size: 13.5px; padding: 10px 16px; border-radius: 11px; text-decoration: none;
        box-shadow: 0 6px 16px -8px rgba(0, 0, 0, .5);
    }
    .afd-hero__cta:hover { background: #FFD08A; }
    @media (max-width: 767px) {
        .afd-hero__body { padding: 20px; }
        .afd-hero__title { font-size: 23px; }
        .afd-hero__side { align-items: stretch; width: 100%; }
    }

    /* ══ Journey strip ══ */
    .afd-journey {
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        background: #F8FAFC; border: 0.5px solid #e5e7eb; border-radius: 14px; padding: 14px 20px;
    }
    .afd-journey__steps { display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
    .afd-journey__step { display: flex; align-items: center; gap: 8px; opacity: .45; }
    .afd-journey__step.is-done, .afd-journey__step.is-current { opacity: 1; }
    .afd-journey__dot {
        width: 24px; height: 24px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
        font-size: 11.5px; font-weight: 700; background: #e5e7eb; color: #6b7280;
    }
    .afd-journey__step.is-done .afd-journey__dot { background: #0F6E56; color: #fff; }
    .afd-journey__step.is-current .afd-journey__dot { background: #185FA5; color: #fff; }
    .afd-journey__label { font-size: 13px; font-weight: 600; color: #374151; }
    .afd-journey__cta {
        background: #185FA5; color: #fff !important; font-size: 13px; font-weight: 700;
        padding: 9px 16px; border-radius: 9px; text-decoration: none; white-space: nowrap;
    }
    .afd-journey__cta:hover { background: #0F4A84; }

    /* ══ KPI cards (same visual system as the owner dashboard's) ══ */
    .kpi {
        background: #fff; border: 0.5px solid #e5e7eb; border-radius: 14px; padding: 14px 16px;
        height: 100%; transition: transform .2s, box-shadow .2s;
    }
    .kpi:hover { transform: translateY(-2px); box-shadow: 0 12px 26px -14px rgba(16, 41, 77, .3); }
    .kpi--earn { --c: #16A34A; --c2: #DCFCE7; }
    .kpi--pipe { --c: #7C3AED; --c2: #EDE9FE; }
    .kpi--wd   { --c: #185FA5; --c2: #E6F1FB; }
    .kpi--net  { --c: #EA580C; --c2: #FFEDD5; }
    .kpi__top { display: flex; gap: 12px; align-items: flex-start; }
    .kpi__icon {
        width: 36px; height: 36px; border-radius: 10px; flex-shrink: 0;
        background: var(--c2); color: var(--c); display: flex; align-items: center; justify-content: center; font-size: 17px;
    }
    .kpi__label { font-size: 13px; font-weight: 700; color: #10294D; }
    .kpi__value { font-size: 20px; font-weight: 800; color: #0B1E3A; letter-spacing: -.01em; line-height: 1.25; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kpi__sub { font-size: 12px; font-weight: 600; color: var(--c); margin-top: 2px; }
    .kpi__spark { display: block; width: 100%; height: 38px; margin-top: 8px; }
    .kpi__line { fill: none; stroke: var(--c); stroke-width: 2; vector-effect: non-scaling-stroke; stroke-linejoin: round; stroke-linecap: round; }
    .kpi__area { fill: var(--c2); opacity: .9; }

    /* ══ Needs-you rows ══ */
    .afd-need { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 1.25rem; border-bottom: 0.5px solid #f3f4f6; flex-wrap: wrap; }
    .afd-need:last-child { border-bottom: none; }
    .afd-need__text { font-size: 13.5px; font-weight: 600; color: #111827; }
    .afd-need__sub { font-size: 12px; color: #9ca3af; margin-top: 2px; }
    .afd-need__cta { font-size: 12.5px; font-weight: 700; color: #185FA5; text-decoration: none; white-space: nowrap; }
    .afd-need__cta:hover { text-decoration: underline; }

    /* ── Page header (unused now but kept for other blade includes referencing it) ── */
    .dash-header { display: flex; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; gap: 1rem; }
    .dash-title { font-size: 22px; font-weight: 500; color: #111827; margin: 0 0 4px; }
    .dash-subtitle { font-size: 14px; color: #6b7280; margin: 0; }

    /* ── Shared card ─────────────────────────────────────── */
    .dash-card { background: #fff; border: 0.5px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
    .dash-card__head { padding: .85rem 1.25rem; border-bottom: 0.5px solid #e5e7eb; background: #fafafa; }

    /* ── Table ───────────────────────────────────────────── */
    .dash-th { padding: .75rem 1.1rem; font-size: 11px; font-weight: 500; color: #6b7280; text-transform: uppercase; letter-spacing: .06em; border: none; white-space: nowrap; }
    .dash-td { padding: .8rem 1.1rem; border: none; vertical-align: middle; }

    /* ── Commission type badges ──────────────────────────── */
    .comm-badge { display: inline-flex; align-items: center; font-size: 11px; font-weight: 500; padding: 3px 10px; border-radius: 99px; white-space: nowrap; }
    .comm-badge--new       { background: #E1F5EE; color: #0F6E56; }
    .comm-badge--recurring { background: #f3f4f6; color: #5F5E5A; }
    .comm-badge--team      { background: #FFF3DC; color: #8A5A0B; }

    /* ── Team program band ── */
    .afd-team { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; padding: 16px 1.25rem; }
    .afd-team__title { font-size: 14px; font-weight: 700; color: #10294D; margin: 0 0 3px; }
    .afd-team__sub { font-size: 12.5px; color: #6b7280; margin: 0; }
    .afd-team__cta { background: #185FA5; color: #fff !important; font-size: 13px; font-weight: 700; padding: 9px 16px; border-radius: 9px; text-decoration: none; white-space: nowrap; }
    .afd-team__cta:hover { background: #0F4A84; }

    /* ── Floating Action Button — mobile only ────────────── */
    .fab-register-lead {
        position: fixed; bottom: 24px; right: 20px; z-index: 999;
        display: none; align-items: center; gap: 10px;
        background: #185FA5; color: #fff; text-decoration: none; border-radius: 99px;
        box-shadow: 0 4px 20px rgba(24, 95, 165, 0.35); padding: 14px 18px; white-space: nowrap;
    }
    .fab-register-lead__label { font-size: 14px; font-weight: 500; }
    @media (max-width: 576px) {
        .fab-register-lead { display: inline-flex; }
    }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Shared blur toggle for every money figure on this page (same key the owner dashboard's
    // wallet toggle uses — one "hide my numbers" preference across roles).
    var KEY = 'cs_wallet_hidden';
    var hidden = false;
    try { hidden = localStorage.getItem(KEY) === '1'; } catch (e) {}
    function applyBlur() {
        document.querySelectorAll('.afd-money').forEach(function (el) {
            el.style.filter = hidden ? 'blur(8px)' : 'none';
            el.style.userSelect = hidden ? 'none' : 'auto';
        });
        var icon = document.querySelector('#afdBalanceToggle i');
        if (icon) icon.className = hidden ? 'ri-eye-off-line' : 'ri-eye-line';
        if (icon) icon.style.fontSize = '18px';
    }
    applyBlur();
    var toggleBtn = document.getElementById('afdBalanceToggle');
    if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            hidden = !hidden;
            try { localStorage.setItem(KEY, hidden ? '1' : '0'); } catch (e) {}
            applyBlur();
        });
    }

    // Copy-my-referral-link chip.
    var copyBtn = document.getElementById('afdCopyLink');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            var link = copyBtn.getAttribute('data-link');
            var label = document.getElementById('afdCopyLinkLabel');
            var revert = label.textContent;
            var done = function () {
                label.textContent = {!! json_encode(__('Copied!')) !!};
                setTimeout(function () { label.textContent = revert; }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(link).then(done, done);
            } else {
                var ta = document.createElement('textarea');
                ta.value = link; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); } catch (e) {}
                document.body.removeChild(ta); done();
            }
        });
    }
});
</script>
@endpush
