<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Vacancies poster') }} · {{ $title }}</title>
    {{-- Same card language as the pay cards (onboarding-card / scan-pay-card): dark-blue top band,
         a pale QR zone with the framed, CS-marked code (common/partials/branded-qr), public steps,
         the brand block. EVERYTHING printed is for the person scanning; owner advice lives in
         .owner-note / .thin / .toolbar, which never print. --}}
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#EDEBE6;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            color:#1B1E22;-webkit-print-color-adjust:exact;print-color-adjust:exact;}
        .toolbar{display:flex;gap:10px;justify-content:center;padding:18px;}
        .toolbar button,.toolbar a{border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;}
        .toolbar .print{background:#185FA5;color:#fff;}
        .toolbar .back{background:#fff;color:#374151;border:1px solid #d9d5cd;}
        .owner-note{text-align:center;max-width:560px;margin:0 auto 12px;font-size:13px;color:#6b7280;line-height:1.5;padding:0 18px;}
        .thin{max-width:560px;margin:0 auto 18px;background:#FFF8EC;border:1px solid #F3E2C0;border-radius:14px;padding:16px 20px;text-align:left}
        .thin h3{margin:0 0 4px;font-size:16px;color:#5C4712}
        .thin p{margin:0;font-size:13.5px;color:#6b5a2e}
        .thin a{color:#185FA5}
        .sheet{max-width:560px;margin:0 auto 40px;background:#fff;border-radius:20px;overflow:hidden;
            box-shadow:0 20px 60px rgba(20,23,28,.14);}
        .card__top{background:linear-gradient(135deg,#0F2A4A,#185FA5);color:#fff;padding:34px 32px 26px;text-align:center;}
        .card__tagline{font-size:11.5px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#AFD0F0;margin:0 0 10px;}
        .card__h1{font-size:30px;font-weight:800;margin:0;line-height:1.15;letter-spacing:-.01em;}
        .qr-zone{background:#F1F5FA;padding:30px 24px 22px;text-align:center;border-bottom:1px solid #E1E6ED;}
        .card__scan{font-size:16px;font-weight:700;color:#185FA5;margin:14px auto 2px;max-width:420px;line-height:1.35;}
        .card__url{font-size:12px;color:#7C828C;font-family:ui-monospace,Menlo,Consolas,monospace;margin:0;word-break:break-all;}
        .card__body{padding:28px 32px 32px;text-align:center;}
        .steps{text-align:left;display:flex;flex-direction:column;gap:12px;max-width:360px;margin:0 auto;}
        .step{display:flex;gap:12px;align-items:flex-start;font-size:14px;color:#4A4F57;line-height:1.5;}
        .step .n{flex:none;width:24px;height:24px;border-radius:50%;background:#E8F0F9;color:#185FA5;font-size:12.5px;font-weight:800;display:grid;place-items:center;}
        .step b{color:#1B1E22;}
        .brand{margin-top:22px;padding-top:16px;border-top:1px solid #eee;text-align:center;}
        .brand__row{display:inline-flex;align-items:center;gap:9px;}
        .brand__icon{width:30px;height:30px;border-radius:8px;}
        .brand__word{font-size:22px;font-weight:800;letter-spacing:-.01em;color:#14233A;}
        .brand__word span{color:#185FA5;}
        .brand__tag{font-size:10.5px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:#185FA5;margin:6px 0 0;}
        .brand__tag::after{content:"";display:block;width:34px;height:2px;border-radius:2px;background:#E8A33D;margin:7px auto 0;}
        @page{size:A4;margin:10mm;}
        @media print{ body{background:#fff;} .toolbar,.owner-note,.thin{display:none !important;}
            .sheet{box-shadow:none;margin:0 auto;border-radius:0;max-width:100%;}
            .card__top{padding:7mm 8mm 6mm;} .card__h1{font-size:24pt;}
            .qr-zone{padding:7mm 6mm 5mm;}
            .card__scan{font-size:16pt;} .card__url{font-size:9pt;}
            .card__body{padding:6mm 10mm 5mm;} .steps{max-width:130mm;gap:3mm;} .step{font-size:12.5pt;}
            .brand{margin-top:4mm;padding-top:3mm;} .brand__icon{width:9mm;height:9mm;} .brand__word{font-size:19pt;} .brand__tag{font-size:8.5pt;}
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" class="print" onclick="window.print()">{{ __('Print') }}</button>
        <a href="{{ route('owner.vacancy.share') }}" class="back">{{ __('Back') }}</a>
    </div>

    {{-- For the owner only: never printed. --}}
    <p class="owner-note">
        {{ __('Put this where people looking for a home will see it: at the gate, on a notice board, in a shop window. The code never changes, the page behind it does, so post it once and it stays up to date.') }}
    </p>

    @if(!empty($thin) || !empty($thinCount))
    <div class="thin" role="status">
        @if(!empty($thin))
            <h3>{{ __('Before you print: your page is :percent% complete', ['percent' => $thin['percent']]) }}</h3>
            <p>{{ __('You can print now, the code never changes. But this is what people will see when they scan it.') }}</p>
            @include('owner.partials.page-strength', ['s' => $thin])
        @else
            <h3>{{ trans_choice('{1} Before you print: 1 property page is still thin|[2,*] Before you print: :count property pages are still thin', $thinCount, ['count' => $thinCount]) }}</h3>
            <p>{{ __('You can print now, the code never changes.') }} <a href="{{ route('owner.vacancy.share') }}">{{ __('See what each page needs') }}</a></p>
        @endif
    </div>
    @endif

    <div class="sheet">
        <div class="card__top">
            <p class="card__tagline">{{ __('Homes to let') }}</p>
            <h1 class="card__h1">{{ $title }}</h1>
        </div>
        <div class="qr-zone">
            @include('common.partials.branded-qr', ['svg' => $qrSvg, 'ring' => '#185FA5'])
            <p class="card__scan">{{ $subtitle }}</p>
            <p class="card__url">{{ $url }}</p>
        </div>
        <div class="card__body">
            <div class="steps">
                <div class="step"><span class="n">1</span><span>{{ __('Open your phone camera and point it at the code.') }}</span></div>
                <div class="step"><span class="n">2</span><span>{{ __('Tap the link that appears.') }}</span></div>
                <div class="step"><span class="n">3</span><span><b>{{ __('Browse the available homes and apply online') }}</b>, {{ __('no app to install.') }}</span></div>
            </div>

            <div class="brand">
                <div class="brand__row">
                    <img src="{{ asset('assets/images/cs-icon.png') }}" alt="" class="brand__icon">
                    <span class="brand__word">centre<span>sidence</span></span>
                </div>
                <p class="brand__tag">{{ __('Real Estate. Simplified. Connected.') }}</p>
            </div>
        </div>
    </div>
</body>
</html>
