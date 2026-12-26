<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\SystemIncident;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\Payment\RentOrderSettler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant must never pay one invoice twice without anyone knowing (money sweep round 4, pass 2,
 * 2026-12-26). The ways it could happen, each closed here:
 *
 *  1. a stale pay page: checkout accepted an invoice that was already paid;
 *  2. the race: the owner or caretaker recorded cash while the tenant's M-Pesa payment was still
 *     being confirmed (refused now until it is confirmed, or the reconcile job gives up on it);
 *  3. what is left (a confirmation after all that): the money is received but NOT applied, as the
 *     one-PIN bundle already does: no second credit, a critical incident to refund it.
 */
class DoublePaymentGuardTest extends RentPaymentTestCase
{
    private const CASH_GATEWAY = 8;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('gateways')->insert(['id' => self::CASH_GATEWAY, 'owner_user_id' => self::OWNER, 'slug' => 'cash', 'status' => ACTIVE]);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::OWNER, 'gateway_id' => self::CASH_GATEWAY, 'currency' => 'KES', 'conversion_rate' => 1]);
        Schema::table('orders', function ($t) {
            foreach (['system_currency', 'conversion_rate', 'bank_id', 'bank_name', 'bank_account_number', 'deposit_by', 'deposit_slip_id', 'confirmed_by_user_id', 'bundle_id'] as $c) { $t->string($c)->nullable(); }
        });
        Schema::create('payment_bundles', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('status')->default(0); $t->string('payment_id')->nullable(); $t->timestamps(); });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });
        // Caretaker side: owner switch + an assigned property.
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->boolean('caretaker_can_confirm_rent')->default(true); $t->softDeletes(); $t->timestamps(); });
        Schema::create('maintainers', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::table('properties', function ($t) { $t->unsignedBigInteger('maintainer_id')->nullable(); });
        DB::table('owners')->insert(['user_id' => self::OWNER]);
        DB::table('users')->insert(['id' => 40, 'first_name' => 'Cara', 'email' => 'c@x.test', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => self::OWNER]);
        DB::table('maintainers')->insert(['user_id' => 40, 'owner_user_id' => self::OWNER]);
        DB::table('properties')->insert(['id' => 5, 'owner_user_id' => self::OWNER, 'name' => 'Block A', 'maintainer_id' => 40]);
        DB::table('invoices')->update(['property_id' => 5]);

        $this->mock(\App\Services\DepositService::class)->shouldReceive('recordFromPaidInvoice');
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('onInvoicePaid', 'moveInPaymentBlocker')->andReturn(null);
    }

    private function invoiceOf(Order $order): object
    {
        return DB::table('invoices')->find($order->invoice_id);
    }

    private function stkOnTheInvoice(int $gateway = 3): Order
    {
        $order = $this->pendingOrder($gateway);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['order_id' => $order->id, 'property_id' => 5]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()]);   // the prompt went out just now

        return $order->fresh();
    }

    private function ownerMarks(Order $order, int $status): bool
    {
        $this->actingAs(User::find(self::OWNER));

        return (bool) app(InvoiceService::class)->paymentStatusChange(new Request(['id' => $order->invoice_id, 'status' => $status]))->getData(true)['status'];
    }

    private function caretakerConfirms(Order $order)
    {
        return $this->actingAs(User::find(40))->postJson(route('maintainer.rent.confirm'), ['invoice_id' => $order->invoice_id]);
    }

    // ── 2. The race: cash recorded while the tenant's M-Pesa payment is still being confirmed ──

    public function test_the_owner_cannot_record_cash_while_the_tenants_mpesa_payment_is_being_confirmed(): void
    {
        $order = $this->stkOnTheInvoice();

        $this->assertFalse($this->ownerMarks($order, INVOICE_STATUS_PAID));

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $this->invoiceOf($order)->status);
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_the_caretaker_cannot_confirm_cash_while_the_tenants_mpesa_payment_is_being_confirmed(): void
    {
        $order = $this->stkOnTheInvoice();

        $this->caretakerConfirms($order)->assertStatus(409)->assertJson(['success' => false]);

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $this->invoiceOf($order)->status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) $order->fresh()->payment_status);
    }

    public function test_once_the_reconcile_job_has_given_up_on_the_attempt_cash_can_be_recorded(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours((int) config('payments.reconcile.give_up_hours', 24) + 3)]);

        $this->assertTrue($this->ownerMarks($order, INVOICE_STATUS_PAID));
        $this->assertSame(INVOICE_STATUS_PENDING, (int) $order->fresh()->payment_status);   // still never taken over
    }

    public function test_the_caretaker_cannot_confirm_cash_while_a_lost_platform_payment_is_unresolved(): void
    {
        (require base_path('database/migrations/2026_12_14_000001_create_payment_reconciliations_table.php'))->up();
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours(30)]);   // past the in-flight window
        DB::table('payment_reconciliations')->insert(['source' => 'rent', 'source_id' => $order->id, 'gateway' => 'mpesa', 'reference' => $order->payment_id,
            'attempts' => 9, 'last_state' => 'unknown', 'outcome' => 'gave_up', 'created_at' => now(), 'updated_at' => now()]);

        $this->caretakerConfirms($order)->assertStatus(409)->assertJson(['success' => false]);

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $this->invoiceOf($order)->status);
    }

    public function test_the_caretaker_records_cash_on_its_own_order_never_on_the_platforms(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);   // an attempt that never reached M-Pesa

        $this->caretakerConfirms($order)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $cash = DB::table('orders')->find($this->invoiceOf($order)->order_id);
        $this->assertSame(self::CASH_GATEWAY, (int) $cash->gateway_id);
        $this->assertSame(INVOICE_STATUS_PAID, (int) $cash->payment_status);
    }

    // ── Pass 2 (2026-12-26) ──

    /**
     * A double tap: the second request waited for the first's lock, so the invoice it gets from the lock is
     * already paid. Shown by the lock handing back the invoice as the first tap left it.
     */
    private function firstTapAlreadyRecordedCash(): void
    {
        $this->partialMock(\App\Services\Payment\InvoicePaymentGuard::class, function ($m) {
            $m->shouldReceive('lock')->andReturnUsing(function ($invoice) {
                $cash = DB::table('orders')->insertGetId(['invoice_id' => $invoice->id, 'gateway_id' => self::CASH_GATEWAY,
                    'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'amount' => 10000, 'transaction_amount' => 10000]);
                DB::table('invoices')->where('id', $invoice->id)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

                return \App\Models\Invoice::find($invoice->id);
            });
        });
    }

    private function paidOrdersOn(Order $order): int
    {
        return DB::table('orders')->where('invoice_id', $order->invoice_id)->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->count();
    }

    public function test_a_double_tap_on_the_owners_switch_records_the_cash_once(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);
        $this->firstTapAlreadyRecordedCash();

        $this->actingAs(User::find(self::OWNER));
        $res = app(InvoiceService::class)->paymentStatusChange(new Request(['id' => $order->invoice_id, 'status' => INVOICE_STATUS_PAID]))->getData(true);

        $this->assertFalse((bool) $res['status']);
        $this->assertStringContainsString('already paid', $res['message']);
        $this->assertLessThanOrEqual(1, $this->paidOrdersOn($order));   // (the refusal rolls back the staged first tap too)
    }

    public function test_a_double_tap_on_the_caretakers_confirm_records_the_cash_once(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);
        $this->firstTapAlreadyRecordedCash();

        $this->caretakerConfirms($order)->assertStatus(409)->assertJson(['success' => false, 'message' => 'This invoice is already paid.']);

        $this->assertLessThanOrEqual(1, $this->paidOrdersOn($order));
    }

    /** A month whose one-PIN prompt is out counts as in flight like a single prompt (its order carries the reference). */
    public function test_a_month_inside_a_bundle_whose_prompt_is_out_blocks_cash(): void
    {
        $order = $this->stkOnTheInvoice();
        $bundle = DB::table('payment_bundles')->insertGetId(['tenant_id' => 1, 'owner_user_id' => self::OWNER, 'status' => \App\Models\PaymentBundle::STATUS_PENDING, 'payment_id' => $order->payment_id]);
        DB::table('orders')->where('id', $order->id)->update(['bundle_id' => $bundle]);

        $this->assertFalse($this->ownerMarks($order, INVOICE_STATUS_PAID));
        $this->caretakerConfirms($order)->assertStatus(409);

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $this->invoiceOf($order)->status);
    }

    /**
     * A bundle M-Pesa paid for a different amount waits for a person (REVIEW): the money is in. To the platform's
     * account, cash must stay refused after the day's window too: no give-up is ever recorded for a review bundle,
     * so before, the owner could record cash a day later while the money sat with us and was never credited.
     */
    private function monthInAReviewBundle(int $gateway): Order
    {
        $order = $this->stkOnTheInvoice($gateway);
        $bundle = DB::table('payment_bundles')->insertGetId(['tenant_id' => 1, 'owner_user_id' => self::OWNER, 'status' => \App\Models\PaymentBundle::STATUS_REVIEW, 'payment_id' => $order->payment_id]);
        DB::table('orders')->where('id', $order->id)->update(['bundle_id' => $bundle, 'created_at' => now()->subHours(30)]);

        return $order->fresh();
    }

    public function test_a_month_in_a_platform_bundle_waiting_for_review_blocks_cash_after_the_day(): void
    {
        $order = $this->monthInAReviewBundle(3);

        $this->assertFalse($this->ownerMarks($order, INVOICE_STATUS_PAID));
        $this->caretakerConfirms($order)->assertStatus(409);

        $this->assertSame(INVOICE_STATUS_PENDING, (int) $this->invoiceOf($order)->status);
    }

    public function test_a_month_in_an_own_till_bundle_waiting_for_review_is_the_owners_to_record(): void
    {
        $order = $this->monthInAReviewBundle(7);

        $this->assertTrue($this->ownerMarks($order, INVOICE_STATUS_PAID));
    }

    public function test_an_abandoned_attempt_that_never_reached_mpesa_does_not_block_the_owner(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => null]);

        $this->assertTrue($this->ownerMarks($order, INVOICE_STATUS_PAID));
    }

    // ── 3. What is left: an M-Pesa payment landing on an invoice already paid another way ──

    public function test_a_payment_landing_on_an_invoice_already_paid_is_received_but_not_applied(): void
    {
        $order = $this->stkOnTheInvoice();
        // Paid another way in the meantime (e.g. cash recorded after the reconcile job gave up).
        $cash = DB::table('orders')->insertGetId(['invoice_id' => $order->invoice_id, 'gateway_id' => self::CASH_GATEWAY, 'payment_status' => INVOICE_STATUS_PAID, 'amount' => 10000, 'transaction_amount' => 10000]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

        $this->stkCallback($order)->assertOk();

        $this->assertSame(0, $this->walletCredits());                                        // no second credit
        $this->assertSame($cash, (int) $this->invoiceOf($order)->order_id);                  // the invoice keeps its payment
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $this->assertSame('TST123ABC', $order->fresh()->mpesa_transaction_code);            // the money is traceable
        $incident = SystemIncident::sole();
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertStringContainsString('TST123ABC', $incident->message);
    }

    public function test_money_in_the_owners_own_till_on_a_paid_invoice_tells_the_owner_to_refund(): void
    {
        $order = $this->stkOnTheInvoice(7);
        $cash = DB::table('orders')->insertGetId(['invoice_id' => $order->invoice_id, 'gateway_id' => self::CASH_GATEWAY, 'payment_status' => INVOICE_STATUS_PAID, 'amount' => 10000, 'transaction_amount' => 10000]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

        $this->stkCallback($order)->assertOk();

        $this->assertSame(1, SystemIncident::count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', self::OWNER)->count());   // the owner holds that money
    }

    public function test_an_unpaid_invoice_still_settles_normally(): void
    {
        $order = $this->stkOnTheInvoice();

        $this->stkCallback($order)->assertOk();

        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(0, SystemIncident::count());
    }

    public function test_a_first_attempt_confirmed_after_the_tenant_retried_still_settles(): void
    {
        // Tenant retried: the invoice points at the second (still pending) attempt; the first one paid.
        $first = $this->stkOnTheInvoice();
        $second = DB::table('orders')->insertGetId(['invoice_id' => $first->invoice_id, 'gateway_id' => 3, 'payment_status' => INVOICE_STATUS_PENDING, 'payment_id' => 'ws_CO_TEST_2', 'amount' => 10000, 'transaction_amount' => 10000]);
        DB::table('invoices')->where('id', $first->invoice_id)->update(['order_id' => $second]);

        $this->assertTrue(app(RentOrderSettler::class)->settle($first, 'ws_CO_TEST_1', 'TST123ABC'));
        $this->assertSame(1, $this->walletCredits());
    }

    // ── 1. A stale pay page ──

    public function test_checkout_refuses_an_invoice_that_is_already_paid(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => INVOICE_STATUS_PAID]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['status' => INVOICE_STATUS_PAID]);

        // Old code went on to push an M-Pesa prompt for it (and relinked the invoice to the new attempt).
        $this->actingAs(User::find(31))->postJson(route('payment.checkout'), ['invoice_id' => $order->invoice_id, 'gateway' => 'mpesa', 'currency' => 'KES', 'cart_total' => 10000]);

        $this->assertSame(1, DB::table('orders')->count());                                // no new payment attempt
        $this->assertSame($order->id, (int) $this->invoiceOf($order)->order_id);           // the paid order stays linked
    }
}
