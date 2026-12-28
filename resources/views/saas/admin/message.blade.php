@extends('admin.layouts.app')

@section('content')
    <div class="main-content">
        <div class="page-content">
            <div class="container-fluid">
                <div class="page-content-wrapper bg-white p-30 radius-20 cs-controls">
                    @include('centresidence._design')
                    @include('partials.dev-credentials')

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
                    <div class="row">
                        <div class="billing-center-area cs-card cs-card--pad">
                            <table id="messageDataTable" class="table responsive theme-border p-20 ">
                                <thead>
                                    <th>{{ __('SL') }}</th>
                                    <th data-priority="1">{{ __('Name') }}</th>
                                    <th>{{ __('Email') }}</th>
                                    <th>{{ __('Phone') }}</th>
                                    <th>{{ __('Received') }}</th>
                                    <th>{{ __('Status') }}</th>
                                    <th>{{ __('Action') }}</th>
                                </thead>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="modal fade cs-modal" id="replyModal" tabindex="-1" aria-labelledby="replyModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title" id="replyModalLabel"><span class="modalTitle">{{ __('Reply Message') }}</span>
                    </h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"><span
                            class="iconify" data-icon="akar-icons:cross"></span></button>
                </div>
                <form class="ajax" action="{{ route('admin.message.reply') }}" method="post"
                    enctype="multipart/form-data" data-handler="getShowMessage">
                    <input type="hidden" class="id" name="id">
                    <div class="modal-body">
                        <div class="modal-inner-form-box border-bottom mb-25">
                            <div class="row">
                                <div class="col-md-12 mb-25">
                                    <table class="table ">
                                        <tr>
                                            <th class="w-25">{{ __('Name') }}</th>
                                            <td class="name"></td>
                                        </tr>
                                        <tr>
                                            <th class="w-25">{{ __('Email') }}</th>
                                            <td class="email"></td>
                                        </tr>
                                        <tr>
                                            <th class="w-25">{{ __('Phone') }}</th>
                                            <td class="phone"></td>
                                        </tr>
                                        <tr>
                                            <th class="w-25">{{ __('Received') }}</th>
                                            <td class="received"></td>
                                        </tr>
                                        <tr>
                                            <th class="w-25">{{ __('Subject') }}</th>
                                            <td class="subject"></td>
                                        </tr>
                                        <tr>
                                            <th class="w-25">{{ __('Message') }}</th>
                                            <td class="message"></td>
                                        </tr>
                                        <tr class="referral-sec d-none">
                                            <th class="w-25">{{ __('Referred by') }}</th>
                                            <td class="referral" style="color:#0F6E56;font-weight:600;"></td>
                                        </tr>
                                        <tr class="reply-sec d-none">
                                            <th class="w-25">{{ __('Reply') }}</th>
                                            <td class="reply"></td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-12 mb-25">
                                    <label
                                        class="label-text-title color-heading font-medium mb-2">{{ __('Reply') }}</label>
                                    <textarea name="reply" class="form-control"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-start">
                        <a href="javascript:void(0)" class="theme-btn-back me-3" data-bs-dismiss="modal"
                            title="{{ __('Back') }}">{{ __('Back') }}</a>
                        <button type="submit" class="theme-btn me-3"
                            title="{{ __('Reply') }}">{{ __('Reply') }}</button>
                    </div>
                </form>
                {{-- Trial-enquiry onboarding: a separate form (its own action) shown by JS only for a
                     trial-intent message that hasn't been onboarded yet. Do it after due diligence. --}}
                <div class="modal-footer justify-content-start" id="createOwnerFooter" style="display:none;border-top:1px dashed #E6E1D8;">
                    <form method="POST" id="createOwnerForm" action="">
                        @csrf
                        <button type="submit" class="theme-btn"
                            data-cs-confirm="{{ __('Create a Free owner account from this enquiry and send their login details? Do this only after confirming the request is genuine.') }}">
                            {{ __('Create owner account') }}
                        </button>
                    </form>
                    <span class="ms-2" style="font-size:12.5px;color:#9aa2ad;align-self:center;">{{ __('Sign-up enquiry — creates a Free account. Do it after your due-diligence check.') }}</span>
                </div>
                <div class="modal-footer justify-content-start" id="ownerCreatedFooter" style="display:none;">
                    <span style="font-size:13px;color:#0F6E56;font-weight:600;">✓ {{ __('An owner account has been created from this enquiry.') }}</span>
                </div>
                {{-- Stream 1: hand an un-attributed, un-onboarded enquiry to the affiliate lead pool.
                     cs-confirm lives on the FORM (it skips submit buttons). --}}
                <div class="modal-footer justify-content-start" id="marketplaceFooter" style="display:none;border-top:1px dashed #E6E1D8;">
                    <form method="POST" id="sendMarketplaceForm" action=""
                        data-cs-confirm="{{ __('Add this enquiry to the lead marketplace for any affiliate to claim and work?') }}">
                        @csrf
                        <button type="submit" class="theme-btn" style="background:#0F6E56;">{{ __('Send to lead marketplace') }}</button>
                    </form>
                    <span class="ms-2" style="font-size:12.5px;color:#9aa2ad;align-self:center;">{{ __('Use for leads you want affiliates to work; keep direct, hot asks for yourself.') }}</span>
                </div>
                <div class="modal-footer justify-content-start" id="inMarketplaceFooter" style="display:none;">
                    <span style="font-size:13px;color:#0F6E56;font-weight:600;">✓ {{ __('This enquiry is in the lead marketplace.') }}</span>
                </div>
            </div>
        </div>
    </div>
    <input type="hidden" id="messageIndexRoute" value="{{ route('admin.message.index') }}">
    <input type="hidden" id="messageInfoRoute" value="{{ route('admin.message.get.info') }}">
    <input type="hidden" id="createOwnerRoute" value="{{ route('admin.message.create-owner', ['id' => 'ID_PLACEHOLDER']) }}">
    <input type="hidden" id="sendMarketplaceRoute" value="{{ route('admin.message.send-to-marketplace', ['id' => 'ID_PLACEHOLDER']) }}">
@endsection

@push('style')
    @include('common.layouts.datatable-style')
@endpush

@push('script')
    @include('common.layouts.datatable-script')
    @php($messageJs = public_path('assets/js/custom/message.js'))
    <script src="{{ asset('assets/js/custom/message.js') }}?v={{ file_exists($messageJs) ? filemtime($messageJs) : '1' }}"></script>
@endpush
