@extends('saas.frontend.layouts.app')
@section('content')
@php
  // Wording depends on the OWNER's channels only (never on whether a number matched).
  $viaSms = !empty($channels['sms']);
  $viaEmail = !empty($channels['email']);
  $canSend = $viaSms || $viaEmail;
  $where = $viaSms && $viaEmail ? __('by SMS and email') : ($viaSms ? __('by SMS') : __('by email'));
  $check = $viaSms && $viaEmail ? __('Check your SMS or email.') : ($viaSms ? __('Check your SMS.') : __('Check your email.'));
  $newHereUrl = \Illuminate\Support\Facades\Route::has('rent-app') ? route('rent-app') : route('login');
@endphp

{{-- The inside property pay card (/r/{code}). One QR, two doors. Property name first; Centresidence
     is the payment channel ("Pay rent via Centresidence"), never "managed by". --}}

<style>
  .pc-page{background:#FAF9F6;}
  .pc-wrap{max-width:520px;margin:0 auto;padding:150px 20px 90px;}
  .pc-hero{text-align:center;margin:0 0 22px;}
  .pc-hero__icon{display:block;width:58px;height:58px;border-radius:16px;margin:0 auto 14px;box-shadow:0 8px 20px rgba(15,42,74,.18);}
  .pc-hero__eyebrow{font-size:12px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#185FA5;margin:0 0 8px;}
  .pc-hero h1{font-size:28px;font-weight:800;color:#1B1E22;margin:0;line-height:1.15;letter-spacing:-.01em;}
  .pc-card{background:#FFFFFF;border:1px solid #E6E1D8;border-radius:18px;padding:26px 24px;margin:0 0 16px;
    box-shadow:0 1px 2px rgba(20,23,28,.04),0 10px 30px rgba(20,23,28,.05);}
  .pc-card h2{font-size:19px;font-weight:750;color:#1B1E22;margin:0 0 6px;}
  .pc-card p{font-size:14.5px;line-height:1.6;color:#6B7280;margin:0 0 16px;}
  .pc-field{display:block;width:100%;font-size:17px;padding:13px 14px;border:1.5px solid #D9D5CD;border-radius:12px;margin:0 0 12px;}
  .pc-field:focus{outline:none;border-color:#185FA5;box-shadow:0 0 0 3px rgba(24,95,165,.12);}
  .pc-btn{display:block;width:100%;text-align:center;border:none;border-radius:12px;padding:14px 18px;font-size:15.5px;font-weight:700;
    cursor:pointer;text-decoration:none;}
  .pc-btn--pay{background:#3ab54a;color:#fff;}
  .pc-btn--pay:hover{background:#2e8f3b;color:#fff;}
  .pc-btn--ghost{background:#fff;color:#185FA5;border:1.5px solid #D9D5CD;}
  .pc-btn--ghost:hover{border-color:#185FA5;color:#0F4A84;}
  .pc-sent{background:#E1F5EE;border:1px solid #B5E3D0;color:#0F5B47;border-radius:12px;padding:12px 14px;font-size:14px;line-height:1.55;margin:0 0 16px;}
  .pc-wait{background:#FFF8EB;border:1px solid #F3D9A4;color:#7A4B07;border-radius:12px;padding:12px 14px;font-size:14px;line-height:1.55;margin:0 0 16px;}
  .pc-limits{font-size:12.5px;color:#9aa2ad;margin:10px 0 0;text-align:center;}
  .pc-btn--pay[disabled]{background:#7FBF8A;cursor:progress;}
  .pc-spin{display:inline-block;width:16px;height:16px;margin-right:8px;vertical-align:-3px;border-radius:50%;
    border:2px solid rgba(255,255,255,.45);border-top-color:#fff;animation:pc-spin .8s linear infinite;}
  @keyframes pc-spin{to{transform:rotate(360deg)}}
  .pc-field[readonly]{background:#F6F5F2;color:#6B7280;}
  .pc-err{color:#B42318;font-size:13px;margin:-6px 0 10px;}
  .pc-foot{text-align:center;font-size:12.5px;color:#9aa2ad;margin:22px 0 0;}
  .pc-signin{text-align:center;font-size:13.5px;color:#6B7280;margin:12px 0 0;}
</style>

<div class="pc-page">
<div class="pc-wrap">
  <div class="pc-hero">
    <img src="{{ asset('assets/images/cs-icon.png') }}" alt="" class="pc-hero__icon">
    <p class="pc-hero__eyebrow">{{ __('Pay rent via Centresidence') }}</p>
    <h1>{{ $property->name }}</h1>
  </div>

  <div class="pc-card">
    <h2>{{ __('Pay rent') }}</h2>

    @if ($sent)
      <div class="pc-sent" role="status">
        {{ __('Done. If this number is registered here, your payment link is on its way.') }} {{ $check }}
        {{ __('Nothing after a few minutes? Check the number, or ask your landlord.') }}
      </div>
    @elseif ($wait)
      <div class="pc-wait" role="status">
        {{ __('You asked for a link a moment ago, so we didn’t send another.') }} {{ $check }}
        {{ trans_choice('{1} You can ask again in 1 minute.|[2,*] You can ask again in :n minutes.', $wait, ['n' => $wait]) }}
      </div>
    @elseif ($daily)
      <div class="pc-wait" role="status">
        {{ __('You’ve asked for a link 3 times today, which is the daily limit.') }} {{ $check }}
        {{ __('Still nothing? Use the link in your rent SMS or email, sign in, or ask your landlord.') }}
      </div>
    @endif

    @if ($canSend)
      <p>{{ __('Enter the phone number your landlord has for you. We’ll send your personal payment link :where. Open it to see what’s due and pay by M-Pesa.', ['where' => $where]) }}</p>
      <form method="POST" action="{{ route('pay-card.link', $code) }}" id="pcSendForm">
        @csrf
        <input class="pc-field" type="tel" name="phone" inputmode="tel" autocomplete="tel" placeholder="07XX XXX XXX" required maxlength="20" aria-label="{{ __('Your phone number') }}">
        @error('phone')<p class="pc-err">{{ $message }}</p>@enderror
        <button type="submit" class="pc-btn pc-btn--pay" data-sending="{{ __('Sending your link…') }}">{{ __('Send my payment link') }}</button>
      </form>
      <p class="pc-limits">{{ __('One link every 10 minutes, up to 3 a day.') }}</p>
    @else
      <p>{{ __('Use the payment link in your rent SMS or email, or sign in to your tenant account to pay.') }}</p>
      <a class="pc-btn pc-btn--pay" href="{{ route('login') }}">{{ __('Sign in to pay') }}</a>
    @endif
    <p class="pc-signin">{{ __('Have an account?') }} <a href="{{ route('login') }}">{{ __('Sign in') }}</a></p>
  </div>

  <div class="pc-card">
    <h2>{{ __('New here?') }}</h2>
    <p>{{ __('Just moved in? Set up your tenant account to see your invoices and receipts in one place.') }}</p>
    <a class="pc-btn pc-btn--ghost" href="{{ $newHereUrl }}">{{ __('Set up your account') }}</a>
  </div>

  <p class="pc-foot">{{ __('Powered by Centresidence') }}</p>
</div>
</div>
{{-- Sending state: one tap only. The button shows a spinner and locks, the number locks (readonly,
     not disabled, so it is still submitted). Plain JS: this layout loads jQuery last. Coming back via
     the Back button (page restored from cache) unlocks it again. --}}
<script>
(function () {
  var form = document.getElementById('pcSendForm');
  if (!form) return;
  var btn = form.querySelector('button[type=submit]');
  var input = form.querySelector('input[name=phone]');
  var idle = btn.innerHTML;
  form.addEventListener('submit', function (e) {
    if (form.dataset.sending === '1') { e.preventDefault(); return; }
    form.dataset.sending = '1';
    input.readOnly = true;
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    btn.innerHTML = '<span class="pc-spin" aria-hidden="true"></span>' + btn.getAttribute('data-sending');
  });
  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) return;
    form.dataset.sending = '';
    input.readOnly = false;
    btn.disabled = false;
    btn.removeAttribute('aria-busy');
    btn.innerHTML = idle;
  });
})();
</script>
@endsection
