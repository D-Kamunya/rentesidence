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

    use ShopAndPlanTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShopAndPlanTables();
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────



    private function stkResult(string $type, int $id, string $checkoutId, int $resultCode = 0)
    {
        return $this->postJson('/api/payment/confirm?type=' . $type . '&id=' . $id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => $resultCode, 'CheckoutRequestID' => $checkoutId,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TSTPAID01']]],
        ]]]);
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

    /**
     * Round 2 pass 2 (2026-12-27): if recording the payment fails, the payer's page must never say "Payment
     * failed" (they paid, and would pay again). It says it is being recorded; the order stays pending for
     * reconcile, and the alert is raised. Both page paths: the Pusher one and the plain verify one.
     */
    public function test_rent_a_recording_failure_on_the_payers_page_says_being_recorded_never_failed(): void
    {
        \Illuminate\Support\Facades\Schema::hasTable('system_incidents') || \Illuminate\Support\Facades\Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });
        DB::statement("CREATE TRIGGER ledger_fails BEFORE INSERT ON wallet_transactions BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->safaricomSays(['ResultCode' => '0']);

        foreach (['&callback=1&stk_success=1', ''] as $i => $path) {
            $order = $this->pendingOrder(3, 'ws_CO_PAGE_' . $i);
            $r = $this->get('/payment/verify?id=' . $order->id . '&gateway=mpesa' . $path . '&payment_token=tok-ws_CO_PAGE_' . $i);

            $r->assertRedirect();
            $r->assertSessionMissing('error');
            $r->assertSessionHas('info');
            $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status, 'left for reconcile');
            $this->assertSame(1, \App\Models\SystemIncident::where('title', 'Rent payment confirmed but not recorded yet')->where('context->order_id', $order->id)->count());
        }
        $this->assertSame(0, $this->walletCredits());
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

    /** Round 2 pass 2: a shop recording failure on the buyer's page says "being recorded", on both page paths. */
    public function test_marketplace_a_recording_failure_on_the_buyers_page_says_being_recorded_never_failed(): void
    {
        \Illuminate\Support\Facades\Schema::hasTable('system_incidents') || \Illuminate\Support\Facades\Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });
        $this->mock(\App\Services\CommissionService::class)->shouldReceive('holdOnPayment')->andThrow(new \RuntimeException('disk full'));
        $this->safaricomSays(['ResultCode' => '0']);

        foreach (['&callback=1&stk_success=1', ''] as $i => $path) {
            $order = $this->pendingProductOrder('ws_CO_PROD_P' . $i);
            $r = $this->actingAs(\App\Models\User::find(31))->get('/payment/products/verify?id=' . $order->id . '&gateway=mpesa' . $path);

            $r->assertRedirect();
            $r->assertSessionMissing('error');
            $r->assertSessionHas('info');
            $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status, 'left for reconcile');
        }
        $this->assertSame(2, \App\Models\SystemIncident::where('title', 'Shop payment confirmed but not recorded yet')->count());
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

    /** Round 2 pass 2 (2026-12-27): the STK send's answer was lost (no reference stored); the signed callback still activates, once. */
    public function test_subscription_paid_after_the_send_answer_was_lost_activates_once(): void
    {
        $order = $this->pendingSubscriptionOrder();
        DB::table('subscription_orders')->where('id', $order->id)->update(['payment_id' => null]);

        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_LOST');
        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_LOST');

        $this->assertSame([ORDER_PAYMENT_STATUS_PAID, 'ws_CO_SUB_LOST'], [(int) $order->fresh()->payment_status, $order->fresh()->payment_id]);
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
    }

    /**
     * Round 2 pass 2: the affiliate commission and the referral reward are booked INSIDE the plan's settlement
     * (a crash after the commit used to lose them for good), each in its own savepoint, and a failure is
     * reported while the plan stays active.
     */
    public function test_subscription_side_steps_commit_with_the_plan_and_a_failure_is_reported(): void
    {
        \Illuminate\Support\Facades\Schema::hasTable('system_incidents') || \Illuminate\Support\Facades\Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });
        $levels = [];
        $this->mock(\App\Services\AffiliateCommissionService::class)->shouldReceive('handleSubscriptionPayment')->andReturnUsing(function () use (&$levels) {
            $levels[] = DB::transactionLevel();
            DB::table('notifications')->insert(['title' => 'half-written commission', 'user_id' => 999]);
            throw new \RuntimeException('ledger locked');
        });
        $this->mock(\App\Services\LandlordReferralService::class)->shouldReceive('confirmForOwnerUser')->andReturnUsing(function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });
        $order = $this->pendingSubscriptionOrder();

        $this->stkResult('subscription', $order->id, 'ws_CO_SUB_1');

        $this->assertSame([2, 2], $levels, 'both run inside the claim (1) and their own savepoint (2)');
        $this->assertSame(1, $this->activePlansFor(self::OWNER), 'the plan stands');
        $this->assertSame(0, DB::table('notifications')->where('user_id', 999)->count(), 'the half-done step was undone');
        $this->assertSame('Affiliate subscription commission failed after a plan payment', \App\Models\SystemIncident::sole()->title);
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
        $this->actingAs(\App\Models\User::find(self::$OTHER_OWNER))
            ->get('/payment/subscription/verify?id=' . $order->id . '&gateway=mpesa');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
        $this->assertSame(0, DB::table('owner_packages')->where('user_id', self::$OTHER_OWNER)->count());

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

    // ── early renewal ──────────────────────────────────────────────────────────────────────────

    private function livePlan(int $packageId, int $daysLeft, array $extra = []): void
    {
        DB::table('owner_packages')->insert(array_merge([
            'user_id' => self::OWNER, 'package_id' => $packageId, 'pricing_model' => 'subscription', 'is_trail' => 0,
            'monthly_price' => 2500, 'yearly_price' => 25000, // the plan snapshot always records what was paid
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
