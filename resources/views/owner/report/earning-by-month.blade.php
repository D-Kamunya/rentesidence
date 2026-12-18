@extends('owner.layouts.app')

@section('content')
    <div class="main-content">
        <div class="page-content">
            <div class="container-fluid">
                <div class="page-content-wrapper bg-white p-30 radius-20">
                    @include('centresidence._design')

                    <div class="cs-titlebar">
                        <div>
                            <h1 class="cs-title">{{ $pageTitle }}</h1>
                            <ol class="cs-crumb"><li><a href="{{ route('owner.dashboard') }}">{{ __('Dashboard') }}</a></li><li>›</li><li>{{ __('Report') }}</li><li>›</li><li>{{ $pageTitle }}</li></ol>
                        </div>
                    </div>

                    <div class="cs-card cs-card--pad cs-controls" style="margin-bottom:16px;">
                        <div class="row align-items-center">
                            <div class="col-md-4 mb-2">
                                <select class="form-select" name="property_id" id="property_id">
                                    <option value="" selected>--{{ __('Whole portfolio') }}--</option>
                                    @foreach ($properties as $property)
                                        <option value="{{ $property->id }}">{{ $property->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="cs-card"><div class="cs-card__body">
                        <table id="lossProfitDataTable" class="table aaa dt-responsive" style="width:100%;">
                            <thead>
                                <tr>
                                    <th>{{ __('SL') }}</th>
                                    <th class="text-center">{{ __('Month') }}</th>
                                    <th class="text-end">{{ __('Income') }}</th>
                                    <th class="text-end">{{ __('Expense') }}</th>
                                    <th class="text-end">{{ __('Profit/Loss') }}</th>
                                </tr>
                            </thead>
                            <tfoot>
                                <tr>
                                    <th colspan="2"></th>
                                    <th></th>
                                    <th></th>
                                    <th></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div></div>
                </div>
            </div>
        </div>
    </div>
    <input type="hidden" id="ownerName" value="{{ auth()->user()->getNameAttribute() }}">
    <input type="hidden" id="appName" value="{{ getOption('app_name') }}">
    <input type="hidden" id="lossProfitReportRoute" value="{{ route('owner.reports.loss-profit.by.month') }}">
    <input type="hidden" id="reportExportRoute" value="{{ route('owner.reports.export', 'loss-profit') }}">
@endsection
@push('style')
    @include('common.layouts.datatable-style')
@endpush
@push('script')
    @include('common.layouts.datatable-script')
    <script src="{{ asset('assets/js/custom/report-loss-profit.js') }}?v={{ @filemtime(public_path('assets/js/custom/report-loss-profit.js')) }}"></script>
@endpush
