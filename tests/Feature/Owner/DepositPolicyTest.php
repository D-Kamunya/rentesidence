<?php

namespace Tests\Feature\Owner;

use App\Models\PropertyUnit;
use App\Services\DepositPolicyService;
use App\Services\DepositService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Auto-booking G2 — ONE owner-level deposit policy, no unit/owner drift.
 * Locks: every option maps onto the existing unit columns; saving writes it into ALL the owner's units
 * (and only theirs); any later unit save — whatever it sends — takes the policy; with no policy the
 * legacy per-unit deposit is untouched; the preview reports what changes before saving.
 */
class DepositPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.dp_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'dp_sqlite']);
        DB::purge('dp_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        DepositPolicyService::flushCache();

        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('deposit_policy', 20)->nullable();
            $t->decimal('deposit_policy_value', 12, 2)->nullable(); $t->timestamp('deposit_policy_set_at')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('properties', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('property_units', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable();
            $t->decimal('general_rent', 14, 2)->default(0);
            $t->unsignedTinyInteger('security_deposit_type')->default(0); $t->decimal('security_deposit', 14, 2)->default(0);
            $t->softDeletes(); $t->timestamps();
        });

        DB::table('properties')->insert([['id' => 1, 'owner_user_id' => 10, 'name' => 'Mine'], ['id' => 2, 'owner_user_id' => 20, 'name' => 'Theirs']]);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A', 'general_rent' => 20000, 'security_deposit_type' => TYPE_FIXED, 'security_deposit' => 10000],
            ['id' => 2, 'property_id' => 1, 'unit_name' => 'B', 'general_rent' => 40000, 'security_deposit_type' => TYPE_PERCENTAGE, 'security_deposit' => 100],
            ['id' => 3, 'property_id' => 1, 'unit_name' => 'C', 'general_rent' => 30000, 'security_deposit_type' => TYPE_FIXED, 'security_deposit' => 0],
            ['id' => 4, 'property_id' => 2, 'unit_name' => 'X', 'general_rent' => 50000, 'security_deposit_type' => TYPE_FIXED, 'security_deposit' => 7000],
        ]);
    }

    private function svc(): DepositPolicyService
    {
        return app(DepositPolicyService::class);
    }

    public function test_every_option_maps_onto_the_existing_unit_columns(): void
    {
        $this->assertSame([TYPE_PERCENTAGE, 100.0], $this->svc()->unitTerms('one_month', null));
        $this->assertSame([TYPE_PERCENTAGE, 200.0], $this->svc()->unitTerms('months', 2));
        $this->assertSame([TYPE_PERCENTAGE, 50.0], $this->svc()->unitTerms('percentage', 50));
        $this->assertSame([TYPE_FIXED, 15000.0], $this->svc()->unitTerms('fixed', 15000));
        $this->assertSame([TYPE_FIXED, 0.0], $this->svc()->unitTerms('none', null));

        // And the existing resolver turns "one month" into exactly the unit's rent.
        $unit = PropertyUnit::find(2);
        $unit->security_deposit_type = TYPE_PERCENTAGE;
        $unit->security_deposit = 100;
        $this->assertSame(40000.0, app(DepositService::class)->configuredDepositAmount($unit, 40000));
    }

    public function test_preview_reports_changes_without_saving(): void
    {
        $p = $this->svc()->preview(10, 'one_month', null);

        $this->assertSame(3, $p['total']);          // only this owner's units
        $this->assertSame(2, $p['changed']);        // B is already one month
        $this->assertSame(1, $p['overwrites']);     // only A HAD a deposit that would change (C had none)
        $this->assertTrue($p['mixed_rents']);
        $this->assertSame(10000.0, (float) PropertyUnit::find(1)->security_deposit); // nothing written
        $this->assertFalse($this->svc()->isSet(10));
    }

    public function test_apply_writes_every_unit_of_the_owner_and_only_theirs(): void
    {
        $n = $this->svc()->apply(10, 'one_month', null);

        $this->assertSame(3, $n);
        foreach ([1, 2, 3] as $id) {
            $u = PropertyUnit::find($id);
            $this->assertSame(TYPE_PERCENTAGE, (int) $u->security_deposit_type);
            $this->assertSame(100.0, (float) $u->security_deposit);
        }
        $other = PropertyUnit::find(4);
        $this->assertSame(TYPE_FIXED, (int) $other->security_deposit_type);
        $this->assertSame(7000.0, (float) $other->security_deposit);
    }

    public function test_any_later_unit_save_takes_the_policy_whatever_it_sends(): void
    {
        $this->svc()->apply(10, 'months', 2);

        // An edit form / import sends a different deposit — the policy wins.
        $u = PropertyUnit::find(1);
        $u->security_deposit_type = TYPE_FIXED;
        $u->security_deposit = 999;
        $u->save();
        $u->refresh();
        $this->assertSame(TYPE_PERCENTAGE, (int) $u->security_deposit_type);
        $this->assertSame(200.0, (float) $u->security_deposit);

        // A brand-new unit is born on the policy.
        $new = PropertyUnit::create(['property_id' => 1, 'unit_name' => 'D', 'general_rent' => 25000, 'security_deposit_type' => TYPE_FIXED, 'security_deposit' => 1]);
        $this->assertSame(200.0, (float) $new->fresh()->security_deposit);
    }

    public function test_without_a_policy_the_unit_keeps_what_it_is_given(): void
    {
        $u = PropertyUnit::find(4); // owner 20 has no policy
        $u->security_deposit = 8000;
        $u->save();
        $this->assertSame(8000.0, (float) $u->fresh()->security_deposit);
    }

    public function test_invalid_values_are_refused(): void
    {
        foreach ([['months', 0], ['months', 1.5], ['percentage', 0], ['fixed', -5], ['bogus', 1]] as [$policy, $value]) {
            try {
                $this->svc()->normalise($policy, $value);
                $this->fail("Accepted $policy=$value");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }
}
