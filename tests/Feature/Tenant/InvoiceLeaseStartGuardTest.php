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
            $t->date('rent_bills_from')->nullable();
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
        Schema::create('property_units', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_id')->nullable(); $t->string('unit_name')->nullable();
            $t->decimal('general_rent', 14, 2)->nullable(); $t->decimal('security_deposit', 14, 2)->nullable();
            $t->unsignedTinyInteger('security_deposit_type')->nullable(); $t->unsignedTinyInteger('rent_type')->nullable();
            $t->integer('monthly_due_day')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_types', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->decimal('tax', 8, 2)->default(0); $t->boolean('is_default')->default(false); $t->integer('status')->default(1);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenant_deposits', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedBigInteger('invoice_item_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('status')->nullable();
            $t->timestamp('held_at')->nullable(); $t->timestamp('released_at')->nullable(); $t->timestamps();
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

    /** An import's Opening Balance is arrears, not rent: it held a yearly tenant's rent off for the whole year (2026-12-28). */
    public function test_an_opening_balance_never_stands_in_for_yearly_or_custom_rent(): void
    {
        $yearly = $this->makeTenant(21, '2026-01-01', INVOICE_RECURRING_TYPE_YEARLY);
        $custom = $this->makeTenant(22, '2026-01-01', INVOICE_RECURRING_TYPE_CUSTOM);
        DB::table('invoice_recurring_settings')->where('property_unit_id', 22)->update(['cycle_day' => 30]);
        DB::table('invoice_types')->insertOrIgnore(['id' => 1, 'owner_user_id' => $yearly->owner_user_id, 'name' => 'Rent']); // the rent lines' type
        $obType = DB::table('invoice_types')->insertGetId(['owner_user_id' => $yearly->owner_user_id, 'name' => 'Opening Balance']);
        foreach ([$yearly, $custom] as $t) {
            $inv = Invoice::create(['tenant_id' => $t->id, 'owner_user_id' => $t->owner_user_id, 'property_id' => 1, 'property_unit_id' => $t->unit_id,
                'amount' => 4500, 'status' => INVOICE_STATUS_PENDING, 'billing_period' => null]);
            DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'invoice_type_id' => $obType, 'amount' => 4500, 'description' => 'Balance carried over on import']);
        }

        Artisan::call('generate:invoice');

        foreach ([$yearly, $custom] as $t) {
            $this->assertSame(2, Invoice::where('tenant_id', $t->id)->count(), 'unit ' . $t->unit_id); // the balance + the rent
        }
        Artisan::call('generate:invoice'); // and the rent itself still counts: never twice
        $this->assertSame(2, Invoice::where('tenant_id', $yearly->id)->count());
        $this->assertSame(2, Invoice::where('tenant_id', $custom->id)->count());
    }

    /* ── "No charge this period" really means no charge (2026-12-28). Before: nothing was created and the next
       06:00 run billed the full month anyway, because it only skips a month that already has a rent invoice. ── */

    public function test_no_charge_this_period_is_never_billed_by_the_next_run(): void
    {
        $tenant = $this->makeTenant(14, '2026-12-01');
        $res = app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, 'skip');
        $this->assertTrue($res['ok']);
        $this->assertStringContainsString('January 2027', $res['message']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(0, Invoice::where('tenant_id', $tenant->id)->count());

        Carbon::setTestNow(Carbon::parse('2027-01-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(['2027-01-01'], Invoice::where('tenant_id', $tenant->id)->pluck('billing_period')->map(fn ($d) => substr($d, 0, 10))->all());
    }

    public function test_no_charge_with_a_deposit_raises_only_the_deposit(): void
    {
        $tenant = $this->makeTenant(15, '2026-12-01');
        $res = app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, 'skip', null, 5000);
        $this->assertTrue($res['ok'], $res['message']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $tenant->id)->count()); // the deposit, no December rent
        $this->assertNull(Invoice::where('tenant_id', $tenant->id)->value('billing_period'));
    }

    public function test_no_charge_for_a_lease_that_starts_next_month_skips_that_month(): void
    {
        $tenant = $this->makeTenant(16, '2027-01-01');
        app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, 'skip');

        Carbon::setTestNow(Carbon::parse('2027-01-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(0, Invoice::where('tenant_id', $tenant->id)->count());
        Carbon::setTestNow(Carbon::parse('2027-02-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $tenant->id)->where('billing_period', '2027-02-01')->count());
    }

    public function test_after_no_charge_the_first_invoice_and_pay_ahead_start_next_month(): void
    {
        $svc = app(InvoiceRecurringService::class);
        $tenant = $this->makeTenant(17, '2026-12-01');
        $svc->generateFirstInvoice($tenant, 'skip');
        $tenant->refresh();

        $this->assertSame('January 2027', $svc->firstInvoiceContext($tenant)['period_label']);
        $this->assertSame('2027-01-01', $svc->upcomingRentMonths($tenant, 3)[0]['period']);
    }

    public function test_pay_ahead_never_offers_a_month_before_the_lease(): void
    {
        $tenant = $this->makeTenant(18, '2027-02-01');
        $this->assertSame('2027-02-01', app(InvoiceRecurringService::class)->upcomingRentMonths($tenant, 3)[0]['period']);
    }

    public function test_the_first_invoice_offer_says_when_rent_starts_if_nothing_is_charged(): void
    {
        $tenant = $this->makeTenant(19, '2026-12-01');
        $this->assertSame('January 2027', app(InvoiceRecurringService::class)->firstInvoiceContext($tenant)['next_period_label']);
    }

    /* ── The lease's own month with no first-invoice choice is pro-rated, never the whole month (user 2026-12-28).
       Live: a tenancy added on 27 Dec with no choice was billed a full 9,500 for December at 06:00 the next day. ── */

    public function test_the_run_pro_rates_a_lease_that_started_this_month_when_nothing_was_chosen(): void
    {
        $tenant = $this->makeTenant(31, '2026-12-27');
        Carbon::setTestNow(Carbon::parse('2026-12-28 06:00:00'));

        Artisan::call('generate:invoice');

        $inv = Invoice::where('tenant_id', $tenant->id)->get();
        $this->assertCount(1, $inv);
        $this->assertSame('2026-12-01', substr($inv[0]->billing_period, 0, 10));
        $this->assertEquals(round(20000 / 31 * 5, 2), (float) $inv[0]->amount); // 27–31 Dec: 3,225.81, not 20,000
        $lines = DB::table('invoice_items')->where('invoice_id', $inv[0]->id)->get();
        $this->assertCount(1, $lines);
        $this->assertSame(1, (int) $lines[0]->invoice_type_id); // the rent type, as the move-in pro-rate bills it
        $this->assertStringContainsString('pro-rated (5/31 days)', $lines[0]->description);

        Artisan::call('generate:invoice'); // never twice
        $this->assertSame(1, Invoice::where('tenant_id', $tenant->id)->count());

        // January is a whole month.
        Carbon::setTestNow(Carbon::parse('2027-01-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertEquals(20000, (float) Invoice::where('tenant_id', $tenant->id)->where('billing_period', '2027-01-01')->value('amount'));
    }

    public function test_a_lease_from_the_first_or_an_earlier_month_is_still_billed_in_full(): void
    {
        $first   = $this->makeTenant(32, '2026-12-01');
        $earlier = $this->makeTenant(33, '2026-10-17');
        $none    = $this->makeTenant(34, null);
        Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00'));

        Artisan::call('generate:invoice');

        foreach ([$first, $earlier, $none] as $t) {
            $this->assertEquals(20000, (float) Invoice::where('tenant_id', $t->id)->value('amount'), 'unit ' . $t->unit_id);
        }
    }

    public function test_the_owners_full_first_month_choice_stands(): void
    {
        $tenant = $this->makeTenant(35, '2026-12-27');
        Carbon::setTestNow(Carbon::parse('2026-12-27 15:00:00'));
        $res = app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, 'full');
        $this->assertTrue($res['ok']);

        Carbon::setTestNow(Carbon::parse('2026-12-28 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $tenant->id)->count());
        $this->assertEquals(20000, (float) Invoice::where('tenant_id', $tenant->id)->value('amount'));
    }

    public function test_pay_ahead_shows_and_bills_the_lease_month_from_move_in(): void
    {
        $tenant = $this->makeTenant(36, '2026-12-27');
        Carbon::setTestNow(Carbon::parse('2026-12-27 15:00:00'));

        $months = app(InvoiceRecurringService::class)->upcomingRentMonths($tenant, 2);
        $this->assertSame('2026-12-01', $months[0]['period']);
        $this->assertEquals(round(20000 / 31 * 5, 2), $months[0]['amount']);
        $this->assertEquals(20000, $months[1]['amount']);

        Schema::create('vacation_notices', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_id'); $t->string('status')->nullable(); $t->timestamps(); });
        $this->be(User::find($tenant->user_id));
        $req = \Illuminate\Http\Request::create('/tenant/invoice/pay-upcoming', 'POST', ['periods' => ['2026-12-01', '2027-01-01']]);
        $this->app->instance('request', $req);
        (new \App\Http\Controllers\Tenant\InvoiceController())->generateUpcoming($req);

        $this->assertEquals(round(20000 / 31 * 5, 2), (float) Invoice::where('tenant_id', $tenant->id)->where('billing_period', '2026-12-01')->value('amount'));
        $this->assertEquals(20000, (float) Invoice::where('tenant_id', $tenant->id)->where('billing_period', '2027-01-01')->value('amount'));
    }

    /* ── What counts as "already billed" (user 2026-12-28, after the duplicate-tenancy double bill). Each of these was
       proven to bill twice, or never, by a probe on the old code. ── */

    private function rentType(int $ownerId): void
    {
        DB::table('invoice_types')->insertOrIgnore(['id' => 1, 'owner_user_id' => $ownerId, 'name' => 'Rent']);
    }

    private function handMade(Tenant $t, string $type, array $attrs = []): Invoice
    {
        $typeId = DB::table('invoice_types')->where('owner_user_id', $t->owner_user_id)->where('name', $type)->value('id')
            ?: DB::table('invoice_types')->insertGetId(['owner_user_id' => $t->owner_user_id, 'name' => $type]);
        $inv = Invoice::create(array_merge(['tenant_id' => $t->id, 'owner_user_id' => $t->owner_user_id, 'property_id' => 1,
            'property_unit_id' => $t->unit_id, 'amount' => 1500, 'status' => INVOICE_STATUS_PENDING, 'billing_period' => null], $attrs));
        DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'invoice_type_id' => $typeId, 'amount' => 1500, 'description' => $type]);
        return $inv;
    }

    public function test_a_transfer_mid_month_never_bills_the_month_again_on_the_new_unit(): void
    {
        $t = $this->makeTenant(41, '2026-10-01');
        Artisan::call('generate:invoice'); // December, on unit 41
        // What transferUnit does: the same tenancy moves to unit 42; the rent setting is the new unit's.
        $s = InvoiceRecurringSetting::create(['owner_user_id' => $t->owner_user_id, 'property_id' => 1, 'property_unit_id' => 42,
            'invoice_prefix' => 'INV', 'recurring_type' => INVOICE_RECURRING_TYPE_MONTHLY, 'due_day_after' => 5, 'amount' => 25000, 'status' => ACTIVE]);
        DB::table('invoice_recurring_setting_items')->insert(['invoice_recurring_setting_id' => $s->id, 'invoice_type_id' => 1, 'amount' => 25000, 'description' => 'Rent']);
        $t->update(['unit_id' => 42]);

        Carbon::setTestNow(Carbon::parse('2026-12-16 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $t->id)->where('billing_period', '2026-12-01')->count()); // before: 20,000 + 25,000

        Carbon::setTestNow(Carbon::parse('2027-01-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertEquals(25000, (float) Invoice::where('tenant_id', $t->id)->where('billing_period', '2027-01-01')->value('amount')); // the new unit's rent from here
    }

    public function test_a_yearly_first_invoice_raised_in_december_for_a_january_lease_is_that_years_rent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));
        $t = $this->makeTenant(43, '2027-01-10', INVOICE_RECURRING_TYPE_YEARLY);
        $this->assertTrue(app(InvoiceRecurringService::class)->generateFirstInvoice($t, 'full')['ok']);

        Carbon::setTestNow(Carbon::parse('2027-01-11 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $t->id)->count()); // before: the year billed twice
    }

    public function test_a_water_or_repair_invoice_never_stands_in_for_yearly_or_custom_rent(): void
    {
        $yearly = $this->makeTenant(45, '2026-01-01', INVOICE_RECURRING_TYPE_YEARLY);
        $custom = $this->makeTenant(46, '2026-01-01', INVOICE_RECURRING_TYPE_CUSTOM);
        DB::table('invoice_recurring_settings')->where('property_unit_id', 46)->update(['cycle_day' => 30]);
        $this->handMade($yearly, 'Water');
        $this->handMade($custom, 'Repairs');

        Artisan::call('generate:invoice');

        $this->assertSame(1, Invoice::where('tenant_id', $yearly->id)->whereNotNull('billing_period')->count()); // before: blocked all year
        $this->assertSame(1, Invoice::where('tenant_id', $custom->id)->whereNotNull('billing_period')->count());
    }

    public function test_a_deleted_rent_invoice_waives_its_month(): void
    {
        $t = $this->makeTenant(47, '2026-10-01');
        Artisan::call('generate:invoice');
        Invoice::where('tenant_id', $t->id)->first()->delete(); // the owner's Delete

        Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(0, Invoice::where('tenant_id', $t->id)->count());             // before: re-billed every morning
        $this->assertSame(1, Invoice::withTrashed()->where('tenant_id', $t->id)->count()); // kept, as deleted

        $months = app(InvoiceRecurringService::class)->upcomingRentMonths($t, 2);
        $this->assertSame('waived', $months[0]['state']); // pay-ahead never offers it again
        $this->assertSame('available', $months[1]['state']);

        Carbon::setTestNow(Carbon::parse('2027-01-02 06:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $t->id)->where('billing_period', '2027-01-01')->count()); // only that month
    }

    public function test_an_older_hand_made_rent_invoice_holds_its_month_and_a_water_one_does_not(): void
    {
        $rent  = $this->makeTenant(48, '2026-10-01');
        $water = $this->makeTenant(49, '2026-10-01');
        $this->rentType($rent->owner_user_id);
        $this->handMade($rent, 'Rent', ['month' => 'December']);   // made before hand-made invoices carried a period
        $this->handMade($water, 'Water', ['month' => 'December']);

        Artisan::call('generate:invoice');

        $this->assertSame(1, Invoice::where('tenant_id', $rent->id)->count());   // before: December billed again
        $this->assertSame(2, Invoice::where('tenant_id', $water->id)->count());  // the water + the rent
        $this->assertSame('invoiced', app(InvoiceRecurringService::class)->upcomingRentMonths($rent, 1)[0]['state']);
    }

    public function test_a_hand_made_invoices_month_is_the_nearest_one(): void
    {
        $at = fn ($d) => Carbon::parse($d);
        $this->assertSame('2027-01-01', InvoiceRecurringService::periodForMonthName('January', $at('2026-12-28'))->toDateString());
        $this->assertSame('2026-11-01', InvoiceRecurringService::periodForMonthName('November', $at('2027-01-03'))->toDateString());
        $this->assertSame('2026-12-01', InvoiceRecurringService::periodForMonthName('December', $at('2026-12-28'))->toDateString());
        $this->assertNull(InvoiceRecurringService::periodForMonthName('Smarch', $at('2026-12-28')));
    }

    public function test_a_hand_made_rent_invoice_records_its_month_and_a_water_one_does_not(): void
    {
        $t = $this->makeTenant(50, '2026-10-01');
        $this->rentType($t->owner_user_id);
        $waterType = DB::table('invoice_types')->insertGetId(['owner_user_id' => $t->owner_user_id, 'name' => 'Water']);
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->integer('status')->default(1);
            foreach (['max_invoice', 'max_auto_invoice', 'max_tenant', 'max_unit', 'max_property', 'max_maintainer', 'is_trail'] as $c) { $t->integer($c)->nullable(); }
            $t->dateTime('start_date')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('owner_packages')->insert(['user_id' => $t->owner_user_id, 'status' => 1, 'max_invoice' => 1000, 'end_date' => '2030-01-01']);
        $this->be(User::find($t->owner_user_id));
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));
        $save = function (int $typeId, string $month) use ($t) {
            $req = \Illuminate\Http\Request::create('/owner/invoice/store', 'POST', ['month' => $month, 'due_date' => '2027-01-05',
                'invoiceItem' => ['invoice_type_id' => [$typeId], 'id' => [null], 'amount' => [1500], 'description' => [null]]]);
            $m = new \ReflectionMethod(\App\Services\InvoiceService::class, 'getOrCreateInvoice');
            $m->setAccessible(true);
            return $m->invoke(new \App\Services\InvoiceService(), $req, '', $t);
        };

        $this->assertSame('2027-01-01', substr($save(1, 'January')->billing_period, 0, 10)); // rent: its month, next year
        $this->assertNull($save($waterType, 'December')->billing_period);                   // water: no rent month
    }

    public function test_yearly_and_custom_rent_waived_or_billed_on_another_unit_is_not_billed_again(): void
    {
        $cases = [];
        foreach ([[51, INVOICE_RECURRING_TYPE_YEARLY, 'waived'], [52, INVOICE_RECURRING_TYPE_YEARLY, 'moved'],
                  [53, INVOICE_RECURRING_TYPE_CUSTOM, 'waived'], [54, INVOICE_RECURRING_TYPE_CUSTOM, 'moved']] as [$unit, $type, $how]) {
            $cases[] = [$this->makeTenant($unit, '2026-01-01', $type), $how];
        }
        DB::table('invoice_recurring_settings')->whereIn('property_unit_id', [53, 54])->update(['cycle_day' => 30]);
        Artisan::call('generate:invoice');
        foreach ($cases as [$t, $how]) {
            $how === 'waived'
                ? Invoice::where('tenant_id', $t->id)->first()->delete()                    // the owner's Delete
                : Invoice::where('tenant_id', $t->id)->update(['property_unit_id' => 99]);  // billed on the unit before a transfer
        }

        Carbon::setTestNow(Carbon::parse('2026-12-05 06:00:00'));
        Artisan::call('generate:invoice');

        foreach ($cases as [$t, $how]) {
            $this->assertSame($how === 'waived' ? 0 : 1, Invoice::where('tenant_id', $t->id)->count(), 'unit ' . $t->unit_id . ' ' . $how);
        }
    }
}
