<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Pay card') }} · {{ $property->name }}</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#EDEBE6;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            color:#1B1E22;-webkit-print-color-adjust:exact;print-color-adjust:exact;}
        .toolbar{display:flex;gap:10px;justify-content:center;padding:18px;}
        .toolbar button,.toolbar a{border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;}
        .toolbar .print{background:#185FA5;color:#fff;}
        .toolbar .back{background:#fff;color:#374151;border:1px solid #d9d5cd;}
        .sheet{max-width:520px;margin:0 auto 40px;background:#fff;border-radius:20px;overflow:hidden;
            box-shadow:0 20px 60px rgba(20,23,28,.14);}
        .card__top{background:linear-gradient(135deg,#0F2A4A,#185FA5);color:#fff;padding:34px 32px 26px;text-align:center;}
        .card__prop{font-size:13px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#BBD4EE;margin:0 0 6px;}
        .card__tagline{font-size:11.5px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#AFD0F0;margin:0 0 10px;}
        .card__h1{font-size:25px;font-weight:800;margin:0;line-height:1.15;letter-spacing:-.01em;}
        .card__body{padding:28px 32px 32px;text-align:center;}
        .qr-zone{background:#F1F5FA;padding:30px 24px 22px;text-align:center;border-bottom:1px solid #E1E6ED;}
        .qr-frame{display:inline-block;padding:30px;background:#fff;border:3px solid #185FA5;border-radius:22px;
            box-shadow:0 6px 18px rgba(20,23,28,.08);}
        .qr{position:relative;width:220px;height:220px;margin:0;display:flex;align-items:center;justify-content:center;}
        /* The CS mark over the centre: ~20% of the code's width on a white tile. Error correction H
           (30% of the code may be lost) keeps it readable; verified by decoding the rendered card. */
        .qr__mark{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:22%;height:22%;
            background:#fff;border-radius:18%;padding:2.2%;box-sizing:border-box;display:flex;}
        .qr__mark img{width:100%;height:100%;border-radius:20%;display:block;}
        .qr svg{width:100%;height:100%;}
        .card__scan{font-size:15px;font-weight:700;margin-top:14px !important;color:#185FA5;margin:8px 0 2px;}
        .card__url{font-size:12px;color:#7C828C;font-family:ui-monospace,Menlo,Consolas,monospace;margin:0;word-break:break-all;}
        .steps{text-align:left;display:flex;flex-direction:column;gap:12px;max-width:340px;margin:0 auto;}
        .step{display:flex;gap:12px;align-items:flex-start;font-size:14px;color:#4A4F57;line-height:1.5;}
        .step .n{flex:none;width:24px;height:24px;border-radius:50%;background:#E8F0F9;color:#185FA5;font-size:12.5px;font-weight:800;display:grid;place-items:center;}
        .step b{color:#1B1E22;}
        .card__h1--prop{font-size:30px;}
        .card__new{margin:20px auto 0;max-width:340px;font-size:13.5px;font-weight:600;color:#185FA5;background:#E8F0F9;border-radius:10px;padding:10px 12px;}
        .brand{margin-top:22px;padding-top:16px;border-top:1px solid #eee;text-align:center;}
        .brand__row{display:inline-flex;align-items:center;gap:9px;}
        .brand__icon{width:30px;height:30px;border-radius:8px;}
        .brand__word{font-size:22px;font-weight:800;letter-spacing:-.01em;color:#14233A;}
        .brand__word span{color:#185FA5;}
        .brand__tag{font-size:10.5px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:#185FA5;margin:6px 0 0;}
        .brand__tag::after{content:"";display:block;width:34px;height:2px;border-radius:2px;background:#E8A33D;margin:7px auto 0;}
        .brand__note{font-size:11.5px;color:#9aa2ad;margin:8px 0 0;}
        @page{size:A4;margin:10mm;}
        /* Print = a wall sign: the code ~95 mm wide (scans from about a metre), a 4-module white
           margin inside the frame, and the card filling one A4 page. */
        @media print{ body{background:#fff;} .toolbar,.owner-note{display:none !important;}
            .sheet{box-shadow:none;margin:0 auto;border-radius:0;max-width:100%;}
            .card__top{padding:7mm 8mm 6mm;}
            .qr-zone{padding:7mm 6mm 5mm;}
            .qr-frame{padding:12mm;border-width:1mm;border-radius:6mm;box-shadow:none;}
            .qr{width:95mm;height:95mm;}
            .card__scan{font-size:16pt;} .card__url{font-size:9pt;}
            .card__body{padding:6mm 10mm 5mm;} .steps{max-width:130mm;gap:3mm;} .step{font-size:12.5pt;}
            .brand{margin-top:4mm;padding-top:3mm;} .brand__icon{width:9mm;height:9mm;} .brand__word{font-size:19pt;} .brand__tag{font-size:8.5pt;}
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" class="print" onclick="window.print()">{{ __('Print') }}</button>
        <a href="{{ route('owner.property.show', $property->id) }}" class="back">{{ __('Back') }}</a>
    </div>
    <p class="owner-note" style="text-align:center;max-width:520px;margin:0 auto 8px;font-size:13px;color:#6b7280;line-height:1.5;padding:0 18px;">
        {{ __('Pin this on a common wall INSIDE the property (notice board, stairwell, by the caretaker’s office), not at the gate. One card serves every tenant: they enter their phone number and get their own payment link by SMS (your SMS credits) or email. New tenants use it to set up their account.') }}
    </p>

    <div class="sheet">
        <div class="card__top">
            <p class="card__tagline">{{ __('Pay rent here') }}</p>
            <h1 class="card__h1 card__h1--prop">{{ $property->name }}</h1>
        </div>
        <div class="qr-zone">
            <div class="qr-frame"><div class="qr">{!! $qrSvg !!}<span class="qr__mark"><img src="{{ asset('assets/images/cs-icon.png') }}" alt=""></span></div></div>
            <p class="card__scan">{{ __('Scan with your phone camera') }}</p>
            <p class="card__url">{{ $url }}</p>
        </div>
        <div class="card__body">

            <div class="steps">
                <div class="step"><span class="n">1</span><span>{{ __('Scan the code and enter') }} <b>{{ __('your phone number') }}</b>.</span></div>
                <div class="step"><span class="n">2</span><span>{{ __('Open') }} <b>{{ __('your payment link') }}</b> {{ __('from your SMS or email.') }}</span></div>
                <div class="step"><span class="n">3</span><span>{{ __('Pick the month, check the amount, then') }} <b style="white-space:nowrap">{{ __('approve the M-Pesa prompt') }}</b>.</span></div>
            </div>
            <p class="card__new">{{ __('New here? Scan the same code to set up your tenant account.') }}</p>

            <div class="brand">
                <div class="brand__row">
                    <img src="{{ asset('assets/images/cs-icon.png') }}" alt="" class="brand__icon">
                    <span class="brand__word">centre<span>sidence</span></span>
                </div>
                <p class="brand__tag">{{ __('Real Estate. Simplified. Connected.') }}</p>
                <p class="brand__note">{{ __('Pay rent via') }} {{ $appName }}</p>
            </div>
        </div>
    </div>
</body>
</html>
