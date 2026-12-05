@extends('owner.layouts.app')

@php $pageTitle = __('Edit this property\'s page'); @endphp

@section('content')
<div class="main-content">
  <div class="page-content">
    <div class="container-fluid">
      <div class="page-title-box d-sm-flex align-items-center justify-content-between border-bottom mb-20">
        <h3 class="mb-sm-0">{{ $property->name }}</h3>
        <ol class="breadcrumb mb-0">
          <li class="breadcrumb-item"><a href="{{ route('owner.vacancy.share') }}">{{ __('Property pages & QR') }}</a></li>
          <li class="breadcrumb-item active" aria-current="page">{{ __('Edit page') }}</li>
        </ol>
      </div>

      <div class="page-content-wrapper bg-white p-3 p-md-4 radius-20 pgx">
        <style>
          .pgx form{max-width:760px}
          .pgx-back-btn{display:inline-block;border:1px solid #185FA5;color:#185FA5;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:700;margin-bottom:16px}
          .pgx-back-btn:hover{background:#EEF4FB;color:#134d86}
          .pgx h5{font-size:16px;margin:22px 0 4px}
          .pgx .pgx-help{color:#6B7280;font-size:13px;margin:0 0 10px}
          .pgx-features{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px}
          .pgx-opt{display:flex;gap:10px;align-items:center;border:1px solid #E6E1D8;border-radius:10px;padding:10px 12px;margin:0;font-size:14px;cursor:pointer}
          .pgx-opt small{display:block;color:#6B7280}
          .pgx-opt .pgx-warn{color:#8A5A0B;margin-top:4px}
          .pgx-opt input{width:16px;height:16px;flex:none}
          .pgx-save{background:#185FA5;color:#fff;border:0;border-radius:10px;padding:12px 22px;font-weight:700}
          .pgx-save:hover{background:#134d86;color:#fff}
        </style>

        @if($errors->any())
          <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif

        <a class="pgx-back-btn" href="{{ route('owner.vacancy.share') }}">← {{ __('Back to Property pages & QR') }}</a>
        <p class="pgx-help">{{ __('This is what anyone scanning your QR or opening your link sees.') }}
          <a href="{{ $url }}" target="_blank" rel="noopener">{{ __('Preview the page') }} →</a></p>

        <form method="POST" action="{{ route('owner.vacancy.page.update', $property->id) }}">
          @csrf
          <h5>{{ __('About the property') }}</h5>
          <textarea name="description" class="form-control" rows="4" maxlength="1500">{{ old('description', $property->description) }}</textarea>

          <h5>{{ __('Features & facilities') }}</h5>
          <p class="pgx-help">{{ __('Tick what this property has.') }}</p>
          <div class="pgx-features">
            @foreach($options as $key => $label)
              <label class="pgx-opt"><input type="checkbox" name="features[]" value="{{ $key }}" @checked(in_array($key, old('features', $selected)))> {{ $label }}</label>
            @endforeach
          </div>
          <input type="text" name="features_other" class="form-control mt-2" maxlength="300" value="{{ old('features_other', $property->features_other) }}" placeholder="{{ __('Other, separated by commas') }}">

          <h5>{{ __('House rules') }}</h5>
          <p class="pgx-help">{{ __('One rule per line. Leave empty to hide the section.') }}</p>
          <textarea name="house_rules" class="form-control" rows="5" maxlength="2000">{{ old('house_rules', $property->house_rules) }}</textarea>

          <h5>{{ __('Who can people contact?') }}</h5>
          <p class="pgx-help">{{ __('Applications always come to your account whatever you choose here.') }}</p>
          @php $choice = old('public_contact', $property->public_contact ?: 'owner'); @endphp
          <div class="d-grid gap-2">
            <label class="pgx-opt"><input type="radio" name="public_contact" value="owner" @checked($choice === 'owner')>
              <span>{{ __('Show my phone') }}<small>{{ $ownerPhone ?: __('You have no phone number on your profile, so nothing will show.') }}</small>
              @if($ownerPhone && ! $ownerWhatsapp)<small class="pgx-warn">{{ __('This doesn\'t look like a valid mobile number, so the WhatsApp button is hidden. Use 07XXXXXXXX, 01XXXXXXXX or +country code.') }} <a href="{{ route('profile') }}">{{ __('Fix it on your profile') }}</a></small>@endif</span></label>
            <label class="pgx-opt"><input type="radio" name="public_contact" value="caretaker" @checked($choice === 'caretaker')>
              <span>{{ __('Show the caretaker\'s phone') }}<small>{{ $caretaker ? trim($caretaker->first_name . ' ' . $caretaker->last_name) . ' · ' . $caretaker->contact_number : __('No caretaker with a phone number is assigned to this property, so nothing will show.') }}</small>
              @if($caretaker && ! $caretakerWhatsapp)<small class="pgx-warn">{{ __('The caretaker\'s number doesn\'t look like a valid mobile number, so the WhatsApp button is hidden.') }}</small>@endif</span></label>
            <label class="pgx-opt"><input type="radio" name="public_contact" value="none" @checked($choice === 'none')>
              <span>{{ __('Hide contacts') }}<small>{{ __('People use the page and the application form only.') }}</small></span></label>
          </div>

          <div class="mt-4"><button type="submit" class="pgx-save">{{ __('Save page') }}</button></div>
        </form>
      </div>
    </div>
  </div>
</div>
@endsection
