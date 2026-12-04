<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="title" content="{{ getOption('app_name') }}">
    <meta name="description" content="{{ getOption('meta_description') }}">
    <meta name="keywords" content="{{ getOption('meta_keyword') }}">
    <meta name="author" content="{{ getOption('meta_author') }}">

    <meta property="og:type" content="Property">
    <meta property="og:title" content="{{ getOption('app_name') }}">
    <meta property="og:description" content="{{ getOption('meta_description') }}">
    <meta property="og:image" content="{{ getSettingImage('app_logo') }}">

    <meta name="twitter:card" content="{{ getOption('app_name') }}">
    <meta name="twitter:title" content="{{ getOption('app_name') }}">
    <meta name="twitter:description" content="{{ getOption('meta_description') }}">
    <meta name="twitter:image" content="{{ getSettingImage('app_logo') }}">

    <meta name="msapplication-TileImage" content="{{ getSettingImage('app_logo') }}">

    <meta name="msapplication-TileColor" content="#F8F8F8">
    <meta name="theme-color" content="#185FA5">
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>{{ getOption('app_name') . ' - ' . @$pageTitle }}</title>

    @include('common.layouts.style')
    @stack('style')
    @include('common.layouts.pwa-meta')
    <script src="https://js.pusher.com/8.2.0/pusher.min.js"></script>
    <script>
        window.Laravel = {!! json_encode([
            'pusher_key' => config('app.pusher_key'),
            'pusher_cluster' => config('app.pusher_cluster'),
        ]) !!};
    </script>
</head>

<body class="{{ selectedLanguage()->rtl == 1 ? 'direction-rtl' : 'direction-ltr' }}">

    @include('common.layouts.preloader')

    <div id="layout-wrapper">
        @include('owner.layouts.header')
        @include('owner.layouts.sidebar')
        @yield('content')
    @if(session('demo_mode')) @include('common.partials.demo-banner') @endif
    {{-- Real-owner chrome: the demo is a fabricated, read-only account, so "what's new" modals (whose
         seen-state can't even persist under the write guard) would just pop up over the guided tour. --}}
    @unless(session('demo_mode')) @include('partials.feature-announcement') @endunless
    </div>
    @include('owner.layouts.modal')
    @include('common.layouts.script')
    @if (auth()->check() && (int) auth()->user()->role === (int) USER_ROLE_OWNER
        && app(\App\Services\OwnerStandingService::class)->isPaused((int) auth()->id()))
        @include('owner.partials.paused-lock')
    @endif
    {{-- CS toast styling now lives in common.partials.toast-style (loaded via common.layouts.style
         for every account type), so owner no longer needs its own inline copy. --}}
    @stack('script')

    <!-- App Custom js -->
    <script src="{{ asset('assets/js/custom.js') }}?v={{ @filemtime(public_path('assets/js/custom.js')) }}"></script>
    <input type="hidden" id="topSearchRoute" value="{{ route('owner.top.search') }}">
</body>

</html>
