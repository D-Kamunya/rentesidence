<?php

namespace Tests\Feature\Support;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Seeders and one-off commands are run by hand on live and no other test loads them, so a typo there would only show on live. */
class HandRunFilesTest extends TestCase
{
    public function test_every_php_file_parses(): void
    {
        $broken = [];
        $files  = Finder::create()->files()->name('*.php')->notName('*.blade.php')
            ->in([app_path(), base_path('config'), base_path('database'), base_path('routes'), resource_path('lang')]);
        foreach ($files as $file) {
            try {
                token_get_all($file->getContents(), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $broken[] = $file->getPathname() . ':' . $e->getLine() . ' ' . $e->getMessage();
            }
        }
        $this->assertGreaterThan(500, count($files));
        $this->assertSame([], $broken);
    }

    public function test_the_owner_help_seeder_can_be_run_again_on_live(): void
    {
        config(['database.connections.kb_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'kb_sqlite']);
        \DB::purge('kb_sqlite');
        \Schema::create('users', function ($t) { $t->id(); $t->integer('role'); $t->softDeletes(); $t->timestamps(); });
        \Schema::create('kb_categories', function ($t) { $t->id(); foreach (['slug', 'name', 'description', 'icon', 'audience'] as $c) { $t->string($c)->nullable(); } $t->integer('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->softDeletes(); $t->timestamps(); });
        \Schema::create('kb_articles', function ($t) { $t->id(); foreach (['kb_category_id', 'created_by', 'updated_by', 'sort_order'] as $c) { $t->integer($c)->nullable(); } foreach (['slug', 'title', 'type', 'audience', 'status', 'excerpt', 'body'] as $c) { $t->text($c)->nullable(); } $t->timestamp('published_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        \DB::table('users')->insert(['id' => 1, 'role' => USER_ROLE_ADMIN]);

        (new \Database\Seeders\OwnerKnowledgeBaseSeeder)->run();
        $count = \DB::table('kb_articles')->count();
        (new \Database\Seeders\OwnerKnowledgeBaseSeeder)->run();

        $this->assertGreaterThan(20, $count);
        $this->assertSame($count, \DB::table('kb_articles')->count(), 'running it twice must not duplicate articles');
        $this->assertStringContainsString('cannot be marked delivered', \DB::table('kb_articles')->where('slug', 'ow-product-orders')->value('body'));
    }
}
