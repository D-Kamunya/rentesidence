{{-- Who to talk to, the residents' door and the not-an-agency footnote. --}}
<div class="tw-people">
  @if($contact)
    <section class="tw-person tw-person--contact">
      <div>
        <span class="tw-eyebrow">{{ __('Talk to a person') }}</span>
        <h2>{{ __('Questions before you apply?') }}</h2>
      </div>
      <div class="tw-who">
        <span class="tw-avatar">{{ mb_strtoupper(mb_substr($contact['name'] ?: $contact['label'], 0, 1)) }}</span>
        <div><b>{{ $contact['name'] ?: $contact['label'] }}</b><span>{{ $contact['label'] }} · {{ $contact['phone'] }}</span></div>
      </div>
      <div class="tw-actions">
        <a class="tw-btn tw-btn--amber" href="tel:{{ $contact['tel'] }}">{{ __('Call') }}</a>
        <a class="tw-btn tw-btn--wa" href="{{ $contact['whatsapp'] }}" target="_blank" rel="noopener">{{ __('WhatsApp') }}</a>
      </div>
    </section>
  @endif
  <section class="tw-person tw-person--resident">
    <div>
      <span class="tw-eyebrow">{{ __('Residents') }}</span>
      <h2>{{ __('Live here?') }}</h2>
    </div>
    <ul class="tw-can">
      <li>@include('storefront.partials.twin-icon', ['k' => 'other']){{ __('Pay your rent and keep the receipts') }}</li>
      <li>@include('storefront.partials.twin-icon', ['k' => 'other']){{ __('Report an issue and follow it up') }}</li>
      <li>@include('storefront.partials.twin-icon', ['k' => 'other']){{ __('See your invoices and notices') }}</li>
    </ul>
    <div class="tw-actions"><a class="tw-btn tw-btn--blue" href="{{ route('login') }}">{{ __('Residents sign in') }}</a></div>
  </section>
</div>

<p class="tw-own"><img src="{{ asset('assets/images/cs-icon.png') }}" alt="" onerror="this.style.display='none'"><span>{{ $footnote }}</span></p>
