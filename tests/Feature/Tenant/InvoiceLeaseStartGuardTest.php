<?php

namespace Tests\Feature\Tenant;

use App\Models\Invoice;
use App\Models\InvoiceRecurringSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceRecurringService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A tenancy is never billed for a month before its lease begins. Before this guard, the daily
 * generate:invoice run billed the CURRENT month for every active tenant — so a tenant activated on
 * 2 Dec with a lease starting 1 Jan was billed for December, and the move-in invoice did the same.
 */
class InvoiceLeaseStartGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.lease_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'lease_sqlite']);
        DB::purge('lease_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00'));

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('contact_number')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedTinyInteger('role')->nullable();
            $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('properties', function ($t) {
            $t->id();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->string('name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('tenants', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('unit_id')->nullable();
            $t->unsignedTinyInteger('status')->nullable();
            $t->date('lease_start_date')->nullable();
            $t->decimal('general_rent', 14, 2)->nullable();
            $t->decimal('security_deposit', 14, 2)->nullable();
            $t->unsignedTinyInteger('security_deposit_type')->nullable();
            $t->string('pay_token')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('invoice_recurring_settings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->string('invoice_prefix')->nullable();
            $t->unsignedTinyInteger('recurring_type')->nullable();
            $t->integer('cycle_day')->nullable();
            $t->integer('due_day_after')->nullable();
            $t->decimal('amount', 14, 2)->default(0);
            $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('invoice_recurring_setting_items', function ($t) {
            $t->id();
            $t->unsignedBigInteger('invoice_recurring_setting_id');
            $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0);
            $t->string('description')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('invoices', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('invoice_no')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('invoice_recurring_setting_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->string('month')->nullable();
            $t->date('billing_period')->nullable();
            $t->dateTime('due_date')->nullable();
            $t->string('payment_token')->nullable();
            $t->timestamp('payment_token_expires_at')->nullable();
            $t->decimal('amount', 14, 2)->default(0);
            $t->unsignedTinyInteger('status')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('invoice_items', function ($t) {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0);
            $t->string('description')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeTenant(int $unitId, ?string $leaseStart, int $recurringType = INVOICE_RECURRING_TYPE_MONTHLY): Tenant
    {
        $owner = User::firstOrCreate(['email' => 'owner@example.test'], ['first_name' => 'Owner', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        DB::table('properties')->insertOrIgnore(['id' => 1, 'owner_user_id' => $owner->id, 'name' => 'Block A']);
        $user = User::create(['first_name' => 'T' . $unitId, 'contact_number' => '2547000000' . $unitId, 'owner_user_id' => $owner->id, 'role' => USER_ROLE_TENANT, 'status' => 1]);

        $tenant = Tenant::create([
            'user_id' => $user->id, 'owner_user_id' => $owner->id, 'property_id' => 1, 'unit_id' => $unitId,
            'status' => TENANT_STATUS_ACTIVE, 'general_rent' => 20000, 'lease_start_date' => $leaseStart,
        ]);

        $setting = InvoiceRecurringSetting::create([
            'owner_user_id' => $owner->id, 'property_id' => 1, 'property_unit_id' => $unitId,
            'invoice_prefix' => 'INV', 'recurring_type' => $recurringType, 'due_day_after' => 5,
            'amount' => 20000, 'status' => ACTIVE,
        ]);
        DB::table('invoice_recurring_setting_items')->insert([
            'invoice_recurring_setting_id' => $setting->id, 'invoice_type_id' => 1, 'amount' => 20000, 'description' => 'Rent',
        ]);

        return $tenant;
    }

    public function test_lease_not_started_rules(): void
    {
        $svc = app(InvoiceRecurringService::class);

        $nextMonth = new Tenant(['lease_start_date' => '2027-01-01']);
        $laterThisMonth = new Tenant(['lease_start_date' => '2026-12-20']);
        $noLease = new Tenant(['lease_start_date' => null]);

        $this->assertTrue($svc->leaseNotStarted($nextMonth, INVOICE_RECURRING_TYPE_MONTHLY));
        // Starting later THIS month is the move-in pro-rate's job, not a skip.
        $this->assertFalse($svc->leaseNotStarted($laterThisMonth, INVOICE_RECURRING_TYPE_MONTHLY));
        $this->assertFalse($svc->leaseNotStarted($noLease, INVOICE_RECURRING_TYPE_MONTHLY));
        // Yearly/custom wait for the lease day itself.
        $this->assertTrue($svc->leaseNotStarted($laterThisMonth, INVOICE_RECURRING_TYPE_YEARLY));

        $this->assertSame('2027-01-01', $svc->firstBillablePeriod($nextMonth)->toDateString());
        $this->assertSame('2026-12-01', $svc->firstBillablePeriod($laterThisMonth)->toDateString());
        $this->assertSame('2026-12-01', $svc->firstBillablePeriod($noLease)->toDateString());
    }

    public function test_cron_skips_a_tenant_whose_lease_starts_next_month(): void
    {
        $future  = $this->makeTenant(11, '2027-01-01');
        $current = $this->makeTenant(12, '2026-11-15');

        Artisan::call('generate:invoice');

        $this->assertSame(0, Invoice::where('tenant_id', $future->id)->count());
        $this->assertSame(1, Invoice::where('tenant_id', $current->id)->where('billing_period', '2026-12-01')->count());

        // Once January arrives, the future tenant is billed for January — their first month.
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $future->id)->where('billing_period', '2027-01-01')->count());
    }

    public function test_move_in_invoice_bills_the_lease_month_and_the_cron_then_skips_it(): void
    {
        $tenant = $this->makeTenant(13, '2027-01-01');

        $res = app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, 'full');
        $this->assertTrue($res['ok']);
        $this->assertSame(1, Invoice::where('id', $res['invoice_id'])->where('billing_period', '2027-01-01')->count());

        // January cron run: the move-in invoice already holds January's slot → no double bill.
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $tenant->id)->count());
    }
}
