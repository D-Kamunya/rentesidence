<?php

namespace Tests\Feature\Housekeeping;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * housekeeping:records (retention agreed 2026-12-08): SMS history 12 months, email history 6 months,
 * read notifications 90 days, unread 12 months, RESOLVED incidents 12 months. Nothing else is touched.
 */
class HousekeepingRecordsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.hk_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'hk_sqlite', 'housekeeping.records.batch' => 2]); // tiny batches: exercise the loop
        DB::purge('hk_sqlite');
        Carbon::setTestNow('2026-12-08 03:45:00');

        foreach (['sms_histories', 'mail_histories', 'invoices', 'owner_credit_transactions'] as $t) {
            Schema::create($t, function ($b) { $b->id(); $b->string('note')->nullable(); $b->timestamps(); $b->softDeletes(); });
        }
        Schema::create('notifications', function ($b) { $b->id(); $b->tinyInteger('is_seen')->default(0); $b->string('note')->nullable(); $b->timestamps(); });
        Schema::create('system_incidents', function ($b) {
            $b->id(); $b->string('status', 16)->default('open'); $b->timestamp('resolved_at')->nullable(); $b->string('note')->nullable(); $b->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(string $table, string $note, string $createdAt, array $extra = []): void
    {
        DB::table($table)->insert($extra + ['note' => $note, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    private function notes(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('note')->all();
    }

    public function test_each_history_keeps_exactly_its_agreed_window(): void
    {
        foreach (['a', 'b', 'c'] as $x) {
            $this->row('sms_histories', "old-$x", '2025-11-01 00:00:00');      // > 12 months
        }
        $this->row('sms_histories', 'keep', '2026-01-15 00:00:00');            // 11 months
        $this->row('mail_histories', 'old', '2026-05-01 00:00:00');            // > 6 months
        $this->row('mail_histories', 'keep', '2026-07-01 00:00:00');

        $this->row('notifications', 'read-old', '2026-08-01 00:00:00', ['is_seen' => 1]);    // read, > 90 days
        $this->row('notifications', 'read-new', '2026-10-01 00:00:00', ['is_seen' => 1]);
        $this->row('notifications', 'unread-mid', '2026-08-01 00:00:00', ['is_seen' => 0]);  // unread keeps 12 months
        $this->row('notifications', 'unread-old', '2025-10-01 00:00:00', ['is_seen' => 0]);

        $this->row('system_incidents', 'resolved-old', '2025-06-01 00:00:00', ['status' => 'resolved', 'resolved_at' => '2025-07-01 00:00:00']);
        $this->row('system_incidents', 'resolved-new', '2025-06-01 00:00:00', ['status' => 'resolved', 'resolved_at' => '2026-03-01 00:00:00']);
        $this->row('system_incidents', 'open-ancient', '2024-01-01 00:00:00', ['status' => 'open']);
        $this->row('system_incidents', 'ack-ancient', '2024-01-01 00:00:00', ['status' => 'acknowledged']);

        $this->artisan('housekeeping:records')->assertSuccessful();

        $this->assertSame(['keep'], $this->notes('sms_histories'));
        $this->assertSame(['keep'], $this->notes('mail_histories'));
        $this->assertSame(['read-new', 'unread-mid'], $this->notes('notifications'));
        $this->assertSame(['resolved-new', 'open-ancient', 'ack-ancient'], $this->notes('system_incidents'));
    }

    public function test_soft_deleted_history_rows_are_removed_too(): void
    {
        $this->row('sms_histories', 'old-trashed', '2025-01-01 00:00:00', ['deleted_at' => '2025-02-01 00:00:00']);

        $this->artisan('housekeeping:records')->assertSuccessful();

        $this->assertSame(0, DB::table('sms_histories')->count());
    }

    public function test_money_records_are_never_touched_however_old(): void
    {
        $this->row('invoices', 'ancient invoice', '2020-01-01 00:00:00');
        $this->row('owner_credit_transactions', 'ancient ledger line', '2020-01-01 00:00:00');

        $this->artisan('housekeeping:records')->assertSuccessful();

        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame(1, DB::table('owner_credit_transactions')->count());
    }

    public function test_dry_run_deletes_nothing(): void
    {
        $this->row('sms_histories', 'old', '2025-01-01 00:00:00');

        $this->artisan('housekeeping:records', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(1, DB::table('sms_histories')->count());
    }

    public function test_it_runs_nightly_alongside_the_token_purge(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => [(string) $e->command, $e->expression]);
        $this->assertTrue($events->contains(fn ($e) => str_contains($e[0], 'housekeeping:records') && $e[1] === '45 3 * * *'));
        $this->assertTrue($events->contains(fn ($e) => str_contains($e[0], 'passport:purge') && $e[1] === '50 3 * * *'));
    }
}
