@extends('admin.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                @include('centresidence._design')

                <div class="row">
                    <div class="col-12">
                        <div class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                            <div class="page-title-left">
                                <h3 class="mb-sm-0">{{ __('Settings') }}</h3>
                            </div>
                            <div class="page-title-right">
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}" title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a></li>
                                    <li class="breadcrumb-item"><a href="#" title="{{ __('Settings') }}">{{ __('Settings') }}</a></li>
                                    <li class="breadcrumb-item active" aria-current="page">{{ $pageTitle }}</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="settings-page-layout-wrap position-relative">
                    <div class="row">
                        @include('admin.setting.sidebar')

                        <div class="col-md-12 col-lg-12 col-xl-8 col-xxl-9">
                            <div class="mb-4">
                                <h2 style="font-size:20px;font-weight:600;color:#111827;margin:0 0 4px;">{{ $pageTitle }}</h2>
                                <p style="font-size:13.5px;color:#6b7280;margin:0;">{{ __('Kenya monthly rental income (MRI). Used for the owners\' monthly report. Confirm rates against the current Finance Act.') }}</p>
                            </div>

                            <form action="{{ route('admin.tax.settings.update') }}" method="POST"
                                  style="background:#fff;border:0.5px solid #e5e7eb;border-radius:12px;padding:22px;max-width:640px;">
                                @csrf
                                @method('PUT')

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('MRI rate (%)') }}</label>
                                    <input type="number" name="mri_tax_rate" min="0" max="100" step="any" required value="{{ $rate }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('The current rate on gross residential rent received.') }}</p>
                                </div>

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('…applies to months from') }}</label>
                                    <input type="date" name="mri_tax_rate_from"  value="{{ $rateFrom }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('Leave empty if the rate has not changed. Months before this date use the previous rate.') }}</p>
                                </div>

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('Previous rate (%)') }}</label>
                                    <input type="number" name="mri_tax_rate_previous" min="0" max="100" step="any" value="{{ $ratePrevious }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('Used for months before the date above.') }}</p>
                                </div>

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('Affordable Housing Levy on rent (%)') }}</label>
                                    <input type="number" name="mri_housing_levy_rate" min="0" max="100" step="any" required value="{{ $levyRate }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('Shown as its own line. 0 = not applied.') }}</p>
                                </div>

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('Return due on day') }}</label>
                                    <input type="number" name="mri_due_day" min="1" max="28" required value="{{ $dueDay }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('Day of the following month the return is due.') }}</p>
                                </div>

                                <div style="margin-bottom:20px;">
                                    <label style="display:block;font-size:12px;font-weight:500;color:#374151;margin-bottom:6px;">{{ __('Remind owners this many days before') }}</label>
                                    <input type="number" name="mri_reminder_days" min="1" max="15" required value="{{ $reminderDays }}"
                                           style="width:180px;border:0.5px solid #e5e7eb;border-radius:9px;padding:10px 12px;font-size:14px;outline:none;">
                                    <p style="font-size:11.5px;color:#9ca3af;margin:6px 0 0;">{{ __('One reminder per month if not marked filed.') }}</p>
                                </div>
                                <button type="submit"
                                        style="background:#185FA5;color:#fff;border:none;border-radius:9px;font-size:13.5px;font-weight:500;padding:10px 22px;cursor:pointer;">
                                    {{ __('Save Settings') }}
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
