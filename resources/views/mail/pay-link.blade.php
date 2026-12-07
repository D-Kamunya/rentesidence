@extends('mail.layouts.cs')

@section('subject', __('Your rent payment link · :property', ['property' => $propertyName]))

@section('content')
    @include('mail.parts.heading', ['eyebrow' => __('Rent payment'), 'title' => __('Your payment link')])
    {{-- mail.parts.text prints raw HTML, so the property name is escaped here. --}}
    @include('mail.parts.text', ['html' => __('You asked for your rent payment link at :property. Open it to see what is due, choose the month and pay by M-Pesa.', ['property' => '<b>' . e($propertyName) . '</b>'])])
    @include('mail.parts.button', ['url' => $payUrl, 'label' => __('Open my payment page'), 'color' => '#0F6E56'])
    @include('mail.parts.text', ['html' => e(__("Didn't ask for this? You can ignore this email. Keep this link to yourself: it opens your payment page."))])
@endsection
