<?php

namespace Tests\Feature\Owner;

use Tests\TestCase;

/** 2026-12-09 follow-ups: owner Settings pages use the CS buttons; the All Units modal grid has equal columns. */
class SettingsButtonsTest extends TestCase
{
    public function test_no_owner_settings_page_uses_the_legacy_theme_buttons(): void
    {
        foreach (glob(resource_path('views/owner/setting/*.blade.php')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/class="theme-btn(-back)?[\s"]/', file_get_contents($file), basename($file));
        }
        $this->assertStringContainsString('class="cs-btn cs-btn--primary" id="add"', file_get_contents(resource_path('views/owner/setting/invoice-type.blade.php')));
        // Filled and ghost buttons are the same height (the base reserves the ghost's border).
        $this->assertStringContainsString('border:0.5px solid transparent; cursor:pointer;', file_get_contents(resource_path('views/centresidence/_design.blade.php')));
    }

    public function test_all_units_modal_columns_are_equal_width(): void
    {
        $src = file_get_contents(resource_path('views/owner/property/all-unit-list.blade.php'));
        $this->assertStringContainsString('grid-template-columns:repeat(3, minmax(0, 1fr));', $src);
        $this->assertStringContainsString('.ul-split-input > * { min-width:0; }', $src);
    }
}
