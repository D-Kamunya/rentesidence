<?php

namespace Tests\Feature\Payment;

use App\Jobs\SendSellerDispatchAlertJob;
use App\Models\Order;
use App\Services\Credit\CreditService;
use App\Services\Payment\Reconcile\PaymentReconciler;
use App\Services\Payment\RentBundleService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * payments:reconcile (2026-12-14) — the cure for lost callbacks. Whatever the customer paid for,
 * and whether or not anyone has the page open: a payment still pending after 5 minutes is checked
 * with the provider and settled exactly once (a late callback then changes nothing), closed if the
 * provider says it failed, left alone while the provider is unsure, and raised to an admin ONCE if
 * it stays unresolved for 24 hours.
 */
class PaymentReconcilerTest extends RentPaymentTestCase
{
    use ShopAndPlanTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShopAndPlanTables();
        (require base_path('database/migrations/2026_12_10_000001_create_payment_bundles_table.php'))->up();
        (require base_path('database/migrations/2026_12_14_000001_create_payment_reconciliations_table.php'))->up();
        Schema::table('orders', function ($t) {
            foreach (['system_currency', 'conversion_rate'] as $col) {
                if (! Schema::hasColumn('orders', $col)) {
                    $t->string($col)->nullable();
                }
            }
        });
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('sms_credits')->default(0); $t->unsignedInteger('sms_granted_credits')->default(0);
            $t->unsignedInteger('sms_purchased_credits')->default(0); $t->unsignedInteger('agreement_credits')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_credit_transactions', function ($t) {
            $t->id(); $t->string('bucket', 32); $t->unsignedBigInteger('owner_user_id'); $t->string('type', 24);
            $t->unsignedInteger('quantity'); $t->decimal('amount_paid', 10, 2)->nullable();
            $t->unsignedInteger('balance_before'); $t->unsignedInteger('balance_after');
            $t->string('reference')->nullable(); $t->string('payment_id')->nullable(); $t->string('description')->nullable();
            $t->string('status', 12)->default('success'); $t->timestamps();
        });
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────

    private function startedMinutesAgo(string $table, int $id, int $minutes): void
    {
        DB::table($table)->where('id', $id)->update(['created_at' => now()->subMinutes($minutes)]);
    }

    private function run_(): array
    {
        return app(PaymentReconciler::class)->run();
    }

    private function queries(): int
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), 'stkpushquery'))->count();
    }

    private function noAlertExpected(): void
    {
        $this->mock(\App\Services\SystemIncidentService::class)->shouldNotReceive('report');
    }

    private function bundleOf(array $months): \App\Models\PaymentBundle
    {
        $ids = [];
        foreach ($months as $i => $m) {
            $ids[] = $id = DB::table('invoices')->insertGetId(['owner_user_id' => self::OWNER, 'tenant_id' => 1, 'status' => INVOICE_STATUS_PENDING,
                'amount' => 10000, 'month' => $m, 'due_date' => now()->addDays($i)->toDateString(), 'invoice_no' => 'INV-' . $m, 'name' => $m]);
            DB::table('invoice_items')->insert(['invoice_id' => $id, 'invoice_type_id' => 1, 'amount' => 10000]);
        }
        $svc = app(RentBundleService::class);
        $bundle = $svc->open($svc->select(\App\Models\Tenant::find(1), $ids), \App\Models\Gateway::find(3),
            new \App\Models\GatewayCurrency(['currency' => 'KES', 'conversion_rate' => 1]), null, 31);
        $svc->recordPush($bundle, 'ws_CO_BUNDLE_9');

        return $bundle->fresh();
    }

    // ── rent ───────────────────────────────────────────────────────────────────────────────────

    public function test_rent_paid_with_the_callback_lost_is_settled_once_and_the_tenant_told(): void
    {
        $this->noAlertExpected();
        $this->safaricomSays(['ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.']);
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 8);

        $report = $this->run_();

        $this->assertSame(1, $report['rent']['settled']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->where('user_id', 31)->count());
        $this->assertSame('settled', DB::table('payment_reconciliations')->where('source', 'rent')->value('outcome'));

        // The callback finally arrives: nothing twice.
        $this->stkCallback($order);
        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->where('user_id', 31)->count());
    }

    public function test_a_payment_younger_than_five_minutes_is_left_to_its_callback(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 2);

        $this->run_();

        $this->assertSame(0, $this->queries());
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
    }

    public function test_a_cancelled_prompt_closes_the_attempt_but_the_invoice_stays_payable(): void
    {
        $this->safaricomSays(['ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user']);
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 8);

        $this->run_();

        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_an_answer_we_dont_recognise_changes_nothing_and_we_ask_again_later(): void
    {
        $this->noAlertExpected();
        $this->safaricomSays(['ResultCode' => '7777', 'ResultDesc' => 'something new']);
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 8);

        $first = $this->run_();
        $this->assertSame(1, $first['rent']['waiting']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);

        // Second run straight after: backing off, Safaricom isn't asked again yet.
        $second = $this->run_();
        $this->assertSame(1, $second['rent']['deferred']);
        $this->assertSame(1, $this->queries());

        // Once the back-off has passed it asks again.
        DB::table('payment_reconciliations')->update(['last_checked_at' => now()->subMinutes(30)]);
        $this->run_();
        $this->assertSame(2, $this->queries());
    }

    public function test_still_unresolved_after_24_hours_raises_one_admin_alert_then_stops(): void
    {
        $this->safaricomSays(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed']);
        $this->mock(\App\Services\SystemIncidentService::class)->shouldReceive('report')->once()
            ->withArgs(fn ($type, $severity) => $type === \App\Models\SystemIncident::TYPE_PAYMENT_UNCONFIRMED && $severity === 'critical');
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 24 * 60 + 10);

        $this->assertSame(1, $this->run_()['rent']['gave_up']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status); // never guessed

        DB::table('payment_reconciliations')->update(['last_checked_at' => now()->subHours(2)]);
        $this->run_(); // no second alert, no further query
        $this->assertSame(1, $this->queries());
    }

    public function test_a_payment_with_no_provider_reference_is_not_ours_to_ask(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingOrder(3, 'QWE123RTY'); // a typed M-Pesa code, not an STK CheckoutRequestID
        $this->startedMinutesAgo('orders', $order->id, 8);

        $this->assertSame(1, $this->run_()['rent']['skipped']);
        $this->assertSame(0, $this->queries());
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
    }

    public function test_a_dry_run_asks_but_changes_nothing(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingOrder(3);
        $this->startedMinutesAgo('orders', $order->id, 8);

        $this->artisan('payments:reconcile --dry-run')->assertExitCode(0);

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
        $this->assertSame(0, DB::table('payment_reconciliations')->count());
    }

    // ── one-PIN bundles ────────────────────────────────────────────────────────────────────────

    public function test_a_bundle_whose_callback_was_lost_settles_every_month_once(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $bundle = $this->bundleOf(['November', 'December']);
        $this->startedMinutesAgo('payment_bundles', $bundle->id, 8);
        DB::table('orders')->where('bundle_id', $bundle->id)->update(['created_at' => now()->subMinutes(8)]);

        $report = $this->run_();

        $this->assertSame(1, $report['bundle']['settled']);
        $this->assertSame(0, $report['rent']['settled'] ?? 0, 'bundle months are not settled a second time as single orders');
        $this->assertSame(\App\Models\PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(2, DB::table('orders')->where('bundle_id', $bundle->id)->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->count());
        $this->assertSame(2, $this->walletCredits());
        $this->assertEqualsWithDelta(19800.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001);
    }

    // ── marketplace, subscriptions, credits ────────────────────────────────────────────────────

    public function test_a_marketplace_order_is_held_in_escrow_once(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingProductOrder();
        $this->startedMinutesAgo('product_orders', $order->id, 8);

        $this->assertSame(1, $this->run_()['product']['settled']);
        $this->assertSame(SETTLEMENT_STATUS_HELD, $order->fresh()->settlement_status);
        Bus::assertDispatchedTimes(SendSellerDispatchAlertJob::class, 1);
    }

    public function test_a_subscription_activates_for_its_owner(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingSubscriptionOrder();
        $this->startedMinutesAgo('subscription_orders', $order->id, 8);

        $this->assertSame(1, $this->run_()['subscription']['settled']);
        $this->assertSame(1, $this->activePlansFor(self::OWNER));
    }

    public function test_a_credit_top_up_is_credited_once(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        DB::table('owners')->insert(['user_id' => self::OWNER]);
        $pending = CreditService::openPendingPurchase('agreement', self::OWNER, 3, 150, 'Agreement credits');
        $pending->update(['reference' => 'ws_CO_CREDIT_1']);
        $this->startedMinutesAgo('owner_credit_transactions', $pending->id, 8);

        $this->assertSame(1, $this->run_()['credit']['settled']);
        $this->assertSame(3, (int) DB::table('owners')->where('user_id', self::OWNER)->value('agreement_credits'));

        // A late callback finds nothing pending.
        $this->postJson('/api/payment/confirm?type=credit:agreement&id=' . $pending->id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => 0, 'CheckoutRequestID' => 'ws_CO_CREDIT_1',
        ]]]);
        $this->assertSame(3, (int) DB::table('owners')->where('user_id', self::OWNER)->value('agreement_credits'));
    }

    // ── the instant-pay link's own 2-minute fallback ───────────────────────────────────────────

    public function test_a_guest_on_the_instant_link_is_settled_by_the_pages_own_fallback(): void
    {
        $this->safaricomSays(['ResultCode' => '0']);
        $order = $this->pendingOrder(3);

        // After 2 minutes with no Pusher event the page goes to redirect_url, without callback flags.
        $this->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1');

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, $this->walletCredits());
    }

    public function test_the_instant_link_says_still_confirming_while_safaricom_is_processing(): void
    {
        $this->safaricomSays(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed']);
        $order = $this->pendingOrder(3);

        $this->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1')
            ->assertSessionHas('info');

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
    }

    public function test_when_the_providers_firewall_blocks_us_the_rest_of_the_run_waits(): void
    {
        Http::fake([
            '*/oauth/*'        => Http::response(['access_token' => 't']),
            '*/stkpushquery/*' => Http::response('<html><iframe src="/_Incapsula_Resource"></iframe></html>', 200),
        ]);
        foreach (['ws_CO_F1', 'ws_CO_F2', 'ws_CO_F3'] as $ref) {
            $o = $this->pendingOrder(3, $ref);
            $this->startedMinutesAgo('orders', $o->id, 8);
        }

        $report = $this->run_();

        $this->assertSame(1, $this->queries());                // asked once, then stopped hammering
        $this->assertSame(1, $report['rent']['waiting']);
        $this->assertSame(2, $report['rent']['deferred']);
        $this->assertSame(0, DB::table('orders')->where('payment_status', '!=', ORDER_PAYMENT_STATUS_PENDING)->count());
    }
}
