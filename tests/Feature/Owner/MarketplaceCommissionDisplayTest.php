<?php

namespace Tests\Feature\Owner;

use App\Models\Product;
use App\Services\CommissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * What a plan card promises about marketplace commission must be what CommissionService charges
 * (user 2026-12-26: cards showed a bare "1% discount applied" / "1.50" with no anchor, and Starter →
 * Business showed nothing although they pay less than Free).
 */
class MarketplaceCommissionDisplayTest extends TestCase
{
    /** The catalogue as PackageCatalogSeeder plants it: name => [markup, discount, pricing_model]. */
    private const CATALOGUE = [
        'Free'          => [2.0, 0.0, 'free'],
        'Transaction'   => [0.0, 1.0, 'transaction'],
        'Starter'       => [1.5, 0.0, 'subscription'],
        'Growth'        => [1.0, 0.0, 'subscription'],
        'Professional'  => [0.5, 0.0, 'subscription'],
        'Business'      => [0.0, 0.0, 'subscription'],
        'Enterprise'    => [0.0, 0.5, 'subscription'],
        'Corporate'     => [0.0, 1.0, 'subscription'],
        'Institutional' => [0.0, 1.5, 'subscription'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('packages', function ($t) {
            $t->id(); $t->string('name'); $t->string('pricing_model'); $t->tinyInteger('status')->default(1);
            $t->tinyInteger('is_trail')->default(0); $t->tinyInteger('is_default')->default(0);
            $t->decimal('commission_markup', 5, 2)->default(0); $t->decimal('commission_discount', 5, 2)->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_packages', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id'); $t->tinyInteger('status')->default(1);
            $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('product_categories', function ($t) { $t->id(); $t->string('name')->nullable(); $t->decimal('base_commission', 5, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('products', function ($t) { $t->id(); $t->unsignedBigInteger('product_category_id')->nullable(); $t->decimal('price', 10, 2)->default(0); $t->softDeletes(); $t->timestamps(); });

        foreach (self::CATALOGUE as $name => [$markup, $discount, $model]) {
            DB::table('packages')->insert(['name' => $name, 'pricing_model' => $model, 'is_default' => $name === 'Free' ? 1 : 0,
                'commission_markup' => $markup, 'commission_discount' => $discount]);
        }
        DB::table('product_categories')->insert(['id' => 1, 'name' => 'Beauty', 'base_commission' => 12]);
        DB::table('products')->insert(['id' => 1, 'product_category_id' => 1, 'price' => 1000]);
    }

    private function plan(string $name): object
    {
        return DB::table('packages')->where('name', $name)->first();
    }

    public function test_each_plan_shows_its_saving_against_free_and_free_shows_none(): void
    {
        $expected = ['Free' => 0.0, 'Starter' => 0.5, 'Growth' => 1.0, 'Professional' => 1.5, 'Business' => 2.0,
            'Enterprise' => 2.5, 'Corporate' => 3.0, 'Institutional' => 3.5, 'Transaction' => 3.0];

        foreach ($expected as $name => $saving) {
            $this->assertSame($saving, marketplaceSavingVsFree($this->plan($name)), $name);
        }
    }

    public function test_the_saving_shown_is_what_the_commission_service_charges_less_than_free(): void
    {
        $svc = app(CommissionService::class);
        $product = Product::find(1);
        $owner = 500;

        // No live plan: the Free rate (the lapsed / free owner).
        $freeRate = $svc->effectiveRate($product, $owner);
        $this->assertEqualsWithDelta(14.0, $freeRate, 0.001, '12% category + Free markup 2');

        foreach (array_keys(self::CATALOGUE) as $name) {
            DB::table('owner_packages')->delete();
            DB::table('owner_packages')->insert(['user_id' => $owner, 'package_id' => $this->plan($name)->id, 'end_date' => now()->addMonth()]);

            $charged = $svc->effectiveRate($product, $owner);
            $this->assertEqualsWithDelta(marketplaceSavingVsFree($this->plan($name)), $freeRate - $charged, 0.001, "{$name}: the card's saving = what is really charged less");
        }
    }

    public function test_the_plan_cards_no_longer_print_a_bare_discount(): void
    {
        $view = file_get_contents(resource_path('views/saas/owner/subscriptions/partials/plan-list.blade.php'));

        $this->assertStringNotContainsString('discount applied', $view);
        $this->assertSame(3, substr_count($view, 'less marketplace commission than Free'), 'free, transaction and subscription cards');
    }
}
