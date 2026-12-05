{{-- Digital twin: what this property IS. Public info only; rendered on every plan and standing.
     Always looks complete: with nothing written, the story falls back to the facts we know. --}}
@php $twPage = app(\App\Services\PropertyPageService::class); @endphp
<section class="tw-block">
  <div class="tw-card tw-about">
    <div class="tw-about__story">
      <span class="tw-eyebrow">{{ __('The property') }}</span>
      <h2>{{ __('About :property', ['property' => $propertyName]) }}</h2>
      <p class="tw-lead">{{ $twin['about'] ?: ($twin['location']
            ? __(':property is a rental property in :location. See what\'s available below, or leave your details and we\'ll tell you when a home opens up.', ['property' => $propertyName, 'location' => $twin['location']])
            : __('See what\'s available at :property below, or leave your details and we\'ll tell you when a home opens up.', ['property' => $propertyName])) }}</p>
      @if($twin['address'] || $twin['location'])
        <div class="tw-about__addr">@include('storefront.partials.twin-icon', ['k' => 'place'])<span>{{ $twin['address'] ?: $twin['location'] }}@if($twin['address'] && $twin['location']) · {{ $twin['location'] }}@endif</span></div>
      @endif
    </div>
    <div class="tw-stats">
      <div class="tw-stat"><b>{{ $twin['homes'] }}</b><span>{{ trans_choice('Home|Homes', $twin['homes']) }}</span></div>
      <div class="tw-stat"><b>{{ $twin['available'] }}</b><span>{{ __('Available now') }}</span></div>
      <div class="tw-stat"><b>{{ $twin['features'] ? count($twin['features']) : ($twin['nearby']->count() ?: '24/7') }}</b><span>{{ $twin['features'] ? __('Features') : ($twin['nearby']->count() ? __('Places nearby') : __('Apply online')) }}</span></div>
      <div class="tw-stat"><b>{{ $twin['bedRange'] ? preg_replace('/\s*bedrooms?$/i', '', $twin['bedRange']) : __('Online') }}</b><span>{{ $twin['bedRange'] ? __('Bedrooms free') : __('Applications') }}</span></div>
    </div>
  </div>
</section>

@if($twin['features'])
  <section class="tw-block">
    <span class="tw-eyebrow">{{ __('What you get') }}</span>
    <h2>{{ __('Features & facilities') }}</h2>
    <ul class="tw-tiles">
      @foreach($twin['features'] as $f)
        <li class="tw-tile"><span class="tw-ico">@include('storefront.partials.twin-icon', ['k' => $twPage->featureKey($f)])</span>{{ $f }}</li>
      @endforeach
    </ul>
  </section>
@endif

@if($twin['rules'])
  <section class="tw-block">
    <span class="tw-eyebrow">{{ __('Good to know') }}</span>
    <h2>{{ __('House rules') }}</h2>
    <ol class="tw-rules">@foreach($twin['rules'] as $r)<li>{{ $r }}</li>@endforeach</ol>
  </section>
@endif
