<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\ReportExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Server-side report export (ReportController::export → owner.report.pdf.table). Covers the
 * 'loss-profit' report added 2026-12-17 (the only owner report that had no export before — see
 * system-documents-cs-branding) and the per-property filter added right after (the user noticed
 * it only ever showed the whole portfolio, with no way to isolate one property).
 *
 * ReportService::lossProfitByMonth() groups by MySQL's DATE_FORMAT()/YEAR()/MONTH() — sqlite
 * doesn't have those built in, so setUp() registers tiny PDO shims for them (good enough for
 * '%Y-%m' grouping) so the REAL query runs here instead of being stubbed around.
 */
class ReportExportServiceTest extends TestCase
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
        DB::table('invoices')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'status' => INVOICE_STATUS_PAID, 'amount' => 20000, 'due_date' => '2026-11-05'],
            ['owner_user_id' => 10, 'property_id' => 2, 'status' => INVOICE_STATUS_PAID, 'amount' => 95000, 'due_date' => '2026-11-18'],
            ['owner_user_id' => 20, 'property_id' => 3, 'status' => INVOICE_STATUS_PAID, 'amount' => 999999, 'due_date' => '2026-11-05'], // another owner
        ]);
        DB::table('expenses')->insert([
            ['owner_user_id' => 10, 'property_id' => 1, 'total_amount' => 5000, 'created_at' => '2026-11-10 10:00:00', 'updated_at' => '2026-11-10 10:00:00'],
            ['owner_user_id' => 20, 'property_id' => 3, 'total_amount' => 888888, 'created_at' => '2026-11-10 10:00:00', 'updated_at' => '2026-11-10 10:00:00'], // another owner
        ]);
    }

    public function test_loss_profit_by_month_is_now_exportable_with_monthly_totals_across_the_whole_portfolio(): void
    {
        $payload = app(ReportExportService::class)->build('loss-profit');

        $this->assertNotNull($payload);
        $this->assertSame(__('Loss Profit By Month Report'), $payload['title']);
        $this->assertSame(['SL', __('Month'), __('Income'), __('Expense'), __('Profit/Loss')], $payload['headers']);
        $this->assertCount(1, $payload['rows']);
        $this->assertSame('2026-11', $payload['rows'][0][1]);
        $this->assertStringContainsString('115,000', $payload['rows'][0][2]); // 20,000 + 95,000, both of owner 10's properties
        $this->assertStringContainsString('5,000', $payload['rows'][0][3]);
        $this->assertStringContainsString('110,000', $payload['rows'][0][4]); // net
    }

    public function test_the_property_filter_narrows_the_export_to_that_propertys_own_pl(): void
    {
        request()->merge(['property_id' => 1]);

        $payload = app(ReportExportService::class)->build('loss-profit');

        $this->assertCount(1, $payload['rows']);
        $this->assertStringContainsString('20,000', $payload['rows'][0][2]);  // property 1's invoice only
        $this->assertStringContainsString('5,000', $payload['rows'][0][3]);   // property 1's expense only
        $this->assertStringNotContainsString('95,000', implode(' ', $payload['rows'][0])); // property 2 excluded
    }

    public function test_the_export_never_sees_another_owners_invoices_or_expenses(): void
    {
        $payload = app(ReportExportService::class)->build('loss-profit');

        foreach ($payload['rows'] as $row) {
            $this->assertStringNotContainsString('999,999', implode(' ', $row));
            $this->assertStringNotContainsString('888,888', implode(' ', $row));
        }
    }

    public function test_an_unknown_report_name_still_resolves_to_nothing(): void
    {
        $this->assertNull(app(ReportExportService::class)->build('not-a-real-report'));
    }

    public function test_the_report_pdf_carries_the_cs_mark_for_the_new_loss_profit_export(): void
    {
        $payload = app(ReportExportService::class)->build('loss-profit');
        $payload['logo'] = null; // no owner print logo set — falls back to the CS mark
        $payload['appName'] = 'Centresidence';
        $payload['ownerName'] = 'Lan Lord';

        $html = view('owner.report.pdf.table', $payload)->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString(__('Loss Profit By Month Report'), $html);
    }
}
