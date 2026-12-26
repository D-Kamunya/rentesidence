<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\PaymentBundle;
use App\Models\SystemIncident;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * payments:settle (decision 2, 2026-12-26): the admin's way to resolve a rent payment the reconcile job
 * gave up on. Settling goes through the normal exactly-once path (owner credited once); it only reports
 * until --force; a receipt can't settle two payments; a bundle with the wrong amount is left to a person.
 */
class SettlePaymentByHandTest extends RentPaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('orders', function ($t) {
            foreach (['system_currency', 'conversion_rate', 'bundle_id'] as $c) { $t->string($c)->nullable(); }
        });
        (require base_path('database/migrations/2026_12_10_000001_create_payment_bundles_table.php'))->up();
        (require base_path('database/migrations/2026_12_14_000001_create_payment_reconciliations_table.php'))->up();
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });
        $this->mock(\App\Services\DepositService::class)->shouldReceive('recordFromPaidInvoice');
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('onInvoicePaid', 'moveInPaymentBlocker')->andReturn(null);
        Http::fake(['*' => Http::response([], 500)]);   // Safaricom no longer answers for it (why the job gave up)
    }

    /** A platform rent payment the reconcile job gave up on, with its alert. */
    private function lostPayment(int $gateway = 3): Order
    {
        $order = $this->pendingOrder($gateway, 'ws_CO_LOST_1');
        DB::table('invoices')->where('id', $order->invoice_id)->update(['order_id' => $order->id]);
        DB::table('payment_reconciliations')->insert(['source' => 'rent', 'source_id' => $order->id, 'gateway' => 'mpesa', 'reference' => 'ws_CO_LOST_1',
            'attempts' => 9, 'last_state' => 'unknown', 'outcome' => 'gave_up', 'created_at' => now(), 'updated_at' => now()]);
        SystemIncident::create(['type' => SystemIncident::TYPE_PAYMENT_UNCONFIRMED, 'severity' => 'critical', 'title' => 'Payment still unconfirmed',
            'dedup_key' => SystemIncident::TYPE_PAYMENT_UNCONFIRMED . ':rent:' . $order->id]);

        return $order;
    }

    public function test_without_force_it_only_reports(): void
    {
        $order = $this->lostPayment();

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id])->assertSuccessful();
        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'QLX4ABC123'])->assertSuccessful();
        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--failed' => true])->assertSuccessful();

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    /**
     * Live 2026-12-26 (order 752): for an old attempt Safaricom answers 500.001.1001 "The transaction does not
     * Exist." — the same code it uses for "still processing". By the time the alert sends an admin here that is
     * the usual answer, so it must not read as "pending": it means Safaricom no longer knows, not that money is moving.
     */
    public function test_safaricom_no_longer_having_the_attempt_is_not_shown_as_pending(): void
    {
        $order = $this->lostPayment();
        $this->mock(\App\Services\Payment\Status\MpesaStkStatusChecker::class)->shouldReceive('check')
            ->andReturn(\App\Services\Payment\Status\PaymentStatus::pending('500.001.1001', 'The transaction does not Exist.'));

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id])
            ->expectsOutputToContain('Safaricom no longer has this attempt on record')
            ->doesntExpectOutputToContain('Safaricom now says: pending')
            ->assertSuccessful();
    }

    public function test_settling_a_lost_platform_payment_pays_the_invoice_and_credits_the_owner_once(): void
    {
        $order = $this->lostPayment();

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'qlx4abc123', '--force' => true])->assertSuccessful();
        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'QLX4ABC123', '--force' => true])->assertSuccessful();   // run twice

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame('QLX4ABC123', $order->fresh()->mpesa_transaction_code);
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001);
        $this->assertSame('settled', DB::table('payment_reconciliations')->value('outcome'));
        $this->assertSame(SystemIncident::STATUS_RESOLVED, SystemIncident::where('type', SystemIncident::TYPE_PAYMENT_UNCONFIRMED)->sole()->status);
    }

    public function test_a_receipt_already_on_another_payment_is_refused(): void
    {
        $order = $this->lostPayment();
        DB::table('orders')->insert(['invoice_id' => 999, 'gateway_id' => 3, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'mpesa_transaction_code' => 'QLX4ABC123']);

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'QLX4ABC123', '--force' => true])->assertFailed();

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_something_that_is_not_a_receipt_code_is_refused(): void
    {
        $order = $this->lostPayment();

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'paid', '--force' => true])->assertFailed();

        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
    }

    public function test_failed_closes_the_attempt_so_the_tenant_can_pay_again(): void
    {
        $order = $this->lostPayment();

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--failed' => true, '--force' => true])->assertSuccessful();

        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
        $this->assertSame('failed', DB::table('payment_reconciliations')->value('outcome'));
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_payment_no_longer_pending_is_left_alone(): void
    {
        $order = $this->lostPayment();
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);

        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $order->id, '--receipt' => 'QLX4ABC123', '--force' => true])->assertSuccessful();

        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_pending_bundle_settles_every_month(): void
    {
        $a = $this->pendingOrder(3, 'ws_CO_B');
        $b = $this->pendingOrder(3, 'ws_CO_B');
        $bundle = PaymentBundle::create(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3, 'total' => 20000, 'invoice_count' => 2, 'status' => PaymentBundle::STATUS_PENDING, 'payment_id' => 'ws_CO_B']);
        DB::table('orders')->whereIn('id', [$a->id, $b->id])->update(['bundle_id' => $bundle->id]);

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--receipt' => 'QLX4ABC123', '--force' => true])->assertSuccessful();

        $this->assertSame(PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(2, DB::table('invoices')->where('status', INVOICE_STATUS_PAID)->count());
        $this->assertSame(2, $this->walletCredits());
    }

    public function test_a_bundle_without_force_only_reports(): void
    {
        $a = $this->pendingOrder(3, 'ws_CO_B');
        $bundle = PaymentBundle::create(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3, 'total' => 10000, 'invoice_count' => 1, 'status' => PaymentBundle::STATUS_PENDING, 'payment_id' => 'ws_CO_B']);
        DB::table('orders')->where('id', $a->id)->update(['bundle_id' => $bundle->id]);

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--receipt' => 'QLX4ABC123'])->assertSuccessful();
        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--failed' => true])->assertSuccessful();

        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) $bundle->fresh()->status);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $a->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_bundle_mpesa_reported_a_different_amount_for_is_left_to_a_person(): void
    {
        $bundle = PaymentBundle::create(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3, 'total' => 20000, 'invoice_count' => 2, 'status' => PaymentBundle::STATUS_REVIEW, 'paid_amount' => 9000, 'payment_id' => 'ws_CO_B']);

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--receipt' => 'QLX4ABC123', '--force' => true])->assertFailed();

        $this->assertSame(PaymentBundle::STATUS_REVIEW, (int) $bundle->fresh()->status);
    }

    /**
     * Pass 2 (2026-12-26): a platform bundle waiting for review now blocks cash on its months (the money is in),
     * so the admin needs a way to close it once the tenant has been refunded: --refunded, report-only until --force.
     */
    private function reviewBundle(): array
    {
        $a = $this->pendingOrder(3, 'ws_CO_R');
        $bundle = PaymentBundle::create(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3, 'total' => 10000, 'invoice_count' => 1,
            'status' => PaymentBundle::STATUS_REVIEW, 'paid_amount' => 9000, 'payment_id' => 'ws_CO_R', 'mpesa_transaction_code' => 'QLX4REV001']);
        DB::table('orders')->where('id', $a->id)->update(['bundle_id' => $bundle->id]);
        SystemIncident::create(['type' => SystemIncident::TYPE_CALLBACK_EXCEPTION, 'severity' => 'critical', 'title' => 'One-PIN rent payment amount mismatch',
            'dedup_key' => SystemIncident::TYPE_CALLBACK_EXCEPTION . ':bundle:' . $bundle->id]);

        return [$bundle, $a];
    }

    public function test_a_review_bundle_is_closed_as_refunded_only_with_force(): void
    {
        [$bundle, $month] = $this->reviewBundle();

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--refunded' => true])->assertSuccessful();
        $this->assertSame(PaymentBundle::STATUS_REVIEW, (int) $bundle->fresh()->status);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $month->fresh()->payment_status);

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--refunded' => true, '--force' => true])->assertSuccessful();

        $this->assertSame(PaymentBundle::STATUS_CANCELLED, (int) $bundle->fresh()->status);
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $month->fresh()->payment_status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $month->invoice_id)->value('status'));
        $this->assertSame(0, $this->walletCredits());
        $this->assertSame(SystemIncident::STATUS_RESOLVED, SystemIncident::where('type', SystemIncident::TYPE_CALLBACK_EXCEPTION)->sole()->status);
        // The month no longer blocks the owner: nothing about it is unresolved any more.
        $this->assertNull(app(\App\Services\Payment\InvoicePaymentGuard::class)->unresolvedPlatformAttempt(\App\Models\Invoice::find($month->invoice_id)));
    }

    public function test_refunded_is_only_for_a_bundle_waiting_for_review(): void
    {
        $a = $this->pendingOrder(3, 'ws_CO_P');
        $bundle = PaymentBundle::create(['user_id' => 31, 'tenant_id' => 1, 'owner_user_id' => self::OWNER, 'gateway_id' => 3, 'total' => 10000, 'invoice_count' => 1, 'status' => PaymentBundle::STATUS_PENDING, 'payment_id' => 'ws_CO_P']);
        DB::table('orders')->where('id', $a->id)->update(['bundle_id' => $bundle->id]);

        $this->artisan('payments:settle', ['kind' => 'bundle', 'id' => $bundle->id, '--refunded' => true, '--force' => true])->assertFailed();
        $single = $this->lostPayment();   // a plain rent order (not in a bundle): --refunded is never for those
        $this->artisan('payments:settle', ['kind' => 'rent', 'id' => $single->id, '--refunded' => true, '--force' => true])->assertFailed();

        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) $bundle->fresh()->status);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $a->fresh()->payment_status);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $single->fresh()->payment_status);
    }
}
