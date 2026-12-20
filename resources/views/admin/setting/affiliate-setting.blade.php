@extends('admin.layouts.app')

@section('content')
    <div class="main-content">
        <div class="page-content">
            <div class="container-fluid">
                <div class="page-content-wrapper bg-white p-30 radius-20">
                    @include('centresidence._design')

                    <div class="row">
                        <div class="col-12">
                            <div
                                class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                                <div class="page-title-left">
                                    <h3 class="mb-sm-0">{{ __('Settings') }}</h3>
                                </div>
                                <div class="page-title-right">
                                    <ol class="breadcrumb mb-0">
                                        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}"
                                                title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a></li>
                                        <li class="breadcrumb-item"><a href="#"
                                                title="{{ __('Settings') }}">{{ __('Settings') }}</a></li>
                                        <li class="breadcrumb-item active" aria-current="page">{{ $pageTitle }}
                                        </li>
                                    </ol>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="settings-page-layout-wrap position-relative">
                        <div class="row">
                            @include('admin.setting.sidebar')
                            <div class="col-md-12 col-lg-12 col-xl-8 col-xxl-9">
                                <div class="account-settings-rightside cs-card cs-card--pad cs-controls">
                                    <div class="language-settings-page-area">
                                        <div class="account-settings-content-box">
                                            <div class="account-settings-title border-bottom mb-20 pb-20">
                                                <div class="row align-items-center">
                                                    <div class="col-md-6">
                                                        <h4>{{ $pageTitle }}</h4>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="alert alert-info radius-4 mb-25" role="note"
                                                style="font-size:13px;line-height:1.6;">
                                                <strong>{{ __('These rates apply across every affiliate income line.') }}</strong>
                                                {{ __('The first-time rate is paid on an owner\'s first activity in each line; the recurring rate applies for the number of months set below (measured per line, from that line\'s first commission). Income lines:') }}
                                                <span class="d-block mt-1">
                                                    {{ __('Subscription (of the plan fee) · Rent (a set share of our rent fee) · Marketplace (a cut of our sale commission) · Tenant screening · Agreements ·') }}@if(config('centresidence.gas_live', false)) {{ __('Gas tokens (gas only) ·') }}@endif {{ __('Financing (origination fee).') }}
                                                </span>
                                                <span class="d-block mt-1 text-muted">
                                                    {{ __('For the usage lines (screening, agreements,') }}@if(config('centresidence.gas_live', false)) {{ __('gas tokens,') }}@endif {{ __('financing) the rate is applied to OUR take on each event, so a payout never exceeds what we earned — the affiliate earns from what their owners do, not just the plan they are on.') }}
                                                </span>
                                            </div>
                                            <form action="{{ route('admin.setting.general-setting.update') }}"
                                                method="post" enctype="multipart/form-data">
                                                @csrf
                                                <div class="settings-inner-box bg-white theme-border radius-4 mb-25">
                                                    <div class="settings-inner-box-fields p-20 pb-0">
                                                        <div class="row">

                                                            <!-- First-time commission rate -->
                                                            <div class="col-md-6 mb-25">
                                                                <label
                                                                    class="label-text-title color-heading font-medium mb-2">{{ __('First-time Commission Rate (%)') }}</label>
                                                                <input type="number" name="FIRST_TIME_COMMISSION_RATE"
                                                                    class="form-control"
                                                                    value="{{ getOption('FIRST_TIME_COMMISSION_RATE', 0) }}"
                                                                    min="0" max="100" step="0.01">
                                                            </div>

                                                            <!-- Recurring commission rate -->
                                                            <div class="col-md-6 mb-25">
                                                                <label
                                                                    class="label-text-title color-heading font-medium mb-2">{{ __('Recurring Commission Rate (%)') }}</label>
                                                                <input type="number" name="RECURRING_COMMISSION_RATE"
                                                                    class="form-control"
                                                                    value="{{ getOption('RECURRING_COMMISSION_RATE', 0) }}"
                                                                    min="0" max="100" step="0.01">
                                                            </div>

                                                            <!-- Number of recurring commission months -->
                                                            <div class="col-md-6 mb-25">
                                                                <label
                                                                    class="label-text-title color-heading font-medium mb-2">{{ __('Number of Recurring Commission Months') }}</label>
                                                                <input type="number" name="RECURRING_COMMISSION_MONTHS"
                                                                    class="form-control"
                                                                    value="{{ getOption('RECURRING_COMMISSION_MONTHS', 0) }}"
                                                                    min="1" step="1">
                                                            </div>

                                                        </div>
                                                    </div>
                                                </div>

                                                {{-- What an affiliate can use before certification (App\Services\AcademyAccess). --}}
                                                <div class="settings-inner-box bg-white theme-border radius-4 mb-25">
                                                    <div class="settings-inner-box-fields p-20 pb-0">
                                                        <h5 class="mb-2">{{ __('Before certification') }}</h5>
                                                        <p class="text-muted mb-20" style="font-size:13px;line-height:1.6;">
                                                            {{ __('Passing the opening modules opens the dashboard and lets an affiliate add a few leads. Withdrawals, marketing tools and everything else wait for certification. Set the modules to 0 to keep everything closed until certification.') }}
                                                        </p>
                                                        <div class="row">
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Opening modules (the first ones in the course)') }}</label>
                                                                <input type="number" name="affiliate_starter_modules" class="form-control"
                                                                    value="{{ getOption('affiliate_starter_modules', 3) }}" min="0" step="1">
                                                            </div>
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Leads allowed before certification') }}</label>
                                                                <input type="number" name="affiliate_starter_leads" class="form-control"
                                                                    value="{{ getOption('affiliate_starter_leads', 3) }}" min="0" step="1">
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                {{-- Team program — one level; the lead's share is paid by us ON TOP of the recruit's commission. --}}
                                                <div class="settings-inner-box bg-white theme-border radius-4 mb-25">
                                                    <div class="settings-inner-box-fields p-20 pb-0">
                                                        <h5 class="mb-2">{{ __('Team program') }}</h5>
                                                        <p class="text-muted mb-20" style="font-size:13px;line-height:1.6;">
                                                            {{ __('An affiliate with enough paying owners of their own can bring on other affiliates. On every commission a direct recruit earns, the team lead earns the override % below, paid by Centresidence on top (the recruit keeps their full commission). One level only; recruiting itself pays nothing; the override follows the recruit\'s commission window and reverses with it. Keep this OFF until counsel has signed off.') }}
                                                        </p>
                                                        <div class="row">
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Team program') }}</label>
                                                                <select name="TEAM_PROGRAM_ENABLED" class="form-control">
                                                                    <option value="0" @selected((int) getOption('TEAM_PROGRAM_ENABLED', 0) !== 1)>{{ __('Off') }}</option>
                                                                    <option value="1" @selected((int) getOption('TEAM_PROGRAM_ENABLED', 0) === 1)>{{ __('On') }}</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Team override (% of the recruit\'s commission)') }}</label>
                                                                <input type="number" name="TEAM_OVERRIDE_RATE" class="form-control"
                                                                    value="{{ getOption('TEAM_OVERRIDE_RATE', 5) }}" min="0" max="100" step="0.01">
                                                            </div>
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Paying owners needed to build and earn on a team') }}</label>
                                                                <input type="number" name="TEAM_MIN_PAYING_OWNERS" class="form-control"
                                                                    value="{{ getOption('TEAM_MIN_PAYING_OWNERS', 1) }}" min="1" step="1">
                                                            </div>
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('"Paying" = rent or usage revenue within (days)') }}</label>
                                                                <input type="number" name="TEAM_ACTIVE_DAYS" class="form-control"
                                                                    value="{{ getOption('TEAM_ACTIVE_DAYS', 60) }}" min="1" step="1">
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                {{-- Suspension — what happens to commission while an affiliate is suspended. --}}
                                                <div class="settings-inner-box bg-white theme-border radius-4 mb-25">
                                                    <div class="settings-inner-box-fields p-20 pb-0">
                                                        <h5 class="mb-2">{{ __('Suspension') }}</h5>
                                                        <p class="text-muted mb-20" style="font-size:13px;line-height:1.6;">
                                                            {{ __('Suspend is a pause while you decide; Archive ends the relationship. This chooses whether a SUSPENDED affiliate keeps earning on their owners. "Keep accruing": it builds up in their balance and they can withdraw it once reinstated; you can\'t archive them until it is settled. "Stop": nothing new is earned while suspended and nothing is back-paid on reinstatement. Archived affiliates never earn, whatever this says. The affiliate\'s suspended page and the "Commissions" help article follow this setting automatically; make sure the affiliate terms match.') }}
                                                        </p>
                                                        <div class="row">
                                                            <div class="col-md-6 mb-25">
                                                                <label class="label-text-title color-heading font-medium mb-2">{{ __('Commission while suspended') }}</label>
                                                                <select name="AFFILIATE_SUSPENDED_ACCRUES" class="form-control">
                                                                    <option value="0" @selected((int) getOption('AFFILIATE_SUSPENDED_ACCRUES', 0) !== 1)>{{ __('Stop (nothing new is earned)') }}</option>
                                                                    <option value="1" @selected((int) getOption('AFFILIATE_SUSPENDED_ACCRUES', 0) === 1)>{{ __('Keep accruing (withdrawable after reinstatement)') }}</option>
                                                                </select>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <button class="theme-btn"
                                                    title="{{ __('Update') }}">{{ __('Update') }}</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
