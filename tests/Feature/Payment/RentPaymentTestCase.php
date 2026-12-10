<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Shared schema for the rent-payment money tests: an owner (10) with their own till gateway (7) and
 * M-Pesa account (9), the platform's rent gateway (3, owned by admin 1), and a tenant (1 / user 31).
 */
abstract class RentPaymentTestCase extends TestCase
{
    protected const SECRET = 'server-only-secret-xyz';
    protected const OWNER = 10;     // the landlord
    protected const PLATFORM = 1;   // owns the platform's rent gateway

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.rr_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'rr_sqlite', 'centresidence.enabled' => false, 'mpesa.environment' => 'sandbox']);
        DB::purge('rr_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        $mk = function (string $table, array $cols, bool $soft = true) {
            Schema::create($table, function ($t) use ($cols, $soft) {
                $t->id();
                foreach ($cols as $c) {
                    $t->string($c)->nullable();
                }
                if ($soft) {
                    $t->softDeletes();
                }
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'last_name', 'email', 'contact_number', 'role', 'owner_user_id', 'status']);
        $mk('settings', ['option_key', 'option_value'], false);
        $mk('languages', ['name', 'code', 'default']);
        $mk('gateways', ['owner_user_id', 'slug', 'title', 'status']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status']);
        $mk('invoices', ['owner_user_id', 'tenant_id', 'property_id', 'property_unit_id', 'status', 'amount', 'month',
            'due_date', 'invoice_no', 'name', 'order_id', 'payment_token', 'payment_token_expires_at']);
        $mk('invoice_items', ['invoice_id', 'invoice_type_id', 'amount'], false);
        $mk('invoice_types', ['name']);
        $mk('orders', ['invoice_id', 'user_id', 'gateway_id', 'payment_status', 'payment_id', 'transaction_id', 'amount',
            'total', 'subtotal', 'transaction_amount', 'gateway_currency', 'mpesa_transaction_code']);
        $mk('gateway_currencies', ['owner_user_id', 'gateway_id', 'currency', 'conversion_rate']);
        $mk('mpesa_accounts', ['label', 'account_type', 'gateway_id', 'owner_user_id', 'paybill', 'till_number', 'status', 'account_name', 'passkey', 'applies_to_all']);
        $mk('properties', ['owner_user_id', 'name']);
        $mk('mpesa_account_property', ['mpesa_account_id', 'property_id', 'owner_user_id'], false);
        $mk('currencies', ['currency_code', 'symbol', 'currency_placement', 'current_currency']);
        $mk('house_hunt_applications', ['move_in_invoice_id', 'status']);
        $mk('notifications', ['title', 'body', 'url', 'image', 'user_id', 'sender_id', 'view_status']);
        $mk('owner_packages', ['user_id', 'status', 'pricing_model', 'package_id']);
        Schema::create('owner_wallets', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->decimal('balance', 14, 2)->default(0), $t->softDeletes(), $t->timestamps()]);
        Schema::create('wallet_transactions', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_wallet_id')->nullable(), $t->unsignedBigInteger('product_order_id')->nullable(), $t->unsignedBigInteger('invoice_order_id')->nullable(), $t->string('transaction_source')->nullable(), $t->decimal('gross_amount', 14, 2)->default(0), $t->decimal('commission_rate', 8, 2)->default(0), $t->decimal('commission_amount', 14, 2)->default(0), $t->decimal('net_amount', 14, 2)->default(0), $t->string('type')->nullable(), $t->text('description')->nullable(), $t->softDeletes(), $t->timestamps()]);

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => (string) ACTIVE]);
        DB::table('settings')->insert(['option_key' => 'b2c_callback_secret', 'option_value' => self::SECRET]);
        config(['settings.send_email_status' => '0']);
        DB::table('users')->insert([
            ['id' => self::PLATFORM, 'first_name' => 'Admin', 'email' => 'a@x.test', 'role' => USER_ROLE_ADMIN, 'contact_number' => null, 'owner_user_id' => null],
            ['id' => self::OWNER, 'first_name' => 'Lan', 'email' => 'l@x.test', 'role' => USER_ROLE_OWNER, 'contact_number' => null, 'owner_user_id' => null],
            ['id' => 31, 'first_name' => 'Tia', 'email' => 't@x.test', 'role' => USER_ROLE_TENANT, 'contact_number' => '0712345678', 'owner_user_id' => self::OWNER],
        ]);
        DB::table('gateways')->insert([
            ['id' => 3, 'owner_user_id' => self::PLATFORM, 'slug' => 'mpesa', 'status' => ACTIVE], // platform rent gateway
            ['id' => 7, 'owner_user_id' => self::OWNER, 'slug' => 'mpesa', 'status' => ACTIVE],    // the owner's own till
        ]);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::OWNER, 'gateway_id' => 7, 'currency' => 'KES', 'conversion_rate' => 1]);
        DB::table('mpesa_accounts')->insert(['id' => 9, 'label' => 'Main till', 'account_type' => 'TILL', 'gateway_id' => 7, 'owner_user_id' => self::OWNER, 'till_number' => '555111', 'status' => ACTIVE, 'passkey' => 'pk', 'applies_to_all' => 1]);
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES ', 'currency_placement' => 'before', 'current_currency' => 'on']);
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 31, 'owner_user_id' => self::OWNER, 'status' => TENANT_STATUS_ACTIVE]);
        DB::table('invoice_types')->insert(['id' => 1, 'name' => 'Rent']);

        Event::fake([\App\Events\MpesaTransactionProcessed::class]);  // the Pusher "transaction processed" broadcast
        Bus::fake();    // owner SMS / emails
    }

    /** One unpaid rent invoice + its pending order on the given gateway. */
    protected function pendingOrder(int $gatewayId, string $checkoutId = 'ws_CO_TEST_1'): Order
    {
        $invoiceId = DB::table('invoices')->insertGetId(['owner_user_id' => self::OWNER, 'tenant_id' => 1, 'status' => INVOICE_STATUS_PENDING,
            'amount' => 10000, 'month' => 'December', 'invoice_no' => 'INV-1', 'name' => 'December', 'payment_token' => 'tok-' . $checkoutId]);
        DB::table('invoice_items')->insert(['invoice_id' => $invoiceId, 'invoice_type_id' => 1, 'amount' => 10000]);
        $orderId = DB::table('orders')->insertGetId(['invoice_id' => $invoiceId, 'user_id' => 31, 'gateway_id' => $gatewayId,
            'payment_status' => INVOICE_STATUS_PENDING, 'payment_id' => $checkoutId, 'amount' => 10000, 'total' => 10000,
            'subtotal' => 10000, 'transaction_amount' => 10000, 'gateway_currency' => 'KES']);

        return Order::find($orderId);
    }

    protected function ownerPlanIs(string $pricingModel): void
    {
        DB::table('owner_packages')->insert(['user_id' => self::OWNER, 'status' => 1, 'pricing_model' => $pricingModel]);
    }

    protected function walletCredits(): int
    {
        return DB::table('wallet_transactions')->count();
    }

    protected function stkCallback(Order $order)
    {
        return $this->postJson('/api/payment/confirm?type=RentPayment&id=' . $order->id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => 0, 'CheckoutRequestID' => $order->payment_id,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC']]],
        ]]]);
    }

    protected function safaricomSaysPaid(): void
    {
        Http::fake([
            '*/oauth/*' => Http::response(['access_token' => 't']),
            '*/stkpushquery/*' => Http::response(['ResultCode' => '0', 'ResultDesc' => 'paid']),
            '*' => Http::response([], 500),
        ]);
    }

}
