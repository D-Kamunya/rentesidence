@include('common.layouts._kb-nav-style')
<div class="vertical-menu">
    <div data-simplebar class="h-100">
        @include('common.partials.menu-brand')
        <div id="sidebar-menu">
            <ul class="metismenu list-unstyled" id="side-menu">
                <li>
                    <a href="{{ route('admin.dashboard') }}">
                        <i class="ri-dashboard-line"></i>
                        <span>{{ __('Dashboard') }}</span>
                    </a>
                </li>
                @if (isAddonInstalled('PROTYSAAS') > 3)
                    <li>
                        <a href="{{ route('admin.packages.index') }}">
                            <i class="ri-bookmark-2-line"></i>
                            <span>{{ __('Packages') }}</span>
                        </a>
                    </li>
                    <li>
                        <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.owner.index') }}">
                            <i class="ri-user-line"></i>
                            <span>{{ __('Owners') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.packages.owner') }}">
                            <i class="ri-file-list-line"></i>
                            <span>{{ __('Owner Packages') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.subscriptions.orders') }}">
                            <i class="ri-list-check-2"></i>
                            <span>{{ __('All Orders') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.sms.credits.index') }}">
                            <i class="ri-message-2-line"></i>
                            <span>{{ __('SMS Credits') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.screening.index') }}">
                            <i class="ri-shield-user-line"></i>
                            <span>{{ __('Tenant Screening') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.marketplace.refunds') }}">
                            <i class="ri-refund-2-line"></i>
                            <span>{{ __('Refunds') }}@include('partials.nav-count', ['n' => $navBadges['marketplace_refunds'] ?? 0])</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.message.index') }}">
                            <i class="ri-message-fill"></i>
                            <span>{{ __('Enquiries') }}@include('partials.nav-count', ['n' => $navBadges['enquiries'] ?? 0])</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.vacancy-demand') }}">
                            <i class="ri-eye-2-line"></i>
                            <span>{{ __('Vacancy Demand') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.support.index') }}">
                            <i class="ri-customer-service-2-line"></i>
                            <span>{{ __('Support') }}@include('partials.nav-count', ['n' => $navBadges['support'] ?? 0])</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.incidents.index') }}">
                            <i class="ri-error-warning-line"></i>
                            <span>{{ __('System Health') }}@include('partials.nav-count', ['n' => $navBadges['incidents'] ?? 0])</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.email-suppressions.index') }}">
                            <i class="ri-mail-close-line"></i>
                            <span>{{ __('Email Suppression') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.sms-suppressions.index') }}">
                            <i class="ri-message-2-line"></i>
                            <span>{{ __('SMS Suppression') }}</span>
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('admin.feature-announcements.index') }}">
                            <i class="ri-volume-up-line"></i>
                            <span>{{ __('Announcements') }}</span>
                        </a>
                    </li>

                    <li>
                        <a href="javascript: void(0);" class="has-arrow">
                            <i class="ri-lock-2-line"></i>
                            <span>{{ __('Manage Policy') }}</span>
                        </a>
                        <ul class="sub-menu" aria-expanded="false">
                            <li>
                                <a
                                    href="{{ route('admin.setting.terms-conditions') }}">{{ __('Terms & Conditions') }}</a>
                            </li>
                            <li>
                                <a href="{{ route('admin.setting.privacy-policy') }}">{{ __('Privacy Policy') }}</a>
                            </li>
                            <li>
                                <a href="{{ route('admin.setting.cookie-policy') }}">{{ __('Cookie Policy') }}</a>
                            </li>
                        </ul>
                    </li>
                @endif
                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="ri-building-4-line"></i>
                        <span>{{ __('Centresidence') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li><a href="{{ route('admin.centresidence.index') }}">{{ __('Overview') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.partners') }}">{{ __('Finance Partners') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.applications') }}">{{ __('Applications') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.field-studies') }}">{{ __('Site Surveys') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.facilities') }}">{{ __('Facilities') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.defaults') }}">{{ __('Defaults') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.remittances') }}">{{ __('Remittances') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.revenue') }}">{{ __('Commission & Revenue') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.modules') }}">{{ __('Modules & Costs') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.self-financed') }}">{{ __('Self-financed') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.devices') }}">{{ __('Devices') }}</a></li>
                        <li><a href="{{ route('admin.centresidence.infrastructure') }}">{{ __('Infrastructure') }}</a></li>
                    </ul>
                </li>
                <li>
                    <a class="{{ @$navAcademyModulesShowClass }}" href="{{ route('admin.academy.index') }}">
                    <i class="fa fa-graduation-cap"></i>
                    <span>{{ __('Academy') }}</span>
                    </a>
                </li>
                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="fa fa-bullhorn" aria-hidden="true"></i>
                        <span>{{ __('Marketing') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li>
                            <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.suggestions.index') }}">
                                <i class="fa fa-comment" aria-hidden="true"></i>
                                <span>{{ __('Suggestions') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.templates.index') }}">
                                <i class="fa fa-file" aria-hidden="true"></i>
                                <span>{{ __('Templates') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.materials.index') }}">
                                <i class="fa fa-archive" aria-hidden="true"></i>
                                <span>{{ __('Materials') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.demo_prep.index') }}">
                                <i class="fa fa-desktop" aria-hidden="true"></i>
                                <span>{{ __('Demo Prep') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navOwnerAddMMShowClass }}" href="{{ route('admin.demo_invites.index') }}">
                                <i class="fa fa-link" aria-hidden="true"></i>
                                <span>{{ __('Demo Links') }}</span>
                            </a>
                        </li>
                    </ul>
                </li>
                <li>
                    <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.marketplace.index') }}">
                        <i class="fa fa-shopping-basket" aria-hidden="true"></i>
                        <span>{{ __('Lead Marketplace') }}</span>
                    </a>
                </li>
                <li>
                    <a class="{{ @$navCommissionsAddMMShowClass }}" href="{{ route('admin.wallet.commissions') }}">
                        <i class="ri-wallet-3-line"></i>
                        <span>{{ __('Wallet') }}@include('partials.nav-count', ['n' => $navBadges['owner_withdrawals'] ?? 0])</span>
                    </a>
                </li>
                <li>
                    <a class="{{ @$navCommissionsAddMMShowClass }}" href="{{ route('admin.product-categories.index') }}">
                        <i class="fa fa-shopping-basket" aria-hidden="true"></i>
                        <span>{{ __('Product Categories') }}</span>
                    </a>
                </li>
                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="fa fa-users" aria-hidden="true"></i>
                        <span>{{ __('Affiliates') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.affiliates.index') }}">
                            <i class="fa fa-users" aria-hidden="true"></i>
                                <span>{{ __('Affiliates') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.affiliates.applications.index') }}">
                                <i class="fa fa-user-plus" aria-hidden="true"></i>
                                <span>{{ __('Applications') }}@include('partials.nav-count', ['n' => $navBadges['affiliate_applications'] ?? 0])</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.outreach.index') }}">
                                <i class="fa fa-paper-plane" aria-hidden="true"></i>
                                <span>{{ __('Outreach') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.leads.index') }}">
                                <i class="fa fa-cog" aria-hidden="true"></i>
                                <span>{{ __('Leads') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.affiliates.performance') }}">
                                <i class="fa fa-trophy" aria-hidden="true"></i>
                                <span>{{ __('Performance') }}@include('partials.nav-count', ['n' => $navBadges['blocked_affiliates'] ?? 0])</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesAddMMShowClass }}" href="{{ route('admin.affiliates.teams.index') }}">
                                <i class="ri-team-line" aria-hidden="true"></i>
                                <span>{{ __('Teams') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navAffiliatesWithdrawAddMMShowClass }}" href="{{ route('admin.affiliate.withdrawals') }}">
                            <i class="fa fa-users" aria-hidden="true"></i>
                                <span>{{ __('Accounts & Withdrawals') }}@include('partials.nav-count', ['n' => $navBadges['affiliate_withdrawals'] ?? 0])</span>
                            </a>
                        </li>
                        @if (config('referrals.enabled'))
                        <li>
                            <a class="{{ @$navReferralPayoutsMMShowClass }}" href="{{ route('admin.referral-payouts.index') }}">
                            <i class="ri-hand-coin-line" aria-hidden="true"></i>
                                <span>{{ __('Tenant referrals') }}@include('partials.nav-count', ['n' => $navBadges['referral_payouts'] ?? 0])</span>
                            </a>
                        </li>
                        @endif
                    </ul>
                </li>
                <li>
                    <a href="javascript: void(0);" class="has-arrow">
                        <i class="fa fa-rss-square" aria-hidden="true"></i>
                        <span>{{ __('Blog') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li>
                            <a class="{{ @$navBlogAddMMShowClass  }}" href="{{ route('admin.blog.dashboard') }}">
                                <i class="fa fa-file" aria-hidden="true"></i>
                                <span>{{ __('Blog Dashboard') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navBlogSubscribersMMShowClass }}" href="{{ route('admin.blog.subscribers') }}">
                                <i class="fa fa-users" aria-hidden="true"></i>
                                <span>{{ __('Subscribers') }}</span>
                            </a>
                        </li>
                    </ul>
                </li>
                <li>
                    <a href="{{ route('admin.setting.general-setting') }}">
                        <i class="ri-settings-3-line"></i>
                        <span>{{ __('Settings') }}</span>
                    </a>
                </li>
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
                {{-- Install app (auto-hides once installed). --}}
                <li>
                    <a href="#" data-cs-install onclick="return window.csPwaInstall ? (window.csPwaInstall(), false) : true;">
                        <i class="ri-smartphone-line"></i>
                        <span>{{ __('Install app') }}</span>
                    </a>
                </li>
                {{-- Knowledge Base kept LAST — it's colour-highlighted, so links under it read as off. --}}
                <li>
                    <a href="javascript: void(0);" class="has-arrow kb-nav-highlight">
                        <i class="fa fa-book" aria-hidden="true"></i>
                        <span>{{ __('Knowledge Base') }}</span>
                    </a>
                    <ul class="sub-menu" aria-expanded="false">
                        <li>
                            <a class="{{ @$navKBArticlesMMShowClass }}" href="{{ route('admin.kb.articles') }}">
                                <i class="fa fa-file" aria-hidden="true"></i>
                                <span>{{ __('All Articles') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navKBArticlesMMShowClass }}" href="{{ route('admin.kb.articles.create') }}">
                                <i class="fa fa-plus-circle" aria-hidden="true"></i>
                                <span>{{ __('New Article') }}</span>
                            </a>
                        </li>
                        <li>
                            <a class="{{ @$navKBCategoriesMMShowClass }}" href="{{ route('admin.kb.categories') }}">
                                <i class="fa fa-folder" aria-hidden="true"></i>
                                <span>{{ __('Categories') }}</span>
                            </a>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</div>
