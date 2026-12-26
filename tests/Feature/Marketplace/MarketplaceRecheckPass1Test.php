<?php

namespace Tests\Feature\Marketplace;

use App\Http\Controllers\Admin\MarketplaceRefundController;
use App\Http\Controllers\Owner\ProductOrderController as OwnerOrders;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductPaymentController;
use App\Http\Controllers\Tenant\ProductOrderController as TenantOrders;
use App\Http\Requests\CheckoutRequest;
use App\Jobs\SendOrderStatusNotificationJob;
use App\Models\OwnerWallet;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Services\CommissionService;
use App\Services\Payment\ProductOrderSettler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Marketplace recheck, pass 1 (2026-12-26). One test per finding; each failed on the code before the fix.
 *
 * Cast: owner Olive (user 10, owners.id 1) sells; owner Otto (user 11, owners.id 2) has his own shop;
 * tenant Tina (user 20) rents from Olive; admin (user 1).
 */
class MarketplaceRecheckPass1Test extends TestCase
{
    use Concerns\MarketplaceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
    }

    // ── 1. A payment that lands after the order was cancelled ─────────────────────────────────────

    public function test_a_payment_landing_on_a_cancelled_order_is_queued_for_refund_not_lost(): void
    {
        // The prompt went out, then the order was cancelled (reconcile gave up, or the old cancel), then
        // Safaricom's signed callback says the buyer did pay.
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'order_status' => ORDER_STATUS_CANCELLED, 'payment_id' => 'ws_CO_1']);

        $this->assertFalse(app(ProductOrderSettler::class)->settle($order, 'ws_CO_1', 'SGR1ABC'), 'never settled as a sale');

        $o = $order->fresh();
        $this->assertSame('SGR1ABC', $o->mpesa_transaction_code, 'the receipt is kept');
        $this->assertSame(SETTLEMENT_STATUS_HELD, $o->settlement_status, 'the money is on record as received');
        $this->assertSame(REFUND_STATUS_REQUESTED, $o->refund_status, 'and sits in the admin refund queue');
        $this->assertSame(PRODUCT_ORDER_STATUS_REFUND_PENDING, (int) $o->payment_status);
        $this->assertSame(ORDER_STATUS_CANCELLED, (int) $o->order_status, 'the order stays cancelled');
        $this->assertSame(0, DB::table('wallet_transactions')->count(), 'nobody is credited');
        $this->assertNotEmpty($this->incidents, 'admin is alerted');
        $this->assertSame(1, DB::table('notifications')->where('user_id', 20)->count(), 'the buyer is told');
        Bus::assertNotDispatched(\App\Jobs\SendSellerDispatchAlertJob::class);

        // A repeat of the same callback changes nothing.
        $this->assertFalse(app(ProductOrderSettler::class)->settle($order->fresh(), 'ws_CO_1', 'SGR1ABC'));
        $this->assertSame(1, DB::table('notifications')->where('user_id', 20)->count());

        // And the admin can refund it (the money is on record).
        $this->assertTrue(app(CommissionService::class)->moneyReceived($order->fresh()));
    }

    public function test_the_buyer_cannot_cancel_while_their_payment_is_being_confirmed(): void
    {
        $this->as(20);
        $order = $this->order(['payment_id' => 'ws_CO_2']); // pending, prompt out

        $res = (new TenantOrders)->cancel(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);

        // With no prompt out, cancelling works and closes the order on both axes.
        $plain = $this->order();
        (new TenantOrders)->cancel(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $plain->id);
        $this->assertSame([ORDER_PAYMENT_STATUS_CANCELLED, ORDER_STATUS_CANCELLED], [(int) $plain->fresh()->payment_status, (int) $plain->fresh()->order_status]);
    }

    public function test_the_owner_cannot_cancel_while_the_buyer_s_payment_is_being_confirmed(): void
    {
        $this->as(10);
        $order = $this->order(['payment_id' => 'ws_CO_3']);

        $res = (new OwnerOrders)->cancel(Request::create('/', 'POST'), $order->id);

        $this->assertFalse($this->body($res)['status'] ?? false);
        $this->assertSame([ORDER_PAYMENT_STATUS_PENDING, ORDER_STATUS_PENDING], [(int) $order->fresh()->payment_status, (int) $order->fresh()->order_status]);
    }

    // ── 2. One order, one seller: the buyer's own landlord ─────────────────────────────────────────

    private function checkout(array $products): array
    {
        $request = CheckoutRequest::create('/', 'POST', ['products' => $products, 'cartTotal' => 1, 'mpesa_number' => '0712345678']);
        $request->setUserResolver(fn () => auth()->user());

        return $this->body((new ProductPaymentController)->checkout($request));
    }

    public function test_checkout_refuses_another_landlord_s_products(): void
    {
        $this->as(20);

        $res = $this->checkout([['id' => 3, 'quantity' => 1]]);

        $this->assertFalse($res['success']);
        $this->assertStringContainsString('your shop', $res['error']);
        $this->assertSame(0, ProductOrder::count());
    }

    public function test_checkout_refuses_a_cart_mixing_two_shops(): void
    {
        $this->as(20);

        // Cheap item from Olive first: the whole order used to be credited to Olive, Otto's TV included.
        $res = $this->checkout([['id' => 1, 'quantity' => 1], ['id' => 3, 'quantity' => 1]]);

        $this->assertFalse($res['success']);
        $this->assertStringContainsString('your shop', $res['error']);
        $this->assertSame(0, ProductOrder::count());
    }

    public function test_a_product_priced_zero_or_below_can_never_lower_a_cart(): void
    {
        DB::table('products')->insert(['id' => 9, 'owner_user_id' => 1, 'name' => 'Discount', 'price' => -900]);
        $m = new \ReflectionMethod(ProductPaymentController::class, 'computeServerCartTotal');
        $m->setAccessible(true);

        $this->expectException(\Exception::class);
        $m->invoke(new ProductPaymentController, [['id' => 1, 'quantity' => 1], ['id' => 9, 'quantity' => 1]], 100.0);
    }

    public function test_an_owner_cannot_list_a_product_below_one_shilling(): void
    {
        $this->as(10);
        try {
            (new ProductController)->store(Request::create('/', 'POST', ['name' => 'X', 'price' => -5, 'category' => 'c', 'type' => 'product', 'images' => ['a']]));
            $this->fail('a negative price was accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('price', $e->errors());
        }
    }

    // ── 3. Commission per line: a mixed-category cart ─────────────────────────────────────────────

    public function test_each_line_pays_its_own_category_rate(): void
    {
        // Gas 1000 @5% + Lotion 1000 @12% = 50 + 120 = 170, not 5% of 2000 (100).
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD], [1 => 1, 2 => 1]);

        app(CommissionService::class)->releaseSettlement($order->load('orderItems.product'));

        $credit = DB::table('wallet_transactions')->where('type', 'credit')->first();
        $this->assertEqualsWithDelta(170.0, (float) $credit->commission_amount, 0.001);
        $this->assertEqualsWithDelta(1830.0, (float) $credit->net_amount, 0.001);
        $this->assertEqualsWithDelta(1830.0, (float) OwnerWallet::forUser(10)->balance, 0.001);
    }

    public function test_the_price_paid_is_kept_on_the_order_line(): void
    {
        $this->as(20);
        $order = ProductOrder::create(['user_id' => 20, 'gateway_id' => 7, 'transaction_amount' => 2000]);
        (new ProductPaymentController)->addProductOrderItems($order, [['id' => 1, 'quantity' => 2]]);

        // Olive changes her price after the order: the line still says what Tina was charged.
        DB::table('products')->where('id', 1)->update(['price' => 1500]);
        $this->assertEqualsWithDelta(1000.0, (float) DB::table('product_order_items')->value('unit_price'), 0.001);

        // and the commission is worked out on what was charged, not today's price
        $order->forceFill(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD])->save();
        app(CommissionService::class)->releaseSettlement($order->fresh()->load('orderItems.product'));
        $this->assertEqualsWithDelta(100.0, (float) DB::table('wallet_transactions')->value('commission_amount'), 0.001); // 5% of 2000
    }

    public function test_a_later_price_change_does_not_move_a_mixed_cart_s_commission(): void
    {
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD], [1 => 1, 2 => 1]);
        DB::table('product_order_items')->update(['unit_price' => 1000]);
        DB::table('products')->where('id', 1)->update(['price' => 9000]); // gas price raised after the sale

        app(CommissionService::class)->releaseSettlement($order->load('orderItems.product'));

        $this->assertEqualsWithDelta(170.0, (float) DB::table('wallet_transactions')->value('commission_amount'), 0.001);
    }

    public function test_the_owner_cancelling_a_paid_order_queues_the_refund(): void
    {
        $this->as(10);
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD]);

        (new OwnerOrders)->cancel(Request::create('/', 'POST'), $order->id);

        $o = $order->fresh();
        $this->assertSame([PRODUCT_ORDER_STATUS_REFUND_PENDING, REFUND_STATUS_REQUESTED, ORDER_STATUS_CANCELLED], [(int) $o->payment_status, $o->refund_status, (int) $o->order_status]);
        Bus::assertDispatched(SendOrderStatusNotificationJob::class, fn ($job) => str_contains($job->emailData->message, 'refund'));
    }

    public function test_the_affiliate_cut_also_follows_each_line(): void
    {
        DB::table('affiliates')->insert(['id' => 70, 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 70]);
        DB::table('settings')->insert(['option_key' => 'RECURRING_COMMISSION_MONTHS', 'option_value' => '24']);

        // Our 50 on gas pays the affiliate 10% (5); our 120 on lotion pays 20% (24): 29 in all.
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD], [1 => 1, 2 => 1]);
        app(CommissionService::class)->releaseSettlement($order->load('orderItems.product'));

        $this->assertEqualsWithDelta(29.0, (float) DB::table('affiliate_commissions')->where('affiliate_id', 70)->sum('commission_amount'), 0.001);
    }

    // ── 4. Deleting a product must not erase it from orders ───────────────────────────────────────

    public function test_a_deleted_product_still_pays_out_its_held_order(): void
    {
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD]);

        $this->as(10);
        (new ProductController)->destroy(Product::find(1));

        $this->assertNull(Product::find(1), 'gone from the shop');
        $this->assertSame(1, DB::table('product_order_items')->where('product_order_id', $order->id)->count(), 'still on the order');

        // The owner still sees it and still gets paid.
        $this->assertSame(1, ProductOrder::whereHas('orderItems.product', fn ($q) => $q->where('owner_user_id', 1))->count());
        app(CommissionService::class)->releaseSettlement(ProductOrder::with('orderItems.product')->find($order->id));
        $this->assertEqualsWithDelta(950.0, (float) OwnerWallet::forUser(10)->balance, 0.001);

        // and nobody can buy it any more
        $this->as(20);
        $res = $this->checkout([['id' => 1, 'quantity' => 1]]);
        $this->assertFalse($res['success']);
        $this->assertStringContainsString('no longer available', $res['error']);
    }

    // ── 5. Whole shillings: what M-Pesa charges is what the order records ──────────────────────────

    public function test_an_order_with_cents_is_charged_and_recorded_in_whole_shillings(): void
    {
        $this->as(20);
        DB::table('currencies')->insert(['currency_code' => 'KES', 'current_currency' => 'on']);

        $order = (new ProductPaymentController)->placeOrder(999.50, (object) ['id' => 7], (object) ['currency' => 'KES', 'conversion_rate' => 1]);

        $this->assertEqualsWithDelta(1000.0, (float) $order->total, 0.001, 'the STK sends whole shillings, so the order must say 1000');
        $this->assertEqualsWithDelta(1000.0, (float) $order->transaction_amount, 0.001, 'commission and the refund work from this');
        $this->assertEqualsWithDelta(999.50, (float) $order->subtotal, 0.001, 'the goods total is kept');
    }

    // ── 6. Owner cancel of an order whose refund is already asked for ─────────────────────────────

    public function test_owner_cancel_keeps_a_refund_request_refundable(): void
    {
        $this->as(10);
        $order = $this->order(['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'fulfilment_status' => FULFILMENT_DISPATCHED]);

        (new OwnerOrders)->cancel(Request::create('/', 'POST'), $order->id);

        $o = $order->fresh();
        $this->assertSame(PRODUCT_ORDER_STATUS_REFUND_PENDING, (int) $o->payment_status, 'it used to become plain "cancelled" with the money still held');
        $this->assertSame(REFUND_STATUS_REQUESTED, $o->refund_status);
        $this->assertSame(ORDER_STATUS_CANCELLED, (int) $o->order_status);
    }

    public function test_admin_cannot_decline_the_refund_of_an_order_the_owner_cancelled(): void
    {
        // Declining would leave the buyer's money held for ever on an order nobody will deliver.
        $order = $this->order(['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'order_status' => ORDER_STATUS_CANCELLED]);

        (new MarketplaceRefundController)->decline($order->id, app(CommissionService::class));

        $this->assertSame(REFUND_STATUS_REQUESTED, $order->fresh()->refund_status);
    }

    // ── 7. Affiliate reversal follows the affiliate who was paid ──────────────────────────────────

    public function test_a_refund_claws_back_from_the_affiliate_who_earned_it_even_after_reassignment(): void
    {
        DB::table('affiliates')->insert([['id' => 70, 'status' => AFFILIATE_STATUS_ACTIVE], ['id' => 71, 'status' => AFFILIATE_STATUS_ACTIVE]]);
        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 70]);
        DB::table('settings')->insert(['option_key' => 'RECURRING_COMMISSION_MONTHS', 'option_value' => '24']);

        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD], [2 => 1]);
        app(CommissionService::class)->releaseSettlement($order->load('orderItems.product'));
        $earned = (float) DB::table('affiliate_commissions')->where('affiliate_id', 70)->sum('commission_amount');
        $this->assertGreaterThan(0, $earned);

        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 71]); // owner moved to another affiliate

        app(CommissionService::class)->reverseOrderCommission($order->fresh()->load('orderItems.product'));

        $this->assertEqualsWithDelta(0.0, (float) DB::table('affiliate_commissions')->where('affiliate_id', 70)->sum('commission_amount'), 0.001);
        $this->assertSame(0, DB::table('affiliate_commissions')->where('affiliate_id', 71)->count());
    }

    // ── D1. Undelivered orders are never paid out automatically ───────────────────────────────────

    public function test_an_undelivered_order_is_never_auto_released_the_owner_is_reminded_once(): void
    {
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD]);
        ProductOrder::whereKey($order->id)->update(['updated_at' => now()->subDays(10)]);

        $this->artisan('marketplace:auto-release-settlements')->assertSuccessful();
        $this->artisan('marketplace:auto-release-settlements')->assertSuccessful();

        $this->assertSame(SETTLEMENT_STATUS_HELD, $order->fresh()->settlement_status);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', 10)->count(), 'one reminder, not one a day');
        $this->assertNotEmpty($this->incidents);
    }

    public function test_a_delivered_order_still_auto_releases_after_the_window(): void
    {
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'order_status' => ORDER_STATUS_COMPLETED, 'fulfilment_status' => FULFILMENT_DELIVERED, 'delivered_at' => now()->subDays(3)]);

        $this->artisan('marketplace:auto-release-settlements')->assertSuccessful();

        $this->assertSame(SETTLEMENT_STATUS_RELEASED, $order->fresh()->settlement_status);
    }

    // ── D2. Confirming receipt ends self-service refunds ──────────────────────────────────────────

    public function test_after_confirming_receipt_the_buyer_cannot_request_a_refund(): void
    {
        $this->as(20);
        $order = $this->order(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'order_status' => ORDER_STATUS_COMPLETED, 'fulfilment_status' => FULFILMENT_DELIVERED, 'delivered_at' => now()]);
        $json = ['HTTP_ACCEPT' => 'application/json'];

        (new TenantOrders)->confirmReceipt(Request::create('/', 'POST', [], [], [], $json), $order->id);
        $this->assertEqualsWithDelta(950.0, (float) OwnerWallet::forUser(10)->balance, 0.001);

        $res = (new TenantOrders)->requestRefund(Request::create('/', 'POST', [], [], [], $json), $order->id);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertNull($order->fresh()->refund_status);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
    }

    // ── D3. The owner agrees to a refund; only the admin approves it ──────────────────────────────

    public function test_the_owner_agreeing_does_not_tell_the_buyer_it_is_approved(): void
    {
        $this->as(10);
        $order = $this->order(['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED, 'settlement_status' => SETTLEMENT_STATUS_HELD]);

        (new OwnerOrders)->confirmRefund(Request::create('/', 'POST'), $order->id);

        $this->assertNotNull($order->fresh()->refund_seller_agreed_at, 'the admin queue can show "seller agreed"');
        $this->assertSame(REFUND_STATUS_REQUESTED, $order->fresh()->refund_status, 'still the admin\'s call');
        Bus::assertDispatched(SendOrderStatusNotificationJob::class, function ($job) {
            $text = $job->emailData->subject . ' ' . $job->emailData->message;

            return ! str_contains(strtolower($text), 'approved') && str_contains(strtolower($text), 'agreed');
        });
    }
}
