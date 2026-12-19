@extends('admin.layouts.app')

@section('content')
    <div class="main-content">
        <div class="page-content">
            <div class="container-fluid">
                <div class="page-content-wrapper bg-white p-30 radius-20 cs-controls">
                    @include('centresidence._design')

                    <div class="row">
                        <div class="col-12">
                            <div
                                class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                                <div class="page-title-left">
                                    <h3 class="mb-sm-0">{{ $pageTitle }}</h3>
                                </div>
                                <div class="page-title-right">
                                    <ol class="breadcrumb mb-0">
                                        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}"
                                                title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a></li>
                                        <li class="breadcrumb-item active" aria-current="page">{{ $pageTitle }}</li>
                                    </ol>
                                </div>
                            </div>
                        </div>
                    </div>
                    @include('admin.affiliates._coverage')

                    <div class="row">
                        <div class="col-xl-12 col-xxl-6">
                            <div class="row justify-content-end">
                                <div class="col-auto mb-25">
                                    <a href="{{ route('admin.affiliates.register.form') }}" class="theme-btn w-auto"
                                        title="{{ __('Add New Affiliate') }}">{{ __('Add New Affiliate') }}</a>
                                </div>
                            </div>
                        </div>
                    </div>
                    {{-- Active ↔ Archived. Archived = relationship over: hidden from counts, history kept, restorable. --}}
                    <div class="d-flex align-items-center flex-wrap mb-15" style="gap:8px;">
                        @php($tabBase = 'display:inline-flex; align-items:center; gap:6px; border-radius:99px; font-size:13px; font-weight:500; padding:6px 14px; text-decoration:none;')
                        <a href="{{ route('admin.affiliates.index') }}"
                           style="{{ $tabBase }} {{ $view === 'active' ? 'background:#185FA5; color:#fff;' : 'background:#F4F5F7; color:#4B5563;' }}">{{ __('Active & suspended') }}</a>
                        <a href="{{ route('admin.affiliates.index', ['view' => 'archived']) }}"
                           style="{{ $tabBase }} {{ $view === 'archived' ? 'background:#185FA5; color:#fff;' : 'background:#F4F5F7; color:#4B5563;' }}">{{ __('Archived') }} ({{ $archivedCount }})</a>
                        @if ($view === 'archived')
                            <span style="font-size:12px; color:#6B7280;">{{ __('Archived affiliates have no access and earn nothing new. Their history is kept. Delete permanently is only offered for records with no history at all.') }}</span>
                        @endif
                    </div>
                    <div class="row">
                        <div class="billing-center-area cs-card cs-card--pad">
                            <table id="allAffiliateDataTable" class="table responsive theme-border p-20 ">
                                <thead>
                                    <th>{{ __('SL') }}</th>
                                    <th data-priority="1">{{ __('Name') }}</th>
                                    <th>{{ __('Email') }}</th>
                                    <th>{{ __('Contact Number') }}</th>
                                    <th>{{ __('Referral Code') }}</th>
                                    <th>{{ __('Status') }}</th>
                                </thead>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- The datatable's ajax URL carries ?view=archived when on the Archived tab (jQuery appends its params with &). --}}
    <input type="hidden" id="adminAffiliateRoute" value="{{ $view === 'archived' ? route('admin.affiliates.index', ['view' => 'archived']) : route('admin.affiliates.index') }}">
    @include('admin.partials.user-message-modal')
@endsection

@push('style')
    @include('common.layouts.datatable-style')
@endpush

@push('script')
    @include('common.layouts.datatable-script')
    <script src="{{ asset('assets/js/custom/affiliate.js') }}?v={{ @filemtime(public_path('assets/js/custom/affiliate.js')) }}"></script>
@endpush
