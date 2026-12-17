<?php

namespace Tests\Feature\Owner;

use App\Support\BrandedQr;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Tests\TestCase;

/**
 * The vacancy poster (property / owner QR) carries the same QR as the pay cards — ringed frame + CS mark
 * over the centre, error correction H — and prints only what a passer-by needs (2026-12-17). Decoding was
 * verified separately in Chrome on screen and in the A4 print.
 */
class QrPosterTest extends TestCase
{
    private function poster(): string
    {
        return view('owner.storefront.poster', [
            'thin' => null, 'thinCount' => 0, 'qrSvg' => BrandedQr::svg('https://example.test/p/ABC1234', 520),
            'url' => 'https://example.test/p/ABC1234', 'title' => 'Selman Heights',
            'subtitle' => 'Scan to see Selman Heights: homes available and how to apply', 'property' => null, 'appName' => 'Centresidence',
        ])->render();
    }

    public function test_the_poster_has_the_framed_code_with_the_cs_mark(): void
    {
        $html = $this->poster();

        $this->assertStringContainsString('class="csqr-frame"', $html);
        $this->assertStringContainsString('class="csqr__mark"', $html);
        $this->assertStringContainsString('cs-icon.png', $html);
    }

    public function test_owner_advice_is_on_screen_only_never_on_the_printed_sheet(): void
    {
        $html  = $this->poster();
        $sheet = substr($html, strpos($html, '<div class="sheet">'));

        $this->assertStringContainsString('The code never changes', $html);           // the owner still sees it…
        $this->assertStringNotContainsString('The code never changes', $sheet);       // …but not on the sheet
        $this->assertStringNotContainsString('Post it once', $sheet);
        $print = substr($html, strpos($html, '@media print{'), 300);
        $this->assertStringContainsString('.owner-note', $print);              // hidden in the print rules
        $this->assertStringContainsString('display:none', $print);
    }

    public function test_every_branded_code_uses_high_error_correction(): void
    {
        $url = 'https://example.test/p/ABC1234';

        $this->assertSame((string) QrCode::format('svg')->size(240)->margin(0)->errorCorrection('H')->generate($url), BrandedQr::svg($url));
    }
}
