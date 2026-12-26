<?php

namespace Tests\Feature\Marketplace\Concerns;

use App\Models\ProductOrder;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The marketplace cast shared by the recheck passes (in-memory sqlite).
 * Owner Olive (user 10, owners.id 1) sells; owner Otto (user 11, owners.id 2) has his own shop;
 * tenant Tina (user 20) rents from Olive; admin (user 1).
 */
trait MarketplaceFixture
{
    protected array $incidents = [];

    /** Call from setUp() after parent::setUp(). */
    protected function setUpMarketplace(): void
    {
        config(['database.connections.mkt_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'mkt_sqlite']);
        DB::purge('mkt_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        Bus::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->integer('role')->default(1); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->boolean('caretaker_dispatch_enabled')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_categories', function ($t) { $t->id(); $t->string('name')->nullable(); $t->decimal('base_commission', 5, 2)->default(0); $t->decimal('affiliate_commission', 5, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('products', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('product_category_id')->nullable(); $t->string('name')->nullable(); $t->decimal('price', 12, 2)->default(0); $t->string('category')->nullable(); $t->string('type')->nullable(); $t->text('images')->nullable(); $t->text('description')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_order_items', function ($t) { $t->id(); $t->unsignedBigInteger('product_order_id'); $t->unsignedBigInteger('product_id'); $t->integer('quantity')->default(1); $t->decimal('unit_price', 14, 2)->nullable(); $t->decimal('commission_rate', 6, 3)->nullable(); $t->decimal('affiliate_rate', 6, 3)->nullable(); $t->timestamps(); });
        Schema::create('product_orders', function ($t) {
            $t->id(); $t->string('order_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('payer_phone')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable();
            foreach (['amount', 'subtotal', 'total', 'transaction_amount', 'refund_amount'] as $c) { $t->decimal($c, 14, 2)->nullable(); }
            $t->decimal('conversion_rate', 8, 2)->default(1);
            foreach (['payment_status', 'order_status', 'fulfilment_status'] as $c) { $t->integer($c)->default(0); }
            foreach (['transaction_id', 'payment_id', 'mpesa_transaction_code', 'settlement_status', 'refund_status', 'refund_reference', 'system_currency', 'gateway_currency'] as $c) { $t->string($c)->nullable(); }
            foreach (['delivered_at', 'dispatched_at', 'settlement_released_at', 'refunded_at', 'refund_seller_agreed_at', 'paid_at'] as $c) { $t->timestamp($c)->nullable(); }
            $t->unsignedBigInteger('dispatched_by')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_wallets', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->decimal('balance', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id')->nullable(); $t->unsignedBigInteger('product_order_id')->nullable(); $t->unsignedBigInteger('invoice_order_id')->nullable(); $t->string('transaction_source')->nullable(); $t->decimal('gross_amount', 14, 2)->default(0); $t->decimal('commission_rate', 8, 2)->default(0); $t->decimal('commission_amount', 14, 2)->default(0); $t->decimal('net_amount', 14, 2)->default(0); $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->boolean('is_default')->default(0); $t->decimal('commission_markup', 8, 2)->nullable(); $t->decimal('commission_discount', 8, 2)->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->integer('status')->default(0); $t->unsignedBigInteger('package_id')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code'); $t->string('symbol')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->integer('status')->default(1); $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_commissions', function ($t) { $t->id(); foreach (['affiliate_id', 'owner_id', 'order_id', 'subscription_id', 'subscription_payment_id', 'parent_commission_id', 'recruit_affiliate_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); } foreach (['product', 'source', 'external_ref', 'type', 'currency', 'cadence'] as $c) { $t->string($c)->nullable(); } foreach (['subscription_amount', 'commission_rate', 'commission_amount'] as $c) { $t->decimal($c, 14, 2)->default(0); } $t->integer('period_month')->nullable(); $t->integer('period_year')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_commission_payments', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month'); $t->integer('period_year'); foreach (['total_new_clients', 'total_recurring_clients'] as $c) { $t->integer($c)->default(0); } foreach (['new_commissions_amount', 'recurring_commissions_amount', 'new_commission_payout', 'recurring_commission_payout', 'rent_commissions_amount', 'rent_commission_payout', 'marketplace_commissions_amount', 'marketplace_commission_payout', 'total_commission_payout', 'total_paid', 'balance'] as $c) { $t->decimal($c, 14, 2)->default(0); } $t->string('status')->nullable(); $t->timestamp('digest_notified_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->string('status')->nullable(); $t->softDeletes(); $t->timestamps(); });

        DB::table('users')->insert([
            ['id' => 1, 'first_name' => 'Admin', 'role' => USER_ROLE_ADMIN, 'owner_user_id' => null, 'contact_number' => null],
            ['id' => 10, 'first_name' => 'Olive', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null, 'contact_number' => null],
            ['id' => 11, 'first_name' => 'Otto', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null, 'contact_number' => null],
            ['id' => 20, 'first_name' => 'Tina', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10, 'contact_number' => '0712345678'],
        ]);
        DB::table('owners')->insert([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => 11]]);
        DB::table('product_categories')->insert([
            ['id' => 1, 'name' => 'Gas', 'base_commission' => 5, 'affiliate_commission' => 10],
            ['id' => 2, 'name' => 'Beauty', 'base_commission' => 12, 'affiliate_commission' => 20],
        ]);
        DB::table('packages')->insert(['id' => 1, 'is_default' => 1, 'commission_markup' => 0, 'commission_discount' => 0]);
        DB::table('products')->insert([
            ['id' => 1, 'owner_user_id' => 1, 'product_category_id' => 1, 'name' => 'Gas 6kg', 'price' => 1000],
            ['id' => 2, 'owner_user_id' => 1, 'product_category_id' => 2, 'name' => 'Lotion', 'price' => 1000],
            ['id' => 3, 'owner_user_id' => 2, 'product_category_id' => 2, 'name' => 'Otto\'s TV', 'price' => 50000],
        ]);

        $this->incidents = [];
        $test = $this;
        app()->instance(\App\Services\SystemIncidentService::class, new class($test) extends \App\Services\SystemIncidentService {
            public function __construct(private $test) {}
            public function report(string $type, string $severity, string $title, string $message = '', array $context = [], ?string $dedupKey = null, int $alertThreshold = 1, ?int $escalateToCriticalAt = null): ?\App\Models\SystemIncident
            {
                $this->test->recordIncident($title, $dedupKey ?: $type);
                return null;
            }
        });
    }

    public function recordIncident(string $title, string $key): void
    {
        $this->incidents[$key] = $title;
    }

    /** An order Tina placed with Olive: items as [productId => qty]. */
    protected function order(array $state = [], array $items = [1 => 1], ?float $amount = null): ProductOrder
    {
        $amount ??= array_sum(array_map(fn ($id, $q) => (float) DB::table('products')->where('id', $id)->value('price') * $q, array_keys($items), $items));
        $order = ProductOrder::create($state + ['user_id' => 20, 'gateway_id' => 7, 'amount' => $amount, 'subtotal' => $amount, 'total' => $amount, 'transaction_amount' => $amount]);
        foreach ($items as $id => $q) {
            DB::table('product_order_items')->insert(['product_order_id' => $order->id, 'product_id' => $id, 'quantity' => $q]);
        }

        return $order->fresh();
    }

    protected function as(int $userId): void
    {
        $this->actingAs(User::find($userId));
    }

    protected function body($response): array
    {
        return method_exists($response, 'getData') ? (array) $response->getData(true) : [];
    }

}
