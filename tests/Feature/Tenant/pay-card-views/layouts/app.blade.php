{{-- Mirrors the real layouts/app.blade.php title line: pages must PUSH 'title' (a section is never shown). --}}
<title>@stack('title') App</title>
@yield('content')
@stack('script')
