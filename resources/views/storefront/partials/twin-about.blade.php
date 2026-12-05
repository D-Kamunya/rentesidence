{{-- Digital twin: what this property IS. Public info only; rendered on every plan and standing. --}}
<style>
  .tw-herofoot{display:flex;flex-wrap:wrap;align-items:center;gap:14px;margin-top:18px}
  .tw-directions{display:inline-block;color:#fff !important;font-weight:650;font-size:14px;border:1px solid rgba(255,255,255,.45);border-radius:999px;padding:8px 16px}
  .tw-directions:hover{background:rgba(255,255,255,.12)}
  .tw-powered{display:inline-flex;align-items:center;gap:7px;color:rgba(255,255,255,.75);font-size:12.5px}
  .tw-powered img{height:18px}
  .tw-sec{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:22px 24px;margin:28px 0 0;box-shadow:var(--shadow-sm)}
  .tw-sec h2,.tw-sechead h2{font-family:var(--serif);font-size:22px;font-weight:600;margin:0 0 10px;color:var(--stone-900)}
  .tw-sec p{margin:0;color:var(--stone-700);font-size:15px;line-height:1.65;white-space:pre-line}
  .tw-sechead{display:flex;flex-wrap:wrap;align-items:baseline;gap:12px;margin:34px 0 16px;scroll-margin-top:120px}
  .tw-sechead h2{margin:0}
  .tw-sechead span{color:var(--stone-500);font-size:14px}
  .tw-chips{display:flex;flex-wrap:wrap;gap:9px;margin:0;padding:0;list-style:none}
  .tw-chips li{background:var(--cs-blue-tint);color:var(--cs-blue);border-radius:999px;padding:7px 14px;font-size:13.5px;font-weight:600}
  .tw-rules{margin:0;padding-left:20px;color:var(--stone-700);font-size:15px;line-height:1.8}
</style>
@if($twin['about'] || $twin['address'])
  <section class="tw-sec">
    <h2>{{ __('About :property', ['property' => $propertyName]) }}</h2>
    @if($twin['about'])<p>{{ $twin['about'] }}</p>@endif
    @if($twin['address'])<p style="margin-top:{{ $twin['about'] ? '10px' : '0' }};color:var(--stone-500)">{{ $twin['address'] }}</p>@endif
  </section>
@endif
@if($twin['features'])
  <section class="tw-sec">
    <h2>{{ __('Features & facilities') }}</h2>
    <ul class="tw-chips">@foreach($twin['features'] as $f)<li>{{ $f }}</li>@endforeach</ul>
  </section>
@endif
@if($twin['rules'])
  <section class="tw-sec">
    <h2>{{ __('House rules') }}</h2>
    <ul class="tw-rules">@foreach($twin['rules'] as $r)<li>{{ $r }}</li>@endforeach</ul>
  </section>
@endif
