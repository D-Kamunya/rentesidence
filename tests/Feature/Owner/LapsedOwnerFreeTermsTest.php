<?php

namespace Tests\Feature\Owner;

use App\Services\SubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An owner without a live plan is never on "nothing": within the Free unit cap they run on Free
 * terms; over it, everything keeps running but they can't add units. The banner and subscription
 * page read this to say what the owner is actually on.
 */
class LapsedOwnerFreeTermsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.ft_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'ft_sqlite']);
        DB::purge('ft_sqlite');

        Schema::create('packages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->integer('max_unit')->nullable(); $t->unsignedTinyInteger('is_trail')->default(0); $t->unsignedTinyInteger('is_default')->default(0); $t->unsignedTinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->softDeletes(); $t->timestamps(); });
    }

    private function owns(int $units): void
    {
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => 10]);
        for ($i = 0; $i < $units; $i++) {
            DB::table('property_units')->insert(['property_id' => 1]);
        }
    }

    public function test_within_the_free_cap_they_are_on_free_terms(): void
    {
        DB::table('packages')->insert(['name' => 'Free', 'pricing_model' => 'free', 'max_unit' => 30, 'status' => 1]);
        $this->owns(4);

        $ft = app(SubscriptionService::class)->freeTerms(10);
        $this->assertTrue($ft['on']);
        $this->assertFalse($ft['over']);
        $this->assertSame(30, $ft['cap']);
        $this->assertSame(4, $ft['units']);
    }

    public function test_over_the_free_cap_is_flagged(): void
    {
        DB::table('packages')->insert(['name' => 'Free', 'pricing_model' => 'free', 'max_unit' => 3, 'status' => 1]);
        $this->owns(5);

        $ft = app(SubscriptionService::class)->freeTerms(10);
        $this->assertTrue($ft['on']);
        $this->assertTrue($ft['over']);
    }

    public function test_no_free_plan_configured_means_no_free_terms(): void
    {
        $this->owns(2);
        $this->assertFalse(app(SubscriptionService::class)->freeTerms(10)['on']);
    }
}
