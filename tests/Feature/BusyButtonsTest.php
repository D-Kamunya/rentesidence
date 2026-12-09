<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Queue 2026-12-09 #7: every submit shows it's working, from ONE place (custom/common.js, loaded by
 * every account layout and the public site). There is no JS test runner in this project, so this
 * guards the contract in the source; the behaviour was verified in headless Chrome (AJAX save ok,
 * AJAX save refused → unlocks with the error, normal POST navigation).
 */
class BusyButtonsTest extends TestCase
{
    private function js(): string
    {
        return file_get_contents(public_path('assets/js/custom/common.js'));
    }

    public function test_the_old_silent_five_second_disable_is_gone(): void
    {
        $this->assertStringNotContainsString('form.find("button[type=submit]").attr("disabled", true);', $this->js());
    }

    public function test_one_shared_busy_state_with_a_spinner_and_its_own_style(): void
    {
        $js = $this->js();
        $this->assertStringContainsString('window.csBusy = function (form, on, submitter)', $js);
        $this->assertStringContainsString('<span class="cs-spin" aria-hidden="true"></span>', $js);
        $this->assertStringContainsString('css.id = "cs-busy-style"', $js);              // styled once, from here
        $this->assertStringContainsString('.cs-busy-main,.cs-busy-main:disabled', $js);    // the clicked button never looks "unavailable"
        $this->assertStringContainsString('attr("aria-busy", "true")', $js);
    }

    public function test_it_decides_after_other_handlers_and_covers_ajax_forms(): void
    {
        $js = $this->js();
        // Requests in flight are counted in the capture phase, before any form handler runs.
        $this->assertStringContainsString('document.addEventListener("submit", function (e) {', $js);
        $this->assertStringContainsString('e.target.__csActiveBefore = $.active;', $js);
        // The decision waits until every handler ran (cancelled with nothing in flight → untouched).
        $this->assertMatchesRegularExpression('/setTimeout\(function \(\) \{\s*var prevented = e\.isDefaultPrevented\(\)/', $js);
        $this->assertStringContainsString('$(document).one("ajaxStop"', $js);
        // A successful form.ajax save holds the lock briefly (no duplicate while it reloads); a refusal unlocks at once.
        $this->assertStringContainsString('if (response && response.status === true) $form.data("csBusyHold", true);', $js);
    }

    public function test_it_leaves_get_downloads_opt_outs_and_self_managed_buttons_alone(): void
    {
        $js = $this->js();
        $this->assertStringContainsString('if (method === "get" || form.target === "_blank" || form.hasAttribute("data-no-busy")) return;', $js);
        $this->assertStringContainsString('$btns.filter(":disabled").length === $btns.length) return; // page handles its own', $js);
        $this->assertStringContainsString('window.addEventListener("pageshow"', $js);           // Back button unlocks
    }

    public function test_every_layout_loads_the_cache_busted_shared_script(): void
    {
        $tag = "assets/js/custom/common.js') }}?v={{ @filemtime(public_path('assets/js/custom/common.js')) }}";
        $this->assertStringContainsString($tag, file_get_contents(resource_path('views/common/layouts/script.blade.php')));
        $this->assertStringContainsString('custom/common.js', file_get_contents(resource_path('views/saas/frontend/layouts/script.blade.php')));
    }
}
