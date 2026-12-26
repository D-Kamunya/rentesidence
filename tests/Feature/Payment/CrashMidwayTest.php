<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\PaymentBundle;
use App\Models\SystemIncident;
use App\Services\Payment\Reconcile\Sources\ProductOrderSource;
use App\Services\Payment\Reconcile\Sources\RentBundleSource;
use App\Services\Payment\Reconcile\Sources\RentOrderSource;
use App\Services\Payment\RentBundleService;
use App\Services\Payment\RentOrderSettler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money sweep round 2, PASS 2 (2026-12-27): a crash or timeout MIDWAY, worked from the rule, not from pass 1.
 *
 * Rule: money M-Pesa has confirmed is either recorded WHOLE (order paid + its books) or not at all, and "not at
 * all" must be something a retry finds. Pass 2 walked every money path step by step and asked, at each step,
 * "if the process dies right here, what state is left, and does anything ever finish it?"
 *
 *  1. Single rent: the claim (order paid, invoice paid) committed on its own, the owner's credit after it. A crash
 *     between them left platform money nobody would ever pass on (reconcile only asks about PENDING orders).
 *  2. One-PIN bundle: the bundle was claimed PAID, then each month settled; a crash midway left months pending
 *     forever, and after a day the owner could record cash on months the tenant had paid.
 *  3. Shop order: claim, then the escrow hold. A crash between left a PAID order with no money on record.
 *  4. The answer to the STK send was lost (timeout): no CheckoutRequestID stored, so the genuine signed callback
 *     was refused as a "forgery" and the money landed unrecorded, with no reference reconcile could ask about.
 *  5. A failed financing deduction after a rent credit was a log line only: a repayment silently skipped.
 *
 * A "crash" here is a failing statement at the step (a SQLite trigger or a throwing service): the transaction
 * either rolls back whole or not, which is exactly what a killed process leaves behind.
 */
class CrashMidwayTest extends RentPaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('orders', function ($t) {
            foreach (['system_currency', 'conversion_rate', 'bundle_id'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('payment_bundles', function ($t) {
            $t->id();
            foreach (['user_id', 'tenant_id', 'owner_user_id', 'gateway_id', 'invoice_count', 'payment_id', 'mpesa_transaction_code', 'paid_amount', 'settled_at'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('total', 14, 2)->default(0);
            $t->unsignedTinyInteger('status')->default(0);
            $t->timestamps();
        });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });

        $this->mock(\App\Services\DepositService::class)->shouldReceive('recordFromPaidInvoice');
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('onInvoicePaid', 'moveInPaymentBlocker')->andReturn(null);
    }

    private function platformStk(string $checkout = 'ws_CO_TEST_1'): Order
    {
        $order = $this->pendingOrder(3, $checkout);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()]);

        return $order->fresh();
    }

    /** The owner's wallet ledger refuses inserts once it holds $after lines (0 = the first one fails). */
    private function ledgerFailsAfter(int $after = 0): void
    {
        DB::statement("CREATE TRIGGER ledger_fails BEFORE INSERT ON wallet_transactions WHEN (SELECT COUNT(*) FROM wallet_transactions) >= {$after} BEGIN SELECT RAISE(ABORT, 'disk full'); END");
    }

    private function ledgerWorksAgain(): void
    {
        DB::statement('DROP TRIGGER ledger_fails');
    }

    private function balance(): float
    {
        return (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance');
    }

    private function signedCallback(string $type, int $id, string $checkout, array $items = [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC']], bool $signed = true)
    {
        return $this->postJson('/api/payment/confirm?type=' . $type . '&id=' . $id . ($signed ? '&token=' . self::SECRET : ''), ['Body' => ['stkCallback' => [
            'ResultCode' => 0, 'CheckoutRequestID' => $checkout, 'CallbackMetadata' => ['Item' => $items],
        ]]]);
    }

    // ── 1. Single rent: paid ⇔ credited ──

    public function test_a_failure_while_crediting_the_owner_leaves_the_payment_unrecorded_for_a_retry(): void
    {
        $order = $this->platformStk();
        $this->ledgerFailsAfter(0);

        $this->stkCallback($order)->assertOk();

        // Old code: order + invoice PAID, owner never credited, and reconcile would never look at it again.
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame(0.0, $this->balance());
        $incident = SystemIncident::where('title', 'Rent payment confirmed but not recorded yet')->sole();
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertStringContainsString('Order #' . $order->id, $incident->message);

        // Reconcile still sees it (pending, with its reference) and settles it once the cause is gone.
        $this->assertSame([$order->id], app(RentOrderSource::class)->pending(now()->subDay(), now()->addMinute(), 10)->pluck('id')->all());
        $this->ledgerWorksAgain();
        $this->assertTrue(app(RentOrderSettler::class)->settle($order->fresh(), $order->payment_id, 'TST123ABC'));

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(9900.0, $this->balance());
        $this->assertFalse(app(RentOrderSettler::class)->settle($order->fresh()), 'exactly once');
        $this->assertSame(1, $this->walletCredits());
    }

    public function test_a_failed_financing_deduction_is_reported_and_the_rent_still_settles(): void
    {
        config(['centresidence.enabled' => true]);
        $this->mock(\App\Centresidence\Services\PaymentModeService::class)->shouldReceive('isTransactionMode')->andReturn(true);
        // The deduction gets halfway (the wallet drawn down) and then fails: that half must not survive.
        $this->mock(\App\Centresidence\Services\RentSettlementService::class)->shouldReceive('handleRentPayment')->andReturnUsing(function () {
            DB::table('owner_wallets')->where('user_id', self::OWNER)->decrement('balance', 500);
            throw new \RuntimeException('facility locked');
        });
        $order = $this->platformStk();

        $this->stkCallback($order)->assertOk();

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(9900.0, $this->balance(), 'the owner keeps the full credit; only the deduction was undone');
        // Old code: a log line only.
        $incident = SystemIncident::where('title', 'Financing deduction failed after a rent payment')->sole();
        $this->assertStringContainsString('facility locked', $incident->message);
    }

    // ── 2. Bundle: the bundle and every month in it, together ──

    private function platformBundle(): PaymentBundle
    {
        $this->ownerPlanIs('transaction');
        DB::table('mpesa_accounts')->insert(['id' => 19, 'label' => 'Platform', 'account_type' => 'PAYBILL', 'gateway_id' => 3, 'owner_user_id' => self::PLATFORM, 'paybill' => '111', 'status' => ACTIVE, 'account_name' => 'CS']);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::PLATFORM, 'gateway_id' => 3, 'currency' => 'KES', 'conversion_rate' => 1]);
        DB::table('settings')->insert(['option_key' => 'centresidence_rent_mpesa_account_id', 'option_value' => 19]);
        $bundleId = DB::table('payment_bundles')->insertGetId(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3,
            'invoice_count' => 2, 'total' => 20000, 'status' => PaymentBundle::STATUS_PENDING, 'payment_id' => 'ws_BUNDLE', 'created_at' => now()]);
        foreach (['November', 'December'] as $i => $month) {
            $inv = DB::table('invoices')->insertGetId(['owner_user_id' => self::OWNER, 'tenant_id' => 1, 'status' => INVOICE_STATUS_PENDING, 'amount' => 10000, 'month' => $month, 'invoice_no' => 'INV-B' . $i, 'name' => $month]);
            DB::table('invoice_items')->insert(['invoice_id' => $inv, 'invoice_type_id' => 1, 'amount' => 10000]);
            DB::table('orders')->insert(['invoice_id' => $inv, 'user_id' => 31, 'gateway_id' => 3, 'bundle_id' => $bundleId, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING,
                'payment_id' => 'ws_BUNDLE', 'amount' => 10000, 'total' => 10000, 'subtotal' => 10000, 'transaction_amount' => 10000, 'gateway_currency' => 'KES', 'created_at' => now()]);
        }

        return PaymentBundle::find($bundleId);
    }

    public function test_a_crash_on_the_second_month_of_a_bundle_rolls_the_whole_bundle_back_for_a_retry(): void
    {
        $bundle = $this->platformBundle();
        $this->ledgerFailsAfter(1);   // the first month's credit goes in, the second one fails

        $this->signedCallback('RentBundle', $bundle->id, 'ws_BUNDLE', [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC'], ['Name' => 'Amount', 'Value' => 20000]])->assertOk();

        // Old code: bundle PAID, first month paid + credited, second month pending forever.
        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) $bundle->fresh()->status);
        $this->assertSame([ORDER_PAYMENT_STATUS_PENDING, ORDER_PAYMENT_STATUS_PENDING], Order::where('bundle_id', $bundle->id)->orderBy('id')->pluck('payment_status')->map(fn ($s) => (int) $s)->all());
        $this->assertSame(0, $this->walletCredits());
        $this->assertSame(0.0, $this->balance());
        $this->assertSame(1, SystemIncident::where('title', 'One-PIN rent payment confirmed but not recorded yet')->count());

        // Reconcile still asks about it, and settles both months once the cause is gone.
        $this->assertSame([$bundle->id], app(RentBundleSource::class)->pending(now()->subDay(), now()->addMinute(), 10)->pluck('id')->all());
        $this->ledgerWorksAgain();
        $result = app(RentBundleService::class)->settleFromCallback($bundle->fresh(), 'ws_BUNDLE', 'TST123ABC', 20000.0);

        $this->assertCount(2, $result['settled']);
        $this->assertSame(PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(2, $this->walletCredits());
        $this->assertSame(19800.0, $this->balance());
    }

    // ── 3. Shop: paid ⇔ held ──

    private function shopOrder(?string $paymentId = 'ws_SHOP'): int
    {
        DB::statement('CREATE TABLE product_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id VARCHAR, user_id INTEGER, gateway_id INTEGER, payment_id VARCHAR, transaction_id VARCHAR, mpesa_transaction_code VARCHAR, payment_status INTEGER DEFAULT 0, order_status INTEGER DEFAULT 0, settlement_status INTEGER, refund_status INTEGER, transaction_amount DECIMAL, amount DECIMAL, paid_at DATETIME, deleted_at DATETIME, created_at DATETIME, updated_at DATETIME)');
        DB::statement('CREATE TABLE product_order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, product_order_id INTEGER, product_id INTEGER, created_at DATETIME, updated_at DATETIME)');

        return DB::table('product_orders')->insertGetId(['user_id' => 31, 'gateway_id' => 3, 'payment_id' => $paymentId, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING,
            'transaction_amount' => 1000, 'amount' => 1000, 'created_at' => now()]);
    }

    public function test_a_failure_while_holding_shop_money_leaves_the_order_pending_for_a_retry(): void
    {
        $id = $this->shopOrder();
        $this->mock(\App\Services\CommissionService::class)->shouldReceive('holdOnPayment')->andThrow(new \RuntimeException('disk full'));

        $this->signedCallback('ProductOrder', $id, 'ws_SHOP')->assertOk();

        // Old code: PAID with settlement_status null: no money on record, rates never frozen, seller never told.
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) DB::table('product_orders')->where('id', $id)->value('payment_status'));
        $this->assertSame('Shop payment confirmed but not recorded yet', SystemIncident::where('title', 'like', 'Shop%')->sole()->title);
        $this->assertSame([$id], app(ProductOrderSource::class)->pending(now()->subDay(), now()->addMinute(), 10)->pluck('id')->all());
    }

    // ── 4. The answer to the STK send was lost ──

    public function test_a_signed_callback_for_a_rent_attempt_whose_send_answer_was_lost_settles_it(): void
    {
        $order = $this->platformStk();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);   // the send timed out: no reference stored

        $this->signedCallback('RentPayment', $order->id, 'ws_CO_LOST')->assertOk();

        // Old code: refused as a forgery; the money landed and nothing was recorded.
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame('ws_CO_LOST', $order->fresh()->payment_id);
        $this->assertSame(9900.0, $this->balance());
    }

    public function test_an_unsigned_callback_never_adopts_a_reference(): void
    {
        $this->safaricomSaysPaid();   // even a real paid CheckoutRequestID can't be pinned on someone else's attempt
        $order = $this->platformStk();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);

        $this->signedCallback('RentPayment', $order->id, 'ws_CO_OTHER', signed: false)->assertOk();

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->payment_id);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_signed_callback_never_replaces_a_stored_reference_or_revives_a_closed_attempt(): void
    {
        $order = $this->platformStk('ws_CO_REAL');
        $this->signedCallback('RentPayment', $order->id, 'ws_CO_OTHER')->assertOk();
        $this->assertSame(['ws_CO_REAL', ORDER_PAYMENT_STATUS_PENDING], [$order->fresh()->payment_id, (int) $order->fresh()->payment_status]);

        $closed = $this->platformStk('ws_CO_2');
        DB::table('orders')->where('id', $closed->id)->update(['payment_id' => null, 'payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);
        $this->signedCallback('RentPayment', $closed->id, 'ws_CO_LATE')->assertOk();
        $this->assertNull($closed->fresh()->payment_id);

        $this->assertSame(0, $this->walletCredits());
        // Neither was silent: the refusal names the attempt and the M-Pesa reference for a hand check.
        $incident = SystemIncident::where('title', 'Payment callback processing failed')->sole();
        $this->assertStringContainsString('ws_CO_LATE', $incident->message);
    }

    public function test_a_signed_callback_for_a_bundle_whose_send_answer_was_lost_settles_every_month(): void
    {
        $bundle = $this->platformBundle();
        DB::table('payment_bundles')->where('id', $bundle->id)->update(['payment_id' => null]);
        DB::table('orders')->where('bundle_id', $bundle->id)->update(['payment_id' => null]);

        $this->signedCallback('RentBundle', $bundle->id, 'ws_BUNDLE_LOST', [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC'], ['Name' => 'Amount', 'Value' => 20000]])->assertOk();

        $this->assertSame(PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(['ws_BUNDLE_LOST'], Order::where('bundle_id', $bundle->id)->pluck('payment_id')->unique()->values()->all());
        $this->assertSame(2, $this->walletCredits());
    }

    public function test_an_adopted_bundle_reference_still_blocks_cash_while_its_settlement_is_retried(): void
    {
        $bundle = $this->platformBundle();
        DB::table('payment_bundles')->where('id', $bundle->id)->update(['payment_id' => null]);
        DB::table('orders')->where('bundle_id', $bundle->id)->update(['payment_id' => null]);
        $this->ledgerFailsAfter(1);   // adopted, then recording fails and rolls back

        $this->signedCallback('RentBundle', $bundle->id, 'ws_BUNDLE_LOST', [['Name' => 'MpesaReceiptNumber', 'Value' => 'TST123ABC'], ['Name' => 'Amount', 'Value' => 20000]])->assertOk();

        $this->assertSame([PaymentBundle::STATUS_PENDING, 'ws_BUNDLE_LOST'], [(int) $bundle->fresh()->status, $bundle->fresh()->payment_id]);
        // Every month carries the reference, so the owner can't record cash on a month the tenant has paid.
        $month = \App\Models\Invoice::find(Order::where('bundle_id', $bundle->id)->value('invoice_id'));
        $this->assertNotNull(app(\App\Services\Payment\InvoicePaymentGuard::class)->lockAndFindAttemptInFlight($month));
    }

    public function test_a_signed_callback_for_a_shop_order_whose_send_answer_was_lost_is_recorded(): void
    {
        $id = $this->shopOrder(null);
        $this->mock(\App\Services\CommissionService::class)->shouldReceive('holdOnPayment')->once();

        $this->signedCallback('ProductOrder', $id, 'ws_SHOP_LOST')->assertOk();

        $this->assertSame([ORDER_PAYMENT_STATUS_PAID, 'ws_SHOP_LOST'], [(int) DB::table('product_orders')->where('id', $id)->value('payment_status'), DB::table('product_orders')->where('id', $id)->value('payment_id')]);
    }
}
