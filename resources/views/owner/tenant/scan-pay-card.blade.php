<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Scan to pay rent') }} · {{ optional($tenant->user)->first_name }}</title>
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
        .card__top{background:linear-gradient(135deg,#0F3D2E,#0F6E56);color:#fff;padding:34px 32px 26px;text-align:center;}
        .card__prop{font-size:13px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#A9E3CF;margin:0 0 6px;}
        .card__h1{font-size:25px;font-weight:800;margin:0;line-height:1.15;letter-spacing:-.01em;}
        .card__who{font-size:14px;color:#CFEFE2;margin:8px 0 0;}
        .card__body{padding:28px 32px 32px;text-align:center;}
        .qr-zone{background:#EFF7F3;padding:30px 24px 22px;text-align:center;border-bottom:1px solid #E1E6ED;}
        .qr-frame{display:inline-block;padding:30px;background:#fff;border:3px solid #0F6E56;border-radius:22px;
            box-shadow:0 6px 18px rgba(20,23,28,.08);}
        .qr{position:relative;width:220px;height:220px;margin:0;display:flex;align-items:center;justify-content:center;}
        /* The CS mark over the centre: ~20% of the code's width on a white tile. Error correction H
           (30% of the code may be lost) keeps it readable; verified by decoding the rendered card. */
        .qr__mark{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:22%;height:22%;
            background:#fff;border-radius:18%;padding:2.2%;box-sizing:border-box;display:flex;}
        .qr__mark img{width:100%;height:100%;border-radius:20%;display:block;}
        .qr svg{width:100%;height:100%;}
        .card__scan{font-size:15px;font-weight:700;margin-top:14px !important;color:#0F6E56;margin:8px 0 2px;}
        .card__url{font-size:12px;color:#7C828C;font-family:ui-monospace,Menlo,Consolas,monospace;margin:0;word-break:break-all;}
        .steps{text-align:left;display:flex;flex-direction:column;gap:12px;max-width:340px;margin:0 auto;}
        .step{display:flex;gap:12px;align-items:flex-start;font-size:14px;color:#4A4F57;line-height:1.5;}
        .step .n{flex:none;width:24px;height:24px;border-radius:50%;background:#E1F5EE;color:#0F6E56;font-size:12.5px;font-weight:800;display:grid;place-items:center;}
        .step b{color:#1B1E22;}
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
        <a href="{{ route('owner.tenant.index') }}" class="back">{{ __('Back') }}</a>
    </div>
    <p class="owner-note" style="text-align:center;max-width:520px;margin:0 auto 8px;font-size:13px;color:#6b7280;line-height:1.5;padding:0 18px;">
        {{ __('Hand this to the tenant to keep INSIDE their home, not on the door: scanning it shows their name and what they owe. The code never changes; each scan pulls up what is due. For a building, use the property pay card instead.') }}
    </p>

    <div class="sheet">
        <div class="card__top">
            <p class="card__prop">{{ __('Scan to pay rent') }}</p>
            <h1 class="card__h1">{{ __('Pay your rent by M-Pesa') }}</h1>
            <p class="card__who">
                {{ trim((optional($tenant->user)->first_name ?? '') . ' ' . (optional($tenant->user)->last_name ?? '')) ?: __('Tenant') }}
                @if(optional($tenant->unit)->unit_name) · {{ $tenant->unit->unit_name }}@endif
                @if(optional($tenant->property)->name) · {{ $tenant->property->name }}@endif
            </p>
        </div>
        <div class="qr-zone">
            <div class="qr-frame"><div class="qr">{!! $qrSvg !!}<span class="qr__mark"><img src="{{ asset('assets/images/cs-icon.png') }}" alt=""></span></div></div>
            <p class="card__scan">{{ __('Scan with your phone camera') }}</p>
            <p class="card__url">{{ $url }}</p>
        </div>
        <div class="card__body">

            <div class="steps">
                <div class="step"><span class="n">1</span><span>{{ __('Scan the code with your') }} <b>{{ __('phone camera') }}</b>.</span></div>
                <div class="step"><span class="n">2</span><span>{{ __('Pick the month and') }} <b>{{ __('check the amount') }}</b> {{ __('— no login needed.') }}</span></div>
                <div class="step"><span class="n">3</span><span>{{ __('Pay with an') }} <b>{{ __('M-Pesa prompt') }}</b> {{ __('on your phone; your receipt is saved automatically.') }}</span></div>
            </div>

            <div class="brand">
                <div class="brand__row">
                    <img src="{{ asset('assets/images/cs-icon.png') }}" alt="" class="brand__icon">
                    <span class="brand__word">centre<span>sidence</span></span>
                </div>
                <p class="brand__tag">{{ __('Real Estate. Simplified. Connected.') }}</p>
                <p class="brand__note">{{ __('Trouble? Contact your landlord.') }}</p>
            </div>
        </div>
    </div>
</body>
</html>
