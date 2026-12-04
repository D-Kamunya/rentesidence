<?php

namespace Tests\Feature\Owner;

use App\Models\OwnerPackage;
use App\Models\Package;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A lapsed paid owner WITHIN the Free unit cap operates on Free terms; one ABOVE the cap stays
 * locked until renewal (no "pay once, add 80 units, ride free"). The cap is read live from the
 * Free package — changing it needs no code change.
 */
class LapsedPlanFreeTermsTest extends TestCase
{
    private int $freeId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.lapse_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'lapse_sqlite']);
        DB::purge('lapse_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings.PROTYSAAS_build_version' => 1, 'addon.PROTYSAAS.build_version' => 1]);

        Schema::create('packages', function ($t) {
            $t->id(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable();
            $t->unsignedTinyInteger('type')->nullable(); $t->integer('max_unit')->default(0);
            $t->integer('max_property')->default(-1); $t->integer('max_tenant')->default(-1);
            $t->integer('max_maintainer')->default(-1); $t->integer('max_invoice')->default(-1);
            $t->integer('max_auto_invoice')->default(-1); $t->unsignedTinyInteger('ticket_support')->default(1);
            $t->unsignedTinyInteger('notice_support')->default(1); $t->unsignedTinyInteger('is_trail')->default(0);
            $t->unsignedTinyInteger('is_default')->default(0); $t->unsignedTinyInteger('status')->default(1);
            $t->decimal('commission_markup', 8, 2)->default(0); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_packages', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id');
            $t->unsignedTinyInteger('package_type')->nullable(); $t->string('pricing_model')->nullable();
            $t->integer('quantity')->default(0); $t->integer('max_unit')->default(0);
            $t->integer('max_invoice')->default(-1); $t->integer('max_auto_invoice')->default(-1);
            $t->integer('max_maintainer')->default(-1); $t->unsignedTinyInteger('status')->default(1);
            $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });

        $this->freeId = Package::create(['name' => 'Free', 'pricing_model' => 'free', 'type' => PACKAGE_TYPE_UNIT, 'max_unit' => 30, 'is_default' => 1, 'commission_markup' => 2.00])->id;
    }

    private function lapsedOwnerWithUnits(int $userId, int $units, int $endedDaysAgo = 30): void
    {
        $paid = Package::create(['name' => 'Growth', 'pricing_model' => 'subscription', 'type' => PACKAGE_TYPE_UNIT, 'max_unit' => 100, 'commission_markup' => 1.00]);
        OwnerPackage::create(['user_id' => $userId, 'package_id' => $paid->id, 'package_type' => PACKAGE_TYPE_UNIT, 'quantity' => 100, 'max_unit' => 100, 'status' => ACTIVE, 'end_date' => now()->subDays($endedDaysAgo)]);
        $propId = DB::table('properties')->insertGetId(['owner_user_id' => $userId]);
        for ($i = 0; $i < $units; $i++) {
            DB::table('property_units')->insert(['property_id' => $propId]);
        }
    }

    /** @test */
    public function a_lapsed_owner_within_the_free_cap_gets_free_terms(): void
    {
        $this->lapsedOwnerWithUnits(7, 20);

        $eff = effectiveOwnerPackage(7);
        $this->assertNotNull($eff);
        $this->assertSame($this->freeId, (int) $eff->package_id);
        $this->assertFalse($eff->exists, 'virtual — the expired paid record is not replaced');
        $this->assertSame(10, getOwnerLimit(RULES_UNIT, 7), 'may add up to the Free cap (30 − 20)');
        $this->assertSame(PHP_INT_MAX, getOwnerLimit(RULES_INVOICE, 7), 'invoicing keeps running');
        $this->assertSame(1, OwnerPackage::where('user_id', 7)->count(), 'no demotion row written');
    }

    /** @test */
    public function over_the_free_cap_a_fresh_lapse_keeps_the_plans_terms_during_grace(): void
    {
        // Decided 2026-12-05: over-cap owners get a grace period (default 5 days) on the lapsed plan.
        $this->lapsedOwnerWithUnits(11, 80, 2);

        $terms = effectiveOwnerPackage(11);
        $this->assertNotNull($terms);
        $this->assertTrue((bool) $terms->is_in_grace);
        $this->assertTrue(getOwnerLimit(RULES_UNIT, 11) > 0);
    }

    /** @test */
    public function a_lapsed_owner_above_the_free_cap_stays_locked_until_renewal(): void
    {
        // Grace is over (ended 30 days ago) → paused: limits are zero until they renew.
        $this->lapsedOwnerWithUnits(8, 80);

        $this->assertNull(effectiveOwnerPackage(8));
        $this->assertTrue(getOwnerLimit(RULES_UNIT, 8) < 1, 'adding units is blocked (callers test < 1)');
        $this->assertSame(0, getOwnerLimit(RULES_INVOICE, 8));
    }

    /** @test */
    public function changing_the_free_cap_shifts_eligibility_without_code_changes(): void
    {
        $this->lapsedOwnerWithUnits(9, 28);
        $this->assertNotNull(effectiveOwnerPackage(9)); // 28 ≤ 30

        Package::whereKey($this->freeId)->update(['max_unit' => 25]); // admin lowers Free to 25
        $this->assertNull(effectiveOwnerPackage(9)); // 28 > 25 → locked
    }

    /** @test */
    public function a_live_plan_is_always_used_as_is(): void
    {
        $paid = Package::create(['name' => 'Starter', 'pricing_model' => 'subscription', 'type' => PACKAGE_TYPE_UNIT, 'max_unit' => 60]);
        OwnerPackage::create(['user_id' => 10, 'package_id' => $paid->id, 'package_type' => PACKAGE_TYPE_UNIT, 'quantity' => 60, 'status' => ACTIVE, 'end_date' => now()->addMonth()]);

        $this->assertSame($paid->id, (int) effectiveOwnerPackage(10)->package_id);
    }
}
