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
 * Money-routing sweep (2026-12-10): where a rent payment's money went is fixed by the gateway its
 * order was placed on (the platform's rent gateway vs the owner's own till) — never by a request
 * flag, never by the owner's plan at callback time.
 *
 * Old bugs these pin down:
 *  - verify() trusted `is_rent_transaction` from the browser URL, so a forged =1 on a payment into
 *    an owner's OWN till credited that owner's Centresidence wallet with money we never received;
 *  - the STK callback re-read the owner's CURRENT plan, so a plan switch mid-STK credited the wallet
 *    for till money, or left platform money uncredited.
 */
class RentRoutingFromOrderTest extends TestCase
{
    private const SECRET = 'server-only-secret-xyz';
    private const OWNER = 10;     // the landlord
    private const PLATFORM = 1;   // owns the platform's rent gateway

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
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 31, 'owner_user_id' => self::OWNER, 'status' => TENANT_STATUS_ACTIVE]);
        DB::table('invoice_types')->insert(['id' => 1, 'name' => 'Rent']);

        Event::fake([\App\Events\MpesaTransactionProcessed::class]);  // the Pusher "transaction processed" broadcast
        Bus::fake();    // owner SMS / emails
    }

    /** One unpaid rent invoice + its pending order on the given gateway. */
    private function pendingOrder(int $gatewayId, string $checkoutId = 'ws_CO_TEST_1'): Order
    {
        $invoiceId = DB::table('invoices')->insertGetId(['owner_user_id' => self::OWNER, 'tenant_id' => 1, 'status' => INVOICE_STATUS_PENDING,
            'amount' => 10000, 'month' => 'December', 'invoice_no' => 'INV-1', 'name' => 'December', 'payment_token' => 'tok-' . $checkoutId]);
        DB::table('invoice_items')->insert(['invoice_id' => $invoiceId, 'invoice_type_id' => 1, 'amount' => 10000]);
        $orderId = DB::table('orders')->insertGetId(['invoice_id' => $invoiceId, 'user_id' => 31, 'gateway_id' => $gatewayId,
            'payment_status' => INVOICE_STATUS_PENDING, 'payment_id' => $checkoutId, 'amount' => 10000, 'total' => 10000,
            'subtotal' => 10000, 'transaction_amount' => 10000, 'gateway_currency' => 'KES']);

        return Order::find($orderId);
    }

    private function ownerPlanIs(string $pricingModel): void
    {
        DB::table('owner_packages')->insert(['user_id' => self::OWNER, 'status' => 1, 'pricing_model' => $pricingModel]);
    }

    private function walletCredits(): int
    {
        return DB::table('wallet_transactions')->count();
    }

    private function stkCallback(Order $order)
    {
        return $this->postJson('/api/payment/confirm?type=RentPayment&id=' . $order->id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => 0, 'CheckoutRequestID' => $order->payment_id,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC']]],
        ]]]);
    }

    private function safaricomSaysPaid(): void
    {
        Http::fake([
            '*/oauth/*' => Http::response(['access_token' => 't']),
            '*/stkpushquery/*' => Http::response(['ResultCode' => '0', 'ResultDesc' => 'paid']),
            '*' => Http::response([], 500),
        ]);
    }

    public function test_routing_is_read_from_the_orders_gateway(): void
    {
        $this->assertTrue($this->pendingOrder(3, 'a')->isPlatformRoutedRent());
        $this->assertFalse($this->pendingOrder(7, 'b')->isPlatformRoutedRent());
    }

    public function test_the_callback_never_credits_the_wallet_for_money_paid_into_the_owners_own_till(): void
    {
        $this->ownerPlanIs('transaction'); // the owner switched to transaction mode while the STK was in flight
        $order = $this->pendingOrder(7);

        $this->stkCallback($order);

        $this->assertSame(INVOICE_STATUS_PAID, (int) $order->fresh()->payment_status); // the rent is still recorded as paid
        $this->assertSame(0, $this->walletCredits());                                  // …but nobody is paid twice
    }

    public function test_the_callback_credits_the_owner_for_platform_money_even_after_a_plan_switch(): void
    {
        $this->ownerPlanIs('subscription'); // switched away from transaction mode mid-STK
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);

        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001); // 10,000 − 1%
    }

    public function test_a_forged_platform_flag_on_the_verify_page_credits_nothing_for_till_money(): void
    {
        $this->safaricomSaysPaid();         // the tenant genuinely paid — into the owner's own till
        $order = $this->pendingOrder(7);

        // A logged-in tenant session (an owner controls their tenants' logins); guests never reach
        // this path's settlement (it needs the session's owner to build the gateway).
        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1&is_rent_transaction=1');

        $this->assertSame(INVOICE_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_forged_owner_flag_on_the_verify_page_cannot_withhold_the_owners_platform_money(): void
    {
        $this->safaricomSaysPaid();
        $order = $this->pendingOrder(3);

        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1&is_rent_transaction=0');

        $this->assertSame(1, $this->walletCredits());
    }

    // ── Exactly-once settlement (RentOrderSettler, 2026-12-10) ─────────────────────────────────

    public function test_two_paths_racing_on_the_same_paid_order_credit_the_owner_once(): void
    {
        $order = $this->pendingOrder(3);
        // Both paths loaded the order while it was still pending (the old check-then-save race).
        $callbackCopy = Order::find($order->id);
        $browserCopy  = Order::find($order->id);
        $settler = app(\App\Services\Payment\RentOrderSettler::class);

        $this->assertTrue($settler->settle($callbackCopy, 'ws_CO_TEST_1', 'TST123ABC'));
        $this->assertFalse($settler->settle($browserCopy));            // lost the claim: changes nothing

        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001);
        $this->assertSame('TST123ABC', $order->fresh()->mpesa_transaction_code); // the loser didn't overwrite the winner
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
    }

    public function test_a_repeated_callback_settles_and_notifies_once(): void
    {
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);
        $this->stkCallback($order);   // Safaricom retry

        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->count());
        Event::assertDispatchedTimes(\App\Events\MpesaTransactionProcessed::class, 1);
    }

    public function test_an_order_credited_before_the_settler_existed_is_never_credited_again(): void
    {
        $order = $this->pendingOrder(3);
        DB::table('wallet_transactions')->insert(['invoice_order_id' => $order->id, 'type' => 'credit', 'net_amount' => 9900]);

        app(\App\Services\Payment\RentOrderSettler::class)->settle($order);

        $this->assertSame(1, $this->walletCredits());
    }

    public function test_the_callback_winning_first_leaves_the_verify_page_nothing_to_do(): void
    {
        $this->safaricomSaysPaid();
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);
        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1');

        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->count());
    }
}
