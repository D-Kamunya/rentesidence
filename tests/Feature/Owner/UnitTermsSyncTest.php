<?php

namespace Tests\Feature\Owner;

use App\Models\PropertyUnit;
use App\Services\TenantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Editing a unit's terms (unit edit / rent charges) pushes them onto the unit's tenancy
 * (TenantService::updateUnitTenant). Fixed 2026-12-06:
 *  - only the CURRENT tenancy follows (active, or a draft about to move in); closed tenancies keep
 *    the rent they actually paid — it used to rewrite every past tenant's rent on each edit;
 *  - a unit with no recognised rent type no longer crashes the save (undefined $due_date).
 */
class UnitTermsSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.uts_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'uts_sqlite']);
        DB::purge('uts_sqlite');

        Schema::create('tenants', function ($t) {
            $t->id();
            foreach (['property_id', 'unit_id', 'status', 'rent_type', 'due_date', 'lease_start_date', 'lease_end_date', 'general_rent',
                'security_deposit_type', 'security_deposit', 'late_fee_type', 'late_fee', 'incident_receipt'] as $c) {
                $t->string($c)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        DB::table('tenants')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_id' => 5, 'status' => TENANT_STATUS_CLOSE, 'general_rent' => 8000, 'due_date' => 5],
            ['id' => 2, 'property_id' => 1, 'unit_id' => 5, 'status' => TENANT_STATUS_CLOSE, 'general_rent' => 9000, 'due_date' => 5],
            ['id' => 3, 'property_id' => 1, 'unit_id' => 5, 'status' => TENANT_STATUS_ACTIVE, 'general_rent' => 10000, 'due_date' => 5],
            ['id' => 4, 'property_id' => 1, 'unit_id' => 6, 'status' => TENANT_STATUS_DRAFT, 'general_rent' => 10000, 'due_date' => 7],
        ]);
    }

    private function unit(array $attrs): PropertyUnit
    {
        return (new PropertyUnit())->forceFill($attrs + ['property_id' => 1]);
    }

    private function rent(int $tenantId): string
    {
        return (string) DB::table('tenants')->where('id', $tenantId)->value('general_rent');
    }

    public function test_a_rent_change_reaches_the_current_tenant_but_never_rewrites_closed_tenancies(): void
    {
        app(TenantService::class)->updateUnitTenant($this->unit(['id' => 5, 'general_rent' => 12000,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 1]));

        $this->assertSame('12000', $this->rent(3));   // current tenancy follows the unit
        $this->assertSame('1', (string) DB::table('tenants')->where('id', 3)->value('due_date'));
        $this->assertSame('8000', $this->rent(1));    // history untouched
        $this->assertSame('9000', $this->rent(2));
    }

    public function test_a_draft_tenancy_about_to_move_in_follows_the_unit(): void
    {
        app(TenantService::class)->updateUnitTenant($this->unit(['id' => 6, 'general_rent' => 15000,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 3]));

        $this->assertSame('15000', $this->rent(4));
    }

    public function test_a_unit_without_a_rent_type_saves_and_keeps_the_tenants_due_date(): void
    {
        app(TenantService::class)->updateUnitTenant($this->unit(['id' => 5, 'general_rent' => 11000, 'rent_type' => null]));

        $this->assertSame('11000', $this->rent(3));
        $this->assertSame('5', (string) DB::table('tenants')->where('id', 3)->value('due_date'));
    }
}
