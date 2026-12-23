{{-- All-properties page: the lower half of each property's card (the photo banner is the upper half).
     A facts strip first, so even a property whose owner wrote almost nothing has a full band; then the
     story + features. No button here: the one way into the property page sits AFTER the unit preview
     (storefront/show), so it never reads as "the homes are behind this" (user, 2026-12-23). PUBLIC-SAFE: facts come from the
     AVAILABLE units only (bedrooms, rent from) plus the total home count, never who lives where. --}}
@if($info)
  @php
      $twPage = app(\App\Services\PropertyPageService::class);
      $facts = array_values(array_filter([
          ['value' => $info['homes'], 'label' => trans_choice('Home|Homes', $info['homes'])],
          ($info['beds'] ?? null) ? ['value' => $info['beds'], 'label' => __('Open now')] : null,
          ($info['rentFrom'] ?? null) ? ['value' => 'KES ' . number_format($info['rentFrom']), 'label' => __('Rent from / month')] : null,
      ]));
      // Same idea as the property page's stats: top up with an honest stand-in so the strip never looks
      // half-empty (every unit listed here is vacant and open to applications).
      if (count($facts) < 3) {
          $facts[] = ['value' => '24/7', 'label' => __('Apply online')];
      }
  @endphp
  <div class="sf-propsum">
    <div class="sf-propsum__facts" style="--n:{{ count($facts) }}">
      @foreach($facts as $fact)
        <div class="sf-propsum__fact"><b>{{ $fact['value'] }}</b><span>{{ $fact['label'] }}</span></div>
      @endforeach
    </div>
    <div class="sf-propsum__body">
      <div class="sf-propsum__text">
        <p>{{ $info['about'] ?: trans_choice(':name has :count home.|:name has :count homes.', $info['homes'], ['name' => $name, 'count' => $info['homes']]) }}</p>
        @if($info['features'] || $info['contact'])
          <div class="tw-chips">
            @foreach($info['features'] as $f)<span class="tw-chip">@include('storefront.partials.twin-icon', ['k' => $twPage->featureKey($f)]){{ $f }}</span>@endforeach
            @if($info['contact'])<a class="tw-chip tw-chip-btn" href="tel:{{ $info['contact']['tel'] }}">{{ $info['contact']['label'] }}: {{ $info['contact']['phone'] }}</a>@endif
          </div>
        @endif
      </div>
    </div>
  </div>
@endif
