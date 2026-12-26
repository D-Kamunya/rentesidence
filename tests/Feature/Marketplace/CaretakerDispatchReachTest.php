<?php

namespace Tests\Feature\Marketplace;

use App\Http\Controllers\Maintainer\DispatchController;
use App\Models\User;
use App\Services\DispatchService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Money sweep round 5, pass 1 (2026-12-27): the caretaker dispatch queue picked orders by "the buyer was
 * ever a tenant on my property" and never asked whose SHOP sold them. A tenant who moved on keeps the old
 * tenancy row, so another shop's orders reached this caretaker, who could mark them delivered (that starts
 * the seller's payout clock). Now only the caretaker's own owner's shop.
 */
class CaretakerDispatchReachTest extends TestCase
{
    use Concerns\MarketplaceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();

        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('maintainer_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('maintainers', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('users')->insert(['id' => 30, 'first_name' => 'Kim', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10, 'contact_number' => '0700000030']);
        DB::table('maintainers')->insert(['user_id' => 30, 'owner_user_id' => 10]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => 10, 'maintainer_id' => 30]);
        // Tina's OLD tenancy on Olive's property (closed: she now rents from Otto).
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 20, 'property_id' => 1, 'status' => TENANT_STATUS_CLOSE]);
        DB::table('owners')->where('id', 1)->update(['caretaker_dispatch_enabled' => 1]);
        $this->as(30);
    }

    private function paid(array $items): \App\Models\ProductOrder
    {
        return $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'order_status' => ORDER_STATUS_PENDING, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'payment_id' => 'ws_CO_OK'], $items);
    }

    public function test_another_shops_order_is_not_in_the_caretakers_queue_and_cannot_be_moved(): void
    {
        $otto = $this->paid([3 => 1]);      // Otto's TV, bought by Tina

        $this->assertSame(0, app(DispatchService::class)->caretakerQueue(User::find(30))->count(), 'old code: listed another shop\'s order');

        foreach (['dispatchOrder', 'deliver'] as $action) {
            try {
                (new DispatchController)->{$action}(Request::create('/', 'POST'), $otto->id);
                $this->fail("old code: the caretaker could {$action} another shop's order");
            } catch (ModelNotFoundException) {
                // refused, as for an unknown id
            }
        }
        $this->assertSame(FULFILMENT_NONE, (int) $otto->fresh()->fulfilment_status);
    }

    public function test_the_own_shops_orders_still_reach_the_caretaker_even_after_the_product_was_deleted(): void
    {
        $olive = $this->paid([1 => 1]);
        $deleted = $this->paid([2 => 1]);
        DB::table('products')->where('id', 2)->update(['deleted_at' => now()]);   // owner removed the lotion after the sale

        $this->assertSame([$olive->id, $deleted->id], app(DispatchService::class)->caretakerQueue(User::find(30))->orderBy('id')->pluck('id')->all());

        (new DispatchController)->dispatchOrder(Request::create('/', 'POST'), $deleted->id);
        $this->assertSame(FULFILMENT_DISPATCHED, (int) $deleted->fresh()->fulfilment_status);
    }
}
