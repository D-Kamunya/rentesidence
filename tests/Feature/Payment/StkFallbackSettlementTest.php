<?php

namespace Tests\Feature\Payment;

use App\Jobs\SendSellerDispatchAlertJob;
use App\Models\ProductOrder;
use App\Models\SubscriptionOrder;
use App\Services\Payment\ProductOrderSettler;
use App\Services\Payment\SubscriptionOrderSettler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The STK verify fallback, switched on (2026-12-14).
 *
 * Until now mpesaStkConfirmed() could never answer true (it needed a logged-in landlord gateway and
 * a currency), so a payment whose Safaricom callback got lost stayed "pending" although the payer
 * had paid. It now asks Safaricom with the platform credentials. That is only safe because EVERY
 * path that settles an order claims it atomically, so these tests pin down, per order type:
 *  - the fallback really settles when Safaricom says paid, and only then;
 *  - callback + fallback (either order, or a repeated callback) settle exactly once;
 *  - the browser's own "declined" flag can't cancel an order (a public URL, client-set);
 *  - a subscription is activated for the order's owner, never for whoever is logged in.
 */
class StkFallbackSettlementTest extends RentPaymentTestCase
{
    private const OTHER_OWNER = 11;

    protected function setUp(): void
    {
        parent::setUp();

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
            foreach (['user_id', 'package_id', 'gateway_id', 'payment_id', 'transaction_id', 'mpesa_transaction_code',
                'duration_type', 'quantity', 'amount', 'transaction_amount', 'infra_amount', 'gateway_currency'] as $c) {
                $t->string($c)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('packages', function ($t) {
            $t->id();
            foreach (['name', 'type', 'pricing_model', 'max_unit', 'max_maintainer', 'max_property', 'max_tenant', 'max_invoice',
                'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price',
                'per_yearly_price', 'is_trail', 'monthly_sms_credits', 'status'] as $c) {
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

        DB::table('users')->insert(['id' => self::OTHER_OWNER, 'first_name' => 'Other', 'email' => 'o@x.test', 'role' => USER_ROLE_OWNER]);
        DB::table('packages')->insert(['id' => 5, 'name' => 'Growth', 'pricing_model' => 'subscription', 'max_unit' => 100, 'status' => ACTIVE, 'is_trail' => 0]);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::PLATFORM, 'gateway_id' => 3, 'currency' => 'KES', 'conversion_rate' => 1]);
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────

    private function pendingProductOrder(string $checkoutId = 'ws_CO_PROD_1'): ProductOrder
    {
        $id = DB::table('product_orders')->insertGetId(['order_id' => 'ORDERIDTEST', 'user_id' => 31, 'gateway_id' => 7,
            'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => $checkoutId, 'amount' => 500, 'gateway_currency' => 'KES']);
        $productId = DB::table('products')->insertGetId(['owner_user_id' => 1, 'price' => 500]);
        DB::table('product_order_items')->insert(['product_order_id' => $id, 'product_id' => $productId, 'quantity' => 1]);

        return ProductOrder::find($id);
    }

    private function pendingSubscriptionOrder(string $checkoutId = 'ws_CO_SUB_1', int $packageId = 5): SubscriptionOrder
    {
        $id = DB::table('subscription_orders')->insertGetId(['user_id' => self::OWNER, 'package_id' => $packageId, 'gateway_id' => 3,
            'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => $checkoutId, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY,
            'quantity' => 1, 'amount' => 2500, 'transaction_amount' => 2500, 'gateway_currency' => 'KES']);

        return SubscriptionOrder::find($id);
    }

    private function stkResult(string $type, int $id, string $checkoutId, int $resultCode = 0)
    {
        return $this->postJson('/api/payment/confirm?type=' . $type . '&id=' . $id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => $resultCode, 'CheckoutRequestID' => $checkoutId,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TSTPAID01']]],
        ]]]);
    }

    private function safaricomSays(array $queryResponse, int $status = 200): void
    {
        Http::fake([
            '*/oauth/*'          => Http::response(['access_token' => 't']),
            '*/stkpushquery/*'   => Http::response($queryResponse, $status),
            '*'                  => Http::response([], 500),
        ]);
    }

    private function activePlansFor(int $userId): int
    {
        return DB::table('owner_packages')->where('user_id', $userId)->where('status', ACTIVE)->count();
    }

    // ── the confirmation itself ────────────────────────────────────────────────────────────────

    public function test_the_fallback_confirms_a_payment_safaricom_reports_paid(): void
    {
        $this->safaricomSays(['ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.']);
        $this->assertTrue(mpesaStkConfirmed('ws_CO_ANY'));
    }

    public function test_the_fallback_says_no_while_unpaid_cancelled_or_unreachable(): void
    {
        $this->safaricomSays(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed']);
        $this->assertFalse(mpesaStkConfirmed('ws_CO_ANY'), 'still processing is not paid');

        $this->safaricomSays(['ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user']);
        $this->assertFalse(mpesaStkConfirmed('ws_CO_ANY'), 'cancelled is not paid');

        $this->safaricomSays([], 500);
        $this->assertFalse(mpesaStkConfirmed('ws_CO_ANY'), 'an error is not paid');

        $this->assertFalse(mpesaStkConfirmed(null));
        $this->assertFalse(mpesaStkConfirmed(''));
    }

    // ── rent: a lost callback is now recovered by the payer's own page ─────────────────────────

    public function test_rent_paid_but_callback_lost_settles_from_the_payers_page_even_as_a_guest(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingOrder(3);

        // A guest on the instant-pay link: the old fallback could never confirm this.
        $this->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&callback=1&stk_success=1&payment_token=tok-ws_CO_TEST_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame(1, $this->walletCredits());

        // The late callback then arrives: nothing is credited twice.
        $this->stkCallback($order);
        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001);
    }

    public function test_rent_the_page_settles_nothing_while_safaricom_has_not_confirmed(): void
    {
        $this->safaricomSays(['errorCode' => '500.001.1001']);
        $order = $this->pendingOrder(3);

        $this->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&callback=1&stk_success=1&payment_token=tok-ws_CO_TEST_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    // ── marketplace ────────────────────────────────────────────────────────────────────────────

    public function test_marketplace_two_paths_racing_hold_and_alert_once(): void
    {
        $order = $this->pendingProductOrder();
        $callbackCopy = ProductOrder::find($order->id);
        $browserCopy  = ProductOrder::find($order->id);
        $settler = app(ProductOrderSettler::class);

        $this->assertTrue($settler->settle($callbackCopy, 'ws_CO_PROD_1', 'TSTPAID01'));
        $this->assertFalse($settler->settle($browserCopy));

        $fresh = $order->fresh();
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $fresh->payment_status);
        $this->assertSame(SETTLEMENT_STATUS_HELD, $fresh->settlement_status);
        $this->assertSame('TSTPAID01', $fresh->mpesa_transaction_code); // the loser didn't overwrite the winner
        Bus::assertDispatchedTimes(SendSellerDispatchAlertJob::class, 1);
        $this->assertSame(1, DB::table('notifications')->where('user_id', 31)->count());
        $this->assertSame(0, $this->walletCredits()); // escrow: nothing credited until release
    }

    public function test_marketplace_a_repeated_callback_settles_once(): void
    {
        $order = $this->pendingProductOrder();

        $this->stkResult('ProductOrder', $order->id, 'ws_CO_PROD_1');
        $this->stkResult('ProductOrder', $order->id, 'ws_CO_PROD_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        Bus::assertDispatchedTimes(SendSellerDispatchAlertJob::class, 1);
        $this->assertSame(1, DB::table('notifications')->where('user_id', 31)->count());
    }

    public function test_marketplace_the_page_wins_then_the_callback_changes_nothing(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingProductOrder();

        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/products/verify?id=' . $order->id . '&gateway=mpesa&callback=1&stk_success=1');
        $this->stkResult('ProductOrder', $order->id, 'ws_CO_PROD_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        Bus::assertDispatchedTimes(SendSellerDispatchAlertJob::class, 1);
    }

    public function test_marketplace_the_browsers_declined_flag_cannot_cancel_a_payment_that_went_through(): void
    {
        $order = $this->pendingProductOrder();

        // Anyone can open this public URL with stk_success=0.
        $this->get('/payment/products/verify?id=' . $order->id . '&gateway=mpesa&callback=1&stk_success=0');
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);

        // Safaricom's real callback then says paid, and it is recorded.
        $this->stkResult('ProductOrder', $order->id, 'ws_CO_PROD_1');
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
    }

    public function test_marketplace_a_cancelled_order_is_never_revived(): void
    {
        $order = $this->pendingProductOrder();
        DB::table('product_orders')->where('id', $order->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);

        $this->assertFalse(app(ProductOrderSettler::class)->settle($order->fresh()));
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        Bus::assertNotDispatched(SendSellerDispatchAlertJob::class);
    }

    // ── subscriptions ──────────────────────────────────────────────────────────────────────────

    public function test_subscription_a_repeated_callback_activates_one_plan_and_notifies_once(): void
    {
        $order = $this->pendingSubscriptionOrder();

        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_1');
        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, DB::table('owner_packages')->where('user_id', self::OWNER)->count());
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
        $this->assertSame(1, DB::table('notifications')->where('user_id', self::OWNER)->count());
        $this->assertSame('TSTPAID01', $order->fresh()->mpesa_transaction_code);
    }

    public function test_subscription_two_paths_racing_activate_once(): void
    {
        $order = $this->pendingSubscriptionOrder();
        $settler = app(SubscriptionOrderSettler::class);

        $this->assertTrue($settler->settle(SubscriptionOrder::find($order->id), 'ws_CO_SUB_1', 'TSTPAID01'));
        $this->assertFalse($settler->settle(SubscriptionOrder::find($order->id)));

        $this->assertSame(1, DB::table('owner_packages')->where('user_id', self::OWNER)->count());
    }

    public function test_subscription_the_plan_goes_to_the_paying_owner_not_whoever_opens_the_verify_link(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingSubscriptionOrder();

        // Another owner opens the public verify URL with this order's id before the callback lands.
        $this->actingAs(\App\Models\User::find(self::OTHER_OWNER))
            ->get('/payment/subscription/verify?id=' . $order->id . '&gateway=mpesa');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
        $this->assertSame(0, DB::table('owner_packages')->where('user_id', self::OTHER_OWNER)->count());

        // And the late callback adds nothing.
        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_1');
        $this->assertSame(1, DB::table('owner_packages')->where('user_id', self::OWNER)->count());
    }

    public function test_subscription_a_failed_activation_leaves_the_order_pending_for_a_retry(): void
    {
        $order = $this->pendingSubscriptionOrder('ws_CO_SUB_1', 999); // package missing → activation throws

        try {
            app(SubscriptionOrderSettler::class)->settle($order);
            $this->fail('expected the activation to throw');
        } catch (\RuntimeException $e) {
        }

        // The claim rolled back with the activation: a callback retry can still settle it.
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(0, DB::table('owner_packages')->count());
    }

    public function test_subscription_the_mobile_api_verify_gives_the_plan_to_the_paying_owner(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingSubscriptionOrder();

        // Public route, no session: auth()->id() was null here, so the paid plan was attached to nobody.
        $this->get('/api/payment-subscription/verify?id=' . $order->id);

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
        $this->assertSame(0, DB::table('owner_packages')->whereNull('user_id')->count());
    }

    // ── early renewal ──────────────────────────────────────────────────────────────────────────

    private function livePlan(int $packageId, int $daysLeft, array $extra = []): void
    {
        DB::table('owner_packages')->insert(array_merge([
            'user_id' => self::OWNER, 'package_id' => $packageId, 'pricing_model' => 'subscription', 'is_trail' => 0,
            'status' => ACTIVE, 'start_date' => now()->subDays(30 - $daysLeft), 'end_date' => now()->addDays($daysLeft),
        ], $extra));
    }

    private function liveEndDate(): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse(DB::table('owner_packages')->where('user_id', self::OWNER)->where('status', ACTIVE)->value('end_date'));
    }

    public function test_renewing_the_same_plan_early_keeps_the_days_already_paid_for(): void
    {
        $this->livePlan(5, 3); // renew opens 3 days before expiry
        app(SubscriptionOrderSettler::class)->settle($this->pendingSubscriptionOrder());

        $this->assertSame(1, $this->activePlansFor(self::OWNER));
        $this->assertSame(33, now()->startOfDay()->diffInDays($this->liveEndDate()->startOfDay())); // 3 left + 30 bought
    }

    public function test_switching_to_a_different_plan_or_leaving_a_trial_carries_nothing(): void
    {
        DB::table('packages')->insert(['id' => 6, 'name' => 'Starter', 'pricing_model' => 'subscription', 'status' => ACTIVE, 'is_trail' => 0]);
        $this->livePlan(6, 3);
        app(SubscriptionOrderSettler::class)->settle($this->pendingSubscriptionOrder('ws_CO_SUB_A'));
        $this->assertSame(30, now()->startOfDay()->diffInDays($this->liveEndDate()->startOfDay()));

        DB::table('owner_packages')->delete();
        $this->livePlan(5, 10, ['is_trail' => 1]);
        app(SubscriptionOrderSettler::class)->settle($this->pendingSubscriptionOrder('ws_CO_SUB_B'));
        $this->assertSame(30, now()->startOfDay()->diffInDays($this->liveEndDate()->startOfDay()));
    }

    public function test_renewing_after_the_plan_ended_starts_from_today(): void
    {
        $this->livePlan(5, -4); // lapsed 4 days ago (grace)
        app(SubscriptionOrderSettler::class)->settle($this->pendingSubscriptionOrder());

        $this->assertSame(30, now()->startOfDay()->diffInDays($this->liveEndDate()->startOfDay())); // no back-billing, no carry
    }
}
