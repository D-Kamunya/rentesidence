<?php

namespace Tests\Feature\Invoice;

use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceRecurringService;
use App\Services\OwnerAdvisor\OwnerSetupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A unit saved without a rent type (monthly / yearly / custom) used to leave its tenant unbilled
 * forever, silently: ensureUnitRecurringSetting returned null and nothing told the owner.
 *  - Placing a tenant now (add, transfer, application, import) makes such a unit monthly, due on the
 *    tenant's day, so new tenants are billed.
 *  - Existing tenants are never billed by the 06:00 run without a choice: they're named to the owner
 *    (checklist, Tenants list, the tenant's page), and saving a rent type on the unit starts billing.
 */
class RentScheduleNoRentTypeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.rs_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'rs_sqlite']);
        DB::purge('rs_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('deposit_policy', 20)->nullable(); $t->decimal('deposit_policy_value', 12, 2)->nullable(); $t->timestamp('deposit_policy_set_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable(); $t->decimal('general_rent', 14, 2)->default(0); $t->unsignedTinyInteger('rent_type')->nullable(); $t->unsignedTinyInteger('monthly_due_day')->nullable(); $t->unsignedTinyInteger('yearly_due_day')->nullable(); $t->unsignedTinyInteger('security_deposit_type')->default(0); $t->decimal('security_deposit', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->unsignedTinyInteger('status')->nullable(); $t->string('pay_token', 48)->nullable(); $t->decimal('general_rent', 14, 2)->nullable(); $t->string('due_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_recurring_settings', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable(); $t->string('invoice_prefix')->nullable(); $t->dateTime('start_date')->nullable(); $t->unsignedTinyInteger('recurring_type')->nullable(); $t->unsignedTinyInteger('cycle_day')->nullable(); $t->unsignedTinyInteger('due_day_after')->nullable(); $t->decimal('amount', 14, 2)->default(0); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_recurring_setting_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_recurring_setting_id'); $t->unsignedBigInteger('invoice_type_id')->nullable(); $t->decimal('amount', 14, 2)->default(0); $t->string('description')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_types', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable(); $t->decimal('tax', 8, 2)->default(0); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_accounts', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->boolean('applies_to_all')->default(true); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        \App\Services\DepositPolicyService::flushCache();

        foreach ([1, 2] as $owner) {
            DB::table('users')->insert(['id' => $owner, 'first_name' => 'Owner' . $owner, 'role' => USER_ROLE_OWNER]);
            DB::table('invoice_types')->insert(['owner_user_id' => $owner, 'name' => 'Rent', 'status' => 1]);
        }
        DB::table('properties')->insert([['id' => 10, 'owner_user_id' => 1, 'name' => 'Riverside'], ['id' => 20, 'owner_user_id' => 2, 'name' => 'Hilltop']]);
    }

    private function unit(int $id, int $property, ?int $rentType, int $rent = 12000): void
    {
        DB::table('property_units')->insert(['id' => $id, 'property_id' => $property, 'unit_name' => 'U' . $id, 'general_rent' => $rent, 'rent_type' => $rentType]);
    }

    private function tenant(int $id, int $owner, int $unit, string $first, array $extra = []): Tenant
    {
        DB::table('users')->insert(['id' => 100 + $id, 'first_name' => $first, 'last_name' => 'T', 'role' => USER_ROLE_TENANT, 'owner_user_id' => $owner]);
        DB::table('tenants')->insert($extra + ['id' => $id, 'user_id' => 100 + $id, 'owner_user_id' => $owner, 'property_id' => $owner === 1 ? 10 : 20, 'unit_id' => $unit, 'status' => TENANT_STATUS_ACTIVE, 'general_rent' => 12000, 'due_date' => '7']);

        return Tenant::find($id);
    }

    private function svc(): InvoiceRecurringService
    {
        return app(InvoiceRecurringService::class);
    }

    // ── New tenants: placing one on a unit with no rent type makes it monthly ────────

    public function test_placing_a_tenant_on_a_unit_with_no_rent_type_makes_it_monthly_on_their_due_day(): void
    {
        $this->unit(1, 10, null);
        $t = $this->tenant(1, 1, 1, 'Amina');

        $setting = $this->svc()->ensureUnitRecurringSetting($t, true);

        $this->assertNotNull($setting);
        $this->assertSame(INVOICE_RECURRING_TYPE_MONTHLY, (int) $setting->recurring_type);
        $this->assertSame(7, (int) $setting->due_day_after);
        $this->assertEquals(12000, (float) $setting->amount);
        $unit = DB::table('property_units')->find(1);
        $this->assertSame(PROPERTY_UNIT_RENT_TYPE_MONTHLY, (int) $unit->rent_type);
        $this->assertSame(7, (int) $unit->monthly_due_day);
    }

    public function test_a_missing_or_nonsense_due_day_falls_back_to_the_fifth(): void
    {
        $this->unit(1, 10, null);
        $t = $this->tenant(1, 1, 1, 'Amina', ['due_date' => null]);

        $this->assertSame(5, (int) $this->svc()->ensureUnitRecurringSetting($t, true)->due_day_after);

        $this->unit(2, 10, null);
        $odd = $this->tenant(2, 1, 2, 'Brian', ['due_date' => '45']);              // no 45th of the month
        $this->assertSame(5, (int) $this->svc()->ensureUnitRecurringSetting($odd, true)->due_day_after);
        $this->assertSame(5, (int) DB::table('property_units')->find(2)->monthly_due_day);
    }

    public function test_without_the_opt_in_nothing_changes_so_the_daily_run_never_starts_billing_existing_tenants(): void
    {
        $this->unit(1, 10, null);
        $t = $this->tenant(1, 1, 1, 'Amina');

        $this->assertNull($this->svc()->ensureUnitRecurringSetting($t));
        $this->assertNull(DB::table('property_units')->find(1)->rent_type);
        $this->assertSame(0, DB::table('invoice_recurring_settings')->count());
    }

    public function test_custom_lease_units_and_units_with_a_rent_type_are_left_as_they_are(): void
    {
        $this->unit(1, 10, PROPERTY_UNIT_RENT_TYPE_CUSTOM);
        $this->unit(2, 10, PROPERTY_UNIT_RENT_TYPE_YEARLY);
        $custom = $this->tenant(1, 1, 1, 'Amina');
        $yearly = $this->tenant(2, 1, 2, 'Brian');

        $this->assertNull($this->svc()->ensureUnitRecurringSetting($custom, true));
        $this->assertSame(PROPERTY_UNIT_RENT_TYPE_CUSTOM, (int) DB::table('property_units')->find(1)->rent_type);
        $this->assertSame(INVOICE_RECURRING_TYPE_YEARLY, (int) $this->svc()->ensureUnitRecurringSetting($yearly, true)->recurring_type);
        $this->assertSame(PROPERTY_UNIT_RENT_TYPE_YEARLY, (int) DB::table('property_units')->find(2)->rent_type);
    }

    public function test_every_path_that_places_a_tenant_opts_in_and_the_daily_run_and_read_paths_do_not(): void
    {
        $optIn = [
            'app/Services/TenantService.php'             => 2, // add (step 3) + transfer
            'app/Services/TenantApplicationService.php'  => 2, // application assigned + move-in paid
            'app/Services/Import/TenantImportService.php' => 1,
        ];
        foreach ($optIn as $file => $n) {
            $this->assertSame($n, preg_match_all('/ensureUnitRecurringSetting\([^)]*\)?\s*,\s*true\)/', file_get_contents(base_path($file))), $file);
        }
        foreach (['app/Console/Commands/GenerateInvoice.php', 'app/Http/Controllers/Tenant/InvoiceController.php'] as $file) {
            $this->assertSame(0, preg_match_all('/ensureUnitRecurringSetting\([^;]*true\)/', file_get_contents(base_path($file))), $file);
        }
    }

    // ── Existing tenants: named to the owner, never billed silently ─────────────────

    public function test_unbilled_tenants_lists_only_this_owners_active_tenants_on_units_with_no_rent_type_and_no_schedule(): void
    {
        $this->unit(1, 10, null);                              // Amina: unbilled
        $this->unit(2, 10, 0);                                 // Brian: unbilled (0 isn't a rent type)
        $this->unit(3, 10, null);                              // Chao: closed tenancy
        $this->unit(4, 10, null);                              // Dida: has a schedule already
        $this->unit(5, 10, PROPERTY_UNIT_RENT_TYPE_CUSTOM);   // Esi: custom lease, by design
        $this->unit(6, 20, null);                              // Fay: another owner's
        $this->tenant(1, 1, 1, 'Amina');
        $this->tenant(2, 1, 2, 'Brian');
        $this->tenant(3, 1, 3, 'Chao', ['status' => TENANT_STATUS_CLOSE]);
        $this->tenant(4, 1, 4, 'Dida');
        DB::table('invoice_recurring_settings')->insert(['owner_user_id' => 1, 'property_unit_id' => 4, 'status' => ACTIVE]);
        $this->tenant(5, 1, 5, 'Esi');
        $this->tenant(6, 2, 6, 'Fay');

        $this->assertSame(['Amina T', 'Brian T'], InvoiceRecurringService::unbilledTenants(1)->pluck('name')->all());
        $this->assertSame(['Fay T'], InvoiceRecurringService::unbilledTenants(2)->pluck('name')->all());
        $this->assertSame(['Brian T'], InvoiceRecurringService::unbilledTenants(1, 2)->pluck('name')->all());
        $this->assertTrue(InvoiceRecurringService::unbilledTenants(1, 6)->isEmpty());   // not theirs

        // Mismatched rows (tenant and property disagree on the owner) never surface for either side:
        // each scope is checked on its own.
        $this->unit(7, 10, null);
        $this->tenant(7, 2, 7, 'Gio');                                             // owner 2's tenant on owner 1's unit
        $this->assertNotContains('Gio T', InvoiceRecurringService::unbilledTenants(1)->pluck('name')->all());
        $this->assertNotContains('Gio T', InvoiceRecurringService::unbilledTenants(2)->pluck('name')->all());
    }

    public function test_the_checklist_names_who_isnt_billed_and_ticks_again_once_fixed(): void
    {
        $this->unit(1, 10, PROPERTY_UNIT_RENT_TYPE_MONTHLY);
        $this->unit(2, 10, null);
        $this->svc()->ensureUnitRecurringSetting($this->tenant(1, 1, 1, 'Amina'));   // billed: a schedule exists
        $this->tenant(2, 1, 2, 'Brian');

        $step = collect(app(OwnerSetupService::class)->checklist(1)['steps'])->firstWhere('key', 'recurring');
        $this->assertFalse($step['done']);                                         // a schedule exists, but Brian isn't billed
        $this->assertStringContainsString('Brian T', $step['label']);
        $this->assertSame(route('owner.property.allUnit'), $step['cta_url']);

        DB::table('property_units')->where('id', 2)->update(['rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY]);
        $this->svc()->ensureUnitRecurringSetting(Tenant::find(2));
        $checklist = app(OwnerSetupService::class)->checklist(1);
        // Nothing left to do, so the step leaves the checklist: billing turns itself on with each tenant.
        $this->assertNull(collect($checklist['steps'])->firstWhere('key', 'recurring'));
    }

    public function test_billing_that_turned_itself_on_is_never_shown_as_a_to_do(): void
    {
        $this->unit(1, 10, PROPERTY_UNIT_RENT_TYPE_MONTHLY);
        $before = app(OwnerSetupService::class)->checklist(1);                     // no tenant yet
        $this->assertNull(collect($before['steps'])->firstWhere('key', 'recurring'));

        $this->svc()->ensureUnitRecurringSetting($this->tenant(1, 1, 1, 'Amina'));
        $after = app(OwnerSetupService::class)->checklist(1);
        $this->assertNull(collect($after['steps'])->firstWhere('key', 'recurring'));
        $this->assertStringNotContainsString('Turn on automatic', json_encode($after['steps']));
    }

    public function test_the_notice_shows_on_the_tenants_list_and_that_tenants_page_and_never_another_owners(): void
    {
        $this->unit(1, 10, PROPERTY_UNIT_RENT_TYPE_MONTHLY);
        $this->unit(2, 10, null);
        $this->svc()->ensureUnitRecurringSetting($this->tenant(1, 1, 1, 'Amina'));
        $this->tenant(2, 1, 2, 'Brian');
        $note = fn (array $with) => view('owner.partials.unbilled-tenants-note', $with)->render();

        $this->actingAs(User::find(1));
        $list = $note(['context' => 'tenants']);
        $this->assertStringContainsString('1 tenant isn&#039;t billed automatically', $list);
        $this->assertStringContainsString('Brian T (U2)', $list);                    // with the unit, so it can be found
        $this->assertStringNotContainsString('Amina', $list);
        $one = $note(['context' => 'tenant', 'tenantId' => 2]);
        $this->assertStringContainsString('tdUnbilled', $one);
        $this->assertStringContainsString('Their unit, U2,', $one);
        $this->assertSame('', trim($note(['context' => 'tenant', 'tenantId' => 1])));
        $this->assertSame('', trim($note(['context' => 'tenant'])));               // no id → nothing, never "all"

        $this->actingAs(User::find(2));
        $this->assertSame('', trim($note(['context' => 'tenants'])));
        $this->assertSame('', trim($note(['context' => 'tenant', 'tenantId' => 2])));

        foreach (['owner/tenants/index', 'owner/tenants/details/profile'] as $page) {
            $this->assertStringContainsString('owner.partials.unbilled-tenants-note', file_get_contents(resource_path("views/{$page}.blade.php")), $page);
        }
    }

    public function test_saving_a_rent_type_on_the_unit_starts_billing_at_once_but_only_the_owners_own_tenant(): void
    {
        $this->unit(1, 10, null);
        $this->tenant(1, 1, 1, 'Amina');
        $start = fn () => (new \ReflectionMethod(\App\Services\PropertyService::class, 'startRentScheduleFor'))
            ->invoke(app(\App\Services\PropertyService::class), \App\Models\PropertyUnit::find(1));

        $this->actingAs(User::find(1));
        $start();                                                                   // still no rent type: nothing
        $this->assertSame(0, DB::table('invoice_recurring_settings')->count());

        DB::table('property_units')->where('id', 1)->update(['rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY]);
        $this->actingAs(User::find(2));
        $start();                                                                   // another owner saving can't start it
        $this->assertSame(0, DB::table('invoice_recurring_settings')->count());

        $this->actingAs(User::find(1));
        $start();
        $this->assertSame(1, DB::table('invoice_recurring_settings')->where('property_unit_id', 1)->where('status', ACTIVE)->count());

        $src = file_get_contents(app_path('Services/PropertyService.php'));
        $this->assertSame(3, substr_count($src, 'startRentScheduleFor('), 'unitEdit + rentChargeStore call it (plus its definition)');
    }
}
