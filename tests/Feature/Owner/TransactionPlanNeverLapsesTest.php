<?php

namespace Tests\Feature\Owner;

use App\Models\Package;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The Transaction plan is never paid per period, so it must never lapse — by any route. */
class TransactionPlanNeverLapsesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tx_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'tx_sqlite']);
        DB::purge('tx_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00'));

        Schema::create('owner_packages', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); $t->unsignedTinyInteger('package_type')->nullable();
            $t->string('pricing_model')->nullable(); $t->integer('quantity')->nullable(); $t->string('name')->nullable();
            foreach (['max_maintainer', 'max_property', 'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'is_trail'] as $c) { $t->integer($c)->nullable(); }
            foreach (['monthly_price', 'yearly_price', 'per_monthly_price', 'per_yearly_price'] as $c) { $t->decimal($c, 12, 2)->nullable(); }
            $t->unsignedBigInteger('order_id')->nullable(); $t->dateTime('start_date')->nullable(); $t->dateTime('end_date')->nullable();
            $t->unsignedTinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_assigning_transaction_with_a_short_duration_still_never_lapses(): void
    {
        $tx = new Package(['id' => 5, 'pricing_model' => 'transaction', 'name' => 'Transaction']);
        setUserPackage(10, $tx, 30, 1, 99); // e.g. via a checkout order with a monthly duration

        $end = Carbon::parse(DB::table('owner_packages')->where('user_id', 10)->where('status', 1)->value('end_date'));
        $this->assertTrue($end->gte(now()->addYears(49)));
    }

    public function test_other_plans_keep_their_duration_so_trials_still_expire(): void
    {
        $trial = new Package(['id' => 6, 'pricing_model' => 'subscription', 'name' => 'Trial']);
        setUserPackage(11, $trial, 14);

        $end = Carbon::parse(DB::table('owner_packages')->where('user_id', 11)->where('status', 1)->value('end_date'));
        $this->assertSame('2026-12-17', $end->toDateString());
    }

    public function test_the_repair_migration_extends_only_active_short_transaction_plans(): void
    {
        DB::table('owner_packages')->insert([
            ['id' => 1, 'user_id' => 20, 'pricing_model' => 'transaction', 'status' => 1, 'start_date' => '2026-05-15 00:00:00', 'end_date' => '2026-06-14 00:00:00'], // lapsed → fix
            ['id' => 2, 'user_id' => 21, 'pricing_model' => 'transaction', 'status' => 0, 'start_date' => '2026-05-15 00:00:00', 'end_date' => '2026-06-14 00:00:00'], // history → leave
            ['id' => 3, 'user_id' => 22, 'pricing_model' => 'subscription', 'status' => 1, 'start_date' => '2026-11-15 00:00:00', 'end_date' => '2026-12-15 00:00:00'], // paid plan → leave
            ['id' => 4, 'user_id' => 23, 'pricing_model' => 'transaction', 'status' => 1, 'start_date' => '2026-08-01 00:00:00', 'end_date' => '2076-07-19 00:00:00'], // already fine
        ]);

        (require database_path('migrations/2026_12_03_000005_repair_lapsing_transaction_plans.php'))->up();

        $this->assertStringStartsWith('2076-05', (string) DB::table('owner_packages')->where('id', 1)->value('end_date'));
        $this->assertStringStartsWith('2026-06-14', (string) DB::table('owner_packages')->where('id', 2)->value('end_date'));
        $this->assertStringStartsWith('2026-12-15', (string) DB::table('owner_packages')->where('id', 3)->value('end_date'));
        $this->assertStringStartsWith('2076-07-19', (string) DB::table('owner_packages')->where('id', 4)->value('end_date'));
    }
}
