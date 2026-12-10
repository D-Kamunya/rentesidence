<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** currencyPrice() looks the active currency up once per request, not twice per amount (2026-12-10). */
class CurrentCurrencyMemoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.cc_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'cc_sqlite']);
        DB::purge('cc_sqlite');
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES', 'currency_placement' => 'before', 'current_currency' => 'on']);
    }

    public function test_many_amounts_cost_one_currency_lookup(): void
    {
        DB::enableQueryLog();
        foreach ([100, 2500, 9000, 12000] as $amount) {
            $this->assertStringStartsWith('KES ', currencyPrice($amount));
        }
        $lookups = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'currencies'))->count();
        $this->assertSame(1, $lookups);
    }

    public function test_a_new_request_sees_a_changed_currency(): void
    {
        $this->assertStringStartsWith('KES ', currencyPrice(1));
        DB::table('currencies')->update(['symbol' => 'USD']);
        app()->forgetScopedInstances(); // what Laravel does between requests and queued jobs
        $this->assertStringStartsWith('USD ', currencyPrice(1));
    }
}
