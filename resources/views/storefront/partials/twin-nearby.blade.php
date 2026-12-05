{{-- Nearby places (the owner's Information entries). Their photo if added; otherwise a branded
     cover with an icon matched to the kind of place. --}}
@if($nearby->isNotEmpty())
  @php $twPage = app(\App\Services\PropertyPageService::class); @endphp
  <section class="tw-block">
    <span class="tw-eyebrow">{{ __('The neighbourhood') }}</span>
    <h2>{{ __('Nearby') }}</h2>
    <div class="tw-near">
      @foreach($nearby as $n)
        <article class="tw-card tw-place">
          <div class="tw-place__media">
            @include('storefront.partials.twin-icon', ['k' => $twPage->nearbyKind((string) $n->name)])
            @if($n->fileAttach)<img src="{{ $n->fileAttach->FileUrl }}" alt="{{ $n->name }}" loading="lazy" onerror="this.remove()">@endif
            @if($n->distance)<span class="tw-place__dist">{{ $n->distance }}</span>@endif
          </div>
          <div class="tw-place__body">
            <b>{{ $n->name }}</b>
            @if($n->additional_information)<p>{{ $n->additional_information }}</p>@endif
            @if($n->contact_number)<a class="tw-btn tw-btn--line" href="tel:{{ preg_replace('/[^0-9+]/', '', $n->contact_number) }}">{{ $n->contact_number }}</a>@endif
          </div>
        </article>
      @endforeach
    </div>
  </section>
@endif
