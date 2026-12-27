@extends('saas.frontend.layouts.app')

@section('content')
@php
    $pageTitle = $headline ?? __('Vacancies');
    $user      = Auth::check() ? Auth::user() : null;
    $currentUrl = url()->current();
    $notified  = session('storefront_notified');
    $notifyEmail = session('notify_email');
    $twin      = $twin ?? null;   // set on a property page: the building's digital twin
@endphp

{{--
    Vacancy Storefront (Layer 1). House Hunt SCOPED to one owner or one property, wrapped in a
    shareable surface with a "notify me → free tenant / House Watch" funnel on the empty state.
    Reuses the CS dark-premium styling + the exact apply flow (tenant.house-hunt.application.submit)
    from the House Hunt detail page — same engine, scoped.
--}}

<style>
  main{background:#FAF9F6}
  .sf{
    --paper:#FAF9F6; --paper-2:#EFF4FA; --card:#FFFFFF; --card-2:#F4F1EC;
    --stone-900:#1B1E22; --stone-700:#3A3F47; --stone-500:#6B7280; --stone-400:#9AA0A8;
    --line:#E6E1D8;
    --cs-blue:#185FA5; --cs-blue-2:#1c72c2; --cs-blue-tint:#E8F0F9;
    --amber:#E7A339; --amber-2:#f0af49;
    --shadow:0 20px 46px -24px rgba(20,23,28,.16); --shadow-sm:0 10px 26px -18px rgba(20,23,28,.10);
    --serif:Georgia,'Iowan Old Style','Times New Roman',serif;
    --sans:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;
    color-scheme:light;font-family:var(--sans);color:var(--stone-900)}
  .sf *{box-sizing:border-box}
  .sf a{text-decoration:none}
  .sf-wrap{max-width:1200px;margin:0 auto;padding:0 24px}

  /* Unified hero — a CLEAN (text-free) brand scene fills the hero; OUR own crisp lockup + the live
     details are overlaid on the dark-sky left over a left-weighted scrim, leaving the lit house clear
     on the right. No baked text = no ghosting. Swap the scene via assets/images/storefront-cover.jpg. */
  /* The content is TOP-aligned (flex-start), not centered — centering pushed any content taller
     than the band out the top, and overflow:hidden then ate the logo. Top-align pins the lockup to
     padding-top no matter how tall the content grows; the band just extends below if needed. */
  .sf-hero{position:relative;width:100%;min-height:clamp(360px,38vw,540px);overflow:hidden;
    background:#06101F url('{{ asset('assets/images/storefront-cover.jpg') }}') center center/cover no-repeat}
  @media(max-width:640px){
    .sf-hero{background-position:72% center;min-height:380px}
    .sf-hero__inner{padding:108px 20px 30px}
    .sf-lockup{gap:10px;margin-bottom:18px}
    .sf-lockup__icon{height:40px}
    .sf-lockup__name{font-size:21px}
    .sf-lockup__tag{font-size:9px;letter-spacing:.1em}
    .sf-hero h1{font-size:clamp(26px,7vw,34px)}
    .sf-hero__sub{font-size:15px;text-shadow:0 1px 10px rgba(0,0,0,.85)}
    /* stack the info items so they never clip on the right */
    .sf-inforow{flex-direction:column;align-items:flex-start;gap:12px;margin-top:18px;padding-top:16px}
    .sf-info{width:100%}
    .sf-info__v{max-width:none;white-space:normal}
  }
  .sf-hero__scrim{position:absolute;inset:0;z-index:1;pointer-events:none;background:
      linear-gradient(90deg, rgba(5,11,22,.92) 0%, rgba(5,11,22,.74) 26%, rgba(5,11,22,.36) 48%, rgba(5,11,22,.06) 70%, rgba(5,11,22,0) 86%),
      linear-gradient(180deg, rgba(5,11,22,.34) 0%, rgba(5,11,22,0) 28%, rgba(5,11,22,0) 68%, rgba(5,11,22,.55) 100%)}
  .sf-hero__inner{position:relative;z-index:2;width:100%;max-width:1200px;margin:0 auto;
    /* top padding clears the site navbar (#mainNav is position:absolute and overlays the page top) —
       same offsets House Hunt's hero uses (132px desktop / 98px mobile) plus a little air */
    padding:140px 24px 46px;box-sizing:border-box;
    display:flex;flex-direction:column;justify-content:flex-start;align-items:flex-start}
  .sf-hero__inner > *{max-width:600px}
  /* Our OWN brand lockup (crisp, not baked into the photo) */
  .sf-lockup{display:flex;align-items:center;gap:13px;margin-bottom:24px}
  .sf-lockup__icon{height:50px;width:auto;display:block;filter:drop-shadow(0 6px 16px rgba(0,0,0,.45))}
  .sf-lockup__wm{display:flex;flex-direction:column;line-height:1}
  .sf-lockup__name{font-size:25px;font-weight:700;letter-spacing:-.01em;color:#fff}
  .sf-lockup__tag{font-size:10px;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:#7FB2E6;margin-top:6px}
  .sf-eyebrow{display:inline-flex;align-items:center;gap:8px;font-size:12px;font-weight:700;letter-spacing:.12em;
    text-transform:uppercase;color:var(--amber);margin-bottom:12px}
  .sf-eyebrow svg{width:15px;height:15px}
  .sf-hero h1{font-family:var(--serif);font-weight:600;letter-spacing:-.015em;color:#FBF8F2;
    font-size:clamp(28px,4.4vw,48px);margin:0;text-wrap:balance;text-shadow:0 3px 26px rgba(0,0,0,.6)}
  .sf-hero__sub{margin-top:11px;color:#E6ECF4;font-size:16.5px;max-width:560px;text-shadow:0 1px 12px rgba(0,0,0,.6)}
  /* Overlaid info row — the per-page specifics (property / owner / location / count) */
  .sf-inforow{display:flex;flex-wrap:wrap;align-items:center;gap:14px 26px;margin-top:22px;
    padding-top:20px;border-top:1px solid rgba(255,255,255,.16);max-width:900px}
  .sf-info{display:flex;align-items:center;gap:11px;min-width:0}
  .sf-info__ic{width:36px;height:36px;border-radius:10px;background:rgba(255,255,255,.12);
    border:1px solid rgba(255,255,255,.20);display:flex;align-items:center;justify-content:center;color:#CFE1F5;flex:0 0 auto}
  .sf-info__ic svg{width:18px;height:18px}
  /* label stacks ABOVE value (was jamming inline → "Managed byMr Owner") */
  .sf-info__txt{display:flex;flex-direction:column;min-width:0}
  .sf-info__k{font-size:10.5px;font-weight:800;letter-spacing:.11em;text-transform:uppercase;color:#A9C0DB;line-height:1.1}
  .sf-info__v{font-size:14.5px;font-weight:750;color:#fff;line-height:1.25;margin-top:4px;
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px}

  /* Section head */
  .sf-sec-head{margin:38px 0 4px}
  .sf-sec-head h2{font-size:clamp(20px,2.6vw,26px);font-weight:750;color:var(--stone-900)}
  .sf-sec-head p{margin-top:6px;color:var(--stone-500);font-size:14.5px}

  /* Units grid */
  .sf-units{display:grid;grid-template-columns:repeat(3,1fr);gap:24px;padding:22px 0 18px}
  @media(max-width:900px){.sf-units{grid-template-columns:repeat(2,1fr)}}
  @media(max-width:600px){.sf-units{grid-template-columns:1fr}}
  .sf-card{background:var(--card);border:1px solid var(--line);border-radius:16px;overflow:hidden;
    box-shadow:var(--shadow-sm);display:flex;flex-direction:column;transition:.2s}
  .sf-card:hover{transform:translateY(-5px);border-color:color-mix(in srgb,var(--cs-blue) 45%,var(--line))}
  .sf-card__media{position:relative;aspect-ratio:16/10;overflow:hidden;cursor:pointer;background:var(--card-2)}
  .sf-card__media img{width:100%;height:100%;object-fit:cover;display:block;transition:.35s}
  .sf-card__media:hover img{transform:scale(1.04)}
  .sf-noimg{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;flex-direction:column;
    gap:6px;color:var(--stone-400);font-size:13px;font-weight:600}
  .sf-noimg svg{width:34px;height:34px;opacity:.6}
  .sf-photos{position:absolute;bottom:10px;right:10px;z-index:2;background:rgba(0,0,0,.55);backdrop-filter:blur(4px);
    color:#fff;font-size:11.5px;font-weight:600;padding:5px 10px;border-radius:99px;display:inline-flex;align-items:center;gap:6px}
  .sf-photos svg{width:13px;height:13px}
  .sf-roomtag{position:absolute;top:10px;left:10px;z-index:2;background:rgba(10,16,26,.62);backdrop-filter:blur(4px);
    color:#fff;font-size:11.5px;font-weight:700;padding:5px 11px;border-radius:99px}
  .sf-lightbox-cap{position:absolute;left:50%;bottom:14px;transform:translateX(-50%);background:rgba(10,16,26,.72);
    color:#fff;font-size:13px;font-weight:700;padding:6px 15px;border-radius:99px}
  .sf-card__body{padding:20px;display:flex;flex-direction:column;flex:1}
  .sf-card__title{font-size:18px;font-weight:750;color:var(--stone-900);margin:0}
  .sf-card__prop{display:flex;align-items:center;gap:7px;color:var(--stone-500);font-size:13.5px;margin-top:6px}
  .sf-card__prop svg{width:14px;height:14px;color:var(--cs-blue);flex:0 0 auto}
  .sf-specs{display:flex;gap:16px;margin-top:16px;flex-wrap:wrap}
  .sf-spec{display:inline-flex;align-items:center;gap:7px;color:var(--stone-700);font-size:14px}
  .sf-spec svg{width:18px;height:18px;color:var(--stone-500)}
  .sf-amenities{margin-top:14px;display:flex;flex-wrap:wrap;gap:6px}
  .sf-amenity{font-size:11.5px;color:var(--stone-700);background:var(--card-2);border:1px solid var(--line);
    padding:4px 10px;border-radius:99px}
  .sf-foot{margin-top:auto;padding-top:16px;border-top:1px solid var(--line);
    display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:16px}
  .sf-rent{color:var(--amber);font-weight:750;font-size:15.5px;white-space:nowrap;text-align:right}
  .sf-rent small{display:block;color:var(--stone-500);font-weight:500;font-size:11px}
  .sf-rent--ask{color:var(--stone-700);font-weight:650;font-size:13.5px}
  .sf-apply{margin-top:16px;width:100%;display:inline-flex;align-items:center;justify-content:center;gap:8px;
    background:var(--cs-blue);color:#fff !important;font-weight:650;font-size:15px;padding:13px;border-radius:11px;
    border:none;cursor:pointer;transition:.18s}
  .sf-apply:hover{background:var(--cs-blue-2);transform:translateY(-1px)}
  .sf-instant-note { font-size: 11.5px; color: #0F6E56; text-align: center; margin-top: 6px; }
  /* Reserved: same shape as Apply, faded cs-blue — reads as a disabled button, not loose text */
  .sf-apply.sf-apply--reserved,.sf-apply.sf-apply--reserved:hover{background:color-mix(in srgb,var(--cs-blue) 10%,#fff);
    color:color-mix(in srgb,var(--cs-blue) 62%,#fff) !important;border:1px solid color-mix(in srgb,var(--cs-blue) 22%,#fff);
    cursor:not-allowed;transform:none;font-weight:600}

  .sf-propgroup{margin-top:10px}
  /* Outlined, so each unit's solid "Apply" stays the main action and the two never look alike. */
  .sf a.sf-propgroup__all{display:flex;width:100%;max-width:440px;margin:0 auto 34px;padding:12px 20px;text-align:center;
    background:#fff;color:var(--cs-blue);border:1.5px solid var(--cs-blue)}
  .sf a.sf-propgroup__all:hover{background:var(--cs-blue-tint);color:var(--cs-blue)}
  .sf a.sf-propgroup__all svg{width:16px;height:16px;flex:none}
  .sf-propgroup > h3{font-size:18px;font-weight:800;color:var(--stone-900);margin:26px 0 2px;
    display:flex;align-items:center;gap:9px}
  .sf-propgroup > h3 svg{width:18px;height:18px;color:var(--cs-blue)}

  /* Instant booking chip — green pill with a lightning bolt, same everywhere */
  .cs-ib-chip{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;letter-spacing:.01em;
    color:#fff;background:rgba(15,110,86,.94);border:1px solid rgba(255,255,255,.28);border-radius:99px;padding:5px 12px;
    box-shadow:0 4px 14px -6px rgba(0,0,0,.45);backdrop-filter:blur(6px);white-space:nowrap}
  .cs-ib-chip svg{width:13px;height:13px;color:#FFD08A}
  .sf-ib{margin-left:8px;vertical-align:middle}
  .sf-hero-ib{margin:10px 0 2px}
  /* Property banner — the building photo partitions one property's units from the next */
  .sf-propbanner{position:relative;border-radius:16px;overflow:hidden;margin:38px 0 18px;min-height:156px;
    display:flex;align-items:flex-end;background:#13263d;box-shadow:var(--shadow-sm)}
  .sf-propbanner img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
  .sf-propbanner__scrim{position:absolute;inset:0;background:linear-gradient(180deg,rgba(10,20,32,.12),rgba(10,20,32,.84))}
  .sf-propbanner__noimg{position:absolute;inset:0;background:
      radial-gradient(600px 220px at 85% -30%, rgba(231,163,57,.20), transparent 60%),
      linear-gradient(135deg,#17487A,#0E2E52);display:flex;align-items:center;justify-content:center}
  .sf-propbanner__noimg svg{width:56px;height:56px;color:rgba(255,255,255,.20)}
  .sf-propbanner__body{position:relative;z-index:2;padding:22px 24px;color:#fff}
  .sf-propbanner__name{font-size:clamp(20px,3vw,24px);font-weight:800;margin:0;color:#fff;text-shadow:0 2px 14px rgba(0,0,0,.5);
    display:flex;align-items:center;gap:9px}
  .sf-propbanner__name svg{width:19px;height:19px;color:var(--amber)}
  .sf-propbanner__loc{display:block;margin-top:7px;font-size:13.5px;color:#e4eaf2;text-shadow:0 1px 8px rgba(0,0,0,.5)}
  .sf-propbanner__meta{display:inline-flex;align-items:center;gap:7px;margin-top:11px;font-size:12.5px;font-weight:700;
    background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.24);border-radius:99px;padding:5px 13px;color:#fff}

  /* Funnel panels */
  .sf-panel{background:var(--card);border:1px solid var(--line);border-radius:18px;box-shadow:var(--shadow-sm);
    padding:30px;margin:26px 0 70px}
  .sf-empty{text-align:center;max-width:640px;margin:46px auto 70px}
  .sf-empty__icon{width:66px;height:66px;border-radius:50%;background:var(--cs-blue-tint);display:flex;
    align-items:center;justify-content:center;margin:0 auto 18px;color:var(--cs-blue)}
  .sf-empty__icon svg{width:30px;height:30px}
  .sf-empty h2{font-size:clamp(22px,3vw,28px);font-weight:800;color:var(--stone-900);margin:0}
  .sf-empty p{color:var(--stone-500);font-size:15.5px;margin-top:10px;line-height:1.6}

  .sf-notify{margin-top:24px;text-align:left}
  .sf-notify h4{font-size:14px;font-weight:800;color:var(--stone-900);margin:0 0 4px}
  .sf-notify p.hint{color:var(--stone-500);font-size:13px;margin:0 0 16px}
  .sf-grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  @media(max-width:560px){.sf-grid2{grid-template-columns:1fr}}
  .sf-fld label{display:block;font-size:11.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;
    color:var(--stone-500);margin-bottom:6px}
  .sf-fld input{width:100%;font-family:inherit;font-size:14.5px;padding:11px 13px;border-radius:10px;
    border:1px solid var(--line);background:var(--paper-2);color:var(--stone-900)}
  .sf-fld input:focus{outline:2px solid var(--cs-blue);outline-offset:1px;border-color:transparent}
  .sf-fld.full{grid-column:1/-1}
  .sf-btn{margin-top:16px;display:inline-flex;align-items:center;justify-content:center;gap:8px;
    background:var(--cs-blue);color:#fff !important;font-weight:650;font-size:15px;padding:13px 22px;border-radius:11px;
    border:none;cursor:pointer;transition:.18s}
  .sf-btn:hover{background:var(--cs-blue-2)}
  .sf-err{color:#e5484d;font-size:12.5px;margin-top:6px;display:block}

  .sf-watch{display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap;
    background:linear-gradient(180deg,#F7FAFE,#EEF4FB);border:1px solid var(--cs-blue-tint);
    border-radius:16px;padding:24px;margin:10px 0 70px}
  .sf-watch__icon{width:46px;height:46px;border-radius:12px;background:var(--cs-blue);color:#fff;display:flex;
    align-items:center;justify-content:center;flex:0 0 auto}
  .sf-watch__icon svg{width:22px;height:22px}
  .sf-watch__body{flex:1;min-width:260px}
  .sf-watch__body h4{font-size:16px;font-weight:800;color:var(--stone-900);margin:0 0 4px}
  .sf-watch__body p{color:var(--stone-500);font-size:13.5px;margin:0}
  .sf-watch details{margin-top:12px}
  .sf-watch summary{cursor:pointer;color:var(--cs-blue);font-weight:700;font-size:14px;list-style:none}
  .sf-watch summary::-webkit-details-marker{display:none}

  /* Success */
  .sf-success{background:linear-gradient(180deg,#F1FBF4,#E6F7EC);border:1px solid #BfE8CB;border-radius:18px;
    padding:28px;margin:26px 0 20px;text-align:center}
  .sf-success h3{font-size:20px;font-weight:800;color:#166534;margin:0 0 6px}
  .sf-success p{color:#3A3F47;font-size:14.5px;margin:0 0 16px}
  .sf-success .sf-btn{background:var(--amber);color:#10131a !important}
  .sf-success .sf-btn:hover{background:var(--amber-2)}

  /* Modals */
  .sf-modal .modal-content{background:var(--card);border:1px solid var(--line);border-radius:18px;color:var(--stone-900);box-shadow:var(--shadow)}
  .sf-modal .modal-header{border-bottom:1px solid var(--line);padding:20px 24px}
  .sf-modal .modal-title{color:var(--stone-900);font-weight:750;font-size:19px}
  .sf-modal .modal-body{padding:22px 24px}
  .sf-modal .btn-close{filter:none}
  .sf-unitinfo{background:var(--cs-blue-tint);border:1px solid color-mix(in srgb,var(--cs-blue) 40%,var(--line));
    border-radius:12px;padding:14px 16px;color:var(--stone-700);font-size:14px;line-height:1.7;margin-bottom:22px;
    display:flex;gap:14px;align-items:center}
  .sf-unitinfo__img{width:76px;height:76px;border-radius:10px;object-fit:cover;flex:0 0 auto;border:1px solid var(--line)}
  .sf-unitinfo strong{color:var(--stone-900)}
  .sf-formsec{font-size:12px;font-weight:750;letter-spacing:.08em;text-transform:uppercase;color:var(--cs-blue);margin:0 0 14px}
  .hd-grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:22px}
  .hd-grid3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px}
  @media(max-width:600px){.hd-grid2,.hd-grid3{grid-template-columns:1fr}}
  .hd-col-full{grid-column:1/-1}
  .sf-field label{display:block;font-size:11.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;
    color:var(--stone-500);margin-bottom:6px}
  .sf-field label .req{color:var(--amber)}
  .sf-modal .form-control{width:100%;font-family:inherit;font-size:14.5px;padding:11px 13px;border-radius:10px;
    border:1px solid var(--line);background:var(--paper-2);color:var(--stone-900)}
  .sf-modal .form-control:focus{outline:2px solid var(--cs-blue);outline-offset:1px;border-color:transparent}
  .sf-modal .form-control.is-invalid{border-color:#e5484d}
  .sf-modal .modal-footer{border-top:1px solid var(--line);padding:18px 24px;flex-direction:column;gap:10px}
  .sf-submit{width:100%;background:var(--cs-blue);color:#fff !important;font-weight:650;font-size:15px;padding:13px;
    border:none;border-radius:11px;cursor:pointer;transition:.18s}
  .sf-submit:hover{background:var(--cs-blue-2)}
  .sf-close{width:100%;background:transparent;color:var(--stone-500) !important;font-weight:600;font-size:14.5px;
    padding:12px;border:1px solid var(--line);border-radius:11px;cursor:pointer}
  .sf-close:hover{border-color:var(--stone-400);color:var(--stone-900) !important}
  #imageLightboxModal .modal-content{background:#0B0F15;border:1px solid var(--line);border-radius:16px}
  /* brighter, obviously-tappable prev/next so tenants know the gallery scrolls */
  #imageLightboxModal .carousel-control-prev,
  #imageLightboxModal .carousel-control-next{opacity:1;width:11%}
  #imageLightboxModal .carousel-control-prev-icon,
  #imageLightboxModal .carousel-control-next-icon{width:52px;height:52px;background-size:44% 44%;border-radius:50%;
    background-color:rgba(12,18,28,.62);border:1px solid rgba(255,255,255,.45);box-shadow:0 6px 18px rgba(0,0,0,.45);transition:.15s}
  #imageLightboxModal .carousel-control-prev:hover .carousel-control-prev-icon,
  #imageLightboxModal .carousel-control-next:hover .carousel-control-next-icon{background-color:var(--cs-blue);border-color:#fff;transform:scale(1.06)}
  /* Phones: the apply/book form stays a compact card (~70% of the screen) instead of filling the page.
     Header + Submit stay put; only the fields scroll. (Form grew with move-in date + similar-homes opt-in.) */
  @media (max-width:575.98px){
    #sharedApplyModal .modal-content{max-height:72vh;max-height:72dvh;display:flex;flex-direction:column;overflow:hidden}
    #sharedApplyModal .modal-header,#sharedApplyModal .modal-footer{flex:none}
    #sharedApplyModal .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;-webkit-overflow-scrolling:touch;overscroll-behavior:contain}
  }
</style>

<div class="sf">

  {{-- Unified hero — the brand image fills it; the live details are overlaid on a blended scrim --}}
  <div class="sf-hero" @if($twin && $twin['photo']) style="background-image:url('{{ $twin['photo'] }}');background-position:center" @endif>
    <div class="sf-hero__scrim"></div>
    <div class="sf-hero__inner">
      {{-- On a property page the PROPERTY is the hero; our mark is only "Powered by", below. --}}
      @unless($twin)
      <div class="sf-lockup">
        <img class="sf-lockup__icon" src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence"
             onerror="this.style.display='none'">
        <span class="sf-lockup__wm">
          <span class="sf-lockup__name">{{ getOption('app_name') ?: 'centresidence' }}</span>
          <span class="sf-lockup__tag">{{ __('Real Estate. Simplified. Connected.') }}</span>
        </span>
      </div>
      @endunless
      @php
          $ibCache = [];
          // Property-scope page: the hero is that property's — show its instant-booking chip there too.
          $heroIb = ($scope ?? '') === 'property' && !empty($notifyScope['scope_property_id'])
              && ($ibCache[$notifyScope['scope_property_id']] = \App\Services\InstantBookService::advertised((int) $notifyScope['scope_property_id']));
      @endphp
      <span class="sf-eyebrow">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg>
        {{ $twin ? ($twin['available'] ? __('Homes available now') : __('Welcome')) : __('Available to rent') }}
      </span>
      @if($heroIb)
        <span class="cs-ib-chip sf-hero-ib"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13 2 4.5 13.5H11L10 22l8.5-11.5H12L13 2z"/></svg>{{ __('Instant booking — approved on the spot') }}</span>
      @endif
      <h1>{{ $headline }}</h1>
      <p class="sf-hero__sub">{{ $subheadline }}</p>

      <div class="sf-inforow">
        @if($twin)
          <div class="sf-info">
            <span class="sf-info__ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg></span>
            <span class="sf-info__txt"><span class="sf-info__k">{{ __('At a glance') }}</span><span class="sf-info__v">{{ trans_choice(':count home|:count homes', $twin['homes'], ['count' => $twin['homes']]) }}@if($twin['bedRange']) · {{ __(':range open', ['range' => $twin['bedRange']]) }}@endif</span></span>
          </div>
        @elseif(!empty($propertyName))
          <div class="sf-info">
            <span class="sf-info__ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg></span>
            <span class="sf-info__txt"><span class="sf-info__k">{{ __('Property') }}</span><span class="sf-info__v" title="{{ $propertyName }}">{{ $propertyName }}</span></span>
          </div>
        @endif
        <div class="sf-info">
          <span class="sf-info__ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0zM4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/></svg></span>
          <span class="sf-info__txt"><span class="sf-info__k">{{ __('Landlord') }}</span><span class="sf-info__v" title="{{ $ownerName }}">{{ $ownerName }}</span></span>
        </div>
        @if(!empty($location))
          <div class="sf-info">
            <span class="sf-info__ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg></span>
            <span class="sf-info__txt"><span class="sf-info__k">{{ __('Location') }}</span><span class="sf-info__v" title="{{ $location }}">{{ $location }}</span></span>
          </div>
        @endif
        @if($totalUnits > 0 || $twin)
          <div class="sf-info">
            <span class="sf-info__ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>
            <span class="sf-info__txt"><span class="sf-info__k">{{ __('Available now') }}</span><span class="sf-info__v">{{ $totalUnits > 0 ? $totalUnits . ' ' . trans_choice('vacancy|vacancies', $totalUnits) : __('Nothing right now') }}</span></span>
          </div>
        @endif
      </div>
      @if($twin)
        <div class="tw-herofoot">
          @if($twin['directions'])
            <a class="tw-directions-btn" href="{{ $twin['directions'] }}" target="_blank" rel="noopener">{{ __('Get directions') }} →</a>
          @endif
          <span class="tw-powered"><img src="{{ asset('assets/images/cs-icon.png') }}" alt="" onerror="this.style.display='none'">{{ __('Powered by :app', ['app' => getOption('app_name') ?: 'Centresidence']) }}</span>
        </div>
      @endif
    </div>
  </div>

  <div class="sf-wrap">
@if(!empty($ownerPreview))
  {{-- Only the owner sees this: a website sign-up whose check isn't done yet (OwnerPublicCheck). --}}
  <div id="sfOwnerPreview" style="background:#0F4A84;color:#fff;text-align:center;padding:10px 16px;font-size:13.5px;line-height:1.5;border-radius:10px;margin:18px 0 0">
    {{ __('Private preview: only you can see this page until our team has checked your account. We\'ll tell you when it\'s public.') }}
  </div>
@endif

    @if($notified)
      {{-- Notify-me captured → convert to a free tenant account + House Watch --}}
      <div class="sf-success">
        <h3>{{ __('You’re on the list ✅') }}</h3>
        <p>{{ __('We’ll let you know as soon as a home opens up. Want it even faster? Create a free account and track openings in your area.') }}</p>
        <a class="sf-btn" href="{{ route('tenant.join', array_filter(['for' => 'moving', 'email' => $notifyEmail])) }}">
          {{ __('Create your free account') }}
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" width="15" height="15"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
      </div>
    @endif

    @include('storefront.partials.twin-styles')
    @if($twin)
      @include('storefront.partials.twin-about')
    @endif

    @if($totalUnits > 0)

      @foreach($groups as $group)
        @php $property = $group->property; @endphp
        <div class="sf-propgroup">
          @if($scope === 'owner')
            @php
                $thumb    = trim($property->thumbnail_image ?? '');
                $noImg    = asset('assets/images/no-image.jpg');
                $hasBanner = $thumb && $thumb !== $noImg;
                $detail   = $property->propertyDetail;
                $loc      = collect([optional($detail)->city_id, optional($detail)->state_id])
                                ->filter()->map(fn($x) => ucfirst(strtolower($x)))->implode(', ');
                $vCount   = $group->units->count();
                $sumInfo  = ($propertyInfo ?? [])[$property->id] ?? null;
            @endphp
            <div class="sf-propbanner {{ $sumInfo ? 'sf-propbanner--joined' : '' }}">
              @if($hasBanner)
                <img src="{{ $thumb }}" alt="{{ $property->name }}" loading="lazy" onerror="this.style.display='none'">
                <div class="sf-propbanner__scrim"></div>
              @else
                <div class="sf-propbanner__noimg">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9 21V13h6v8"/></svg>
                </div>
                <div class="sf-propbanner__scrim"></div>
              @endif
              <div class="sf-propbanner__body">
                <h3 class="sf-propbanner__name">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg>
                  {{ $property->name }}
                </h3>
                @if($loc)<span class="sf-propbanner__loc">{{ $loc }}</span>@endif
                <span class="sf-propbanner__meta">{{ $vCount }} {{ trans_choice('vacancy|vacancies', $vCount) }} {{ __('available') }}</span>
                @if($ibCache[$property->id] ??= \App\Services\InstantBookService::advertised((int) $property->id))
                  <span class="cs-ib-chip sf-ib"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13 2 4.5 13.5H11L10 22l8.5-11.5H12L13 2z"/></svg>{{ __('Instant booking') }}</span>
                @endif
              </div>
            </div>
            @include('storefront.partials.twin-property-summary', ['info' => $sumInfo, 'name' => $property->name])
          @else
            {{-- Property page: the building is already the hero, so this is simply its "Available now" section. --}}
            <div class="tw-sechead" id="available">
              <span class="tw-eyebrow">{{ __('Ready to move in') }}</span>
              <h2>{{ __('Available now') }}</h2>
              <div class="tw-sechead__meta">
                <span class="tw-sechead__count">{{ $group->units->count() }} {{ trans_choice('vacancy|vacancies', $group->units->count()) }}</span>
                @if($ibCache[$property->id] ??= \App\Services\InstantBookService::advertised((int) $property->id))
                  <span class="cs-ib-chip"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13 2 4.5 13.5H11L10 22l8.5-11.5H12L13 2z"/></svg>{{ __('Instant booking') }}</span>
                @endif
              </div>
            </div>
          @endif

          @php
              // All-properties page: a short preview per property, then ONE way into the property page,
              // where every home is listed (user, 2026-12-23). The property page itself lists them all.
              $isPreview = $scope === 'owner';
              $shownUnits = $isPreview ? $group->units->take(3) : $group->units;
          @endphp
          <div class="sf-units">
            @foreach($shownUnits as $unit)
              @php
                  $unitImages = $unit->images;
                  $hasImages  = $unitImages->isNotEmpty();
                  $firstImage = $hasImages
                      ? asset('storage/' . $unitImages->first()->folder_name . '/' . $unitImages->first()->file_name)
                      : null;
                  $imageData  = $unitImages->map(fn($img) => [
                      'url'     => asset('storage/' . $img->folder_name . '/' . $img->file_name),
                      'label'   => $img->category_label,
                      'caption' => $img->caption,
                  ])->toJson();
                  $firstLabel = $hasImages ? $unitImages->first()->category_label : null;
                  $unitLabel  = $unit->unit_name ?? ('Unit ' . $unit->id);
              @endphp

              <div class="sf-card">
                <div class="sf-card__media" @if($hasImages) onclick="openImageModal({{ $unit->id }}, {{ $imageData }})" @endif>
                  @if($hasImages)
                    <img src="{{ $firstImage }}" alt="{{ $unitLabel }}" loading="lazy"
                         onerror="this.onerror=null;this.src='{{ asset('assets/images/unit.png') }}';">
                    @if($firstLabel)<span class="sf-roomtag">{{ $firstLabel }}</span>@endif
                    @if($unitImages->count() > 1)
                      <span class="sf-photos">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                        {{ $unitImages->count() }} {{ __('photos') }}
                      </span>
                    @endif
                  @else
                    <div class="sf-noimg">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                      {{ __('No photo available') }}
                    </div>
                  @endif
                </div>

                <div class="sf-card__body">
                  <h3 class="sf-card__title">{{ __('Unit') }} {{ $unitLabel }}</h3>
                  <div class="sf-card__prop">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg>
                    {{ $property->name }}
                  </div>

                  <div class="sf-specs">
                    @php $bedLabel = \App\Support\UnitFeatures::bedLabel($unit->bedroom); $bathLabel = \App\Support\UnitFeatures::bathLabel($unit->bath); @endphp
                    @if ($bedLabel)
                    <span class="sf-spec">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M2 20v-6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v6"/><path d="M4 12V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v5"/><path d="M2 20h20"/></svg>
                      {{ $bedLabel }}
                    </span>
                    @endif
                    @if ($bathLabel)
                    <span class="sf-spec">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12V6a2 2 0 0 1 4 0M2 12h20v3a5 5 0 0 1-5 5H7a5 5 0 0 1-5-5z"/></svg>
                      {{ $bathLabel }}
                    </span>
                    @endif
                    @php $parkingLabel = \App\Support\UnitFeatures::matchChoice('parking', $unit->parking); @endphp
                    @if ($parkingLabel)
                    <span class="sf-spec">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 17V7h4a3 3 0 0 1 0 6H9"/></svg>
                      {{ $parkingLabel }}
                    </span>
                    @endif
                  </div>

                  @if(!empty($unit->amenities))
                    <div class="sf-amenities">
                      @foreach(array_slice(explode(',', $unit->amenities), 0, 6) as $amenity)
                        @if(trim($amenity) !== '')<span class="sf-amenity">{{ trim($amenity) }}</span>@endif
                      @endforeach
                    </div>
                  @endif

                  <div class="sf-foot">
                    @if(\App\Support\UnitFeatures::hasRent($unit->general_rent))<div class="sf-rent">KES {{ number_format($unit->general_rent) }}<small>{{ __('per month') }}</small></div>@else<div class="sf-rent sf-rent--ask">{{ __('Rent on request') }}</div>@endif
                  </div>

                  @php
                      // One lookup per property for the whole page (instant-book is a property switch).
                      $ibCache = $ibCache ?? [];
                      $unitInstant = $ibCache[$unit->property_id] ??= \App\Services\InstantBookService::advertised((int) $unit->property_id);
                  @endphp
                  @if($unit->holdingApplication)
                  {{-- An approved applicant is signing for it — relists by itself if the hold lapses. --}}
                  <div class="sf-apply sf-apply--reserved" aria-disabled="true" title="{{ __('An approved applicant is completing their agreement') }}">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg><span>{{ __('Reserved — application in progress') }}</span>
                  </div>
                  @else
                  <button type="button" class="sf-apply" data-apply-unit="{{ $unit->id }}"
                          onclick="openApplyModal(
                              {{ $unit->id }},
                              {{ json_encode($unitLabel) }},
                              {{ json_encode($property->name) }},
                              {{ json_encode($ownerName) }},
                              {{ (float) $unit->general_rent }},
                              {{ $property->id }},
                              {{ json_encode($firstImage) }}
                          )">
                    {{ $unitInstant ? __('Book now — instant approval') : __('Apply for this unit') }}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" width="15" height="15"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                  </button>
                  @if($unitInstant)
                  <div class="sf-instant-note">{{ __('Approved on the spot · sign · pay the deposit + first rent to secure it') }}</div>
                  @endif
                  @endif
                </div>
              </div>
            @endforeach
          </div>
          @if($isPreview)
            @php $allCount = $group->units->count(); @endphp
            <a class="tw-btn sf-propgroup__all" href="{{ route('storefront.property', $property->id) }}#available">
              {{ $allCount > $shownUnits->count()
                  ? __('See all :count available homes at :name', ['count' => $allCount, 'name' => $property->name])
                  : __('More about :name', ['name' => $property->name]) }}
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          @endif
        </div>
      @endforeach

      {{-- House Watch strip — even when there are vacancies, let people in this area subscribe --}}
      @unless($notified)
      <div class="sf-watch">
        <div class="sf-watch__icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
        </div>
        <div class="sf-watch__body">
          <h4>{{ __('Don’t see the right fit? Set up a House Watch.') }}</h4>
          <p>{{ __('Tell us the area you’re after and we’ll let you know the moment a matching home opens up — no account needed to start.') }}</p>
          <details>
            <summary>{{ __('Notify me of new homes →') }}</summary>
            @include('storefront.partials.notify-form', ['variant' => 'watch'])
          </details>
        </div>
      </div>
      @endunless

    @else

      {{-- EMPTY STATE = THE FUNNEL --}}
      @unless($notified)
      <div class="sf-empty">
        <div class="sf-empty__icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9 21V13h6v8"/></svg>
        </div>
        <h2>{{ __('Nothing available right now') }}</h2>
        <p>{{ __('Leave your details and we’ll be the first to tell you when a home opens up — and you can watch your whole area, not just this one.') }}</p>

        <div class="sf-panel sf-notify">
          @include('storefront.partials.notify-form', ['variant' => 'empty'])
        </div>
      </div>
      @endunless

    @endif

    @if($twin)
      @include('storefront.partials.twin-nearby', ['nearby' => $twin['nearby']])
      @include('storefront.partials.twin-people', ['contact' => $twin['contact'],
          'footnote' => __('This page belongs to :property. :app provides the software; the owner runs the property.', ['property' => $propertyName, 'app' => getOption('app_name') ?: 'Centresidence'])])
    @else
      @include('storefront.partials.twin-people', ['contact' => $sharedContact ?? null,
          'footnote' => __('These homes are listed by :owner. :app provides the software; the owner runs the properties.', ['owner' => $ownerName, 'app' => getOption('app_name') ?: 'Centresidence'])])
    @endif
  </div>

  {{-- Shared image lightbox modal --}}
  <div class="modal fade" id="imageLightboxModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
      <div class="modal-content border-0">
        <div class="modal-header border-0 pb-0">
          <h6 class="modal-title text-white" id="lightboxTitle"></h6>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body p-2">
          <div id="lightboxCarousel" class="carousel slide" data-bs-ride="false">
            <div class="carousel-inner" id="lightboxInner"></div>
            <button class="carousel-control-prev" type="button" data-bs-target="#lightboxCarousel" data-bs-slide="prev"><span class="carousel-control-prev-icon"></span></button>
            <button class="carousel-control-next" type="button" data-bs-target="#lightboxCarousel" data-bs-slide="next"><span class="carousel-control-next-icon"></span></button>
          </div>
        </div>
      </div>
    </div>
  </div>

  {{-- Shared application modal (identical flow to House Hunt) --}}
  {{-- After a guest applies: track it with a free account (twin/placard sitting). --}}
  <div id="applyJoinOffer" role="status" style="display:none;position:fixed;left:50%;bottom:20px;transform:translateX(-50%);z-index:1080;max-width:560px;width:calc(100% - 32px);background:#fff;color:#1f2937;border:1px solid #dbe3ee;border-radius:14px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:14px 16px;gap:12px;align-items:center;flex-wrap:wrap">
    <div style="flex:1;min-width:220px;font-size:14px;line-height:1.45"><strong>{{ __('Application sent.') }}</strong> {{ __('Create a free account to track it and get homes like this one.') }}</div>
    <a href="#" class="btn sf-join-btn" style="background:#185FA5;color:#fff;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap">{{ __('Create free account') }}</a>
    <button type="button" class="btn-close" aria-label="{{ __('Close') }}" onclick="this.parentElement.style.display='none'"></button>
  </div>

  <div class="modal fade sf-modal" id="sharedApplyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <form id="sharedApplyForm" class="ajaxx" method="POST"
            action="{{ route('tenant.house-hunt.application.submit') }}" data-handler="applicationHandler">
        @csrf
        <input type="hidden" name="property_unit_id" id="applyUnitId">
        <input type="hidden" name="property_id" id="applyPropertyId">
        <input type="hidden" name="source" value="storefront">

        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="applyModalTitle">{{ __('Apply for Unit') }}</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="sf-unitinfo" id="applyUnitInfo"></div>
            @include('listing.partials.apply-account-band')

            <p class="sf-formsec">{{ __('Moving in') }}</p>
            <div class="sf-field" style="margin-bottom:14px"><label>{{ __('When would you like to move in?') }}</label>
              <input type="date" name="preferred_move_in" class="form-control" min="{{ now()->toDateString() }}" max="{{ now()->addDays(90)->toDateString() }}" value="{{ old('preferred_move_in') }}">
              <small style="color:var(--stone-400);font-size:12px">{{ __('Optional. Your first month\'s rent counts from this day.') }}</small></div>

            <p class="sf-formsec">{{ __('Personal Information') }}</p>
            <div class="hd-grid2">
              <div class="sf-field"><label>{{ __('First Name') }} <span class="req">*</span></label>
                <input type="text" name="first_name" class="form-control" value="{{ old('first_name', $user?->first_name) }}" required @if($user && filled($user->first_name)) readonly style="opacity:.75;cursor:not-allowed" @endif></div>
              <div class="sf-field"><label>{{ __('Last Name') }} <span class="req">*</span></label>
                <input type="text" name="last_name" class="form-control" value="{{ old('last_name', $user?->last_name) }}" required @if($user && filled($user->last_name)) readonly style="opacity:.75;cursor:not-allowed" @endif></div>
              <div class="sf-field"><label>{{ __('Phone Number') }} <span class="req">*</span></label>
                <input type="text" name="contact_number" class="form-control" value="{{ old('contact_number', $user?->contact_number) }}" required @if($user && filled($user->contact_number)) readonly style="opacity:.75;cursor:not-allowed" @endif></div>
              <div class="sf-field"><label>{{ __('Email') }} <span class="req">*</span></label>
                <input type="email" name="email" class="form-control" value="{{ old('email', $user?->email) }}" required @if($user && filled($user->email)) readonly style="opacity:.75;cursor:not-allowed" @endif></div>
              <div class="sf-field"><label>{{ __('Job') }}</label>
                <input type="text" name="job" class="form-control" value="{{ old('job', $user?->tenant?->job) }}"></div>
              <div class="sf-field"><label>{{ __('Age') }}</label>
                <input type="number" name="age" class="form-control" value="{{ old('age', $user?->tenant?->age) }}"></div>
              <div class="sf-field hd-col-full"><label>{{ __('Family Members') }}</label>
                <input type="number" name="family_member" class="form-control" value="{{ old('family_member', $user?->tenant?->family_member) }}"></div>
            </div>

            <p class="sf-formsec">{{ __('Address Information') }} <span style="text-transform:none;font-weight:600;color:var(--stone-400)">— {{ __('optional') }}</span></p>
            <div class="hd-grid3">
              <div class="sf-field hd-col-full"><label>{{ __('Address') }}</label>
                <input type="text" name="permanent_address" class="form-control"></div>
              <div class="sf-field"><label>{{ __('Country') }}</label>
                <input type="text" name="permanent_country_id" class="form-control"></div>
              <div class="sf-field"><label>{{ __('State') }}</label>
                <input type="text" name="permanent_state_id" class="form-control"></div>
              <div class="sf-field"><label>{{ __('City') }}</label>
                <input type="text" name="permanent_city_id" class="form-control"></div>
              <div class="sf-field hd-col-full"><label>{{ __('Zip Code') }}</label>
                <input type="text" name="permanent_zip_code" class="form-control"></div>
            </div>
            <label class="sf-optin" style="display:flex;gap:10px;align-items:flex-start;margin-top:16px;font-size:13.5px;line-height:1.45;cursor:pointer">
              <input type="checkbox" name="similar_homes_opt_in" value="1" style="margin-top:3px;width:16px;height:16px;flex:none">
              <span>{{ __('If this home doesn\'t work out, tell me about similar homes nearby.') }} <small style="opacity:.7">{{ __('Optional. At most one email, and only if you haven\'t heard back within a week.') }}</small></span>
            </label>
          </div>
          <div class="modal-footer">
            <button type="submit" class="sf-submit">{{ __('Submit Application') }}</button>
            <button type="button" class="sf-close" data-bs-dismiss="modal">{{ __('Close') }}</button>
          </div>
        </div>
      </form>
    </div>
  </div>

</div>
@endsection

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
function openImageModal(unitId, images) {
    if (!images || images.length === 0) return;
    const inner = document.getElementById('lightboxInner');
    inner.innerHTML = images.map((item, i) => {
        const url = (item && item.url) ? item.url : item;         // supports {url,label,caption} or a bare url
        const label = (item && item.label) ? item.label : '';
        const note = (item && item.caption) ? item.caption : '';
        const parts = [label, note].filter(Boolean).map(s => String(s).replace(/[<>&]/g, ''));
        const cap = parts.length ? '<div class="sf-lightbox-cap">' + parts.join(' · ') + '</div>' : '';
        return `<div class="carousel-item ${i === 0 ? 'active' : ''}">
            <img src="${url}" class="d-block w-100" style="max-height:75vh;object-fit:contain;" alt="Unit image ${i + 1}" loading="lazy">
            ${cap}
        </div>`;
    }).join('');
    document.getElementById('lightboxTitle').textContent = 'Unit photos (' + images.length + ')';
    // Only show the scroll arrows when there's more than one photo.
    const multi = images.length > 1;
    document.querySelectorAll('#lightboxCarousel .carousel-control-prev, #lightboxCarousel .carousel-control-next')
        .forEach(c => { c.style.display = multi ? '' : 'none'; });
    const carousel = bootstrap.Carousel.getOrCreateInstance(document.getElementById('lightboxCarousel'));
    carousel.to(0);
    new bootstrap.Modal(document.getElementById('imageLightboxModal')).show();
}

function openApplyModal(unitId, unitName, propertyName, agentName, rent, propertyId, imageUrl) {
    document.getElementById('applyUnitId').value     = unitId;
    document.getElementById('applyPropertyId').value = propertyId;
    document.getElementById('applyModalTitle').textContent = 'Apply for Unit ' + unitName;
    const imgHtml = imageUrl
        ? '<img src="' + imageUrl + '" class="sf-unitinfo__img" alt="" onerror="this.style.display=\'none\'">'
        : '';
    document.getElementById('applyUnitInfo').innerHTML =
        imgHtml +
        '<div>' +
          '<strong>' + propertyName + '</strong><br>' +
          'Unit: ' + unitName + '<br>' +
          'Owner: ' + agentName + '<br>' +
          'Rent: ' + (Number(rent) > 0 ? 'KES ' + Number(rent).toLocaleString() + ' / Month' : 'On request') +
        '</div>';

    const form = document.getElementById('sharedApplyForm');
    ['permanent_address','permanent_country_id','permanent_state_id',
     'permanent_city_id','permanent_zip_code'].forEach(name => {
        const el = form.querySelector('[name="' + name + '"]');
        if (el) el.value = '';
    });

    new bootstrap.Modal(document.getElementById('sharedApplyModal')).show();
}

$(document).ready(function () {
    $('form.ajaxx').on('submit', function (e) {
        e.preventDefault();
        const $form = $(this);
        const handlerName = $form.data('handler');
        const handler = window[handlerName];
        $.ajax({
            url:    $form.attr('action'),
            method: $form.attr('method'),
            data:   $form.serialize(),
            success: function (response) { if (typeof handler === 'function') handler(response, $form); },
            error: function (xhr) { if (typeof commonHandler === 'function') commonHandler(xhr.responseJSON, $form); }
        });
    });

    const applyModalEl = document.getElementById('sharedApplyModal');
    if (applyModalEl) {
        applyModalEl.addEventListener('hidden.bs.modal', function () {
            const form = this.querySelector('form');
            if (form) form.reset();
        });
    }
});

function applicationHandler(data, $form) {
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    if (data["status"] == true) {
        alertAjaxMessage("success", data["message"]);
        $form[0].reset();
        const bsModal = bootstrap.Modal.getInstance(document.getElementById('sharedApplyModal'));
        if (bsModal) bsModal.hide();
        // Guests: offer a free account to track the application (never created for them).
        const join = data["data"] && data["data"]["join_url"];
        const offer = document.getElementById('applyJoinOffer');
        if (join && offer) {
            offer.querySelector('a').setAttribute('href', join);
            offer.style.display = 'flex';
        }
    } else {
        commonHandler(data);
    }
}
</script>
