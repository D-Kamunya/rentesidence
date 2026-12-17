{{--
    The one QR block for every printed or shown code (pay card, door card, vacancy poster, share page).
    Generate the SVG with App\Support\BrandedQr::svg() (error correction H — needed for the mark).

    @include('common.partials.branded-qr', [
        'svg'     => $qrSvg,
        'ring'    => '#185FA5',   // frame colour (door card: #0F6E56)
        'compact' => false,       // true = on-screen thumbnail: no frame, just the code + mark
    ])
--}}
@php
    $ring    = $ring ?? '#185FA5';
    $compact = (bool) ($compact ?? false);
@endphp
@once
<style>
    /* Frame: white margin (≥4 modules) inside a cs-blue ring. */
    .csqr-frame{display:inline-block;padding:30px;background:#fff;border:3px solid var(--csqr-ring,#185FA5);border-radius:22px;
        box-shadow:0 6px 18px rgba(20,23,28,.08);}
    .csqr{position:relative;width:220px;height:220px;margin:0;display:flex;align-items:center;justify-content:center;}
    .csqr svg{width:100%;height:100%;display:block;}
    /* The CS mark over the centre: ~22% of the code's width on a white tile. */
    .csqr__mark{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:22%;height:22%;
        background:#fff;border-radius:18%;padding:2.2%;box-sizing:border-box;display:flex;}
    .csqr__mark img{width:100%;height:100%;border-radius:20%;display:block;}
    .csqr--compact{width:100%;height:100%;}
    /* Print = a wall sign: the code ~95 mm wide scans from about a metre. */
    @media print{
        .csqr-frame{padding:12mm;border-width:1mm;border-radius:6mm;box-shadow:none;}
        .csqr-frame .csqr{width:95mm;height:95mm;}
    }
</style>
@endonce
@if ($compact)
    <div class="csqr csqr--compact">{!! $svg !!}<span class="csqr__mark"><img src="{{ asset('assets/images/cs-icon.png') }}" alt=""></span></div>
@else
    <div class="csqr-frame" style="--csqr-ring: {{ $ring }}"><div class="csqr">{!! $svg !!}<span class="csqr__mark"><img src="{{ asset('assets/images/cs-icon.png') }}" alt=""></span></div></div>
@endif
