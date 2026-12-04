<?php

namespace Tests\Feature\Owner;

use App\Services\InstantBookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The instant-booking "way to receive the payment" check mirrors what checkout needs and tells the
 * owner exactly what's set (the account, read back) or exactly what's off — so a saved-but-switched-
 * off M-Pesa never looks like "not set up".
 */
class PaymentRailCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.rail_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'rail_sqlite']);
        DB::purge('rail_sqlite');
        config(['settings' => []]);

        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedTinyInteger('status'); $t->string('pricing_model')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('slug'); $t->unsignedTinyInteger('status')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_accounts', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('account_type'); $t->string('till_number')->nullable(); $t->string('paybill')->nullable(); $t->string('account_name')->nullable(); $t->string('label', 40)->nullable(); $t->boolean('applies_to_all')->default(true); $t->unsignedTinyInteger('status')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_account_property', function ($t) { $t->id(); $t->unsignedBigInteger('mpesa_account_id'); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('owner_user_id'); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
    }

    private function rail(): array
    {
        return app(InstantBookService::class)->paymentRail(10);
    }

    public function test_active_gateway_and_account_shows_the_account(): void
    {
        DB::table('gateways')->insert(['id' => 1, 'owner_user_id' => 10, 'slug' => 'mpesa', 'status' => ACTIVE]);
        DB::table('mpesa_accounts')->insert(['owner_user_id' => 10, 'gateway_id' => 1, 'account_type' => 'TILLNUMBER', 'till_number' => '5203988', 'status' => ACTIVE]);

        $r = $this->rail();
        $this->assertTrue($r['ok']);
        $this->assertSame('Till 5203988', $r['account']);
        $this->assertStringContainsString('Till 5203988', $r['hint']);
    }

    public function test_saved_account_switched_off_says_so_instead_of_not_set(): void
    {
        DB::table('gateways')->insert(['id' => 1, 'owner_user_id' => 10, 'slug' => 'mpesa', 'status' => ACTIVE]);
        DB::table('mpesa_accounts')->insert(['owner_user_id' => 10, 'gateway_id' => 1, 'account_type' => 'PAYBILL', 'paybill' => '400200', 'account_name' => '77', 'status' => 0]);

        $r = $this->rail();
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['saved']);
        $this->assertStringContainsString('Paybill 400200 · Acc 77', $r['hint']);
        $this->assertStringContainsString('switched off', $r['hint']);
    }

    public function test_gateway_switched_off_says_so(): void
    {
        DB::table('gateways')->insert(['id' => 1, 'owner_user_id' => 10, 'slug' => 'mpesa', 'status' => 0]);
        DB::table('mpesa_accounts')->insert(['owner_user_id' => 10, 'gateway_id' => 1, 'account_type' => 'TILLNUMBER', 'till_number' => '5203988', 'status' => ACTIVE]);

        $r = $this->rail();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('M-Pesa payments are switched off', $r['hint']);
    }

    public function test_nothing_saved_offers_setup(): void
    {
        $r = $this->rail();
        $this->assertFalse($r['ok']);
        $this->assertEmpty($r['saved'] ?? null);
    }

    public function test_a_lapsed_transaction_plan_still_checks_the_platform_account_like_checkout(): void
    {
        // end_date in the past, row still active → checkout routes via the platform account.
        DB::table('owner_packages')->insert(['user_id' => 10, 'status' => ACTIVE, 'pricing_model' => 'transaction', 'end_date' => now()->subMonth()]);
        $this->assertTrue($this->rail()['platform']);
    }

    public function test_transaction_plan_uses_the_platform_account_and_mentions_the_unused_own_one(): void
    {
        DB::table('owner_packages')->insert(['user_id' => 10, 'status' => ACTIVE, 'pricing_model' => 'transaction', 'end_date' => now()->addYear()]);
        DB::table('mpesa_accounts')->insert(['owner_user_id' => 10, 'account_type' => 'TILLNUMBER', 'till_number' => '5203988', 'status' => ACTIVE]);

        $r = $this->rail();
        $this->assertTrue($r['platform']);
        $this->assertFalse($r['ok']); // platform account not configured in this test
        $this->assertStringContainsString("isn't used on the Transaction plan", $r['hint']);

        config(['settings' => ['centresidence_rent_mpesa_account_id' => 1]]);
        $this->assertTrue($this->rail()['ok']);
    }
}
