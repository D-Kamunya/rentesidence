{{-- All-properties page: the same specifics as each property's own page, in short. --}}
@if($info)
  @php $twPage = app(\App\Services\PropertyPageService::class); @endphp
  <div class="tw-card tw-summary">
    <div class="tw-summary__text">
      <p>{{ $info['about'] ?: trans_choice(':name has :count home.|:name has :count homes.', $info['homes'], ['name' => $name, 'count' => $info['homes']]) }}</p>
      @if($info['features'] || $info['contact'])
        <div class="tw-chips">
          @foreach($info['features'] as $f)<span class="tw-chip">@include('storefront.partials.twin-icon', ['k' => $twPage->featureKey($f)]){{ $f }}</span>@endforeach
          @if($info['contact'])<a class="tw-chip tw-chip-btn" href="tel:{{ $info['contact']['tel'] }}">{{ $info['contact']['label'] }}: {{ $info['contact']['phone'] }}</a>@endif
        </div>
      @endif
    </div>
    <a class="tw-btn tw-btn--line" style="margin-top:0;align-self:center" href="{{ $info['url'] }}">{{ __('View property') }} →</a>
  </div>
@endif
