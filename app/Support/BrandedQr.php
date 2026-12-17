<?php

namespace App\Support;

use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Every QR we print or show carries the CS mark over its centre (common/partials/branded-qr).
 * Error correction H (30% of the code may be lost) keeps it scannable under the mark and through
 * scuffs, fading or a pin through a corner. SVG needs no imagick/gd, so it works on any host.
 */
final class BrandedQr
{
    public static function svg(string $url, int $size = 240): string
    {
        return (string) QrCode::format('svg')->size($size)->margin(0)->errorCorrection('H')->generate($url);
    }
}
