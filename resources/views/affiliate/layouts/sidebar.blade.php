@include('common.layouts._kb-nav-style')
@php
    // A small lock on pages the affiliate's training hasn't opened yet (AcademyAccess); the link explains why.
    $afAccess = app(\App\Services\AcademyAccess::class);
    $afLock   = '<i class="ri-lock-2-line" style="display:inline;width:auto;min-width:0;padding:0;font-size:11px;opacity:.65;margin-left:4px;letter-spacing:0;" aria-label="' . e(__('Locked')) . '"></i>';
    $afCertLock  = $afAccess->isCertified(auth()->user()?->affiliate) ? '' : $afLock;
    $afStartLock = $afAccess->hasStarted(auth()->user()?->affiliate) ? '' : $afLock;
@endphp
<div class="vertical-menu">
    <div data-simplebar class="h-100">
        @include('common.partials.menu-brand')

        <!--- Sidemenu -->
        <div id="sidebar-menu">
            <!-- Left Menu Start -->
            <ul class="metismenu list-unstyled" id="side-menu">

                <li>
                    <a href="{{ route('affiliate.dashboard') }}">
                        <i class="ri-dashboard-line"></i>
                        <span>{{ __('Dashboard') }}{!! $afStartLock !!}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('affiliate.marketplace.index') }}">
                        <i class="fa fa-shopping-basket" aria-hidden="true"></i>
                        <span>{{ __('Lead Marketplace') }}{!! $afCertLock !!}@include('partials.nav-count', ['n' => $navBadges['marketplace_leads'] ?? 0])</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('affiliate.leads') }}">
                        <i class="fa fa-cog" aria-hidden="true"></i>
                        <span>{{ __('My Leads') }}{!! $afStartLock !!}@include('partials.nav-count', ['n' => $navBadges['lead_suggestions'] ?? 0])</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('affiliate.academy.index') }}">
                        <i class="fa fa-graduation-cap"></i>
                        <span>{{ __('Academy') }}@include('partials.nav-count', ['n' => $navBadges['academy'] ?? 0])</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('affiliate.marketing-tools') }}">
                        <i class="ri-lightbulb-line"></i>
                        <span>{{ __('Marketing Tools') }}{!! $afCertLock !!}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('affiliate.materials.index') }}">
                        <i class="fa fa-shopping-bag" aria-hidden="true"></i>
                        <span>{{ __('Marketing Materials') }}{!! $afCertLock !!}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('affiliate.referrals.index') }}">
                        <i class="ri-group-line"></i>
                        <span>{{ __('My Referrals') }}{!! $afCertLock !!}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('affiliate.commissions.index') }}">
                        <i class="ri-money-dollar-circle-line"></i>
                        <span>{{ __('Earnings / Wallet') }}{!! $afCertLock !!}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('affiliate.leaderboard') }}">
                        <i class="ri-trophy-line"></i>
                        <span>{{ __('Leaderboard') }}{!! $afCertLock !!}</span>
                    </a>
                </li>

                @if ((int) getOption('TEAM_PROGRAM_ENABLED', 0) === 1)
                <li>
                    <a href="{{ route('affiliate.team.index') }}">
                        <i class="ri-team-line"></i>
                        <span>{{ __('Your Team') }}{!! $afCertLock !!}</span>
                    </a>
                </li>
                @endif

                {{-- Support — reach our team (reusable support rail). --}}
                <li>
                    <a href="{{ route('support.index') }}">
                        <i class="ri-customer-service-2-line"></i>
                        <span>{{ __('Support') }}@include('partials.nav-count', ['n' => $navBadges['support'] ?? 0])</span>
                    </a>
                </li>
                {{-- Install app (auto-hides once installed). --}}
                <li>
                    <a href="#" data-cs-install onclick="return window.csPwaInstall ? (window.csPwaInstall(), false) : true;">
                        <i class="ri-smartphone-line"></i>
                        <span>{{ __('Install app') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('affiliate.kb.index') }}" class="kb-nav-highlight">
                        <i class="fa fa-book"></i>
                        <span>{{ __('Knowledge Base') }}{!! $afCertLock !!}</span>
                    </a>
                </li>
            </ul>
        </div>

        <!-- Sidebar -->
    </div>
</div>
