<link href="https://fonts.googleapis.com/css2?family=Josefin+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<style>
    /* ── Centresidence public header ──────────────────────────────────────────
       LIGHT brand chrome (fintech = trust + openness). Two-tone WORDMARK, light
       surface variant; the glossy dimensional lockup is reserved for the login brand
       moment. On the home route the bar is TRANSPARENT over the light hero; on other
       frontend pages it is solid white. cs-blue is the interactive accent. */
    .menu-section-area{background:transparent}
    #mainNav.navbar{border-bottom:1px solid transparent;transition:background .25s,border-color .25s}
    #mainNav.csnav--solid{background:rgba(255,255,255,.92)!important;backdrop-filter:blur(12px);
        -webkit-backdrop-filter:blur(12px);border-bottom-color:#EAE6DE}
    #mainNav.csnav--transparent{background:transparent!important;box-shadow:none!important}
    /* home: transparent over the hero, a soft white blur once scrolled (no hard bar) */
    #mainNav.csnav--transparent.sticky{background:rgba(255,255,255,.9)!important;
        backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);
        box-shadow:0 10px 30px -22px rgba(24,95,165,.35)!important;border-bottom-color:#EAE6DE}

    /* Brand lockup: shiny square CS icon + two-tone wordmark (light-surface colours) */
    .cs-lockup{display:inline-flex;align-items:center;gap:11px}
    .cs-logo-icon{height:40px;width:auto;display:block;filter:drop-shadow(0 4px 10px rgba(24,95,165,.22))}
    .cs-wordmark{display:inline-flex;align-items:baseline;font-weight:800;letter-spacing:-.02em;
        font-size:23px;line-height:1;font-family:var(--sans,-apple-system,'Segoe UI',Roboto,Arial,sans-serif)}
    .cs-wordmark .a{color:#1F2430}
    .cs-wordmark .b{color:#185FA5}

    /* Nav links + actions on light — ink text, cs-blue hover; the primary CTA (Sign In /
       Dashboard) is a solid cs-blue fill (the interactive accent), never amber. */
    #mainNav .nav-link{color:#2A2F37!important;font-weight:550}
    #mainNav .nav-link:hover,#mainNav .nav-link.active{color:#185FA5!important}
    #mainNav .theme-btn-outline{color:#FFFFFF!important;border:1px solid #185FA5!important;
        background:#185FA5!important;border-radius:10px;padding:9px 22px;transition:.18s;font-weight:650;
        white-space:nowrap;display:inline-block;margin-right:2px;box-shadow:0 8px 20px -9px rgba(24,95,165,.5)}
    #mainNav .theme-btn-outline:hover{border-color:#124B84!important;background:#124B84!important;color:#FFFFFF!important;transform:translateY(-1px)}
    #mainNav .navbar-nav-right{justify-content:flex-end;overflow:visible}
    #mainNav .container{overflow:visible}
    #mainNav .nav-dash-link{color:#FFFFFF!important;border:1px solid #185FA5!important;background:#185FA5!important;
        border-radius:10px;padding:9px 22px;font-weight:650;white-space:nowrap;display:inline-block;
        transition:.18s;box-shadow:0 8px 20px -9px rgba(24,95,165,.5)}
    #mainNav .nav-dash-link:hover{border-color:#124B84!important;background:#124B84!important;color:#FFFFFF!important;transform:translateY(-1px)}
    #mainNav .navbar-toggler{color:#2A2F37;border-color:rgba(24,95,165,.25)}

    /* Offcanvas (mobile drawer) — DUSK, matching the in-app menu drawers
       (assets/css/cs-nav-dusk.css): #0B1E3A→#10294D→#185FA5 + warm amber glow. The
       Sign In / Dashboard CTA stays solid cs-blue (the interactive accent, never amber). */
    @media (max-width:991.98px){
        #offcanvasNavbarDark{
            background:
                radial-gradient(120% 40% at 100% 104%,rgba(239,140,52,.34) 0%,rgba(239,140,52,0) 62%),
                radial-gradient(90% 30% at 0% 0%,rgba(56,189,248,.12) 0%,rgba(56,189,248,0) 70%),
                linear-gradient(180deg,#0B1E3A 0%,#10294D 55%,#123563 100%)!important;
            color:#E6EEF8;border-left:1px solid rgba(255,255,255,.08)!important;
            border-radius:22px 0 0 22px;box-shadow:-18px 0 44px -18px rgba(11,30,58,.85);
            width:min(86vw,360px)!important}
        #offcanvasNavbarDark .offcanvas-header{padding:20px 20px 16px;margin:0 6px;border-bottom:1px solid rgba(255,255,255,.08)}
        #offcanvasNavbarDark .offcanvas-header .cs-wordmark .a{color:#FFFFFF}
        #offcanvasNavbarDark .offcanvas-header .cs-wordmark .b{color:#8EC5FF}
        #offcanvasNavbarDark .offcanvas-header .cs-logo-icon{filter:drop-shadow(0 6px 14px rgba(0,0,0,.45))}
        #offcanvasNavbarDark .btn-close{filter:invert(1) grayscale(1) brightness(2)!important;opacity:.75;
            background-color:rgba(255,255,255,.08);border-radius:10px;padding:10px}
        #offcanvasNavbarDark .offcanvas-body{display:flex;flex-direction:column;padding:14px 16px 22px}
        #offcanvasNavbarDark .navbar-nav-middle{gap:2px}
        #offcanvasNavbarDark .nav-link{color:rgba(230,238,248,.82)!important;font-size:16px;font-weight:600;
            padding:12px 14px!important;border-radius:12px;display:flex;align-items:center;gap:10px;
            transition:background .18s,color .18s}
        #offcanvasNavbarDark .nav-link::after{content:"\203A";margin-left:auto;font-size:20px;line-height:1;color:rgba(230,238,248,.3)}
        #offcanvasNavbarDark .nav-link:hover,#offcanvasNavbarDark .nav-link:focus{background:rgba(255,255,255,.07);color:#FFFFFF!important}
        #offcanvasNavbarDark .nav-link:hover::after{color:#FFD08A}
        #offcanvasNavbarDark .nav-link.active{color:#FFD08A!important;background:rgba(255,208,138,.08)}
        #offcanvasNavbarDark .navbar-nav-right{margin-top:auto;padding-top:18px;border-top:1px solid rgba(255,255,255,.08)}
        #offcanvasNavbarDark .login-menu-item{width:100%}
        #offcanvasNavbarDark .theme-btn-outline,#offcanvasNavbarDark .nav-dash-link{display:block;width:100%;text-align:center;
            padding:13px 22px;font-size:15px;border-radius:12px;border-color:rgba(142,197,255,.35)!important;
            box-shadow:0 14px 28px -14px rgba(56,140,230,.9)}
        #offcanvasNavbarDark .csnav-drawer-tag{display:block;margin:14px 0 0;text-align:center;font-size:12px;
            letter-spacing:.08em;color:rgba(255,208,138,.75)}
        .offcanvas-backdrop.show{background:#0B1E3A;opacity:.5}
        /* Keep the mobile bugfix: the nav's glass blur traps the fixed drawer, so drop the
           blur on mobile (the nav keeps its solid background). Desktop keeps the glass. */
        #mainNav.csnav--solid,
        #mainNav.csnav--transparent,
        #mainNav.csnav--transparent.sticky{
            backdrop-filter:none!important; -webkit-backdrop-filter:none!important;
        }
    }
    @media (min-width:992px){
        #offcanvasNavbarDark,
        #offcanvasNavbarDark .offcanvas-body,
        #offcanvasNavbarDark .offcanvas-header{background:transparent!important}
    }
    @media (min-width:992px){
        #offcanvasNavbarDark .nav-link{color:#2A2F37!important}
        #offcanvasNavbarDark .csnav-drawer-tag{display:none}
    }

    /* Mid-size laptop fix (~1280px): the rigid col-lg-2/6/4 split let the wordmark overflow
       its column into the first nav link, and the two-word labels (House Hunt, Contact Us,
       How It Works) wrapped to two lines. At lg+ size the three regions to their content —
       brand auto, middle grows and centres, actions auto — and keep every link on one line. */
    @media (min-width:992px){
        #mainNav .navbar-nav-brand-box{flex:0 0 auto;width:auto;max-width:none;padding-right:18px}
        #mainNav .navbar-nav-middle{flex:1 1 auto;width:auto;max-width:none;justify-content:center;column-gap:2px}
        #mainNav .navbar-nav-right{flex:0 0 auto;width:auto;max-width:none}
        #mainNav .nav-link{white-space:nowrap;padding-left:11px;padding-right:11px}
    }
</style>
@if (env('LOGIN_HELP') == 'active')
    <div class="alert alert-danger text-center mb-0" role="alert">
        This page only for addon
        <button type="button" id="topBannerClose" class="close float-end" data-dismiss="alert" aria-label="Close"><span
                aria-hidden="true">&times;</span></button>
    </div>
@endif
<section class="menu-section-area" style="font-family: 'Josefin Sans', sans-serif;">
    <!-- Navigation -->
    <nav class="navbar sticky-header navbar-expand-lg {{ (request()->is('/') || request()->routeIs('frontend')) ? 'csnav--transparent' : 'csnav--solid' }}"
         aria-label="Centresidence navbar" id="mainNav">
        <div class="container">
            <a class="navbar-brand mobile-navbar-brand" href="{{ route('frontend') }}">
                <span class="cs-lockup"><img src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence" class="cs-logo-icon"><span class="cs-wordmark"><span class="a">centre</span><span class="b">sidence</span></span></span>
            </a>
            <div class="navbar-right-mobile d-flex align-items-center">
                <button class="navbar-toggler" type="button" data-bs-toggle="offcanvas"
                    data-bs-target="#offcanvasNavbarDark" aria-controls="offcanvasNavbarDark">
                    <span class="iconify" data-icon="heroicons-outline:menu"></span>
                </button>
            </div>
            <div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasNavbarDark"
                aria-labelledby="offcanvasNavbarDarkLabel">
                <div class="offcanvas-header">
                    <h5 class="offcanvas-title" id="offcanvasNavbarDarkLabel">
                        <span class="cs-lockup"><img src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence" class="cs-logo-icon"><span class="cs-wordmark"><span class="a">centre</span><span class="b">sidence</span></span></span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
                </div>
                <div class="offcanvas-body">
                    <div class="col-lg-2 col-xl-2 navbar-nav-brand-box">
                        <a class="navbar-brand desktop-navbar-brand" href="{{ route('frontend') }}">
                            <span class="cs-lockup"><img src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence" class="cs-logo-icon"><span class="cs-wordmark"><span class="a">centre</span><span class="b">sidence</span></span></span>
                        </a>
                    </div>
                    <ul class="navbar-nav mb-2 mb-lg-0 col-lg-6 col-xl-6 navbar-nav-middle">
                        @if (getOption('home_feature_section_status'))
                            <li class="nav-item">
                                    <a class="nav-link" href="{{ route('frontend') }}">Home</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link {{ request()->is('/') ? 'active' : '' }}" aria-current="page"
                                    href="{{ route('frontend') }}#features"><span>{{ __('Features') }}</span></a>
                            </li>
                            <li class="nav-item">
                                    <a class="nav-link" href="{{ route('house.hunt') }}">House Hunt</a>
                            </li>
                        @endif
                        <li class="nav-item">
                            <a class="nav-link"
                                href="{{ route('frontend') }}#contact-us"><span>{{ __('Contact Us') }}</span></a>
                        </li>
                        @if (getOption('home_how_it_word_section_status', 1) == ACTIVE)
                            <li class="nav-item">
                                <a class="nav-link"
                                href="{{ route('frontend') }}#howitworks"><span>{{ __('How It Works') }}</span></a>
                            </li>
                        @endif
                        <li class="nav-item">
                            <a class="nav-link"
                                href="{{ route('blog.index') }}"><span>{{ __('Blog') }}</span></a>
                        </li>
                    </ul>
                    <div class="navbar-nav mb-2 mb-lg-0 col-lg-4 col-xl-4 navbar-nav-right">
                        <div class="nav-dash login-menu-item">
                            @auth
                                @if (auth()->user()->role == USER_ROLE_ADMIN)
                                    <a href="{{ route('admin.dashboard') }}"
                                        class="nav-dash-link"><span>{{ __('Dashboard') }}</span></a>
                                @elseif (auth()->user()->role == USER_ROLE_OWNER)
                                    <a href="{{ route('owner.dashboard') }}"
                                        class="nav-dash-link"><span>{{ __('Dashboard') }}</span></a>
                                @elseif (auth()->user()->role == USER_ROLE_TENANT)
                                    <a href="{{ route('tenant.dashboard') }}"
                                        class="nav-dash-link"><span>{{ __('Dashboard') }}</span></a>
                                @elseif (auth()->user()->role == USER_ROLE_MAINTAINER)
                                    <a href="{{ route('maintainer.dashboard') }}"
                                        class="nav-dash-link"><span>{{ __('Dashboard') }}</span></a>
                                @elseif (auth()->user()->role == USER_ROLE_AFFILIATE)
                                    <a href="{{ route('affiliate.dashboard') }}"
                                        class="nav-dash-link"><span>{{ __('Dashboard') }}</span></a>
                                @endif
                            @else
                                <a href="{{ route('login') }}" class="theme-btn-outline"><span>{{ __('Sign In') }}</span></a>
                            @endauth
                        </div>
                        <p class="csnav-drawer-tag d-lg-none">{{ __('Real Estate. Simplified. Connected.') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </nav>
    <!-- Navigation -->
</section>

<script>
    /* Mobile menu (Bootstrap offcanvas) hardening — fixes two reported phone bugs:
       1) Same-page anchor links (#features/#contact-us/#howitworks) left the drawer OPEN,
          blocking the content as it scrolled. → close the drawer after tapping ANY link.
       2) After navigating away and returning via the back/forward cache, Bootstrap could
          restore the offcanvas half-open with a stale backdrop, so the hamburger no longer
          revealed a usable menu. → on bfcache restore, force a clean state so it re-opens. */
    (function () {
        var oc = document.getElementById('offcanvasNavbarDark');
        if (!oc) return;

        function hideDrawer() {
            try {
                if (window.bootstrap && bootstrap.Offcanvas) {
                    bootstrap.Offcanvas.getOrCreateInstance(oc).hide();
                }
            } catch (e) {}
        }

        // (1) Auto-close on any link tap. For same-page #anchors we let the drawer's hide
        //     animation and the scroll run together — the drawer clears the view immediately.
        oc.querySelectorAll('a.nav-link, a.nav-dash-link, a.theme-btn-outline').forEach(function (a) {
            a.addEventListener('click', function () { hideDrawer(); });
        });

        // (2) Clean up any stale offcanvas state when restored from the back/forward cache.
        window.addEventListener('pageshow', function (e) {
            if (!e.persisted) return;
            hideDrawer();
            document.querySelectorAll('.offcanvas-backdrop').forEach(function (b) { b.remove(); });
            document.body.classList.remove('offcanvas-backdrop', 'modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
            oc.classList.remove('show');
            oc.style.removeProperty('visibility');
        });
    })();
</script>
