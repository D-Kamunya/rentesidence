<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Users read "Caretaker" everywhere; "maintainer" stays a code name only (user 2026-12-26).
 */
class CaretakerWordingTest extends TestCase
{
    public function test_the_role_is_named_caretaker(): void
    {
        $this->assertSame('Caretaker', getRoleName(USER_ROLE_MAINTAINER));
    }

    public function test_no_page_or_script_shows_maintainer_to_a_user(): void
    {
        $files = array_merge(
            glob(resource_path('views/**/*.blade.php')) ?: [],
            $this->filesUnder(resource_path('views'), '.blade.php'),
            $this->filesUnder(public_path('assets/js/custom'), '.js'),
            $this->filesUnder(app_path('Http/Controllers'), '.php'),
            $this->filesUnder(app_path('Services'), '.php'),
        );
        $visible = [
            '/__\(\s*[\'"][^\'"]*\bMaintainers?\b/',             // a translated label
            '/>\s*Maintainers?\s*</',                             // bare HTML text
            '/\.html\(\s*[\'"][^\'"]*Maintainer/',               // text a script writes
            '/\s\(?maintainers?\)?[\'"]\s*\)/i',                // "... (maintainer)')" ending a message (not .x-maintainer selectors)
        ];

        $hits = [];
        foreach (array_unique($files) as $file) {
            foreach (file($file) as $n => $line) {
                foreach ($visible as $re) {
                    if (preg_match($re, $line) && ! preg_match('/route\(|Route::|->name\(|Log::|maintainer\.[a-z]/', $line)) {
                        $hits[] = str_replace(base_path() . '/', '', $file) . ':' . ($n + 1) . '  ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $hits, "Visible 'maintainer' wording:\n" . implode("\n", $hits));
    }

    public function test_stored_help_and_academy_text_is_reworded_once_and_edits_are_left_alone(): void
    {
        Schema::create('kb_articles', function ($t) { $t->id(); $t->string('title'); $t->text('body')->nullable(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title'); $t->text('content')->nullable(); });
        DB::table('kb_articles')->insert([
            ['id' => 1, 'title' => 'Add a caretaker (maintainer)', 'body' => '<li>Go to <strong>Maintenance → Maintainers</strong> and add one.</li>'],
            ['id' => 2, 'title' => 'Dispatch', 'body' => 'Your on-site <strong>caretaker (maintainer)</strong> can handle these steps.'],
            ['id' => 3, 'title' => 'Toolkit', 'body' => '<strong>Maintenance & maintainers</strong> — tenants log requests'],
            ['id' => 4, 'title' => 'Edited by an admin', 'body' => 'Our maintainers handle repairs.'],
        ]);
        DB::table('academy_modules')->insert(['id' => 1, 'title' => 'Toolkit',
            'content' => '<strong>Maintenance &amp; maintainers</strong> — owners assign a caretaker/maintainer and track them.']);

        $migration = require database_path('migrations/2026_12_26_000020_caretaker_wording_in_stored_content.php');
        $migration->up();
        $migration->up(); // re-runnable

        $this->assertSame('Add a caretaker', DB::table('kb_articles')->where('id', 1)->value('title'));
        $this->assertStringContainsString('Maintenance → Caretakers', DB::table('kb_articles')->where('id', 1)->value('body'));
        $this->assertStringContainsString('<strong>caretaker</strong> can handle', DB::table('kb_articles')->where('id', 2)->value('body'));
        $this->assertStringContainsString('Maintenance & caretakers', DB::table('kb_articles')->where('id', 3)->value('body'));
        $this->assertSame('Our maintainers handle repairs.', DB::table('kb_articles')->where('id', 4)->value('body'), 'admin wording is not ours to change');
        $this->assertSame('<strong>Maintenance &amp; caretakers</strong> — owners assign a caretaker and track them.', DB::table('academy_modules')->value('content'));
    }

    /** @return string[] */
    private function filesUnder(string $dir, string $suffix): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (str_ends_with($f->getFilename(), $suffix)) {
                $out[] = $f->getPathname();
            }
        }

        return $out;
    }
}
