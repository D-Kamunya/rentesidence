{{-- Who to talk to and the residents' door. Words always rest on an inner panel. --}}
<div class="tw-people">
  @if($contact)
    <section class="tw-person tw-person--contact">
      <div>
        <span class="tw-eyebrow">{{ __('Talk to a person') }}</span>
        <h2>{{ __('Questions before you apply?') }}</h2>
      </div>
      <div class="tw-panel tw-panel--glass">
        <div class="tw-who">
          <span class="tw-avatar">{{ mb_strtoupper(mb_substr($contact['name'] ?: $contact['label'], 0, 1)) }}</span>
          <div><b>{{ $contact['name'] ?: $contact['label'] }}</b><span class="tw-role">{{ $contact['label'] }}</span></div>
        </div>
        <div class="tw-phone"><span>{{ __('Phone') }}</span><b>{{ $contact['phone'] }}</b></div>
      </div>
      <div class="tw-actions">
        <a class="tw-btn tw-btn--amber" href="tel:{{ $contact['tel'] }}">@include('storefront.partials.twin-icon', ['k' => 'call']){{ __('Call') }}</a>
        @if($contact['whatsapp'])<a class="tw-btn tw-btn--wa" href="{{ $contact['whatsapp'] }}" target="_blank" rel="noopener">@include('storefront.partials.twin-icon', ['k' => 'chat']){{ __('WhatsApp') }}</a>@endif
      </div>
    </section>
  @endif
  <section class="tw-person tw-person--resident">
    <div>
      <span class="tw-eyebrow">{{ __('Residents') }}</span>
      <h2>{{ __('Live here?') }}</h2>
    </div>
    <ul class="tw-can">
      @foreach(['pay' => __('Pay your rent and keep the receipts'), 'tools' => __('Report an issue and follow it up'), 'doc' => __('See your invoices and notices')] as $ico => $text)
        <li class="tw-panel"><span class="tw-ico">@include('storefront.partials.twin-icon', ['k' => $ico])</span><span>{{ $text }}</span></li>
      @endforeach
    </ul>
    <div class="tw-actions"><a class="tw-btn tw-btn--blue" href="{{ route('login') }}">{{ __('Residents sign in') }}</a></div>
  </section>
</div>

@include('storefront.partials.twin-brand', ['footnote' => $footnote])
