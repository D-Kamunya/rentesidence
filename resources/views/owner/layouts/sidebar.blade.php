@include('common.layouts._kb-nav-style')
<div class="vertical-menu">
    <div data-simplebar class="h-100">
        @include('common.partials.menu-brand')
        <!--- Sidemenu -->
        <div id="sidebar-menu">
            <!-- Left Menu Start -->
            <ul class="metismenu list-unstyled" id="side-menu">

                <li>
                    <a href="{{ route('owner.dashboard') }}">
                        <i class="ri-dashboard-line"></i>
                        <span>{{ __('Dashboard') }}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('owner.products.index') }}" data-tour="owner-shop">
                        <i class="ri-store-2-line"></i>
                        <span>{{ __('My Shop') }}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('owner.order.index') }}" >
                        <i class="ri-bill-line"></i>
                        <span>{{ __('Product Orders') }}@include('partials.nav-count', ['n' => $navBadges['orders_dispatch'] ?? 0])</span>
                    </a>
                </li>

                <li>
                    <a href="javascript: void(0);" class="has-arrow" data-tour="owner-financing">
                        <i class="ri-funds-line"></i>
                        <span>{{ __('Financing') }}</span>
                    </a>
                    <ul class="sub-menu {{ @$navFinancingMMShowClass }}" aria-expanded="false">
                        <li class="{{ @$subNavBrowseOffersMMActiveClass }}">
                            <a href="{{ route('owner.financing.index') }}"
                                class="{{ @$subNavBrowseOffersActiveClass }}">{{ __('Browse offers') }}</a>
                        </li>
                        <li class="{{ @$subNavMyFinancingMMActiveClass }}">
                            <a href="{{ route('owner.financing.mine') }}"
                                class="{{ @$subNavMyFinancingActiveClass }}">{{ __('My financing') }}</a>
                        </li>
                        <li class="{{ @$subNavRentDeductionsMMActiveClass }}">
                            <a href="{{ route('owner.financing.deductions') }}"
                                class="{{ @$subNavRentDeductionsActiveClass }}">{{ __('Rent & deductions') }}</a>
                        </li>
                        <li class="{{ @$subNavSiteSurveysMMActiveClass }}">
                            <a href="{{ route('owner.financing.surveys') }}"
                                class="{{ @$subNavSiteSurveysActiveClass }}">{{ __('Site surveys') }}</a>
                        </li>
                        <li class="{{ @$subNavMyDevicesMMActiveClass }}">
                            <a href="{{ route('owner.devices.index') }}"
                                class="{{ @$subNavMyDevicesActiveClass }}">{{ __('My devices') }}</a>
                        </li>
                    </ul>
                </li>

                <li>
                    <a href="javascript: void(0);" class="has-arrow" data-tour="owner-properties">
                        <i class="ri-building-line"></i>
                        <span>{{ __('Properties') }}</span>
                    </a>
                    <ul class="sub-menu {{ @$navPropertyMMShowClass }}" aria-expanded="false">
                        <li class="{{ @$subNavAllPropertyMMActiveClass }}">
                            <a href="{{ route('owner.property.allProperty') }}"
                                class="{{ @$subNavAllPropertyActiveClass }}">{{ __('All Property') }}</a>
                        </li>
                        <li class="{{ @$subNavAllUnitMMActiveClass }}">
                            <a href="{{ route('owner.property.allUnit') }}"
                                class="{{ @$subNavAllUnitActiveClass }}">{{ __('All Unit') }}</a>
                        </li>
                        <li class="{{ @$subNavOwnPropertyActiveClass }}">
                            <a href="{{ route('owner.property.ownProperty') }}"
                                class="{{ @$subNavOwnPropertyActiveClass }}">{{ __('Own Property') }}</a>
                        </li>
                        <li class="{{ @$subNavLeasePropertyActiveClass }}">
                            <a href="{{ route('owner.property.leaseProperty') }}"
                                class="{{ @$subNavLeasePropertyActiveClass }}">{{ __('Lease Property') }}</a>
                        </li>
                        <li class="{{ @$subNavVacancyShareMMActiveClass }}">
                            <a href="{{ route('owner.vacancy.share') }}"
                                class="{{ @$subNavVacancyShareActiveClass }}">{{ __('Property pages & QR') }}</a>
                        </li>
                        <li class="{{ @$subNavPropertyPhotosMMActiveClass }}">
                            <a href="{{ route('owner.property.photos-overview') }}"
                                class="{{ @$subNavPropertyPhotosActiveClass }}">{{ __('Property Photos') }}</a>
                        </li>
                    </ul>
                </li>

                <li>
                    <a href="javascript: void(0);" class="has-arrow" data-tour="owner-tenants">
                        <i class="ri-user-3-line"></i>
                        <span>{{ __('Tenants') }}</span>
                    </a>
                    <ul class="sub-menu {{ @$navTenantMMShowClass }}" aria-expanded="false">
                        <li class="{{ @$subNavAllTenantMMActiveClass }}">
                            <a href="{{ route('owner.tenant.index', ['type' => 'all']) }}"
                                class="{{ @$subNavAllTenantActiveClass }}">{{ __('All Tenants') }}</a>
                        </li>
                        <li class="{{ @$subNavTenantHistoryMMActiveClass }}">
                            <a href="{{ route('owner.tenant.index', ['type' => 'history']) }}"
                                class="{{ @$subNavTenantHistoryActiveClass }}">{{ __('Tenant History') }}</a>
                        </li>
                        <li class="{{ @$subNavTenantApplicationMMActiveClass }}">
                            <a href="{{ route('owner.tenant.applications.index') }}"
                                class="{{ @$subNavTenantApplicationActiveClass }}">{{ __('Tenant Applications') }}@include('partials.nav-count', ['n' => $navBadges['applications'] ?? 0])</a>
                        </li>
                        <li class="{{ @$subNavBookingMMActiveClass }}">
                            <a href="{{ route('owner.booking.index') }}"
                                class="{{ @$subNavBookingActiveClass }}">{{ __('Bookings & Deposits') }}</a>
                        </li>
                        <li class="{{ @$subNavDepositMMActiveClass }}">
                            <a href="{{ route('owner.deposit.index') }}"
                                class="{{ @$subNavDepositActiveClass }}">{{ __('Deposits Held') }}@include('partials.nav-count', ['n' => $navBadges['deposits_due'] ?? 0])</a>
                        </li>
                        <li class="{{ @$subNavScreeningMMActiveClass }}">
                            <a href="{{ route('owner.screening.index') }}"
                                class="{{ @$subNavScreeningActiveClass }}">{{ __('Screen a Tenant') }}</a>
                        </li>
                    </ul>
                </li>

                <li>
                    <a href="javascript: void(0);" class="has-arrow" data-tour="owner-billing">
                        <i class="ri-wallet-line"></i>
                        <span>{{ __('Billing Center') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li class="">
                            <a href="{{ route('owner.invoice.index') }}" class="">{{ __('All Invoices') }}</a>
                        </li>
                        <li class="">
                            <a href="{{ route('owner.invoice.recurring-setting.index') }}"
                                class="">{{ __('Recurring Setting') }}</a>
                        </li>
                    </ul>
                </li>

                <li>
                    <a href="{{ route('owner.sms.credits.index') }}" data-tour="owner-sms">
                        <i class="ri-message-2-line"></i>
                        <span>{{ __('SMS Credits') }}@include('partials.nav-count', ['n' => $navBadges['sms_failed'] ?? 0])</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('owner.expense.index') }}">
                        <i class="ri-file-list-line"></i>
                        <span>{{ __('Expenses') }}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('owner.documents.index') }}">
                        <i class="ri-article-line"></i>
                        <span>{{ __('Documents') }}</span>
                    </a>
                </li>

                <li>
                    <a href="{{ route('owner.information.index') }}">
                        <i class="ri-folder-info-line"></i>
                        <span>{{ __('Information') }}</span>
                    </a>
                </li>

                @if (isAddonInstalled('PROTYLISTING') > 0)
                    @if (getOption('LISTING_STATUS', 0) == ACTIVE)
                        <li>
                            <a href="javascript: void(0);" class="has-arrow">
                                <i class="ri-information-line"></i>
                                <span>{{ __('My Listing') }}</span>
                            </a>
                            <ul class="sub-menu" aria-expanded="false">
                                <li>
                                    <a href="{{ route('owner.listing.create') }}">{{ __('Upload List') }}</a>
                                </li>
                                <li>
                                    <a href="{{ route('owner.listing.index') }}">{{ __('All List') }}</a>
                                </li>
                                <li>
                                    <a href="{{ route('owner.listing.contact') }}">{{ __('Contact List') }}</a>
                                </li>
                            </ul>
                        </li>
                    @endif
                @endif

                <li>
                    <a href="javascript: void(0);" class="has-arrow" data-tour="owner-maintenance">
                        <i class="ri-account-circle-line"></i>
                        <span>{{ __('Maintenance') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li><a href="{{ route('owner.maintainer.index') }}">{{ __('Maintainers') }}</a></li>
                        <li><a
                                href="{{ route('owner.maintenance-request.index') }}">{{ __('Maintenance Request') }}@include('partials.nav-count', ['n' => $navBadges['maintenance'] ?? 0])</a>
                        </li>
                    </ul>
                </li>

                @if (true) {{-- tickets are core; never gated on the owner's plan --}}
                    <li>
                        <a href="{{ route('owner.ticket.index') }}">
                            <i class="ri-bookmark-2-line"></i>
                            <span>{{ __('Tickets') }}</span>@include('partials.nav-count', ['n' => $navBadges['tickets'] ?? 0])
                        </a>
                    </li>
                @endif
                @if (true) {{-- notices are core; never gated on the plan --}}
                    <li>
                        <a href="{{ route('owner.noticeboard.index') }}">
                            <i class="ri-artboard-line"></i>
                            <span>{{ __('Notice Board') }}</span>
                        </a>
                    </li>
                @endif

                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="ri-folder-chart-line"></i>
                        <span>{{ __('Report') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li class="{{ @$subNavMriMMActiveClass }}">
                            <a href="{{ route('owner.tax.mri.index') }}" class="{{ @$subNavMriActiveClass }}">{{ __('Rental Income Tax') }}</a>
                        </li>
                        <li>
                            <a href="{{ route('owner.reports.earning') }}">{{ __('Earning') }}</a>
                        </li>
                        <li>
                            <a
                                href="{{ route('owner.reports.loss-profit.by.month') }}">{{ __('Loss / Profit By Month') }}</a>
                        </li>
                        <li>
                            <a href="{{ route('owner.reports.expenses') }}">{{ __('Expenses') }}</a>
                        </li>
                        {{-- <li>
                            <a href="{{ route('owner.reports.lease') }}">{{ __('Lease') }}</a>
                        </li> --}}
                        <li>
                            <a href="{{ route('owner.reports.occupancy') }}">{{ __('Occupancy') }}</a>
                        </li>
                        <li>
                            <a href="{{ route('owner.reports.maintenance') }}">{{ __('Maintenance') }}</a>
                        </li>
                        <li>
                            <a href="{{ route('owner.reports.tenant') }}">{{ __('Tenant') }}</a>
                        </li>
                    </ul>
                </li>
                <li>
                    <a href="{{ route('owner.setting.gateway.index') }}">
                        <i class="ri-settings-3-line"></i>
                        <span>{{ __('Settings') }}</span>
                    </a>
                </li>

                @if (isAddonInstalled('PROTYSMS') > 0)
                    {{-- Owner-written email to their own tenants/maintainers. Sent "<Owner> via
                         Centresidence" with Reply-To the owner (see CustomMail). Email templates were
                         retired: every system email is CS-styled, so owners no longer author them. --}}
                    <li>
                        <a href="{{ route('sms-mail.mail') }}">
                            <i class="ri-mail-send-line"></i>
                            <span>{{ __('Email Tenants') }}</span>
                        </a>
                    </li>
                @endif
                @if (isAddonInstalled('PROTYAGREEMENT') > 0)
                    <li>
                        <a href="{{ route('owner.agreement.index') }}" data-tour="owner-agreement">
                            <i class="ri-contacts-line"></i>
                            <span>{{ __('Agreement') }}</span>
                        </a>
                    </li>
                @endif
                @if (isAddonInstalled('PROTYTENANCY') > 0)
                    @if (env('TENANCY_STATUS') == ACTIVE)
                        <li>
                            <a href="{{ route('owner.domain.index') }}">
                                <i class="ri-cloud-line"></i>
                                <span>{{ __('Domain Config') }}</span>
                            </a>
                        </li>
                    @endif
                @endif
                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="ri-account-circle-line"></i>
                        <span>{{ __('Profile') }}</span>
                    </a>
                    <ul class="sub-menu {{ @$navProfileMMShowClass }}" aria-expanded="false">
                        <li class="{{ @$subNavProfileMMActiveClass }}"><a class="{{ @$subNavProfileActiveClass }}"
                                href="{{ route('profile') }}">{{ __('My Profile') }}</a></li>
                        <li><a href="{{ route('change-password') }}">{{ __('Change Password') }}</a></li>
                    </ul>
                </li>
                <li>
                    <a href="{{ route('owner.wallet.index') }}" data-tour="owner-wallet">
                        <i class="ri-wallet-line"></i>
                        <span>{{ __('Wallet') }}</span>
                    </a>
                </li>
                @if (isAddonInstalled('PROTYSAAS') > 1)
                    <li>
                        <a href="{{ route('owner.subscription.index') }}">
                            <i class="ri-exchange-dollar-fill"></i>
                            <span>{{ __('My Subscription') }}</span>
                        </a>
                    </li>
                @endif
                {{-- Support — reach our team (reusable support rail). --}}
                <li>
                    <a href="{{ route('support.index') }}" data-tour="owner-support">
                        <i class="ri-customer-service-2-line"></i>
                        <span>{{ __('Support') }}@include('partials.nav-count', ['n' => $navBadges['support'] ?? 0])</span>
                    </a>
                </li>
                {{-- Install app — the permanent home for the PWA prompt (auto-hides once installed). --}}
                <li>
                    <a href="#" data-cs-install onclick="return window.csPwaInstall ? (window.csPwaInstall(), false) : true;">
                        <i class="ri-smartphone-line"></i>
                        <span>{{ __('Install app') }}</span>
                    </a>
                </li>
                {{-- Knowledge Base kept LAST — it's colour-highlighted, so links under it read as off. --}}
                <li>
                    <a href="{{ route('owner.kb.index') }}" class="kb-nav-highlight">
                        <i class="fa fa-book"></i>
                        <span>{{ __('Knowledge Base') }}</span>
                    </a>
                </li>
            </ul>
        </div>
        <!-- Sidebar -->
    </div>
</div>
