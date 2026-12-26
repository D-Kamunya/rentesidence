<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\SystemIncident;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money-path flow-over, pass 1 (2026-12-26): what reading every rent path end to end turned up.
 *
 *  1. A tenant's payment on an invoice the owner DELETED while the prompt was out went "paid" with no
 *     owner credit and no alert: platform money nobody would ever pass on. Now received, not applied.
 *  2. The owner could delete a paid invoice (the payment's record) or one with a payment in flight.
 *  3. The owner could change an invoice's amount while the tenant was paying the old one.
 *  4. The owner's wallet balance and its ledger line were two separate writes.
 *  5. Financing was taken out of a rent credit even when the credit itself had failed.
 */
class MoneyFlowOverTest extends RentPaymentTestCase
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
        Schema::table('invoice_types', fn ($t) => $t->unsignedBigInteger('owner_user_id')->nullable());
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });

        $this->mock(\App\Services\DepositService::class)->shouldReceive('recordFromPaidInvoice');
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('onInvoicePaid', 'moveInPaymentBlocker')->andReturn(null);
    }

    /** A tenant's M-Pesa prompt on the invoice, sent just now. */
    private function stkOnTheInvoice(int $gateway = 3): Order
    {
        $order = $this->pendingOrder($gateway);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['order_id' => $order->id]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()]);

        return $order->fresh();
    }

    private function invoiceOf(Order $order): object
    {
        return DB::table('invoices')->find($order->invoice_id);
    }

    private function ownerDeletes(int $invoiceId): array
    {
        $this->actingAs(User::find(self::OWNER));

        return app(InvoiceService::class)->destroy($invoiceId)->getData(true);
    }

    /** Make the next wallet ledger insert fail, as a crash or a DB error would. */
    private function ledgerInsertFails(): void
    {
        DB::statement("CREATE TRIGGER ledger_fails BEFORE INSERT ON wallet_transactions BEGIN SELECT RAISE(ABORT, 'disk full'); END");
    }

    // ── 1. A payment on an invoice deleted while the prompt was out ──

    public function test_a_platform_payment_on_a_deleted_invoice_is_received_but_not_applied(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('invoices')->where('id', $order->invoice_id)->update(['deleted_at' => now()]);   // owner deleted it meanwhile

        $this->stkCallback($order)->assertOk();

        // Old code: the order went PAID, nobody was credited and nobody was told.
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $this->assertSame('TST123ABC', $order->fresh()->mpesa_transaction_code);   // the money is traceable
        $this->assertSame(0, $this->walletCredits());
        $incident = SystemIncident::sole();
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertStringContainsString('deleted', $incident->title);
        $this->assertStringContainsString('TST123ABC', $incident->message);
    }

    public function test_an_own_till_payment_on_a_deleted_invoice_tells_the_owner_to_refund(): void
    {
        $order = $this->stkOnTheInvoice(7);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['deleted_at' => now()]);

        $this->stkCallback($order)->assertOk();

        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $order->fresh()->payment_status);
        $bell = DB::table('notifications')->where('user_id', self::OWNER)->sole();   // the owner holds that money
        $this->assertStringContainsString('deleted', $bell->body);
    }

    // ── 2. Deleting an invoice ──

    public function test_the_owner_cannot_delete_a_paid_invoice(): void
    {
        $order = $this->stkOnTheInvoice(self::CASH_GATEWAY);
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'payment_id' => null]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['status' => INVOICE_STATUS_PAID]);

        $this->assertFalse($this->ownerDeletes($order->invoice_id)['status']);

        $this->assertNull($this->invoiceOf($order)->deleted_at);
    }

    public function test_the_owner_cannot_delete_an_invoice_while_the_tenants_payment_is_being_confirmed(): void
    {
        $order = $this->stkOnTheInvoice();

        $this->assertFalse($this->ownerDeletes($order->invoice_id)['status']);

        $this->assertNull($this->invoiceOf($order)->deleted_at);
    }

    public function test_the_owner_can_still_delete_an_unpaid_invoice_with_nothing_in_flight(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);   // the prompt failed

        $this->assertTrue($this->ownerDeletes($order->invoice_id)['status']);

        $this->assertNotNull($this->invoiceOf($order)->deleted_at);
    }

    // ── 3. Editing an invoice while the tenant pays it ──

    public function test_the_owner_cannot_change_an_invoice_while_the_tenants_payment_is_being_confirmed(): void
    {
        $order = $this->stkOnTheInvoice();
        DB::table('invoice_types')->insert(['id' => 2, 'name' => 'Water', 'owner_user_id' => self::OWNER]);
        DB::table('tenants')->where('id', 1)->update(['property_id' => 5, 'unit_id' => 6]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['property_id' => 5, 'property_unit_id' => 6]);
        $this->actingAs(User::find(self::OWNER));

        $result = app(InvoiceService::class)->store(new Request([
            'id' => $order->invoice_id, 'property_id' => 5, 'property_unit_id' => 6, 'month' => 'December', 'due_date' => now()->toDateString(),
            'invoiceItem' => ['id' => [null], 'invoice_type_id' => [2], 'amount' => [500], 'description' => ['Water']],
        ]))->getData(true);

        $this->assertFalse($result['status']);
        $this->assertSame(\App\Services\Payment\InvoicePaymentGuard::attemptInFlightEditMessage(), $result['message']);
        $this->assertSame(10000, (int) $this->invoiceOf($order)->amount);
    }

    // ── Pass 2 (2026-12-26): the other cells of edit and delete ──

    private function ownerEdits(Order $order): array
    {
        DB::table('invoice_types')->insertOrIgnore(['id' => 2, 'name' => 'Water', 'owner_user_id' => self::OWNER]);
        DB::table('tenants')->where('id', 1)->update(['property_id' => 5, 'unit_id' => 6]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['property_id' => 5, 'property_unit_id' => 6]);
        $this->actingAs(User::find(self::OWNER));

        return app(InvoiceService::class)->store(new Request([
            'id' => $order->invoice_id, 'property_id' => 5, 'property_unit_id' => 6, 'month' => 'December', 'due_date' => now()->toDateString(),
            'invoiceItem' => ['id' => [null], 'invoice_type_id' => [2], 'amount' => [500], 'description' => ['Water']],
        ]))->getData(true);
    }

    public function test_a_paid_invoice_cannot_be_edited(): void
    {
        $order = $this->stkOnTheInvoice(self::CASH_GATEWAY);
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'payment_id' => null]);
        DB::table('invoices')->where('id', $order->invoice_id)->update(['status' => INVOICE_STATUS_PAID]);

        $result = $this->ownerEdits($order);

        $this->assertFalse($result['status']);
        $this->assertStringContainsString('Paid invoices cannot be edited', $result['message']);
        $this->assertSame(10000, (int) $this->invoiceOf($order)->amount);
    }

    /** A platform payment the reconcile job gave up on: the money may be with us, so the invoice stays as it was. */
    public function test_a_lost_platform_payment_blocks_editing_and_deleting_the_invoice(): void
    {
        (require base_path('database/migrations/2026_12_14_000001_create_payment_reconciliations_table.php'))->up();
        $order = $this->stkOnTheInvoice();
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours(30)]);   // past the in-flight window
        DB::table('payment_reconciliations')->insert(['source' => 'rent', 'source_id' => $order->id, 'gateway' => 'mpesa', 'reference' => $order->payment_id,
            'attempts' => 9, 'last_state' => 'unknown', 'outcome' => 'gave_up', 'created_at' => now(), 'updated_at' => now()]);

        $edit = $this->ownerEdits($order);
        $this->assertFalse($edit['status']);
        $this->assertStringContainsString('Centresidence account', $edit['message']);
        $this->assertFalse($this->ownerDeletes($order->invoice_id)['status']);

        $this->assertSame(10000, (int) $this->invoiceOf($order)->amount);
        $this->assertNull($this->invoiceOf($order)->deleted_at);
    }

    // ── 4 + 5. The owner's wallet credit ──

    public function test_a_failed_wallet_line_leaves_the_balance_untouched(): void
    {
        $order = $this->stkOnTheInvoice();
        $this->ledgerInsertFails();

        $this->stkCallback($order)->assertOk();

        // Old code: balance +9,900 with no ledger line behind it (books:check wallet_ledger mismatch).
        $this->assertSame(0.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'));
        // Since round 2 pass 2 (2026-12-27) the payment is recorded whole or not at all: it stays pending for the
        // retry (CrashMidwayTest). Pass 1 let it stand paid without its credit, which nothing ever repaired.
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $order->fresh()->payment_status);
        $this->assertSame('Rent payment confirmed but not recorded yet', SystemIncident::sole()->title);
    }

    public function test_financing_is_not_taken_from_a_credit_that_failed(): void
    {
        config(['centresidence.enabled' => true]);
        $this->mock(\App\Centresidence\Services\PaymentModeService::class)->shouldReceive('isTransactionMode')->andReturn(true);
        $this->mock(\App\Centresidence\Services\RentSettlementService::class)->shouldNotReceive('handleRentPayment');
        $order = $this->stkOnTheInvoice();
        $this->ledgerInsertFails();

        $this->stkCallback($order)->assertOk();
    }

    public function test_financing_is_taken_from_a_credit_that_went_through(): void
    {
        config(['centresidence.enabled' => true]);
        $this->mock(\App\Centresidence\Services\PaymentModeService::class)->shouldReceive('isTransactionMode')->andReturn(true);
        $this->mock(\App\Centresidence\Services\RentSettlementService::class)->shouldReceive('handleRentPayment')->once();
        $order = $this->stkOnTheInvoice();

        $this->stkCallback($order)->assertOk();

        $this->assertSame(1, $this->walletCredits());
    }
}
