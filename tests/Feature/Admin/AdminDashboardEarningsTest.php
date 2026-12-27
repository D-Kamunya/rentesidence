<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\DashboardController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Admin dashboard redesign (2026-12-28). The "Earned this month" sparkline reads earningsTrend(),
 * which sums each month through earningsBetween(): a second copy of platformEarnings()' rules over
 * one window. If the two ever drift (a stream added to one and not the other, a different status
 * filter), the chart and the headline figure silently disagree. This pins them together, stream by
 * stream: the current month's bar equals the headline, and last month's rows stay out of it.
 */
class AdminDashboardEarningsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['credits.buckets' => ['sms' => ['label' => 'SMS'], 'screening' => ['label' => 'Screening']]]);

        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSH', 'currency_placement' => 'before', 'current_currency' => 'on']);
        Schema::create('subscription_orders', function ($t) { $t->id(); $t->tinyInteger('payment_status')->nullable(); $t->decimal('total', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->string('transaction_source')->nullable(); $t->decimal('commission_amount', 14, 2)->default(0); $t->decimal('gross_amount', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('centresidence_owner_infrastructure_invoices', function ($t) { $t->id(); $t->decimal('paid_total', 14, 2)->default(0); $t->timestamp('paid_at')->nullable(); $t->timestamps(); });
        Schema::create('partner_remittance_batches', function ($t) { $t->id(); $t->decimal('origination_fee', 14, 2)->default(0); $t->decimal('servicing_fee', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('owner_credit_transactions', function ($t) { $t->id(); $t->string('bucket')->nullable(); $t->string('type')->nullable(); $t->string('status')->nullable(); $t->decimal('amount_paid', 14, 2)->default(0); $t->timestamps(); });
    }

    /** One row of every stream at $at; returns what platformEarnings should count of it. */
    private function seedAt(\Carbon\Carbon $at, float $scale): float
    {
        DB::table('subscription_orders')->insert([
            ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'total' => 100 * $scale, 'created_at' => $at],
            ['payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'total' => 9999, 'created_at' => $at], // unpaid: never earnings
        ]);
        DB::table('wallet_transactions')->insert([
            ['transaction_source' => 'marketplace', 'commission_amount' => 10 * $scale, 'gross_amount' => 70, 'created_at' => $at],
            ['transaction_source' => 'token', 'commission_amount' => 5 * $scale, 'gross_amount' => 50, 'created_at' => $at],
            ['transaction_source' => 'rent', 'commission_amount' => 777, 'gross_amount' => 777, 'created_at' => $at], // rent is the owner's money
        ]);
        DB::table('centresidence_owner_infrastructure_invoices')->insert(['paid_total' => 20 * $scale, 'paid_at' => $at, 'created_at' => $at]);
        DB::table('partner_remittance_batches')->insert(['origination_fee' => 3 * $scale, 'servicing_fee' => 2 * $scale, 'created_at' => $at]);
        DB::table('owner_credit_transactions')->insert([
            ['bucket' => 'sms', 'type' => 'purchase', 'status' => 'success', 'amount_paid' => 7 * $scale, 'created_at' => $at],
            ['bucket' => 'screening', 'type' => 'purchase', 'status' => 'success', 'amount_paid' => 8 * $scale, 'created_at' => $at],
            ['bucket' => 'sms', 'type' => 'purchase', 'status' => 'failed', 'amount_paid' => 4444, 'created_at' => $at], // failed purchase
            ['bucket' => 'sms', 'type' => 'usage', 'status' => 'success', 'amount_paid' => 3333, 'created_at' => $at],   // spending a credit
        ]);

        return (100 + 10 + 5 + 20 + 3 + 2 + 7 + 8) * $scale;
    }

    private function invokeHidden(DashboardController $c, string $method, ...$args)
    {
        $m = new \ReflectionMethod($c, $method);
        $m->setAccessible(true);

        return $m->invoke($c, ...$args);
    }

    public function test_this_months_trend_bar_equals_the_headline_earnings_figure(): void
    {
        $thisMonth = $this->seedAt(now()->startOfMonth()->addDays(2)->setTime(10, 0), 1);
        $lastMonth = $this->seedAt(now()->subMonthNoOverflow()->startOfMonth()->addDays(5), 3);

        $c = new DashboardController();
        $headline = $this->invokeHidden($c, 'platformEarnings');
        $trend    = $this->invokeHidden($c, 'earningsTrend');

        $this->assertEqualsWithDelta($thisMonth, $headline['total_month'], 0.001, 'headline counts this month only');
        $this->assertEqualsWithDelta($thisMonth + $lastMonth, $headline['total_all'], 0.001, 'all-time counts both months');
        $this->assertCount(6, $trend);
        $this->assertEqualsWithDelta($headline['total_month'], end($trend)['total'], 0.001, 'the current bar is the headline figure');
        $this->assertEqualsWithDelta($lastMonth, $trend[4]['total'], 0.001, 'last month lands in its own bar, not this one');
        $this->assertEqualsWithDelta($thisMonth + $lastMonth, array_sum(array_column($trend, 'total')), 0.001);
    }

    public function test_every_stream_moves_the_trend_exactly_as_it_moves_the_headline(): void
    {
        // Stream by stream, so a stream dropped from earningsBetween alone is caught by name.
        $at = now()->startOfMonth()->addDay();
        $streams = [
            'subscriptions'  => fn () => DB::table('subscription_orders')->insert(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'total' => 11, 'created_at' => $at]),
            'marketplace'    => fn () => DB::table('wallet_transactions')->insert(['transaction_source' => 'marketplace', 'commission_amount' => 12, 'created_at' => $at]),
            'token'          => fn () => DB::table('wallet_transactions')->insert(['transaction_source' => 'token', 'commission_amount' => 13, 'created_at' => $at]),
            'infrastructure' => fn () => DB::table('centresidence_owner_infrastructure_invoices')->insert(['paid_total' => 14, 'paid_at' => $at]),
            'financing'      => fn () => DB::table('partner_remittance_batches')->insert(['origination_fee' => 15, 'servicing_fee' => 1, 'created_at' => $at]),
            'credits'        => fn () => DB::table('owner_credit_transactions')->insert(['bucket' => 'screening', 'type' => 'purchase', 'status' => 'success', 'amount_paid' => 17, 'created_at' => $at]),
        ];
        $c = new DashboardController();
        foreach ($streams as $name => $insert) {
            $before = $this->invokeHidden($c, 'platformEarnings')['total_month'];
            $insert();
            $after = $this->invokeHidden($c, 'platformEarnings')['total_month'];
            $this->assertGreaterThan($before, $after, "$name counts in the headline");
            $this->assertEqualsWithDelta($after, $c->earningsBetween(now()->startOfMonth(), now()->endOfMonth()), 0.001, "$name counts the same in the trend");
        }
    }

    public function test_no_marketplace_sales_reads_as_money_not_a_bare_zero(): void
    {
        // currencyPrice(0) prints a bare "0", which showed as "Commission on 0 in sales" on live (user, 2026-12-28).
        $note = $this->invokeHidden(new DashboardController(), 'platformEarnings')['streams']['marketplace']['note'];
        $this->assertStringContainsString('0.00', $note);
        $this->assertStringNotContainsString('on 0 in', $note);
    }
}
