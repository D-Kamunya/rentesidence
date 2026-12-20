@extends('mail.layouts.cs')

@section('subject', __('Confirm your email address'))
@section('preheader', __('Your account is open. Confirm this is your email address.'))

@section('content')
    @include('mail.parts.heading', ['eyebrow' => __('Your account'), 'title' => __('Confirm your email address')])
    @include('mail.parts.text', ['html' => $content['message']])

    @include('mail.parts.button', ['url' => route('user.email.verified', $content['user']->verify_token), 'label' => __('Confirm my email')])

    @include('mail.parts.panel', ['rows' => [
        ['k' => __('Your OTP'), 'v' => $content['user']->otp, 'mono' => true],
    ]])

    @include('mail.parts.note', ['text' => __('If you didn\'t create this account, you can safely ignore this email.')])
@endsection
