<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Every Blade view must compile to valid PHP. Most owner pages are too heavy to render in the sqlite
 * test schema, so a Blade slip (e.g. an inline @php(...) in a file that also uses @php … @endphp)
 * would otherwise pass every test and only fail as a 500 in the browser. This catches it for all
 * views at once, without rendering anything.
 */
class BladeViewsCompileTest extends TestCase
{
    public function test_every_blade_view_compiles_to_valid_php(): void
    {
        $broken = [];
        $files  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            try {
                token_get_all(Blade::compileString(file_get_contents($file->getPathname())), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $broken[] = str_replace(resource_path('views') . '/', '', $file->getPathname()) . ': ' . $e->getMessage() . ' (compiled line ' . $e->getLine() . ')';
            }
        }

        $this->assertSame([], $broken, "Views that don't compile:\n" . implode("\n", $broken));
    }
}
