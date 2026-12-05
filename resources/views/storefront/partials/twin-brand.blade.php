{{-- Our one place to introduce ourselves on an owner's page. Positioning: a real-estate FINTECH (never an
     agency, never "managed by"); the ownership line stays on the card. --}}
@php $twApp = getOption('app_name') ?: 'Centresidence'; @endphp
<section class="tw-brand" style="background-image:url('{{ asset('assets/images/storefront-cover.jpg') }}')">
  <div class="tw-brand__inner">
    <span class="tw-eyebrow">{{ __('The real-estate fintech behind this page') }}</span>
    <div class="tw-brand__title">
      <img src="{{ asset('assets/images/cs-icon.png') }}" alt="" onerror="this.style.display='none'">
      <h2>{{ __('Powered by :app', ['app' => $twApp]) }}</h2>
    </div>
    {{-- Our identity, the loudest line on the card. --}}
    <p class="tw-brand__tagline">{{ __('Real Estate. Simplified.') }} <span>{{ __('Connected.') }}</span></p>
    <p class="tw-brand__lead">{{ __('Property, running on financial rails.') }}</p>
    <p>{{ __('Rent that moves by M-Pesa and is recorded to the shilling. Payment history that builds trust. Financing for upgrades that help a property earn more and be worth more.') }}</p>
    <ul class="tw-brand__pillars">
      <li>@include('storefront.partials.twin-icon', ['k' => 'pay']){{ __('Payments & receipts') }}</li>
      <li>@include('storefront.partials.twin-icon', ['k' => 'guard']){{ __('Trusted rental records') }}</li>
      <li>@include('storefront.partials.twin-icon', ['k' => 'backup_power']){{ __('Property upgrade financing') }}</li>
      <li>@include('storefront.partials.twin-icon', ['k' => 'growth']){{ __('Earn more. Worth more.') }}</li>
    </ul>
    <div class="tw-actions">
      <a class="tw-btn tw-btn--amber" href="{{ url('/') }}">{{ __('Own property? See how it works') }}</a>
      <a class="tw-btn tw-btn--ghost" href="{{ route('house.hunt') }}">{{ __('Find a home') }}</a>
    </div>
    <div class="tw-brand__note">{{ $footnote }}</div>
  </div>
</section>
