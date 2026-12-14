<?php

namespace Tests\Feature\Payment;

use App\Models\ProductOrder;
use App\Models\SubscriptionOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace + subscription tables and fixtures on top of RentPaymentTestCase, shared by the STK
 * fallback and reconciler tests. Integer payment_status columns, as in production (the old code
 * compared them with ===).
 */
trait ShopAndPlanTables
{
    protected static int $OTHER_OWNER = 11;

    protected function createShopAndPlanTables(): void
    {

        Schema::create('product_orders', function ($t) {
            $t->id();
            $t->unsignedTinyInteger('payment_status')->default(0); // an integer column, as in production
            foreach (['order_id', 'user_id', 'gateway_id', 'payment_id', 'transaction_id',
                'mpesa_transaction_code', 'settlement_status', 'amount', 'gateway_currency'] as $c) {
                $t->string($c)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('product_order_items', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_order_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->integer('quantity')->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('products', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->decimal('price', 14, 2)->default(0), $t->softDeletes(), $t->timestamps()]);

        Schema::create('subscription_orders', function ($t) {
            $t->id();
            $t->unsignedTinyInteger('payment_status')->default(0);
            $t->string('change_type', 16)->nullable();
            $t->dateTime('period_end_at')->nullable();
            $t->decimal('credit_amount', 12, 2)->nullable();
            foreach (['user_id', 'package_id', 'gateway_id', 'payment_id', 'transaction_id', 'mpesa_transaction_code',
                'duration_type', 'quantity', 'amount', 'transaction_amount', 'infra_amount', 'gateway_currency',
                'package_type', 'pricing_model', 'system_currency', 'subtotal', 'total', 'conversion_rate', 'bank_id', 'bank_name',
                'bank_account_number', 'deposit_by', 'deposit_slip_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('packages', function ($t) {
            $t->id();
            $t->unsignedTinyInteger('status')->default(1);   // integers, as in production (compared with ===)
            $t->unsignedTinyInteger('is_trail')->default(0);
            foreach (['name', 'type', 'pricing_model', 'max_unit', 'max_maintainer', 'max_property', 'max_tenant', 'max_invoice',
                'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price',
                'per_yearly_price', 'monthly_sms_credits'] as $c) {
                $t->string($c)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        // setUserPackage writes the full plan snapshot.
        Schema::drop('owner_packages');
        Schema::create('owner_packages', function ($t) {
            $t->id();
            foreach (['user_id', 'package_id', 'package_type', 'pricing_model', 'quantity', 'name', 'max_maintainer', 'max_property',
                'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price',
                'yearly_price', 'per_monthly_price', 'per_yearly_price', 'order_id', 'is_trail', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('start_date')->nullable();
            $t->dateTime('end_date')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        DB::table('users')->insert(['id' => self::$OTHER_OWNER, 'first_name' => 'Other', 'email' => 'o@x.test', 'role' => USER_ROLE_OWNER]);
        DB::table('packages')->insert(['id' => 5, 'name' => 'Growth', 'pricing_model' => 'subscription', 'max_unit' => 100, 'status' => ACTIVE, 'is_trail' => 0]);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::PLATFORM, 'gateway_id' => 3, 'currency' => 'KES', 'conversion_rate' => 1]);
    }

    protected function pendingProductOrder(string $checkoutId = 'ws_CO_PROD_1'): ProductOrder
    {
        $id = DB::table('product_orders')->insertGetId(['order_id' => 'ORDERIDTEST', 'user_id' => 31, 'gateway_id' => 7,
            'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => $checkoutId, 'amount' => 500, 'gateway_currency' => 'KES']);
        $productId = DB::table('products')->insertGetId(['owner_user_id' => 1, 'price' => 500]);
        DB::table('product_order_items')->insert(['product_order_id' => $id, 'product_id' => $productId, 'quantity' => 1]);

        return ProductOrder::find($id);
    }

    protected function pendingSubscriptionOrder(string $checkoutId = 'ws_CO_SUB_1', int $packageId = 5): SubscriptionOrder
    {
        $id = DB::table('subscription_orders')->insertGetId(['user_id' => self::OWNER, 'package_id' => $packageId, 'gateway_id' => 3,
            'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => $checkoutId, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY,
            'quantity' => 1, 'amount' => 2500, 'transaction_amount' => 2500, 'gateway_currency' => 'KES']);

        return SubscriptionOrder::find($id);
    }

    protected function safaricomSays(array $queryResponse, int $status = 200): void
    {
        Http::fake([
            '*/oauth/*'          => Http::response(['access_token' => 't']),
            '*/stkpushquery/*'   => Http::response($queryResponse, $status),
            '*'                  => Http::response([], 500),
        ]);
    }

    protected function activePlansFor(int $userId): int
    {
        return DB::table('owner_packages')->where('user_id', $userId)->where('status', ACTIVE)->count();
    }
}
