<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Link-hover colour is fixed at the CORE: a global rule may only recolour PLAIN (class-less) links.
 * Any bare `a:hover { color }` would turn every button-styled <a> blue again.
 */
class LinkHoverCssTest extends TestCase
{
    public function test_no_global_rule_recolours_classed_links_on_hover(): void
    {
        foreach (['assets/css/style.css', 'frontend/assets/css/style.css', 'assets/libs/bootstrap/css/bootstrap.min.css'] as $file) {
            $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(public_path($file)));
            preg_match_all('/(?<=[}\s;])a(?::not\([^)]*\))*:hover(?::not\([^)]*\))*\s*\{([^}]*)\}/', ' ' . $css, $rules, PREG_SET_ORDER);
            foreach ($rules as $rule) {
                if (preg_match('/(?<![-\w])color\s*:/', $rule[1]) && ! str_contains($rule[0], 'a:not([class]):hover')) {
                    // A descendant rule such as ".menu a:hover" is scoped and fine; only a rule that
                    // STARTS the selector is global.
                    $before = rtrim(substr(' ' . $css, 0, strpos(' ' . $css, $rule[0])));
                    $this->assertFalse($before === '' || str_ends_with($before, '}') || str_ends_with($before, ';'),
                        "$file has a global link hover colour: " . substr($rule[0], 0, 80));
                }
            }
            $this->assertStringContainsString('a:not([class]):hover', $css, "$file lost the plain-link hover rule");
        }
    }
}
