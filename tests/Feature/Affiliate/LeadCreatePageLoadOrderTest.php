<?php

namespace Tests\Feature\Affiliate;

use App\Http\Controllers\Affiliates\LeadController;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * Regression for the "lag when tapping Register a lead" report (2026-12-18): the two CDN
 * <link>/<script> tags for tom-select and intl-tel-input sat OUTSIDE any @section in the child
 * view. In a Blade @extends child, stray markup like that renders as the literal first bytes of
 * the response — ahead of the parent layout's own <!doctype html> — so the browser blocked on
 * fetching both external libraries before it could even start parsing the real page. Moved them
 * into @push('style')/@push('scripts') so the layout's own @stack(...) places them correctly.
 */
class LeadCreatePageLoadOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        View::getFinder()->prependLocation(__DIR__ . '/lead-create-views');
        View::share('errors', new ViewErrorBag);
    }

    public function test_the_page_starts_with_the_doctype_not_a_stray_cdn_tag(): void
    {
        $html = app(LeadController::class)->create()->render();

        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html));
    }

    public function test_the_cdn_library_scripts_load_after_the_head_not_before_the_doctype(): void
    {
        $html = app(LeadController::class)->create()->render();

        $headEnd = strpos($html, '</head>');
        $tomSelect = strpos($html, 'tom-select.complete.min.js');
        $intlTelInput = strpos($html, 'intlTelInput.min.js');

        $this->assertNotFalse($headEnd);
        $this->assertNotFalse($tomSelect);
        $this->assertNotFalse($intlTelInput);
        $this->assertGreaterThan($headEnd, $tomSelect, 'tom-select script must load after <head>, not block it from the top of the response');
        $this->assertGreaterThan($headEnd, $intlTelInput, 'intl-tel-input script must load after <head>, not block it from the top of the response');
    }
}
