{{--
    Shared letterhead strip for on-screen/printed receipts: the CS icon + wordmark + tagline, sitting
    above the document's own header card. Not wrapped in .no-print — a printed receipt should still
    carry the brand even without the page chrome.

    @include('common.partials.doc-brand-strip')
--}}
@once
<style>
    .cs-doc-brand { display:flex; align-items:center; gap:10px; max-width:860px; margin:0 auto 14px; }
    .cs-doc-brand__icon { width:28px; height:28px; border-radius:7px; display:block; }
    .cs-doc-brand__name { font-size:13px; font-weight:700; color:#0F2A52; line-height:1.2; }
    .cs-doc-brand__tag { font-size:8.5px; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:#185FA5; }
</style>
@endonce
<div class="cs-doc-brand">
    <img src="{{ asset('assets/images/cs-icon.png') }}" alt="Centresidence" class="cs-doc-brand__icon">
    <div>
        <div class="cs-doc-brand__name">Centresidence</div>
        <div class="cs-doc-brand__tag">{{ __('Real Estate. Simplified. Connected.') }}</div>
    </div>
</div>
