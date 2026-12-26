<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The owner's "Payment status" switch on an invoice (InvoiceService::paymentStatusChange) may only
 * record money the owner handled themselves. It must never touch a payment that went to the
 * PLATFORM's account: that one is settled by its provider's confirmation, which credits the owner's
 * wallet exactly once (money sweep round 4, found by the books check's rent rule, 2026-12-26).
 *
 * Before: marking paid reused the invoice's waiting M-Pesa order, so the tenant's later confirmation
 * found it "already paid" and the owner was never credited; setting a platform-paid order back to
 * pending let the 5-minute reconcile settle it, and credit the owner, a second time.
 */
class OwnerMarkPaidTest extends TestCase
{
    private const OWNER = 2;
    private const PLATFORM_GATEWAY = 10;
    private const CASH_GATEWAY = 11;
    private const OWN_MPESA_GATEWAY = 12;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.markpaid_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'markpaid_sqlite']);
        DB::purge('markpaid_sqlite');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('email')->nullable(); $t->integer('role')->default(2); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('slug'); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateway_currencies', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('gateway_id'); $t->string('currency'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code'); $t->string('symbol')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('invoice_no')->nullable(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->integer('status')->default(0); $t->unsignedBigInteger('order_id')->nullable(); $t->decimal('amount', 14, 2)->default(0); $t->timestamp('paid_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('orders', function ($t) {
            $t->id();
            foreach (['payment_id', 'transaction_id', 'system_currency', 'gateway_currency', 'bank_name', 'bank_account_number', 'deposit_by', 'mpesa_transaction_code'] as $c) { $t->string($c)->nullable(); }
            foreach (['user_id', 'invoice_id', 'bundle_id', 'gateway_id', 'bank_id', 'deposit_slip_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            foreach (['amount', 'tax_amount', 'tax_percentage', 'conversion_rate', 'subtotal', 'total', 'transaction_amount'] as $c) { $t->decimal($c, 14, 2)->nullable(); }
            $t->integer('payment_status')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('notifications', function ($t) { $t->id(); foreach (['title', 'body', 'url', 'image', 'user_id', 'sender_id', 'view_status'] as $c) { $t->text($c)->nullable(); } $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenant_deposits', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->string('status')->default('held'); $t->timestamps(); });
        (require base_path('database/migrations/2026_12_14_000001_create_payment_reconciliations_table.php'))->up();
        DB::table('users')->insert([['id' => 1, 'role' => USER_ROLE_ADMIN], ['id' => self::OWNER, 'role' => USER_ROLE_OWNER], ['id' => 3, 'role' => USER_ROLE_TENANT], ['id' => 4, 'role' => USER_ROLE_OWNER]]);
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 3, 'owner_user_id' => self::OWNER]);
        DB::table('currencies')->insert(['currency_code' => 'KES', 'current_currency' => 'on']);
        DB::table('gateways')->insert([
            ['id' => self::PLATFORM_GATEWAY, 'owner_user_id' => 1, 'slug' => 'mpesa'],
            ['id' => self::CASH_GATEWAY, 'owner_user_id' => self::OWNER, 'slug' => 'cash'],
            ['id' => self::OWN_MPESA_GATEWAY, 'owner_user_id' => self::OWNER, 'slug' => 'mpesa'],
        ]);
        DB::table('gateway_currencies')->insert(['owner_user_id' => self::OWNER, 'gateway_id' => self::CASH_GATEWAY, 'currency' => 'KES']);

        // The "invoice paid" hooks (deposit + booking) are not what this test is about.
        $this->mock(\App\Services\DepositService::class)->shouldReceive('recordFromPaidInvoice');
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('onInvoicePaid');

        $this->actingAs(User::find(self::OWNER));
    }

    private function invoice(int $status = INVOICE_STATUS_PENDING, ?array $order = null, int $owner = self::OWNER): int
    {
        $invoiceId = DB::table('invoices')->insertGetId(['owner_user_id' => $owner, 'tenant_id' => 1, 'status' => $status, 'amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        if ($order) {
            $orderId = DB::table('orders')->insertGetId($order + ['invoice_id' => $invoiceId, 'user_id' => 3, 'transaction_amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('invoices')->where('id', $invoiceId)->update(['order_id' => $orderId]);
        }

        return $invoiceId;
    }

    private function setStatus(int $invoiceId, $status)
    {
        return app(InvoiceService::class)->paymentStatusChange(new Request(['id' => $invoiceId, 'status' => $status]));
    }

    private function ok($response): bool
    {
        return (bool) ($response->getData(true)['status'] ?? false);
    }

    // ── the money cases ──

    public function test_marking_paid_never_takes_over_the_tenants_waiting_payment_to_the_platform(): void
    {
        // An attempt the reconcile job has given up on (while it is still being confirmed, cash is refused
        // altogether: DoublePaymentGuardTest).
        $invoiceId = $this->invoice(INVOICE_STATUS_PENDING, ['gateway_id' => self::PLATFORM_GATEWAY, 'payment_id' => 'ws_CO_1', 'payment_status' => ORDER_PAYMENT_STATUS_PENDING]);
        $stk = (int) DB::table('invoices')->where('id', $invoiceId)->value('order_id');
        DB::table('orders')->where('id', $stk)->update(['created_at' => now()->subHours((int) config('payments.reconcile.give_up_hours', 24) + 3)]);

        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));

        // The STK attempt is left for its confirmation (which credits the owner once if it went through).
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) DB::table('orders')->where('id', $stk)->value('payment_status'));
        // The owner's cash is recorded on its own order, on the owner's cash gateway.
        $invoice = DB::table('invoices')->find($invoiceId);
        $this->assertSame(INVOICE_STATUS_PAID, (int) $invoice->status);
        $this->assertNotSame($stk, (int) $invoice->order_id);
        $cash = DB::table('orders')->find($invoice->order_id);
        $this->assertSame(self::CASH_GATEWAY, (int) $cash->gateway_id);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $cash->payment_status);
    }

    public function test_a_payment_received_by_the_platform_cannot_be_set_back_to_unpaid_by_hand(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID, ['gateway_id' => self::PLATFORM_GATEWAY, 'payment_id' => 'ws_CO_2', 'payment_status' => ORDER_PAYMENT_STATUS_PAID]);
        $order = (int) DB::table('invoices')->where('id', $invoiceId)->value('order_id');

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) DB::table('orders')->where('id', $order)->value('payment_status'));
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    // ── what keeps working as before ──

    public function test_cash_is_recorded_and_can_be_undone_on_the_owners_own_order(): void
    {
        $invoiceId = $this->invoice();

        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $order = DB::table('orders')->find(DB::table('invoices')->where('id', $invoiceId)->value('order_id'));
        $this->assertSame(self::CASH_GATEWAY, (int) $order->gateway_id);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->payment_status);

        // Undo (a cash payment recorded by mistake): the record stays, cancelled, and the tenant is told.
        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) DB::table('orders')->where('id', $order->id)->value('payment_status'));
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
        $this->assertNull(DB::table('invoices')->where('id', $invoiceId)->value('order_id'));
        $this->assertSame(1, DB::table('notifications')->where('user_id', 3)->count());

        // Recording it again is a new payment with its own record.
        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $this->assertSame(2, DB::table('orders')->count());
    }

    // ── a paid invoice stays paid (user 2026-12-26: changing it opens a window for fraud) ──

    public function test_an_mpesa_confirmed_payment_to_the_owners_own_till_cannot_be_set_back_to_unpaid(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID, ['gateway_id' => self::OWN_MPESA_GATEWAY, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'payment_id' => 'ws_CO_OWN_1']);

        // Old code allowed it: the tenant's confirmed payment vanished from their history.
        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) DB::table('orders')->value('payment_status'));
    }

    public function test_an_invoice_settled_from_the_deposit_cannot_be_set_back_to_unpaid(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID);   // paid with no order: a deposit settlement applied it

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_a_cash_payment_whose_deposit_is_on_record_cannot_be_undone(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID, ['gateway_id' => self::CASH_GATEWAY, 'payment_status' => ORDER_PAYMENT_STATUS_PAID]);
        DB::table('tenant_deposits')->insert(['invoice_id' => $invoiceId]);

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    public function test_a_month_paid_in_a_one_pin_bundle_cannot_be_set_back_to_unpaid(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID, ['gateway_id' => self::OWN_MPESA_GATEWAY, 'payment_id' => 'ws_CO_BUNDLE', 'bundle_id' => 5,
            'payment_status' => ORDER_PAYMENT_STATUS_PAID]);

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PENDING)));

        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    public function test_an_invoice_already_paid_is_not_paid_again(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PAID, ['gateway_id' => self::OWN_MPESA_GATEWAY, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'payment_id' => 'ws_CO_OWN_1', 'transaction_id' => 'orig']);

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $this->assertSame('orig', DB::table('orders')->value('transaction_id'));
    }

    // ── a platform payment the reconcile job gave up on (decision 2, 2026-12-26) ──

    private function gaveUp(int $gatewayId): int
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PENDING, ['gateway_id' => $gatewayId, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => 'ws_CO_LOST_1']);
        $orderId = (int) DB::table('invoices')->where('id', $invoiceId)->value('order_id');
        DB::table('orders')->where('id', $orderId)->update(['created_at' => now()->subHours(30)]);
        DB::table('payment_reconciliations')->insert(['source' => 'rent', 'source_id' => $orderId, 'gateway' => 'mpesa', 'reference' => 'ws_CO_LOST_1',
            'attempts' => 9, 'last_state' => 'unknown', 'outcome' => 'gave_up', 'resolved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $invoiceId;
    }

    public function test_cash_is_refused_while_a_platform_payment_the_reconcile_job_gave_up_on_is_unresolved(): void
    {
        $invoiceId = $this->gaveUp(self::PLATFORM_GATEWAY);

        // Old code recorded cash: if the M-Pesa money had landed, the owner was never credited for it.
        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_cash_is_allowed_once_the_admin_has_closed_the_lost_platform_payment(): void
    {
        $invoiceId = $this->gaveUp(self::PLATFORM_GATEWAY);
        DB::table('orders')->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);   // payments:settle --failed

        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
    }

    public function test_cash_is_allowed_after_a_lost_payment_to_the_owners_own_till(): void
    {
        $invoiceId = $this->gaveUp(self::OWN_MPESA_GATEWAY);   // the owner can read their own statement

        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
    }

    public function test_a_payment_to_the_owners_own_till_or_bank_is_still_the_owners_to_confirm(): void
    {
        // Money in the owner's own account never touches the wallet, so confirming it by hand is theirs.
        $invoiceId = $this->invoice(INVOICE_STATUS_PENDING, ['gateway_id' => self::OWN_MPESA_GATEWAY, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING]);
        $order = (int) DB::table('invoices')->where('id', $invoiceId)->value('order_id');

        $this->assertTrue($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) DB::table('orders')->where('id', $order)->value('payment_status'));
    }

    // ── refusals ──

    public function test_only_pending_or_paid_is_accepted(): void
    {
        $invoiceId = $this->invoice();

        $this->assertFalse($this->ok($this->setStatus($invoiceId, 7)));
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_another_owners_invoice_is_refused(): void
    {
        $invoiceId = $this->invoice(INVOICE_STATUS_PENDING, null, 4);

        $this->assertFalse($this->ok($this->setStatus($invoiceId, INVOICE_STATUS_PAID)));
        $this->assertSame(INVOICE_STATUS_PENDING, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }
}
