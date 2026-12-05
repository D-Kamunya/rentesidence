{{-- Digital twin: what's around, the residents' door and the not-an-agency footer. --}}
<style>
  .tw-near{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px}
  .tw-near__item{border:1px solid var(--line);border-radius:12px;padding:12px 14px;background:var(--paper)}
  .tw-near__item b{display:block;font-size:14.5px;color:var(--stone-900)}
  .tw-near__item span{display:block;font-size:13px;color:var(--stone-500);margin-top:2px}
  .tw-near__item a{display:inline-block;margin-top:6px;font-size:13px;font-weight:650;color:var(--cs-blue)}
  .tw-residents{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px}
  .tw-residents p{white-space:normal}
  .tw-btn{display:inline-block;background:var(--cs-blue);color:#fff !important;border-radius:11px;padding:11px 18px;font-weight:650;font-size:14px}
  .tw-btn:hover{background:var(--cs-blue-2)}
  .tw-btn--wa{background:#128C5E;margin-left:8px}
  .tw-btn--wa:hover{background:#0f7a52}
  .tw-own{text-align:center;color:var(--stone-500);font-size:13px;line-height:1.6;margin:30px auto 44px;max-width:620px}
</style>

@if($twin['nearby']->isNotEmpty())
  <section class="tw-sec">
    <h2>{{ __('Nearby') }}</h2>
    <div class="tw-near">
      @foreach($twin['nearby'] as $n)
        <div class="tw-near__item">
          <b>{{ $n->name }}</b>
          @if($n->distance)<span>{{ $n->distance }}</span>@endif
          @if($n->additional_information)<span>{{ $n->additional_information }}</span>@endif
          @if($n->contact_number)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $n->contact_number) }}">{{ $n->contact_number }}</a>@endif
        </div>
      @endforeach
    </div>
  </section>
@endif

@if($twin['contact'])
  @php $c = $twin['contact']; @endphp
  <section class="tw-sec">
    <div class="tw-residents">
      <div>
        <h2>{{ __('Questions about this property?') }}</h2>
        <p>{{ $c['label'] }}@if($c['name']): {{ $c['name'] }}@endif · {{ $c['phone'] }}</p>
      </div>
      <div>
        <a class="tw-btn" href="tel:{{ $c['tel'] }}">{{ __('Call') }}</a>
        <a class="tw-btn tw-btn--wa" href="{{ $c['whatsapp'] }}" target="_blank" rel="noopener">{{ __('WhatsApp') }}</a>
      </div>
    </div>
  </section>
@endif

<section class="tw-sec">
  <div class="tw-residents">
    <div>
      <h2>{{ __('Live here?') }}</h2>
      <p>{{ __('Sign in to pay rent or report an issue.') }}</p>
    </div>
    <a class="tw-btn" href="{{ route('login') }}">{{ __('Residents sign in') }}</a>
  </div>
</section>

<p class="tw-own">{{ __('This page belongs to :property. :app provides the software; the owner runs the property.', ['property' => $propertyName, 'app' => getOption('app_name') ?: 'Centresidence']) }}</p>
