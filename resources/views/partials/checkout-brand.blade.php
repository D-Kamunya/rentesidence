{{-- Brand lockup for the public payment pages' dark header (pay link + paid receipt): the glossy CS
     icon (our mark for dark surfaces), the page title, the company line and the locked tagline.
     Positioning: "Centresidence Real Estate Technologies" is the agreed company line (real-estate
     fintech; never "property management company"). $title = the page title; $secure = show a small
     padlock in the title (checkout). --}}
@once
<style>
    .cs-co-brand { text-align: center; }
    .cs-co-brand__icon { width: 46px; height: 46px; border-radius: 12px; display: block; margin: 0 auto 10px; box-shadow: 0 6px 16px -6px rgba(0,0,0,.45); }
    .cs-co-brand__title { display: inline-flex; align-items: center; gap: 7px; color: #fff !important; font-size: 15px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 0; }
    .cs-co-brand__title svg { width: 13px; height: 13px; opacity: .75; }
    .cs-co-brand__company { font-size: 12.5px; color: rgba(255,255,255,.72) !important; margin: 4px 0 0; }
    .cs-co-brand__tagline { font-size: 10px; font-weight: 700; letter-spacing: .18em; text-transform: uppercase; color: #9CC9F2 !important; margin: 6px 0 0; }
</style>
@endonce
<div class="cs-co-brand">
    <img class="cs-co-brand__icon" src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence" width="46" height="46">
    <h1 class="cs-co-brand__title">
        @if (!empty($secure))<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>@endif
        {{ $title }}
    </h1>
    <p class="cs-co-brand__company">Centresidence Real Estate Technologies</p>
    <p class="cs-co-brand__tagline">{{ __('Real Estate. Simplified. Connected.') }}</p>
</div>
