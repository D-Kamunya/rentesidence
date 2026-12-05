{{-- Dashboard prompt: shown while any live property's public page is thin; disappears once they're done. --}}
@php $pgThin = app(\App\Services\PropertyPageService::class)->thinPages((int) auth()->id()); @endphp
@if($pgThin->isNotEmpty())
  <div class="pgs-card" style="border:1px solid #E6E1D8;border-radius:14px;background:#fff;padding:20px 22px;margin-bottom:22px;box-shadow:0 10px 26px -20px rgba(20,23,28,.25)">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:12px">
      <div style="flex:1 1 280px">
        <h4 style="font-size:17px;font-weight:700;margin:0 0 4px">{{ trans_choice('{1} 1 property page needs a little more|[2,*] :count property pages need a little more', $pgThin->count(), ['count' => $pgThin->count()]) }}</h4>
        <p style="font-size:13.5px;color:#6B7280;margin:0">{{ __('This is what house hunters see when they scan your QR or open your link. A fuller page earns more applications.') }}</p>
      </div>
      <a class="pgs-card__btn" href="{{ route('owner.vacancy.share') }}" style="background:#185FA5;color:#fff;border-radius:9px;padding:9px 15px;font-size:13px;font-weight:700;white-space:nowrap">{{ __('See all pages') }}</a>
    </div>
    @foreach($pgThin->take(3) as $row)
      <div style="border-top:1px solid #F0ECE4;margin-top:14px;padding-top:12px">
        <a href="{{ route('storefront.property', $row['id']) }}" target="_blank" rel="noopener" style="font-weight:700;font-size:14.5px">{{ $row['name'] }} ↗</a>
        @include('owner.partials.page-strength', ['s' => $row, 'limit' => 2])
      </div>
    @endforeach
  </div>
@endif
