<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Demo link no longer active') }} · {{ getOption('app_name', 'Centresidence') }}</title>
    <style>
        :root { --brand:#185FA5; --brand-dark:#0C447C; --ink:#1f2937; --muted:#6b7280; --bg:#f3f5f9; --card:#ffffff; --line:#e5e7eb; }
        @media (prefers-color-scheme: dark) { :root { --ink:#e5e7eb; --muted:#9ca3af; --bg:#0f172a; --card:#1e293b; --line:#334155; } }
        * { box-sizing:border-box; }
        body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px;
               font-family:'Poppins',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif; background:var(--bg); color:var(--ink); }
        .card { background:var(--card); border:1px solid var(--line); border-radius:20px; max-width:460px; width:100%;
                padding:44px 36px; text-align:center; box-shadow:0 12px 40px rgba(0,0,0,.08); }
        .icon { width:76px; height:76px; margin:0 auto 22px; border-radius:50%; display:flex; align-items:center; justify-content:center;
                background:rgba(24,95,165,.10); color:var(--brand); }
        h1 { font-size:24px; margin:0 0 10px; font-weight:700; }
        p { color:var(--muted); font-size:15px; line-height:1.6; margin:0 0 24px; }
        .btn { display:inline-flex; padding:11px 24px; border-radius:10px; font-size:14px; font-weight:600;
               text-decoration:none; background:var(--brand); color:#fff; transition:background .15s; }
        .btn:hover { background:var(--brand-dark); color:#fff; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none">
                <path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1M4 4l16 16" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </div>
        <h1>{{ __('This demo link is no longer active') }}</h1>
        <p>{{ __('The link may have expired or been withdrawn. Get in touch and we will gladly set up a fresh demo for you.') }}</p>
        <a class="btn" href="{{ route('frontend', ['intent' => 'trial']) }}#contact-us">{{ __('Contact us') }}</a>
    </div>
</body>
</html>
