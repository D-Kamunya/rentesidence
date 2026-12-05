{{-- ── FOUC guard (app-wide, robust) ──────────────────────────────────────────────
     An external <link> stylesheet SHOULD be render-blocking, but in practice the browser
     can still paint an early, fully UNSTYLED frame of the body (raw serif, no CSS at all)
     before the head stylesheets apply — and the preloader can't mask it, because with no
     CSS yet it isn't a fixed overlay. (Worst in Edge; intermittent in Chrome.) So we keep
     the app shell hidden until the page has loaded (CSS applied), showing only the
     preloader / a white screen in the meantime. The hiding class is added by JS, so a
     no-JS client is NEVER affected (the rule can't match), and a 3s failsafe guarantees
     content can never stay hidden if `load` never fires. #preloader is exempted so the
     brand splash still shows. This supersedes the earlier clientWidth trick, which relied
     on script-blocks-on-stylesheet timing that didn't hold across browsers. --}}
<style>html.cs-booting body > *:not(#preloader){visibility:hidden!important}</style>
<script>
    document.documentElement.className += ' cs-booting';
    (function () {
        function reveal() { document.documentElement.classList.remove('cs-booting'); }
        window.addEventListener('load', reveal);
        window.addEventListener('pageshow', reveal); // bfcache restore safety
        setTimeout(reveal, 3000);
    })();
</script>

<link href="{{ asset('assets/libs/bootstrap/css/bootstrap.min.css') }}?v={{ @filemtime(public_path('assets/libs/bootstrap/css/bootstrap.min.css')) }}" rel="stylesheet">
<link href="{{ asset('assets/libs/jquery-ui/jquery-ui.min.css') }}" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('assets/css/animate.min.css') }}">

<!-- Google Font CSS -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,100;0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,100;1,200;1,300;1,400;1,500;1,600&display=swap" rel="stylesheet">

<link rel="stylesheet" href="{{ asset('assets/libs/owl-carousel/owl.carousel.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/libs/owl-carousel/owl.theme.default.min.css') }}">

<link rel="stylesheet" href="{{ asset('assets/libs/venobox/venobox.min.css') }}">
<link href="{{ asset('assets/css/icons.min.css') }}" rel="stylesheet">

<!-- Dropzone css -->
<link href="{{ asset('assets/libs/dropzone/dropzone.css') }}" rel="stylesheet">
<style>
    :root {
        {{-- Brand blue = CS blue (#185FA5 / hover #0F4A84). Admin color-mode can still override
             via the options; the fallbacks below default to CS blue so the whole app's primary
             buttons + link hovers conform (replaced the legacy #3686FC). --}}
        @if (getOption('website_color_mode', 0) == ACTIVE)
            --primary-color: {{ getOption('website_primary_color', '#185FA5') }};
            --secondary-color: {{ getOption('website_secondary_color', '#8253FB') }};
            --button-primary-color: {{ getOption('button_primary_color', '#185FA5') }};
            --button-hover-color: {{ getOption('button_hover_color', '#0F4A84') }};
        @else
            --primary-color: #185FA5;
            --secondary-color: #8253FB;
            --button-primary-color: #185FA5;
            --button-hover-color: #0F4A84;
        @endif
    }
</style>
<link href="{{ asset('assets/css/style.css') }}?v={{ @filemtime(public_path('assets/css/style.css')) }}" rel="stylesheet">
<link href="{{ asset('assets/css/extra-style.css') }}" rel="stylesheet">

<!-- RTL Style Start -->
@if (selectedLanguage()->rtl == 1)
    <link href="{{ asset('assets/css/rtl-style.css') }}" rel="stylesheet">
@endif
<!-- RTL Style End -->

<link rel="stylesheet" href="{{ asset('assets/css/responsive.css') }}">

{{-- Dusk nav chrome (sidebar + mobile drawer + topbar buttons/dropdowns) for EVERY account
     type — see the header of the file. After responsive.css so it wins; mtime-busted. --}}
<link rel="stylesheet" href="{{ asset('assets/css/cs-nav-dusk.css') }}?v={{ @filemtime(public_path('assets/css/cs-nav-dusk.css')) }}">

{{-- Universal mobile fix: every page's content sits in a white box
     (.page-content-wrapper.p-30). Its 30px side padding eats too much width on
     phones and crushes inner content into tall narrow columns. Trim it on small
     screens. Loaded after responsive.css so it wins. Applies app-wide (admin,
     owner, affiliate, tenant, maintainer, finance-partner). --}}
<style>
    @media (max-width: 640px) {
        /* Even, tight page gutters. Default is lopsided on phones — .page-content adds
           0 left / 20px right, and .container-fluid adds 12px each side → ~12px left vs
           ~32px right. Zero the page-content sides and let the fluid gutter do it evenly. */
        .page-content { padding-left: 0 !important; padding-right: 0 !important; }

        .page-content-wrapper.p-30 { padding: 14px !important; }

        /* An inner bootstrap .container re-adds side gutters AND caps its own width
           (centring with dead gutters at 576–767px) — so content gets crushed into a
           narrow column inside an already-narrow card. Let it use the full trimmed card
           on phones. Applies app-wide (owner/tenant/maintainer/affiliate/admin), which is
           why several dashboards nest a .container inside .page-content-wrapper. */
        .page-content-wrapper .container {
            max-width: 100% !important;
            padding-left: 0 !important;
            padding-right: 0 !important;
        }

        /* Mobile safety-net: a bare data table becomes its OWN horizontal-scroll box
           instead of forcing the whole page to scroll sideways (the #1 phone break).
           Scoped to the app content box; DataTables-managed tables (.dataTable) keep
           their own responsive handling; tables already inside a .table-responsive
           wrapper are unaffected in practice. Component-level polish stays per-page
           as issues surface on-device. */
        .page-content-wrapper table:not(.dataTable) {
            display: block;
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        /* Flush the topbar hamburger to the left — its px-3 leaves an intrusive gap on phones. */
        #vertical-menu-btn { padding-left: 6px !important; }
    }

    /* ── Shared brand mark (sidebar/topbar) — see common/layouts/_brand.blade.php ── */
    .cs-brand { display: inline-flex; align-items: center; justify-content: center; height: 100%; }
    .cs-brand__img { max-height: 30px; width: auto; object-fit: contain; }
    .cs-brand__img--lg { max-height: 34px; }
    /* CS icon (submark) — reads cleanly on light topbars where the glossy wordmark can't. */
    .cs-brand__icon { height: 30px; width: auto; object-fit: contain; }
    .cs-brand__lockup { display: inline-flex; align-items: center; gap: 9px; }
    .cs-brand__icon--lg { height: 30px; }
    .cs-brand__word {
        font-family: inherit; font-size: 20px; font-weight: 700; letter-spacing: -0.02em;
        line-height: 1; white-space: nowrap;
    }
    .cs-brand__word--a { color: #1F2430; }   /* dark half / full name */
    .cs-brand__word--b { color: #185FA5; }   /* brand-blue half */
    .cs-brand__mono {
        display: inline-flex; align-items: center; justify-content: center;
        width: 32px; height: 32px; border-radius: 9px;
        background: #185FA5; color: #fff; font-weight: 700; font-size: 16px; line-height: 1;
    }
    /* Keep the brand box a sensible height so a missing/large logo can't balloon it. */
    .navbar-brand-box { display: flex; align-items: center; justify-content: center; }
    .navbar-brand-box .logo-lg img, .navbar-brand-box .logo-sm img { max-height: 34px; width: auto; }

    /* ── Initials avatar fallback (topbar profile, notification senders, etc.) ── */
    .cs-avatar {
        display: inline-flex; align-items: center; justify-content: center;
        width: 32px; height: 32px; border-radius: 50%; flex: none;
        color: #fff; font-weight: 600; font-size: 12px; line-height: 1;
        text-transform: uppercase; vertical-align: middle;
    }
    .cs-avatar.avatar-xs { width: 28px; height: 28px; font-size: 11px; }
    /* Topbar language globe fallback */
    .cs-lang-globe { font-size: 20px; color: #6b7280; line-height: 1; }

    /* ── Document display (consistent across KYC, tenant docs, doc-config, tenant details) ── */
    /* Clickable thumbnail — opens the file full-size in a new tab (view, not download). */
    .doc-thumb { display:inline-flex; align-items:center; justify-content:center; width:54px; height:54px; border-radius:9px;
        border:0.5px solid #e5e7eb; overflow:hidden; background:#f3f4f6; cursor:zoom-in; text-decoration:none; position:relative; transition:border-color .13s, box-shadow .13s; }
    .doc-thumb:hover { border-color:#185FA5; box-shadow:0 0 0 3px rgba(24,95,165,.12); }
    .doc-thumb img { width:100%; height:100%; object-fit:cover; }
    .doc-thumb--pdf { flex-direction:column; gap:1px; background:#FAECE7; color:#A32D2D; cursor:pointer; }
    .doc-thumb--pdf i { font-size:20px; line-height:1; }
    .doc-thumb--pdf span { font-size:8px; font-weight:700; letter-spacing:.03em; }
    .doc-thumb--empty { background:#fafafa; color:#c9ccd1; cursor:default; border-style:dashed; font-size:16px; }
    .doc-thumb--empty:hover { border-color:#e5e7eb; box-shadow:none; }

    /* Large preview inside a modal — click to open full-size. */
    .doc-preview-wrap { display:flex; flex-direction:column; gap:8px; }
    .doc-preview { display:block; width:100%; max-height:340px; object-fit:contain; border-radius:10px; border:0.5px solid #e5e7eb;
        background:#f7f9fc; cursor:zoom-in; }
    .doc-preview-open { align-self:flex-start; font-size:12px; font-weight:600; color:#185FA5; text-decoration:none; display:inline-flex; align-items:center; gap:5px; }
    .doc-preview-open:hover { color:#0F4A84; }
    .doc-preview--pdf { display:flex; align-items:center; gap:12px; padding:16px; border:0.5px solid #e5e7eb; border-radius:10px; background:#fafafa; }
    .doc-preview--pdf .doc-preview__ic { width:44px; height:44px; border-radius:10px; background:#FAECE7; color:#A32D2D; display:flex; align-items:center; justify-content:center; font-size:22px; flex:none; }

    /* Document-request prompt (tenant "please upload X" cards) */
    .doc-request { display:flex; align-items:center; gap:14px; padding:14px 44px 14px 16px; margin-bottom:16px;
        background:#FDF6EC; border:0.5px solid #F5D9A8; border-radius:12px; }
    .doc-request__ic { width:40px; height:40px; border-radius:11px; flex:none; display:inline-flex; align-items:center; justify-content:center; background:#FAEEDA; color:#854F0B; font-size:19px; }
    .doc-request__body { flex:1; min-width:0; }
    .doc-request__title { font-size:14px; font-weight:600; color:#6B3E08; margin:0; }
    .doc-request__text { font-size:12.5px; color:#7A4A10; margin:2px 0 0; }
    .doc-request__btn { flex:none; display:inline-flex; align-items:center; gap:6px; background:#854F0B; color:#fff; border:none;
        font-size:12.5px; font-weight:600; padding:8px 14px; border-radius:8px; cursor:pointer; white-space:nowrap; }
    .doc-request__btn:hover { background:#6f4109; }

    /* (Retired 2026-09-01) The per-class button-hover override list that used to live here was
       replaced by a scoped `a:hover:not([class*="btn"])…` rule in style.css — button-styled
       anchors now keep their own hover color automatically, with no per-class list to maintain. */

    /* Uniform header: give the legacy `.page-title-box` breadcrumb header the cs- look
       app-wide (title weight/size, muted crumb, blue links, no divider) so pages not yet
       converted to cs-titlebar still read on-brand. Hardcoded hex so it works everywhere,
       independent of the cs token layer. Pages already using cs-titlebar are unaffected. */
    .page-title-box { border-bottom: none !important; margin-bottom: 18px !important; padding-bottom: 0 !important; }
    .page-title-box .page-title-left h3, .page-title-box h3 {
        font-size: 22px !important; font-weight: 500 !important; color: #111827 !important; margin: 0 !important;
    }
    .page-title-box .breadcrumb { font-size: 12px; margin: 6px 0 0; padding: 0; background: transparent; }
    .page-title-box .breadcrumb .breadcrumb-item { color: #9ca3af; }
    .page-title-box .breadcrumb .breadcrumb-item a { color: #185FA5; text-decoration: none; }
    .page-title-box .breadcrumb .breadcrumb-item a:hover { color: #0F4A84; }
    .page-title-box .breadcrumb .breadcrumb-item.active { color: #6b7280; }
</style>

<!-- FAVICONS -->
<link rel="icon" href="{{ getSettingImage('app_fav_icon') }}" type="image/png" sizes="16x16">
<link rel="shortcut icon" href="{{ getSettingImage('app_fav_icon') }}" type="image/x-icon">
<link rel="shortcut icon" href="{{ getSettingImage('app_fav_icon') }}">


<!-- Sweetalert & Toastr -->
<link rel="stylesheet" href="{{asset('assets/sweetalert2/sweetalert2.css')}}">
<link rel="stylesheet" href="{{ asset('assets/css/toastr.min.css') }}">
@include('common.partials.toast-style')
<link rel="stylesheet" href="{{ asset('assets/css/dropify.css') }}">

<!-- Select2 -->
<link href="{{ asset('assets/css/select2.min.css') }}" rel="stylesheet" />
