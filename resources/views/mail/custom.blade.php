@extends('mail.layouts.cs')

@section('subject', $content['subject'] ?? (getOption('app_name') ?: 'Centresidence'))

@section('content')
    @include('mail.parts.text', ['html' => $content['message']])

    @if (!empty($content['sender']['name']))
        @php
            $csApp = getOption('app_name') ?: 'Centresidence';
            $csAbuse = getOption('app_email') ?: config('mail.from.address');
            $csRef = $content['sender']['ref'] ?? '';
        @endphp
        {{-- Authorship footer — owner-written mail must never read as the platform's own words. --}}
        <div style="font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; font-size:12.5px; line-height:1.6; color:#6B7A90; border-top:1px solid #E5EAF1; padding-top:14px; margin:8px 0 0;">
            {{ __('This message was written and sent by :name using :app. :app did not write it.', ['name' => $content['sender']['name'], 'app' => $csApp]) }}
            @if (!empty($content['sender']['email']))
                {{ __('Replying to this email goes directly to :name.', ['name' => $content['sender']['name']]) }}
            @endif
            <br>
            {{ __('Is this message abusive or suspicious?') }}
            <a href="mailto:{{ $csAbuse }}?subject={{ rawurlencode('Report message ' . $csRef) }}" style="color:#185FA5;">{{ __('Report it to :app', ['app' => $csApp]) }}</a>.
        </div>
    @endif
@endsection
