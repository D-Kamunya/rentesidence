<?php

namespace Tests\Feature\Tenant;

use PHPUnit\Framework\TestCase;

/**
 * Front-end pieces of the pay page polish (2026-12-26) that only exist in JS/CSS, checked at the source.
 * The visual result was checked in headless Chrome (phone light + forced dark, desktop, owner dashboard).
 */
class PayPageChromeTest extends TestCase
{
    private function read(string $rel): string
    {
        return file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
    }

    public function test_the_pay_now_button_shows_the_whole_shillings_m_pesa_will_charge_without_changing_what_is_sent(): void
    {
        $js = $this->read('public/assets/js/custom/tenant-invoice-pay.js');
        $this->assertStringContainsString('Math.ceil(Math.round(currencyAmount * 100) / 100)', $js); // = mpesaWholeShillings()
        $this->assertStringContainsString('$("#gatewayCurrencyAmount").text("(" + label + ")")', $js);
        // The hidden cart_total still carries the billed figure, exactly as before.
        $this->assertStringContainsString('name="cart_total" value="\' + formatted + \'"', $js);
    }

    public function test_the_first_card_has_room_below_the_top_bar_in_both_places_that_set_it(): void
    {
        $js = $this->read('public/assets/js/custom.js');
        $this->assertStringNotContainsString('"calc(80px + 0px) calc(24px / 2) 0 calc(24px / 2)"', $js);
        $this->assertSame(2, substr_count($js, '"calc(96px + 0px) calc(24px / 2) 0 calc(24px / 2)"'));
        $this->assertSame(1, substr_count($js, '"calc(131px + 0px) calc(24px / 2) 0 calc(24px / 2)"')); // under the notice banner
        $this->assertStringContainsString('.page-content { padding-top: 96px; }', $this->read('public/assets/css/cs-nav-dusk.css'));
    }
}
