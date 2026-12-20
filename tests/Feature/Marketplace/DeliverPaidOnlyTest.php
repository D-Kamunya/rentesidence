<?php

namespace Tests\Feature\Marketplace;

use App\Http\Controllers\Admin\MarketplaceRefundController;
use App\Http\Controllers\Owner\ProductOrderController;
use App\Models\ProductOrder;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\DispatchService;
use App\Services\Payment\ProductOrderSettler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Only a paid shop order can be marked delivered, and delivering never marks anything paid
 * (user decision 2026-12-20). "Paid" comes from a confirmed payment and nowhere else.
 */
class DeliverPaidOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.dlv_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'dlv_sqlite']);
        DB::purge('dlv_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        Queue::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('email')->nullable(); $t->integer('role')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('products', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_order_items', function ($t) { $t->id(); $t->unsignedBigInteger('product_order_id'); $t->unsignedBigInteger('product_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_orders', function ($t) { $t->id(); $t->string('order_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->decimal('transaction_amount', 14, 2)->default(0); foreach (['payment_status', 'order_status', 'fulfilment_status'] as $c) { $t->integer($c)->default(0); } foreach (['transaction_id', 'payment_id', 'mpesa_transaction_code', 'settlement_status', 'refund_status'] as $c) { $t->string($c)->nullable(); } foreach (['delivered_at', 'dispatched_at', 'settlement_released_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('dispatched_by')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('product_order_id')->nullable(); $t->string('type')->nullable(); $t->string('transaction_source')->nullable(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });

        User::create(['id' => 10, 'first_name' => 'Olive']);
        User::create(['id' => 11, 'first_name' => 'Other']);
        DB::table('owners')->insert([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => 11]]);
        DB::table('products')->insert(['id' => 1, 'owner_user_id' => 1]);
        $this->actingAs(User::find(10));
    }

    private function order(array $with = []): ProductOrder
    {
        $order = ProductOrder::create($with + ['order_id' => 'O1', 'user_id' => 20, 'transaction_amount' => 500]);
        DB::table('product_order_items')->insert(['product_order_id' => $order->id, 'product_id' => 1]);

        return $order->fresh();
    }

    private function deliver(ProductOrder $order): bool
    {
        return (new ProductOrderController)->markComplete(Request::create('/', 'POST'), $order->id)->isSuccessful();
    }

    public function test_an_unpaid_order_is_refused_and_stays_unpaid(): void
    {
        $order = $this->order();

        $this->assertFalse($this->deliver($order));
        $this->assertSame([ORDER_PAYMENT_STATUS_PENDING, ORDER_STATUS_PENDING], [(int) $order->fresh()->payment_status, (int) $order->fresh()->order_status]);
        Queue::assertNothingPushed(); // the tenant isn't told it was delivered

        // and when the tenant does pay, the money is set aside for the owner as usual
        $this->assertTrue(app(ProductOrderSettler::class)->settle($order->fresh(), 'CID', 'REC'));
        $this->assertSame(SETTLEMENT_STATUS_HELD, $order->fresh()->settlement_status);
        $this->assertTrue($this->deliver($order));
        $this->assertSame([ORDER_STATUS_COMPLETED, FULFILMENT_DELIVERED], [(int) $order->fresh()->order_status, (int) $order->fresh()->fulfilment_status]);
        $this->assertNotNull($order->fresh()->delivered_at);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status, 'delivering leaves the payment status alone');
    }

    public function test_cancelled_and_refund_pending_orders_are_refused(): void
    {
        foreach ([
            ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED],
            ['payment_status' => PRODUCT_ORDER_STATUS_CANCELLED],
            ['payment_status' => PRODUCT_ORDER_STATUS_PAID, 'order_status' => ORDER_STATUS_CANCELLED],
        ] as $state) {
            $order = $this->order($state);
            $this->assertFalse($this->deliver($order));
            $this->assertSame($state['payment_status'], (int) $order->fresh()->payment_status);
            $this->assertNull($order->fresh()->delivered_at);
        }
    }

    public function test_another_owner_cannot_deliver_it(): void
    {
        $order = $this->order(['payment_status' => PRODUCT_ORDER_STATUS_PAID]);
        $this->actingAs(User::find(11));
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->deliver($order);
    }

    public function test_the_caretaker_follows_the_same_rule(): void
    {
        $onTheWay = ['fulfilment_status' => FULFILMENT_DISPATCHED];
        $svc = app(DispatchService::class);

        $this->assertFalse($svc->markDelivered($this->order($onTheWay + ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING]))['ok']);
        $this->assertTrue($svc->markDelivered($this->order($onTheWay + ['payment_status' => PRODUCT_ORDER_STATUS_PAID]))['ok']);
    }

    public function test_declining_a_refund_puts_the_order_back_where_it_was(): void
    {
        $asked = ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED];
        $paid   = $this->order($asked + ['settlement_status' => SETTLEMENT_STATUS_HELD]);
        $unpaid = $this->order($asked);

        foreach ([$paid, $unpaid] as $o) {
            (new MarketplaceRefundController)->decline($o->id, app(CommissionService::class));
            $this->assertNull($o->fresh()->refund_status);
        }
        $this->assertSame(PRODUCT_ORDER_STATUS_PAID, (int) $paid->fresh()->payment_status, 'else its held money never auto-releases');
        $this->assertSame(PRODUCT_ORDER_STATUS_PENDING, (int) $unpaid->fresh()->payment_status);
    }

    public function test_the_button_is_only_live_on_a_paid_order(): void
    {
        \Illuminate\Support\Facades\View::getFinder()->prependLocation(dirname(__DIR__) . '/Affiliate/dashboard-views');
        Schema::table('users', function ($t) { $t->string('last_name')->nullable(); $t->string('contact_number')->nullable(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code'); $t->string('symbol'); $t->string('currency_placement')->default('before'); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->string('slug')->nullable(); $t->string('title')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->integer('rtl')->default(0); $t->integer('status')->default(1); $t->integer('default')->default(1); $t->unsignedBigInteger('icon_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('languages')->insert(['name' => 'English', 'code' => 'en']);
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSh', 'current_currency' => 'on']);
        User::create(['id' => 20, 'first_name' => 'Tina']);

        $live = function (array $state) {
            ProductOrder::query()->forceDelete();
            $order = $this->order($state);
            $html  = (new ProductOrderController)->index(Request::create('/'))->render();
            $this->assertStringContainsString($order->order_id, $html);

            return str_contains($html, 'po-complete-btn"');
        };
        $this->assertFalse($live([]));
        $this->assertFalse($live(['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING]));
        $this->assertTrue($live(['payment_status' => PRODUCT_ORDER_STATUS_PAID]));
    }
}
