<?php

namespace Tests\Feature\Tenant;

use App\Models\DepositSettlement;
use App\Models\HouseHuntApplication;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantDeposit;
use App\Models\User;
use App\Models\VacationNotice;
use App\Services\DepositService;
use App\Services\DepositSettlementService;
use App\Services\TenantApplicationService;
use App\Services\VacationNoticeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ★ The whole deposit, end to end, on ONE tenancy (the gate before the auto-booking family merges):
 *
 *   approved applicant signs → move-in invoice (deposit + first rent) → PAID → tenancy ACTIVE and the
 *   deposit HELD (a liability, never income) → monthly rent bills on its own, never re-billing the
 *   move-in month → tenant files notice to vacate → owner settles the deposit (deduction + refund) →
 *   ledger discharged, notice completed → tenant confirms receipt.
 *
 * The real move-out migrations are run (tenant_deposits, vacation_notices, deposit_settlements +
 * response columns) so the test exercises the true schema, not a hand-written copy.
 */
class DepositLifecycleEndToEndTest extends TestCase
{
    use Concerns\MoveInHarness;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.e2e_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'e2e_sqlite']);
        DB::purge('e2e_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-11-28 09:00:00'));
        config(['settings' => ['send_email_status' => 0, 'application_payment_days' => 3, 'application_hold_days' => 7, 'vacation_notice_days' => 30]]);

        $this->schema();
        // Swap the harness's hand-made tenant_deposits for the REAL move-out migrations.
        Schema::drop('tenant_deposits');
        foreach ([
            '2026_09_02_000001_create_tenant_deposits_table.php',
            '2026_09_03_000001_create_vacation_notices_table.php',
            '2026_09_03_000002_create_deposit_settlements_table.php',
            '2026_09_03_000003_add_tenant_response_to_deposit_settlements.php',
            '2026_09_04_000001_add_owner_response_to_deposit_settlements.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }
        // Settlement notices format money (currencyPrice → currencies), as in production.
        Schema::create('currencies', function ($t) {
            $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable();
            $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES', 'currency_placement' => 'before', 'current_currency' => 'on']);

        $this->owner = User::create(['first_name' => 'Owner', 'email' => 'owner@example.test', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        User::create(['first_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN, 'status' => 1]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => $this->owner->id, 'name' => 'Block A']);
        DB::table('property_units')->insert([
            'id' => 7, 'property_id' => 1, 'unit_name' => 'A1', 'general_rent' => 30000,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_one_deposit_from_move_in_invoice_to_confirmed_refund(): void
    {
        $pipeline = app(TenantApplicationService::class);
        $deposits = app(DepositService::class);

        // ── 1. Signed, lease from 1 Dec, deposit = one month's rent, full first month ─────────────
        $app = $this->awaitingSignature(true, 'full', '2026-12-01', 100);
        $this->assertSame('payment', $pipeline->afterSignature($app->id, 'signed')['stage']);
        $app->refresh();
        $tenantId = (int) $app->tenant_id;
        $moveIn   = Invoice::find($app->move_in_invoice_id);
        $this->assertSame(60000.0, (float) $moveIn->amount);                       // 2× rent up front
        $this->assertSame(0.0, $deposits->totalHeldForTenant($tenantId));           // invoiced ≠ held
        $this->assertSame(30000.0, $deposits->pendingDepositForTenant($tenantId));  // "awaiting payment"

        // ── 2. Paid → active + deposit HELD ─────────────────────────────────────────────────────
        $moveIn->status = INVOICE_STATUS_PAID;
        $moveIn->save();
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::find($tenantId)->status);
        $this->assertSame(HOUSE_HUNT_APPLICATION_ACCEPTED, (int) $app->fresh()->status);
        $this->assertSame(30000.0, $deposits->totalHeldForTenant($tenantId));
        $this->assertSame(30000.0, $deposits->totalHeldForOwner($this->owner->id));
        $this->assertSame(0.0, $deposits->pendingDepositForTenant($tenantId));
        $this->assertSame(30000.0, (float) $moveIn->rentPortion());                // only rent is commissionable

        // ── 3. Rent bills on its own: nothing in Nov, Dec already covered, Jan billed once ───────
        Artisan::call('generate:invoice');                                          // 28 Nov
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $tenantId)->count());      // Dec = the move-in invoice
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00'));
        Artisan::call('generate:invoice');
        Artisan::call('generate:invoice');                                          // idempotent
        $jan = Invoice::where('tenant_id', $tenantId)->where('billing_period', '2027-01-01')->get();
        $this->assertCount(1, $jan);
        $this->assertSame(30000.0, (float) $jan->first()->amount);                 // rent only, no deposit again

        $jan->first()->update(['status' => INVOICE_STATUS_PAID]);
        $this->assertSame(30000.0, $deposits->totalHeldForTenant($tenantId));      // paying rent never touches the deposit

        // ── 4. Notice to vacate ──────────────────────────────────────────────────────────────────
        $tenant = Tenant::find($tenantId);
        $notice = app(VacationNoticeService::class)->fileNotice($tenant, '2027-02-28', 'Relocating');
        $this->assertTrue($notice['ok']);
        $this->assertTrue((bool) $notice['meets_notice']);

        // ── 5. Owner settles: KES 4,000 damage, KES 26,000 refunded ─────────────────────────────
        Carbon::setTestNow(Carbon::parse('2027-02-28 12:00:00'));
        $res = app(DepositSettlementService::class)->record($tenant->fresh(),
            [['type' => 'damage', 'description' => 'Broken window', 'amount' => 4000]],
            'mpesa', 'QAB12CD34', '2027-02-28', 'Window repaired');
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(26000.0, (float) $res['refund']);

        $this->assertSame(0.0, $deposits->totalHeldForTenant($tenantId));          // ledger discharged
        $d = TenantDeposit::where('tenant_id', $tenantId)->first();
        $this->assertSame(TenantDeposit::STATUS_SETTLED, $d->status);
        $this->assertSame(26000.0, (float) $d->released_amount);
        $this->assertSame(VacationNotice::STATUS_COMPLETED, VacationNotice::find($notice['notice_id'])->status);

        // ── 6. Tenant confirms receipt — the end of the deposit's life ──────────────────────────
        $settlement = DepositSettlement::find($res['settlement_id']);
        $this->assertSame(30000.0, (float) $settlement->deposit_held);
        $this->assertSame(4000.0, (float) $settlement->total_deductions);
        $ack = app(DepositSettlementService::class)->respond($settlement, $tenant->fresh(), 'confirm');
        $this->assertTrue($ack['ok']);
        $this->assertSame(DepositSettlement::STATUS_CONFIRMED, $settlement->fresh()->status);

        // Nothing was ever charged twice: move-in (Dec) + Jan rent, no stray deposit lines.
        $this->assertSame(2, Invoice::where('tenant_id', $tenantId)->count());
    }
}
