<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Loss Profit By Month report (owner dashboard). Until 2026-12-17 this page had no pagination at
 * all (a bare forelse loop — could run to hundreds of rows for a long-running owner) and no way to
 * look at one property on its own (always the whole portfolio) — the user flagged both after the
 * CS-branding pass touched this report's export. Now it's a DataTable like its six siblings, with
 * an optional property_id filter.
 *
 * ReportService::lossProfitByMonth() groups by MySQL's DATE_FORMAT()/YEAR()/MONTH() — setUp()
 * registers PDO shims for sqlite so the real query runs under the test suite too.
 */
class LossProfitReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings' => []]);

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => date('Y-m', strtotime($date)), 2);
        $pdo->sqliteCreateFunction('YEAR', fn ($date) => (int) date('Y', strtotime($date)), 1);
        $pdo->sqliteCreateFunction('MONTH', fn ($date) => (int) date('n', strtotime($date)), 1);

        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedTinyInteger('status')->default(0); $t->decimal('amount', 14, 2)->default(0); $t->date('due_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('expenses', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('property_id')->nullable(); $t->decimal('total_amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });

        $this->actingAs(new User(['id' => 10]));
    }

    private function svc(): ReportService
    {
        return new ReportService();
    }

    public function test_whole_portfolio_aggregates_across_every_property_by_month(): void
    {
        DB::table('invoices')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 20000, 'due_date' => '2026-11-05'],
            ['owner_user_id' => 10, 'property_id' => 2, 'status' => INVOICE_STATUS_PAID, 'amount' => 95000, 'due_date' => '2026-11-18'],
        ]);

        $rows = $this->svc()->lossProfitByMonth();

        $this->assertCount(1, $rows);
        $this->assertSame(115000.0, (float) $rows['2026-11']['income']);
    }

    public function test_a_property_id_narrows_it_to_that_propertys_own_pl(): void
    {
        DB::table('invoices')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 20000, 'due_date' => '2026-11-05'],
            ['owner_user_id' => 10, 'property_id' => 2, 'status' => INVOICE_STATUS_PAID, 'amount' => 95000, 'due_date' => '2026-11-18'],
        ]);
        DB::table('expenses')->insert(['owner_user_id' => 10, 'property_id' => 1, 'total_amount' => 5000, 'created_at' => '2026-11-10 10:00:00', 'updated_at' => '2026-11-10 10:00:00']);

        $rows = $this->svc()->lossProfitByMonth(1);

        $this->assertCount(1, $rows);
        $this->assertSame(20000.0, (float) $rows['2026-11']['income']);
        $this->assertSame(5000.0, (float) $rows['2026-11']['expense']);
    }

    public function test_another_owners_invoices_and_expenses_never_leak_in(): void
    {
        DB::table('invoices')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 20000, 'due_date' => '2026-11-05'],
            ['owner_user_id' => 20, 'property_id' => 2, 'status' => INVOICE_STATUS_PAID, 'amount' => 999999, 'due_date' => '2026-11-05'],
        ]);

        $rows = $this->svc()->lossProfitByMonth();

        $this->assertSame(20000.0, (float) $rows['2026-11']['income']);
    }

    public function test_the_datatables_wrapper_paginates_instead_of_dumping_every_month_at_once(): void
    {
        // 14 consecutive months of activity — enough to prove pagination actually slices the page,
        // not just that the whole list happens to be short.
        foreach (range(0, 13) as $i) {
            $month = date('Y-m-d', strtotime("2025-10-01 +{$i} months"));
            DB::table('invoices')->insert(['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 1000, 'due_date' => $month]);
        }

        request()->merge(['draw' => 1, 'start' => 0, 'length' => 10]);
        $response = $this->svc()->lossProfitByMonthTable();
        $json = json_decode($response->getContent(), true);

        $this->assertSame(14, $json['recordsTotal']);
        $this->assertSame(14, $json['recordsFiltered']);
        $this->assertCount(10, $json['data']); // page 1 of 2 — NOT all 14 at once
        $this->assertArrayHasKey('total_income', $json);
        $this->assertSame(14000.0, (float) $json['total_income']);
    }

    public function test_the_datatables_wrapper_honours_the_property_filter_too(): void
    {
        DB::table('invoices')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 20000, 'due_date' => '2026-11-05'],
            ['owner_user_id' => 10, 'property_id' => 2, 'status' => INVOICE_STATUS_PAID, 'amount' => 95000, 'due_date' => '2026-11-18'],
        ]);

        request()->merge(['draw' => 1, 'start' => 0, 'length' => 10, 'property_id' => 1]);
        $json = json_decode($this->svc()->lossProfitByMonthTable()->getContent(), true);

        $this->assertSame(1, $json['recordsTotal']);
        $this->assertSame(20000.0, (float) $json['total_income']);
    }
}
