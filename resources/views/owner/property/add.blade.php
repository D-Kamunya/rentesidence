@extends('owner.layouts.app')

@section('content')
    <div class="main-content">
        <div class="page-content">
            <div class="container-fluid">
                <!-- Page Content Wrapper Start -->
                <div class="page-content-wrapper bg-white p-30 radius-20">
                    <!-- start page title -->
                    <div class="row">
                        <div class="col-12">
                            <div
                                class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
                                <div class="page-title-left">
                                    <h3 class="mb-sm-0">{{ $pageTitle }}</h3>
                                </div>
                                <div class="page-title-right">
                                    <ol class="breadcrumb mb-0">
                                        <li class="breadcrumb-item"><a href="{{ route('owner.dashboard') }}"
                                                title="{{ __('Dashboard') }}">{{ __('Dashboard') }}</a></li>
                                        <li class="breadcrumb-item"><a href="{{ route('owner.property.allProperty') }}"
                                                title="{{ __('Properties') }}">{{ __('Properties') }}</a>
                                        </li>
                                        <li class="breadcrumb-item active" aria-current="page">{{ $pageTitle }}</li>
                                    </ol>
                                </div>

                            </div>
                        </div>
                    </div>
                    <!-- end page title -->
                    <!-- All Property Area row Start -->
                    <div class="all-property-area">
                        <!-- Add Property Stepper Area Start -->
                        <div class="add-property-stepper-area">
                            <div class="row">
                                <!-- Stepper Start -->
                                <div class="col-12">
                                    <div id="msform">
                                        <!-- progressbar -->
                                        <div class="stepper-progressbar-wrap radius-10 theme-border p-25 mb-25">
                                            <ul id="progressbar" class="text-center">
                                                <li class="active" id="accountInformationStep">
                                                    <span class="form-stepper-nav-icon"><i
                                                            class="ri-home-4-fill"></i></span>
                                                    <span>{{ __('Property Information') }}</span>
                                                </li>
                                                <li id="locationStep">
                                                    <span class="form-stepper-nav-icon"><i
                                                            class="ri-map-pin-2-fill"></i></span>
                                                    <span>{{ __('Location') }}</span>
                                                </li>
                                                <li id="unitStep">
                                                    <span class="form-stepper-nav-icon"><i
                                                            class="ri-layout-4-fill"></i></span>
                                                    <span>{{ __('Unit') }}</span>
                                                </li>
                                                <li id="rentChargesStep">
                                                    <span class="form-stepper-nav-icon"><i
                                                            class="ri-file-text-fill"></i></span>
                                                    <span>{{ __('Rent & Charges') }}</span>
                                                </li>
                                                <li id="imageStep">
                                                    <span class="form-stepper-nav-icon"><i
                                                            class="ri-image-add-fill"></i></span>
                                                    <span>{{ __('Image') }}</span>
                                                </li>
                                            </ul>
                                        </div>
                                        <!-- Start:: fieldSets -->
                                        <fieldset>
                                            <div id="addHtmlForm"></div>
                                        </fieldset>
                                        <!-- End:: fieldSets -->
                                    </div>
                                </div>
                                <!-- Stepper End -->
                            </div>
                        </div>
                        <!-- Add Property Stepper Area End -->
                    </div>
                    <!-- All Property Area row End -->
                </div>
                <!-- Page Content Wrapper End -->
            </div>
        </div>
        <!-- End Page-content -->
    </div>

    <input type="hidden" id="property_id" value="{{ @$property->id }}">
    <input type="hidden" id="imageStoreRoute" value="{{ route('owner.property.image.store') }}">
    <input type="hidden" id="getPropertyInformationRoute" value="{{ route('owner.property.getPropertyInformation') }}">
    <input type="hidden" id="getLocationRoute" value="{{ route('owner.property.getLocation') }}">
    <input type="hidden" id="getUnitRoute" value="{{ route('owner.property.getUnitByPropertyId') }}">
    <input type="hidden" id="getRentChargeRoute" value="{{ route('owner.property.getRentCharge') }}">
@endsection

@push('style')
    {{-- Wizard buttons (all five steps): same CS look as the tenant wizard's ten-btn. One place, so every
         step matches. The step partials are rendered into #addHtmlForm by AJAX, so they inherit this. --}}
    <style>
        #msform .pw-nav {
            display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
            margin-top: 24px; padding-top: 18px; border-top: 1px solid #eef0f3;
        }
        #msform .pw-nav > .pw-btn--primary:only-child { margin-left: auto; }
        #msform .pw-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 7px;
            font-size: 13.5px; font-weight: 600; line-height: 1.2;
            padding: 11px 22px; min-height: 44px; border-radius: 8px; border: 1px solid transparent;
            cursor: pointer; white-space: nowrap; text-decoration: none;
            transition: background .15s, transform .12s, box-shadow .15s, color .15s;
        }
        #msform .pw-btn svg { flex-shrink: 0; margin: 0 !important; }
        #msform .pw-btn--primary { background: #185FA5; color: #fff; box-shadow: 0 2px 8px rgba(24,95,165,.22); }
        #msform .pw-btn--primary:hover,
        #msform .pw-btn--primary:focus-visible { background: #0F4A84; color: #fff; transform: translateY(-1px); box-shadow: 0 4px 14px rgba(24,95,165,.3); }
        #msform .pw-btn--ghost { background: #f3f4f6; color: #374151; border-color: #e5e7eb; }
        #msform .pw-btn--ghost:hover,
        #msform .pw-btn--ghost:focus-visible { background: #e5e7eb; color: #111827; }
        #msform .pw-btn--sm { font-size: 12.5px; padding: 7px 14px; min-height: 34px; }
        #msform .pw-btn[disabled] { opacity: .5; cursor: not-allowed; transform: none; box-shadow: none; }
        @media (max-width: 575.98px) {
            #msform .pw-nav > .pw-btn--primary { flex: 1 1 auto; }
        }
    </style>
@endpush

@push('script')
    <script src="{{ asset('assets/js/custom/property.js') }}?v={{ @filemtime(public_path('assets/js/custom/property.js')) }}"></script>
@endpush
