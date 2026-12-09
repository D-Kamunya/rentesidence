<?php

namespace Tests\Feature\Owner;

use Tests\TestCase;

/**
 * Property add/edit wizard (queue 2026-12-09 #1): every step's nav uses the CS wizard buttons
 * (pw-btn, styled once in owner/property/add.blade.php), never the legacy theme-btn/action-button.
 * The Back buttons keep their JS hook classes (locationBack, unitBack, ...) that property.js binds to.
 */
class PropertyWizardButtonsTest extends TestCase
{
    private const DIR = 'resources/views/owner/property/partial/';

    private const STEPS = [
        'render-property-information' => null,
        'render-location' => 'locationBack',
        'render-unit' => 'unitBack',
        'render-rent-charge' => 'rentChargeBack',
        'render-image' => 'imageBack',
    ];

    public function test_every_step_uses_the_cs_wizard_buttons_and_no_legacy_classes(): void
    {
        foreach (self::STEPS as $step => $backHook) {
            $src = file_get_contents(base_path(self::DIR . $step . '.blade.php'));

            $this->assertStringNotContainsString('action-button', $src, "$step still uses the legacy action-button");
            $this->assertDoesNotMatchRegularExpression('/class="[^"]*\btheme-btn\b/', $src, "$step still uses the legacy theme-btn");
            $this->assertStringContainsString('<div class="pw-nav">', $src, "$step has no pw-nav button row");
            $this->assertStringContainsString('pw-btn pw-btn--primary', $src, "$step has no primary button");

            if ($backHook) {
                // The Back button keeps the hook property.js listens on, and is styled as the ghost button.
                $this->assertStringContainsString('class="' . $backHook . ' pw-btn pw-btn--ghost"', $src, "$step lost its Back hook");
                $this->assertStringContainsString('".' . $backHook . '"', file_get_contents(public_path('assets/js/custom/property.js')));
            }
        }
    }

    public function test_the_wizard_page_defines_the_button_styles_once(): void
    {
        $page = file_get_contents(base_path('resources/views/owner/property/add.blade.php'));
        foreach (['#msform .pw-nav', '#msform .pw-btn--primary', '#msform .pw-btn--ghost', '#msform .pw-btn[disabled]'] as $rule) {
            $this->assertStringContainsString($rule, $page);
        }
    }
}
