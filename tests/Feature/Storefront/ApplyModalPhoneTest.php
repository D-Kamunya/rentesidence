<?php

namespace Tests\Feature\Storefront;

use Tests\TestCase;

/**
 * Regression 2026-12-05: on phones the apply / book-now modal grew to ~2 screens tall (move-in date +
 * similar-homes opt-in were added) and Submit went off-screen. Both views cap it at ~72% of the
 * screen with only the body scrolling; this guards that rule from being dropped in a restyle.
 */
class ApplyModalPhoneTest extends TestCase
{
    public function test_both_apply_modals_stay_a_compact_card_on_phones(): void
    {
        foreach (['views/storefront/show.blade.php', 'views/listing/frontend/house-hunt/view.blade.php'] as $view) {
            $src = file_get_contents(resource_path($view));

            $this->assertMatchesRegularExpression(
                '/@media \(max-width:575\.98px\)\{\s*#sharedApplyModal \.modal-content\{max-height:72vh/',
                $src,
                $view
            );
            $this->assertStringContainsString('#sharedApplyModal .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto', $src, $view);
        }
    }
}
