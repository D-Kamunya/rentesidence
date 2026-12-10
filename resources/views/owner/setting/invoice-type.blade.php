@extends('owner.layouts.app')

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
                                        <li class="breadcrumb-item"><a href="{{ route('owner.dashboard') }}"
                                                title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a></li>
                                        <li class="breadcrumb-item"><a href="#"
                                                title="{{ __('Settings') }}">{{ __('Settings') }}</a></li>
                                        <li class="breadcrumb-item active" aria-current="page">{{ $pageTitle }}</li>
                                    </ol>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="settings-page-layout-wrap position-relative">
                        <div class="row">
                            @include('owner.setting.sidebar')
                            <div class="col-md-12 col-lg-12 col-xl-8 col-xxl-9">
                                @php
                                    $ipOwner = \App\Models\Owner::where('user_id', auth()->id())->first();
                                    $ipCurrent = ownerInvoicePrefix((int) auth()->id());
                                    $ipCustom = ownerInvoicePrefixClean((string) ($ipOwner->invoice_prefix ?? '')) !== '';
                                @endphp
                                <div class="account-settings-rightside cs-card cs-card--pad cs-controls">
                                    <div class="invoice-type-settings-page-area">
                                        <div class="account-settings-content-box">
                                            <div class="account-settings-title border-bottom mb-20 pb-20">
                                                <div class="row align-items-center">
                                                    <div class="col-md-6">
                                                        <h4>{{ $pageTitle }}</h4>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="property-details-right text-end">
                                                            <button type="button" class="cs-btn cs-btn--primary" id="add" data-paused-lock
                                                                title="{{ __('Add Invoice Type') }}">
                                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg> {{ __('Add Invoice Type') }}
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="invoice-type-table-area">
                                                <div class="pt-2">
                                                    <table id="datatableSettingsInvoiceType"
                                                        class="table bg-white theme-border p-20 dt-responsive">
                                                        <thead>
                                                            <tr>
                                                                <th>{{ __('Name') }}</th>
                                                                <th>{{ __('Tax') }}</th>
                                                                <th>{{ __('Action') }}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            @foreach ($invoiceTypes as $invoiceType)
                                                                <tr>
                                                                    <td>{{ $invoiceType->name }}</td>
                                                                    <td>{{ number_format($invoiceType->tax, 2) }}{{ taxSetting(auth()->id())->type == TAX_TYPE_PERCENTAGE ? '%' : '' }}
                                                                    </td>
                                                                    <td>
                                                                        <div class="tbl-action-btns d-inline-flex">
                                                                            <a class="p-1 tbl-action-btn edit"
                                                                                data-item="{{ $invoiceType }}"
                                                                                title="Edit"><span class="iconify"
                                                                                    data-icon="clarity:note-edit-solid"></span>
                                                                            </a>
                                                                            @if ($invoiceType->name != 'Rent')
                                                                            <a href="#"
                                                                                class="p-1 tbl-action-btn deleteItem"
                                                                                data-formid="delete_row_form_{{ $invoiceType->id }}"
                                                                                title="Delete"><span class="iconify"
                                                                                    data-icon="ep:delete-filled"></span></a>
                                                                            @endif
                                                                            <form
                                                                                action="{{ route('owner.setting.invoice-type.destroy', [$invoiceType->id]) }}"
                                                                                method="post"
                                                                                id="delete_row_form_{{ $invoiceType->id }}">
                                                                                {{ method_field('DELETE') }}
                                                                                <input type="hidden" name="_token"
                                                                                    value="{{ csrf_token() }}">
                                                                            </form>
                                                                        </div>
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        {{-- One card, two sections: .account-settings-rightside is full-height, so a second card pushed the table off screen. --}}
                                                <div class="ip-section" id="invoicePrefix">
                                            <span class="ip-eyebrow">{{ __('Numbering') }}</span>
                                            <h4 class="mb-2">{{ __('Invoice number prefix') }}</h4>
                                            {{-- The state is said in words, so an empty box never looks broken and a grey
                                                 placeholder is never mistaken for a saved value (queue 2026-12-09 #5). --}}
                                            <div class="ip-state">
                                                <span class="ip-state__label">{{ __('In use now') }}</span>
                                                <span class="ip-state__chip">{{ $ipCurrent }}</span>
                                                <span class="ip-state__src">
                                                    @if ($ipCustom)
                                                        {{ __('your own prefix') }}
                                                    @else
                                                        {{ __('made from your business name') }}
                                                        (<a href="{{ route('profile') }}">{{ __('Profile → Print Details') }}</a>)
                                                    @endif
                                                </span>
                                                <span class="ip-state__eg">{{ __('e.g.') }} {{ $ipCurrent }}-00000123</span>
                                            </div>
                                            <label for="ipInput" class="ip-label">
                                                {{ $ipCustom ? __('Your own prefix') : __('Want your own? (optional)') }}
                                            </label>
                                            <form action="{{ route('owner.setting.invoice-prefix.update') }}" method="POST" class="ip-form">
                                                @csrf
                                                <input type="text" id="ipInput" name="invoice_prefix" maxlength="12" class="form-control ip-input"
                                                       value="{{ $ipCustom ? $ipOwner->invoice_prefix : '' }}" placeholder="{{ __('e.g. ABC') }}"
                                                       aria-label="{{ __('Invoice number prefix') }}">
                                                <button type="submit" class="ip-save">{{ __('Save') }}</button>
                                            </form>
                                            <small class="ip-hint">
                                                {{ __('Letters and numbers only, up to 12. New invoices use it; invoices already sent keep their numbers.') }}
                                                @if ($ipCustom)
                                                    {{ __('Clear the box and save to go back to') }} <strong>{{ ownerInvoicePrefix((int) auth()->id(), true) }}</strong> {{ __('(from your business name).') }}
                                                @endif
                                            </small>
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
    </div>

    <div class="modal fade cs-modal" id="addInvoiceTypeModal" tabindex="-1" aria-labelledby="addInvoiceTypeModalLabel"
        aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title" id="addInvoiceTypeModalLabel">{{ __('Add Invoice Type') }}</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"><span
                            class="iconify" data-icon="akar-icons:cross"></span>
                    </button>
                </div>
                <form class="ajax" action="{{ route('owner.setting.invoice-type.store') }}" method="post"
                    data-handler="getShowMessage">
                    <div class="modal-body">
                        <div class="modal-inner-form-box">
                            <div class="row">
                                <div class="col-md-6">
                                    <label
                                        class="label-text-title color-heading font-medium mb-2">{{ __('Name') }}</label>
                                    <input type="text" name="name" class="form-control"
                                        placeholder="{{ __('Name') }}">
                                </div>
                                <div class="col-md-6">
                                    <label class="label-text-title color-heading font-medium mb-2">{{ __('Tax') }}
                                        ({{ taxSetting(auth()->id())->type == TAX_TYPE_PERCENTAGE ? '%' : 'Fixed' }})</label>
                                    <input type="text" name="tax" class="form-control"
                                        placeholder="{{ __('Tax') }}">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-end gap-2">
                        <button type="button" class="cs-btn cs-btn--ghost" data-bs-dismiss="modal"
                            title="{{ __('Back') }}">{{ __('Back') }}</button>
                        <button type="submit" class="cs-btn cs-btn--primary"
                            title="{{ __('Add Invoice Type') }}">{{ __('Submit') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade edit_modal" id="editInvoiceTypeModal" tabindex="-1"
        aria-labelledby="editInvoiceTypeModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title" id="editInvoiceTypeModalLabel">{{ __('Edit Invoice Type') }}</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"><span
                            class="iconify" data-icon="akar-icons:cross"></span>
                    </button>
                </div>
                <form class="ajax" action="{{ route('owner.setting.invoice-type.store') }}" method="post"
                    data-handler="getShowMessage">
                    <input type="hidden" name="id">
                    <div class="modal-body">
                        <div class="modal-inner-form-box">
                            <div class="row">
                                <div class="col-md-6">
                                    <label
                                        class="label-text-title color-heading font-medium mb-2">{{ __('Name') }}</label>
                                    <input type="text" name="name" class="form-control"
                                        placeholder="{{ __('Name') }}">
                                </div>
                                <div class="col-md-6">
                                    <label class="label-text-title color-heading font-medium mb-2">{{ __('Tax') }}
                                        ({{ taxSetting(auth()->id())->type == TAX_TYPE_PERCENTAGE ? '%' : 'Fixed' }})</label>
                                    <input type="text" name="tax" class="form-control"
                                        placeholder="{{ __('Tax') }}">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-end gap-2">
                        <button type="button" class="cs-btn cs-btn--ghost" data-bs-dismiss="modal"
                            title="Back">{{ __('Back') }}</button>
                        <button type="submit" class="cs-btn cs-btn--primary"
                            title="{{ __('Update') }}">{{ __('Update') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('style')
    @include('common.layouts.datatable-style')
    <style>
        /* Its own section, clearly apart from the invoice-types table above (it read as a display error). */
        .ip-section { margin-top:56px; padding-top:32px; border-top:1px solid #e5e7eb; }
        .ip-eyebrow { display:block; font-size:11px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#9ca3af; margin-bottom:6px; }
        .ip-state { display:flex; align-items:center; flex-wrap:wrap; gap:6px 10px; padding:12px 14px; margin:4px 0 18px;
            background:#F0F7FF; border:1px solid #D6E7F8; border-radius:10px; font-size:13.5px; color:#374151; max-width:640px; }
        .ip-state__label { font-weight:600; color:#0C447C; }
        .ip-state__chip { font-weight:700; letter-spacing:.05em; padding:3px 10px; border-radius:7px; background:#185FA5; color:#fff; }
        .ip-state__src { color:#4B5563; }
        .ip-state__src a { color:#185FA5; font-weight:600; }
        .ip-state__eg { color:#6B7280; font-size:12.5px; margin-left:auto; }
        .ip-label { display:block; font-size:13px; font-weight:600; color:#374151; margin-bottom:6px; }
        /* Input and Save share one height and baseline (the legacy theme-btn sat taller and lower). */
        .ip-form { display:flex; align-items:stretch; gap:8px; max-width:340px; }
        .ip-form .ip-input { height:40px; text-transform:uppercase; flex:1 1 auto; min-width:0; }
        .ip-form .ip-input::placeholder { text-transform:none; }
        .ip-save { height:40px; padding:0 20px; border:0; border-radius:8px; background:#185FA5; color:#fff; font-weight:600; font-size:13.5px; }
        .ip-save:hover { background:#0F4A84; }
        .ip-hint { display:block; margin-top:8px; font-size:12px; color:#6b7280; max-width:640px; }
    </style>
@endpush

@push('script')
    @include('common.layouts.datatable-script')

    <script src="{{ asset('/') }}assets/js/pages/settings-invoice-type-datatables.init.js"></script>
    <script src="{{ asset('assets/js/custom/invoice-type.js') }}?v={{ @filemtime(public_path('assets/js/custom/invoice-type.js')) }}"></script>
@endpush
