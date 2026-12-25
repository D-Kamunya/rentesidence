<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\PropertyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The property wizard's Units step used to forceDelete every unit left out of the form, with no tenant
 * check: switching the unit type or dropping a row wiped occupied units, leaving active tenants with no
 * unit and no rent (3 such tenants were found on live). Now an occupied unit can't be removed, and an
 * empty one is only soft-deleted so its history survives.
 */
class UnitWizardRemovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.uw_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'uw_sqlite']);
        DB::purge('uw_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        $mk = function (string $table, array $cols) {
            Schema::create($table, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    $t->text($c)->nullable();
                }
                $t->softDeletes();
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'email', 'role', 'owner_user_id', 'status']);
        $mk('properties', ['owner_user_id', 'name', 'number_of_unit', 'unit_type', 'usage', 'status', 'thumbnail_image_id']);
        $mk('property_units', ['property_id', 'unit_name', 'general_rent', 'bedroom', 'bath', 'kitchen', 'square_feet', 'amenities',
            'condition', 'parking', 'description', 'security_deposit_type', 'security_deposit', 'late_fee_type', 'late_fee',
            'incident_receipt', 'rent_type', 'monthly_due_day', 'yearly_due_day', 'lease_start_date', 'lease_end_date', 'lease_payment_due_date', 'usage']);
        $mk('property_unit_images', ['unit_id', 'folder_name', 'file_name']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status']);
        $mk('file_managers', ['origin_type', 'origin_id', 'folder_name', 'file_name']);

        DB::table('users')->insert([['id' => 10, 'first_name' => 'Ann', 'role' => USER_ROLE_OWNER]]);
        DB::table('properties')->insert([['id' => 1, 'owner_user_id' => 10, 'name' => 'Ann Court', 'number_of_unit' => 3, 'unit_type' => PROPERTY_UNIT_TYPE_MULTIPLE]]);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A1'],
            ['id' => 2, 'property_id' => 1, 'unit_name' => 'A2'],
            ['id' => 3, 'property_id' => 1, 'unit_name' => 'A3'],
        ]);
        $this->actingAs(User::find(10));
    }

    private function save(string $type, array $rows): array
    {
        $key = $type === 'single' ? 'single' : 'multiple';
        $units = ['id' => [], 'unit_name' => [], 'bedroom' => [], 'bath' => [], 'kitchen' => []];
        foreach ($rows as $r) {
            $units['id'][] = $r[0];
            $units['unit_name'][] = $r[1];
            $units['bedroom'][] = 1;
            $units['bath'][] = 1;
            $units['kitchen'][] = 1;
        }

        return app(PropertyService::class)->unitStore(new Request([
            'property_id' => 1,
            'unit_type'   => $type === 'single' ? PROPERTY_UNIT_TYPE_SINGLE : PROPERTY_UNIT_TYPE_MULTIPLE,
            $key          => $units,
        ]))->getData(true);
    }

    private function tenantIn(int $unit, int $status = TENANT_STATUS_ACTIVE, int $owner = 10): void
    {
        DB::table('tenants')->insert(['owner_user_id' => $owner, 'property_id' => 1, 'unit_id' => $unit, 'status' => $status]);
    }

    public function test_dropping_an_occupied_unit_is_refused_by_name_and_nothing_changes(): void
    {
        $this->tenantIn(2);

        $res = $this->save('multiple', [[1, 'A1 renamed'], [3, 'A3']]);         // A2 left out, A1 renamed

        $this->assertFalse($res['status']);
        $this->assertStringContainsString('A2 has a tenant', $res['message']);
        $this->assertNull(DB::table('property_units')->find(2)->deleted_at);      // still there
        $this->assertSame('A1', DB::table('property_units')->find(1)->unit_name); // whole save rolled back
    }

    public function test_switching_to_a_single_unit_cant_wipe_occupied_units(): void
    {
        $this->tenantIn(2);
        $this->tenantIn(3);

        $res = $this->save('single', [[1, 'Whole house']]);                       // only one unit kept: A2, A3 drop out

        $this->assertFalse($res['status']);
        $this->assertStringContainsString('Units A2, A3 have tenants', $res['message']);
        $this->assertSame(3, DB::table('property_units')->whereNull('deleted_at')->count());
        $this->assertSame('A1', DB::table('property_units')->find(1)->unit_name);
    }

    public function test_an_empty_unit_left_out_is_soft_deleted_so_its_history_survives(): void
    {
        $res = $this->save('multiple', [[1, 'A1'], [2, 'A2']]);                   // A3 left out, nobody in it

        $this->assertTrue($res['status'], json_encode($res));
        $a3 = DB::table('property_units')->find(3);
        $this->assertNotNull($a3, 'the row must survive (soft delete), not vanish');
        $this->assertNotNull($a3->deleted_at);
    }

    public function test_a_closed_tenancy_doesnt_block_and_still_finds_its_unit_afterwards(): void
    {
        $this->tenantIn(3, TENANT_STATUS_CLOSE);

        $res = $this->save('multiple', [[1, 'A1'], [2, 'A2']]);

        $this->assertTrue($res['status'], json_encode($res));
        $this->assertSame('A3', \App\Models\PropertyUnit::withTrashed()->find(3)->unit_name);  // history still resolves
    }

    public function test_any_active_tenant_blocks_even_if_its_row_names_another_owner(): void
    {
        $this->tenantIn(3, TENANT_STATUS_ACTIVE, 99);                             // inconsistent row: fail safe

        $res = $this->save('multiple', [[1, 'A1'], [2, 'A2']]);

        $this->assertFalse($res['status']);
        $this->assertNull(DB::table('property_units')->find(3)->deleted_at);
    }
}
