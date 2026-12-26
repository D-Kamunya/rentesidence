<?php

namespace Tests\Feature\Tenant;

use App\Models\DepositSettlement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DepositService;
use App\Services\DepositSettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Money flow-over pass 2 (2026-12-26): a deposit settlement may clear an unpaid invoice from the held
 * deposit (an "arrears" line). Before, the server took the line as posted:
 *  • a line on an invoice ALREADY PAID still came out of the deposit (the invoice was left alone), so the
 *    tenant paid that rent twice: once by M-Pesa or cash, once from the deposit;
 *  • a line for LESS than the invoice still marked the whole invoice paid (more: overcharged the deposit);
 *  • a line on an invoice the tenant was paying online at that moment cleared it under the payment;
 *  • two submits at once both read the deposit as held and saved two settlements.
 * The screen pre-fills the invoice amount, but the field is editable and the page can be stale.
 */
class DepositSettlementArrearsTest extends TestCase
{
    use Concerns\MoveInHarness;

    private User $owner;
    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.dsa_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'dsa_sqlite']);
        DB::purge('dsa_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings' => ['send_email_status' => 0]]);

        $this->schema();
        Schema::drop('tenant_deposits');
        foreach ([
            '2026_09_02_000001_create_tenant_deposits_table.php',
            '2026_09_03_000001_create_vacation_notices_table.php',
            '2026_09_03_000002_create_deposit_settlements_table.php',
            '2026_09_03_000003_add_tenant_response_to_deposit_settlements.php',
            '2026_09_04_000001_add_owner_response_to_deposit_settlements.php',
            '2026_12_14_000001_create_payment_reconciliations_table.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }
        Schema::create('currencies', function ($t) {
            $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable();
            $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES', 'currency_placement' => 'before', 'current_currency' => 'on']);

        $this->owner = User::create(['first_name' => 'Owner', 'email' => 'owner@example.test', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        User::create(['first_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN, 'status' => 1]);
        $tenantUser = User::create(['first_name' => 'Tia', 'email' => 'tia@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        $this->tenant = Tenant::create(['user_id' => $tenantUser->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_ACTIVE]);
        DB::table('tenant_deposits')->insert(['owner_user_id' => $this->owner->id, 'tenant_id' => $this->tenant->id, 'amount' => 30000,
            'status' => 'held', 'held_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function invoice(float $amount = 10000, int $status = INVOICE_STATUS_PENDING): int
    {
        return DB::table('invoices')->insertGetId(['owner_user_id' => $this->owner->id, 'tenant_id' => $this->tenant->id,
            'invoice_no' => 'INV-' . uniqid(), 'amount' => $amount, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function settle(int $invoiceId, float $amount): array
    {
        return app(DepositSettlementService::class)->record($this->tenant->fresh(),
            [['type' => 'arrears', 'description' => 'December rent', 'amount' => $amount, 'invoice_id' => $invoiceId]], 'mpesa', null, null, null);
    }

    private function nothingRecorded(int $invoiceId, int $invoiceStatus): void
    {
        $this->assertSame(0, DepositSettlement::count());
        $this->assertSame(30000.0, app(DepositService::class)->totalHeldForTenant($this->tenant->id));
        $this->assertSame($invoiceStatus, (int) DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    public function test_an_arrears_line_for_the_whole_unpaid_invoice_clears_it_from_the_deposit(): void
    {
        $inv = $this->invoice(10000);

        $res = $this->settle($inv, 10000);

        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(20000.0, (float) $res['refund']);
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $inv)->value('status'));
    }

    public function test_an_invoice_already_paid_is_never_paid_again_from_the_deposit(): void
    {
        $inv = $this->invoice(10000, INVOICE_STATUS_PAID);

        $res = $this->settle($inv, 10000);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('already paid', $res['message']);
        $this->nothingRecorded($inv, INVOICE_STATUS_PAID);
    }

    public function test_a_line_for_part_of_an_invoice_does_not_mark_the_whole_invoice_paid(): void
    {
        $inv = $this->invoice(10000);

        $res = $this->settle($inv, 4000);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('whole invoice', $res['message']);
        $this->nothingRecorded($inv, INVOICE_STATUS_PENDING);
    }

    public function test_a_line_for_more_than_the_invoice_is_refused(): void
    {
        $inv = $this->invoice(10000);

        $res = $this->settle($inv, 12000);

        $this->assertFalse($res['ok']);
        $this->nothingRecorded($inv, INVOICE_STATUS_PENDING);
    }

    public function test_an_invoice_the_tenant_is_paying_online_right_now_is_left_alone(): void
    {
        $inv = $this->invoice(10000);
        DB::table('orders')->insert(['invoice_id' => $inv, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => 'ws_CO_NOW',
            'created_at' => now(), 'updated_at' => now()]);

        $res = $this->settle($inv, 10000);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('still being confirmed', $res['message']);
        $this->nothingRecorded($inv, INVOICE_STATUS_PENDING);
    }

    /**
     * Two submits at once: the second waited for the first and must see the deposit as it is NOW. Shown by
     * the deposit reading held on the first look and settled on the second (what the waiting request sees).
     */
    public function test_a_second_submit_that_waited_for_the_first_records_nothing(): void
    {
        $real = app(DepositService::class);
        $this->partialMock(DepositService::class, function ($m) use ($real) {
            $m->shouldReceive('totalHeldForTenant')->andReturn(30000.0, 0.0);
            $m->shouldReceive('settleHeldForTenant')->andReturnUsing(fn (...$a) => $real->settleHeldForTenant(...$a));
        });

        $res = app(DepositSettlementService::class)->record($this->tenant->fresh(),
            [['type' => 'damage', 'description' => 'Window', 'amount' => 4000]], 'mpesa', null, null, null);

        $this->assertFalse($res['ok']);
        $this->assertSame(0, DepositSettlement::count());
    }
}
