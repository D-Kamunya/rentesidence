<?php

namespace Tests\Feature\Ops;

use App\Models\SystemIncident;
use App\Services\Ops\BooksCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The nightly books check (money sweep round 4). One clean world where every rule holds, then each
 * test breaks exactly one thing and expects exactly that rule (and record) to be named.
 */
class BooksCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.books_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'books_sqlite']);
        DB::purge('books_sqlite');
        Queue::fake();

        $money = fn ($t, array $cols) => array_map(fn ($c) => $t->decimal($c, 14, 2)->nullable(), $cols);
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('users', function ($t) { $t->id(); $t->string('contact_number')->nullable(); $t->integer('role')->default(1); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('slug')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->integer('status')->default(0); $t->unsignedBigInteger('order_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('orders', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->integer('payment_status')->default(0); $money($t, ['transaction_amount']); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_wallets', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->decimal('balance', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->unsignedBigInteger('product_order_id')->nullable(); $t->unsignedBigInteger('invoice_order_id')->nullable(); $t->string('transaction_source')->default('marketplace'); $money($t, ['gross_amount', 'commission_rate', 'commission_amount', 'net_amount']); $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('withdrawal_requests', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->decimal('amount', 14, 2); $t->string('status')->default('pending'); $t->timestamps(); });
        Schema::create('product_orders', function ($t) { $t->id(); $t->string('payment_status')->nullable(); $t->string('settlement_status')->nullable(); $t->string('refund_status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_modules', function ($t) { $t->id(); $t->unsignedBigInteger('owner_id'); $t->timestamps(); });
        Schema::create('token_purchases', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('property_module_id'); $t->string('status'); $money($t, ['owner_revenue_net']); $t->timestamp('purchased_at')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_commissions', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->string('source'); $t->unsignedBigInteger('order_id')->nullable(); $money($t, ['commission_amount']); $t->integer('period_month'); $t->integer('period_year'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_commission_payments', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month'); $t->integer('period_year'); $money($t, ['total_commission_payout']); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2); $t->integer('status')->default(0); $t->timestamps(); });
        Schema::create('settlement_cycles', function ($t) use ($money) { $t->id(); $money($t, ['collected_amount']); $t->timestamps(); });
        Schema::create('settlement_transactions', function ($t) use ($money) { $t->id(); $t->unsignedBigInteger('settlement_cycle_id')->nullable(); $money($t, ['amount']); $t->timestamps(); });
        Schema::create('finance_facilities', function ($t) use ($money) { $t->id(); $money($t, ['outstanding_principal', 'outstanding_interest', 'outstanding_penalty']); $t->timestamps(); });
        Schema::create('deposit_settlement_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->timestamps(); });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity')->default('warning'); $t->string('status')->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });

        $this->cleanWorld();
    }

    /**
     * Owner (user 2) on wallet 1. Platform gateway 10 (admin's), owner's own till 11.
     * Wallet = rent 990 + shop 970 + token 80 + refunded shop sale (485 − 485) − withdrawals out (300 + 200).
     */
    private function cleanWorld(): void
    {
        $now = now();
        $month = (int) $now->format('n');
        $year = (int) $now->format('Y');
        $ins = fn (string $table, array $rows) => DB::table($table)->insert(array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $rows));

        $ins('users', [['id' => 1, 'role' => USER_ROLE_ADMIN, 'contact_number' => '0700000000'], ['id' => 2, 'role' => USER_ROLE_OWNER, 'contact_number' => null]]);
        $ins('gateways', [['id' => 10, 'owner_user_id' => 1, 'slug' => 'mpesa'], ['id' => 11, 'owner_user_id' => 2, 'slug' => 'mpesa']]);
        $ins('invoices', [
            ['id' => 100, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PAID, 'order_id' => 500],   // paid to the platform
            ['id' => 101, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PAID, 'order_id' => 501],   // paid to the owner's till
            ['id' => 102, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PENDING, 'order_id' => 502], // STK still out
            ['id' => 103, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PAID, 'order_id' => null],  // settled from the deposit
        ]);
        $ins('orders', [
            ['id' => 500, 'gateway_id' => 10, 'invoice_id' => 100, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'transaction_amount' => 1000],
            ['id' => 501, 'gateway_id' => 11, 'invoice_id' => 101, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'transaction_amount' => 500],
            ['id' => 502, 'gateway_id' => 10, 'invoice_id' => 102, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'transaction_amount' => 800],
        ]);
        $ins('deposit_settlement_items', [['id' => 1, 'invoice_id' => 103]]);
        $ins('owner_wallets', [['id' => 1, 'user_id' => 2, 'balance' => 1540]]);
        $ins('product_orders', [
            ['id' => 700, 'payment_status' => (string) PRODUCT_ORDER_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_RELEASED, 'refund_status' => null],
            ['id' => 701, 'payment_status' => (string) PRODUCT_ORDER_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => null],
            ['id' => 702, 'payment_status' => (string) PRODUCT_ORDER_STATUS_CANCELLED, 'settlement_status' => SETTLEMENT_STATUS_REFUNDED, 'refund_status' => REFUND_STATUS_REFUNDED],
        ]);
        $ins('withdrawal_requests', [
            ['id' => 1, 'owner_wallet_id' => 1, 'amount' => 300, 'status' => 'pending'],
            ['id' => 2, 'owner_wallet_id' => 1, 'amount' => 200, 'status' => 'approved'],
            ['id' => 3, 'owner_wallet_id' => 1, 'amount' => 100, 'status' => 'rejected'],
        ]);
        $tx = fn (array $r) => $r + ['product_order_id' => null, 'invoice_order_id' => null, 'gross_amount' => null, 'commission_amount' => null, 'transaction_source' => 'marketplace'];
        $ins('wallet_transactions', [
            $tx(['id' => 1, 'owner_wallet_id' => 1, 'invoice_order_id' => 500, 'transaction_source' => 'rent', 'gross_amount' => 1000, 'commission_amount' => 10, 'net_amount' => 990, 'type' => 'credit']),
            $tx(['id' => 2, 'owner_wallet_id' => 1, 'product_order_id' => 700, 'gross_amount' => 1000, 'commission_amount' => 30, 'net_amount' => 970, 'type' => 'credit']),
            $tx(['id' => 3, 'owner_wallet_id' => 1, 'product_order_id' => 702, 'gross_amount' => 500, 'commission_amount' => 15, 'net_amount' => 485, 'type' => 'credit']),
            $tx(['id' => 4, 'owner_wallet_id' => 1, 'product_order_id' => 702, 'gross_amount' => -500, 'commission_amount' => -15, 'net_amount' => -485, 'type' => 'refund']),
            $tx(['id' => 5, 'owner_wallet_id' => 1, 'transaction_source' => 'token', 'gross_amount' => 100, 'commission_amount' => 20, 'net_amount' => 80, 'type' => 'credit']),
            $tx(['id' => 6, 'owner_wallet_id' => 1, 'net_amount' => 300, 'type' => 'debit']),
            $tx(['id' => 7, 'owner_wallet_id' => 1, 'net_amount' => 200, 'type' => 'debit']),
            $tx(['id' => 8, 'owner_wallet_id' => 1, 'net_amount' => 100, 'type' => 'debit']),
            $tx(['id' => 9, 'owner_wallet_id' => 1, 'net_amount' => 100, 'type' => 'credit']),   // rejected #3 given back
        ]);
        $ins('property_modules', [['id' => 1, 'owner_id' => 2]]);
        $ins('token_purchases', [['id' => 1, 'property_module_id' => 1, 'status' => 'completed', 'owner_revenue_net' => 80, 'purchased_at' => $now]]);
        $ins('affiliate_commissions', [
            ['id' => 1, 'affiliate_id' => 5, 'source' => AFFILIATE_COMMISSION_SOURCE_RENT, 'order_id' => 500, 'commission_amount' => 1.5, 'period_month' => $month, 'period_year' => $year],
            ['id' => 2, 'affiliate_id' => 5, 'source' => AFFILIATE_COMMISSION_SOURCE_MARKETPLACE, 'order_id' => 700, 'commission_amount' => 4.5, 'period_month' => $month, 'period_year' => $year],
        ]);
        $ins('affiliate_commission_payments', [['id' => 1, 'affiliate_id' => 5, 'period_month' => $month, 'period_year' => $year, 'total_commission_payout' => 6]]);
        $ins('affiliate_withdrawals', [['id' => 1, 'affiliate_id' => 5, 'amount' => 6, 'status' => AFFILIATE_WITHDRAWAL_PENDING]]);
        $ins('settlement_cycles', [['id' => 1, 'collected_amount' => 300]]);
        $ins('settlement_transactions', [['id' => 1, 'settlement_cycle_id' => 1, 'amount' => 200], ['id' => 2, 'settlement_cycle_id' => 1, 'amount' => 100]]);
        $ins('finance_facilities', [['id' => 1, 'outstanding_principal' => 1000, 'outstanding_interest' => 0, 'outstanding_penalty' => 0]]);
    }

    /** rule => ids, for every rule that did not hold. */
    private function broken(?string $since = null): array
    {
        $out = [];
        foreach (app(BooksCheck::class)->run($since) as $r) {
            if ($r['status'] !== 'ok') {
                $out[$r['rule']] = $r['status'] === 'mismatch' ? $r['ids'] : $r['status'] . ': ' . $r['note'];
            }
        }

        return $out;
    }

    private function balance(float $amount): void
    {
        DB::table('owner_wallets')->where('id', 1)->update(['balance' => $amount]);
    }

    // ── the clean world ──

    public function test_when_the_books_agree_every_rule_holds(): void
    {
        $this->assertSame([], $this->broken());
    }

    // ── 1 + 2. Owner wallets ──

    public function test_a_wallet_balance_that_drifted_from_its_ledger_is_named(): void
    {
        $this->balance(1640);   // 100 more than the ledger explains

        $this->assertSame(['wallet_ledger' => ['wallet 1']], $this->broken());
    }

    public function test_a_rejected_withdrawal_never_given_back_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 9)->delete();   // money still taken off
        $this->balance(1440);                                       // balance followed the ledger

        $this->assertSame(['wallet_withdrawals' => ['wallet 1']], $this->broken());
    }

    public function test_a_withdrawal_paid_without_ever_taking_it_off_the_wallet_is_named(): void
    {
        DB::table('withdrawal_requests')->insert(['id' => 4, 'owner_wallet_id' => 1, 'amount' => 50, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['wallet_withdrawals' => ['wallet 1']], $this->broken());
    }

    // ── 3. Rent to the platform ──

    public function test_rent_paid_to_the_platform_but_never_credited_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 1)->delete();
        $this->balance(550);

        // The affiliate's cut on that order now stands on no platform commission at all: named too.
        $this->assertSame(['rent_credits' => ['order 500'], 'affiliate_cut' => ['rent order 500']], $this->broken());
    }

    public function test_rent_credited_twice_is_named(): void
    {
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'invoice_order_id' => 500, 'transaction_source' => 'rent', 'gross_amount' => 1000, 'commission_amount' => 10, 'net_amount' => 990, 'type' => 'credit', 'created_at' => now(), 'updated_at' => now()]);
        $this->balance(2530);

        $this->assertSame(['rent_credits' => ['order 500']], $this->broken());
    }

    public function test_rent_credited_for_the_wrong_amount_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 1)->update(['gross_amount' => 100]);

        $this->assertSame(['rent_credits' => ['order 500']], $this->broken());
    }

    public function test_a_wallet_credit_for_rent_that_went_to_the_owners_own_till_is_named(): void
    {
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'invoice_order_id' => 501, 'transaction_source' => 'rent', 'gross_amount' => 500, 'commission_amount' => 5, 'net_amount' => 495, 'type' => 'credit', 'created_at' => now(), 'updated_at' => now()]);
        $this->balance(2035);

        $this->assertSame(['rent_credits' => ['order 501']], $this->broken());
    }

    public function test_a_credit_on_an_order_still_waiting_for_payment_is_named(): void
    {
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'invoice_order_id' => 502, 'transaction_source' => 'rent', 'gross_amount' => 800, 'commission_amount' => 8, 'net_amount' => 792, 'type' => 'credit', 'created_at' => now(), 'updated_at' => now()]);
        $this->balance(2332);

        $this->assertSame(['rent_credits' => ['order 502']], $this->broken());
    }

    // ── 4. Shop ──

    public function test_a_released_shop_order_without_its_credit_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 2)->delete();
        DB::table('affiliate_commissions')->where('id', 2)->delete();
        DB::table('affiliate_commission_payments')->update(['total_commission_payout' => 1.5]);
        DB::table('affiliate_withdrawals')->update(['amount' => 1.5]);
        $this->balance(570);

        $this->assertSame(['shop_credits' => ['shop order 700']], $this->broken());
    }

    public function test_an_owner_credited_while_the_money_is_still_held_is_named(): void
    {
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'product_order_id' => 701, 'transaction_source' => 'marketplace', 'gross_amount' => 100, 'commission_amount' => 3, 'net_amount' => 97, 'type' => 'credit', 'created_at' => now(), 'updated_at' => now()]);
        $this->balance(1637);

        $this->assertSame(['shop_credits' => ['shop order 701']], $this->broken());
    }

    public function test_a_refund_that_left_the_owners_credit_standing_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 4)->delete();
        $this->balance(2025);

        $this->assertSame(['shop_credits' => ['shop order 702']], $this->broken());
    }

    public function test_a_refund_reversal_for_the_wrong_amount_is_named(): void
    {
        DB::table('wallet_transactions')->where('id', 4)->update(['net_amount' => -400]);   // owner kept 85
        $this->balance(1625);

        $this->assertSame(['shop_credits' => ['shop order 702']], $this->broken());
    }

    public function test_a_shop_credit_on_an_unpaid_order_is_named(): void
    {
        DB::table('product_orders')->insert(['id' => 703, 'payment_status' => (string) PRODUCT_ORDER_STATUS_PENDING, 'settlement_status' => null, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'product_order_id' => 703, 'transaction_source' => 'marketplace', 'gross_amount' => 100, 'commission_amount' => 3, 'net_amount' => 97, 'type' => 'credit', 'created_at' => now(), 'updated_at' => now()]);
        $this->balance(1637);

        $this->assertSame(['shop_credits' => ['shop order 703']], $this->broken());
    }

    // ── 5. Tokens ──

    public function test_a_token_sale_never_credited_to_the_owner_is_named(): void
    {
        DB::table('token_purchases')->insert(['property_module_id' => 1, 'status' => 'completed', 'owner_revenue_net' => 40, 'purchased_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['token_credits' => ['owner user 2']], $this->broken());
    }

    // ── 6. Affiliates ──

    public function test_an_affiliate_month_whose_total_drifted_from_its_commissions_is_named(): void
    {
        DB::table('affiliate_commission_payments')->update(['total_commission_payout' => 9]);
        DB::table('affiliate_withdrawals')->update(['amount' => 9]);

        $this->assertSame(['affiliate_periods' => ['affiliate 5 (' . now()->format('Y-n') . ')']], $this->broken());
    }

    public function test_an_affiliate_paid_out_more_than_they_earned_is_named(): void
    {
        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => 5, 'amount' => 10, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['affiliate_balances' => ['affiliate 5']], $this->broken());
    }

    public function test_an_affiliate_cut_bigger_than_the_platforms_commission_is_named(): void
    {
        // A deposit-only payment: the platform's 1% is on rent only, so it earned 0, yet the affiliate earned.
        DB::table('wallet_transactions')->where('id', 1)->update(['commission_amount' => 0, 'net_amount' => 1000]);
        $this->balance(1550);

        $this->assertSame(['affiliate_cut' => ['rent order 500']], $this->broken());
    }

    // ── 7. Financing ──

    public function test_a_cycle_collection_that_differs_from_its_lines_is_named(): void
    {
        DB::table('settlement_cycles')->update(['collected_amount' => 350]);

        $this->assertSame(['financing' => ['cycle 1']], $this->broken());
    }

    public function test_a_facility_owing_less_than_nothing_is_named(): void
    {
        DB::table('finance_facilities')->update(['outstanding_interest' => -5]);

        $this->assertSame(['financing' => ['facility 1']], $this->broken());
    }

    // ── 8. Invoices ──

    public function test_an_invoice_marked_paid_with_nothing_received_is_named(): void
    {
        DB::table('invoices')->insert(['id' => 104, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PAID, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['invoices_paid' => ['invoice 104']], $this->broken());
    }

    public function test_money_received_on_an_invoice_still_open_is_named(): void
    {
        DB::table('invoices')->where('id', 101)->update(['status' => INVOICE_STATUS_PENDING]);

        $this->assertSame(['invoices_paid' => ['invoice 101']], $this->broken());
    }

    // ── The judge-from day ──

    public function test_records_from_before_the_judge_from_day_are_left_alone_unless_asked(): void
    {
        $old = now()->subYear();
        DB::table('invoices')->insert(['id' => 105, 'owner_user_id' => 2, 'status' => INVOICE_STATUS_PAID, 'created_at' => $old, 'updated_at' => $old]);
        DB::table('orders')->insert(['id' => 503, 'gateway_id' => 10, 'invoice_id' => 105, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'transaction_amount' => 10, 'created_at' => $old, 'updated_at' => $old]);

        $this->assertSame([], $this->broken(now()->subDays(30)->toDateString()));
        $this->assertSame(['rent_credits' => ['order 503']], $this->broken($old->copy()->subDay()->toDateString()));
    }

    public function test_the_judge_from_day_is_a_setting(): void
    {
        $old = now()->subDays(60);
        DB::table('orders')->insert(['id' => 503, 'gateway_id' => 10, 'invoice_id' => 100, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'transaction_amount' => 10, 'created_at' => $old, 'updated_at' => $old]);
        config(['settings.books_check_since' => now()->subDays(90)->toDateString()]);   // how getOption() reads settings

        $this->assertSame(['rent_credits' => ['order 503']], $this->broken());
    }

    public function test_whole_history_rules_ignore_the_judge_from_day(): void
    {
        DB::table('owner_wallets')->update(['balance' => 1640, 'created_at' => now()->subYears(2)]);

        $this->assertSame(['wallet_ledger' => ['wallet 1']], $this->broken(now()->addDay()->toDateString()));
    }

    // ── System Health ──

    public function test_a_broken_rule_opens_one_incident_and_clears_it_once_the_books_agree(): void
    {
        $this->balance(1640);

        $this->artisan('books:check')->assertSuccessful();
        $this->artisan('books:check')->assertSuccessful();

        $incident = SystemIncident::where('type', SystemIncident::TYPE_BOOKS_MISMATCH)->sole();
        $this->assertSame('books_mismatch:wallet_ledger', $incident->dedup_key);
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $incident->severity);
        $this->assertSame(2, (int) $incident->occurrences);
        $this->assertStringContainsString('wallet 1', $incident->message);

        $this->balance(1540);
        $this->artisan('books:check')->assertSuccessful();

        $this->assertSame(SystemIncident::STATUS_RESOLVED, $incident->fresh()->status);
    }

    public function test_report_and_since_runs_never_touch_system_health(): void
    {
        $this->balance(1640);

        $this->artisan('books:check --report')->expectsOutputToContain('wallet 1')->assertSuccessful();
        $this->artisan('books:check --since=2000-01-01')->assertSuccessful();

        $this->assertSame(0, SystemIncident::count());
    }

    public function test_an_install_without_a_module_skips_its_rule_instead_of_failing(): void
    {
        Schema::drop('settlement_transactions');

        $result = collect(app(BooksCheck::class)->run())->firstWhere('rule', 'financing');
        $this->assertSame('skipped', $result['status']);
    }

    public function test_it_runs_every_night(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'books:check'));

        $this->assertCount(1, $events);
        $this->assertSame('30 4 * * *', $events->first()->expression);
    }
}
