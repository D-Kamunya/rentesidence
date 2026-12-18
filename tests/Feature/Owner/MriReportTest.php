<?php

namespace Tests\Feature\Owner;

use App\Models\Invoice;
use App\Models\MriReport;
use App\Services\Tax\MriReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Kenya Monthly Rental Income (MRI) report. Locks what counts: RENT lines only (never deposits or
 * other charges), RECEIVED in the month (paid_at, not billing month), RESIDENTIAL units only (unit
 * override → property use; mixed → residential), PAID only. A filed month is frozen.
 */
class MriReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.mri_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'mri_sqlite']);
        DB::purge('mri_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings' => ['mri_tax_rate' => 7.5, 'mri_due_day' => 20, 'send_email_status' => 0]]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00'));

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->boolean('mri_auto')->default(true); $t->string('mri_accountant_email')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->string('usage', 12)->default('residential'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('usage', 12)->nullable(); $t->string('unit_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_types', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('invoice_no')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable(); $t->string('month')->nullable(); $t->unsignedTinyInteger('status')->default(0); $t->timestamp('paid_at')->nullable(); $t->decimal('amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('invoice_type_id'); $t->decimal('amount', 14, 2); $t->timestamps(); });
        Schema::create('mri_reports', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->date('period'); $t->decimal('gross_rent', 14, 2)->default(0); $t->decimal('tax_rate', 5, 2); $t->decimal('tax_due', 14, 2)->default(0); $t->decimal('levy_rate', 5, 2)->default(0); $t->decimal('levy_due', 14, 2)->default(0);
            $t->unsignedInteger('payments_count')->default(0); $t->unsignedInteger('units_count')->default(0); $t->date('due_date');
            $t->timestamp('prepared_at')->nullable(); $t->timestamp('notified_at')->nullable(); $t->timestamp('reminded_at')->nullable(); $t->timestamp('filed_at')->nullable(); $t->string('filed_reference')->nullable(); $t->timestamps();
        });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });

        DB::table('users')->insert([['id' => 10, 'first_name' => 'Owner', 'role' => USER_ROLE_OWNER], ['id' => 20, 'first_name' => 'Amina', 'role' => USER_ROLE_TENANT]]);
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 20]);
        DB::table('invoice_types')->insert([['id' => 1, 'owner_user_id' => 10, 'name' => 'Rent'], ['id' => 2, 'owner_user_id' => 10, 'name' => 'Deposit'], ['id' => 3, 'owner_user_id' => 10, 'name' => 'Late fee']]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'name' => 'Flats', 'usage' => 'residential'],
            ['id' => 2, 'owner_user_id' => 10, 'name' => 'Plaza', 'usage' => 'commercial'],
            ['id' => 3, 'owner_user_id' => 10, 'name' => 'Mixed', 'usage' => 'mixed'],
        ]);
        DB::table('property_units')->insert([
            ['id' => 11, 'property_id' => 1, 'usage' => null, 'unit_name' => 'A1'],
            ['id' => 21, 'property_id' => 2, 'usage' => null, 'unit_name' => 'Shop 1'],
            ['id' => 31, 'property_id' => 3, 'usage' => 'commercial', 'unit_name' => 'Ground shop'],
            ['id' => 32, 'property_id' => 3, 'usage' => null, 'unit_name' => 'Flat 1'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invoice(int $unit, int $property, array $lines, int $status = INVOICE_STATUS_PAID, ?string $paidAt = '2026-11-10 10:00:00'): int
    {
        $id = DB::table('invoices')->insertGetId(['invoice_no' => 'INV-' . $unit, 'tenant_id' => 1, 'owner_user_id' => 10, 'property_id' => $property, 'property_unit_id' => $unit, 'month' => 'November', 'status' => $status, 'paid_at' => $paidAt]);
        foreach ($lines as $type => $amount) {
            DB::table('invoice_items')->insert(['invoice_id' => $id, 'invoice_type_id' => $type, 'amount' => $amount]);
        }
        return $id;
    }

    private function svc(): MriReportService
    {
        return app(MriReportService::class);
    }

    public function test_only_residential_rent_received_in_the_month_counts(): void
    {
        $this->invoice(11, 1, [1 => 20000, 2 => 20000, 3 => 500]);           // residential: rent counts, deposit + late fee don't
        $this->invoice(21, 2, [1 => 50000]);                                  // commercial property → excluded
        $this->invoice(31, 3, [1 => 30000]);                                  // mixed, unit set commercial → excluded
        $this->invoice(32, 3, [1 => 15000]);                                  // mixed, unit follows → residential
        $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PENDING, null);    // unpaid → excluded
        $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PAID, '2026-12-01 08:00:00'); // received in December → not November

        $c = $this->svc()->compute(10, Carbon::parse('2026-11-01'));

        $this->assertSame(35000.0, $c['gross']);
        $this->assertSame(2625.0, $c['tax']);                                // 7.5%
        $this->assertSame('2026-12-20', $c['due']->toDateString());
        $this->assertSame(2, $c['payments']);
        $this->assertSame(80000.0, $c['commercial_excluded']);
    }

    public function test_a_rate_change_applies_only_from_its_month_and_the_levy_is_its_own_line(): void
    {
        config(['settings' => ['mri_tax_rate' => 10, 'mri_tax_rate_from' => '2026-07-01', 'mri_tax_rate_previous' => 7.5,
            'mri_housing_levy_rate' => 1.5, 'mri_due_day' => 20, 'send_email_status' => 0]]);
        $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PAID, '2026-06-15 10:00:00');
        $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PAID, '2026-07-15 10:00:00');

        $june = $this->svc()->compute(10, Carbon::parse('2026-06-01'));
        $july = $this->svc()->compute(10, Carbon::parse('2026-07-01'));

        $this->assertSame(7.5, $june['rate']);
        $this->assertSame(1500.0, $june['tax']);
        $this->assertSame(10.0, $july['rate']);
        $this->assertSame(2000.0, $july['tax']);
        $this->assertSame(300.0, $july['levy']);   // 1.5% of 20,000
        $this->assertSame(2300.0, $july['total']);
    }

    public function test_one_return_for_all_properties_with_per_property_subtotals_and_a_property_view(): void
    {
        $this->invoice(11, 1, [1 => 20000]);   // Flats
        $this->invoice(32, 3, [1 => 15000]);   // Mixed → Flat 1

        $all = $this->svc()->compute(10, Carbon::parse('2026-11-01'));
        $this->assertSame(35000.0, $all['gross']);
        $this->assertCount(2, $all['by_property']);
        $this->assertSame('Flats', $all['by_property'][0]['property']);
        $this->assertSame(20000.0, $all['by_property'][0]['gross']);

        $one = $this->svc()->compute(10, Carbon::parse('2026-11-01'), 3);
        $this->assertSame(15000.0, $one['gross']);
    }

    public function test_effective_usage_rules(): void
    {
        $this->assertSame('residential', MriReportService::effectiveUsage(null, 'residential'));
        $this->assertSame('commercial', MriReportService::effectiveUsage(null, 'commercial'));
        $this->assertSame('residential', MriReportService::effectiveUsage(null, 'mixed'));
        // A unit's own choice only counts in a property used for BOTH.
        $this->assertSame('commercial', MriReportService::effectiveUsage('commercial', 'mixed'));
        $this->assertSame('residential', MriReportService::effectiveUsage('residential', 'mixed'));
        $this->assertSame('residential', MriReportService::effectiveUsage('commercial', 'residential')); // stale override ignored
        $this->assertSame('commercial', MriReportService::effectiveUsage('residential', 'commercial'));
    }

    public function test_a_filed_month_is_frozen(): void
    {
        $this->invoice(11, 1, [1 => 20000]);
        $period = Carbon::parse('2026-11-01');
        $r = $this->svc()->prepare(10, $period);
        $this->svc()->markFiled(10, $r->id, 'KRA123');

        // A late payment for November recorded afterwards doesn't change what was filed…
        $this->invoice(32, 3, [1 => 15000]);
        $again = $this->svc()->prepare(10, $period);
        $this->assertSame('20000.00', (string) $again->gross_rent);
        $this->assertSame('KRA123', $again->filed_reference);

        // …until the owner un-files it (then it refreshes on the next prepare).
        $this->svc()->unmarkFiled(10, $r->id);
        $this->assertSame('35000.00', (string) $this->svc()->prepare(10, $period)->gross_rent);
    }

    public function test_monthly_send_respects_the_owner_switch_and_skips_empty_months(): void
    {
        $this->assertTrue($this->svc()->autoOwners()->contains(10)); // no owners row → on by default

        // Nothing received → report saved, but no message.
        $r = $this->svc()->prepareAndNotify(10, Carbon::parse('2026-11-01'));
        $this->assertNull($r->notified_at);

        $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PAID, '2026-10-05 10:00:00');
        $oct = $this->svc()->prepareAndNotify(10, Carbon::parse('2026-10-01'));
        $this->assertNotNull($oct->notified_at);
        $this->assertSame(1, DB::table('notifications')->where('user_id', 10)->count());

        DB::table('owners')->insert(['user_id' => 10, 'mri_auto' => 0]);
        $this->assertFalse($this->svc()->autoOwners()->contains(10));
    }

    public function test_a_reminder_goes_once_shortly_before_the_due_date(): void
    {
        $this->invoice(11, 1, [1 => 20000]);
        $this->svc()->prepare(10, Carbon::parse('2026-11-01')); // due 20 Dec

        $this->assertSame(0, $this->svc()->remindUnfiled(Carbon::parse('2026-12-10')));  // too early
        $this->assertSame(1, $this->svc()->remindUnfiled(Carbon::parse('2026-12-17')));  // within 4 days
        $this->assertSame(0, $this->svc()->remindUnfiled(Carbon::parse('2026-12-18')));  // only once
    }

    public function test_the_pdf_carries_the_cs_mark(): void
    {
        $this->invoice(11, 1, [1 => 20000]);
        $html = $this->svc()->pdfHtml(10, Carbon::parse('2026-11-01'));

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Monthly Rental Income Report', $html);
    }

    public function test_paid_at_is_stamped_when_an_invoice_becomes_paid(): void
    {
        $id = $this->invoice(11, 1, [1 => 20000], INVOICE_STATUS_PENDING, null);
        $inv = Invoice::find($id);
        $inv->status = INVOICE_STATUS_PAID;
        $inv->save();
        $this->assertSame('2026-12-03 09:00:00', (string) DB::table('invoices')->where('id', $id)->value('paid_at'));
    }
}
