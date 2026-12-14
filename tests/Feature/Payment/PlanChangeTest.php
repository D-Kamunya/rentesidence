<?php

namespace Tests\Feature\Payment;

use App\Models\Package;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Services\Payment\SubscriptionOrderSettler;
use App\Services\Subscription\PlanChangeQuote;
use App\Services\Subscription\PlanChangeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mid-period plan changes (decided 2026-12-14), the way normal subscription services work:
 *  - upgrade: pay only the difference for the days left, renewal date unchanged;
 *  - downgrade: at renewal (nothing to pay before the renewal window);
 *  - to Transaction / Free with paid days left: the owner CHOOSES now (days given up) or at the end.
 */
class PlanChangeTest extends RentPaymentTestCase
{
    use ShopAndPlanTables;

    private const STARTER = 21;  // 2,000 / month
    private const GROWTH  = 22;  // 3,000 / month, 30,000 / year
    private const TX      = 23;  // Transaction
    private const FREE    = 24;  // Free

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShopAndPlanTables();
        (require base_path('database/migrations/2026_12_14_000002_add_plan_change_to_subscription_orders.php'))->up();
        (require base_path('database/migrations/2026_10_24_000001_create_transaction_mode_consents_table.php'))->up();

        DB::table('packages')->insert([
            ['id' => self::STARTER, 'name' => 'Starter', 'pricing_model' => 'subscription', 'monthly_price' => 2000, 'yearly_price' => 20000, 'status' => ACTIVE, 'is_trail' => 0],
            ['id' => self::GROWTH, 'name' => 'Growth', 'pricing_model' => 'subscription', 'monthly_price' => 3000, 'yearly_price' => 30000, 'status' => ACTIVE, 'is_trail' => 0],
            ['id' => self::TX, 'name' => 'Transaction', 'pricing_model' => 'transaction', 'monthly_price' => 0, 'yearly_price' => 0, 'status' => ACTIVE, 'is_trail' => 0],
            ['id' => self::FREE, 'name' => 'Free', 'pricing_model' => 'free', 'monthly_price' => 0, 'yearly_price' => 0, 'status' => ACTIVE, 'is_trail' => 0],
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The owner is on $packageId (monthly unless $yearly), paid, ending in $daysLeft days. */
    private function onPlan(int $packageId, float $daysLeft, bool $yearly = false): int
    {
        $p = DB::table('packages')->find($packageId);
        $span = $yearly ? 365 : 30;

        return DB::table('owner_packages')->insertGetId([
            'user_id' => self::OWNER, 'package_id' => $packageId, 'pricing_model' => 'subscription', 'is_trail' => 0, 'name' => $p->name,
            'monthly_price' => $p->monthly_price, 'yearly_price' => $p->yearly_price, 'status' => ACTIVE,
            'start_date' => now()->addSeconds((int) (($daysLeft - $span) * 86400)), 'end_date' => now()->addSeconds((int) ($daysLeft * 86400)),
        ]);
    }

    private function quote(int $packageId, int $duration = PACKAGE_DURATION_TYPE_MONTHLY): PlanChangeQuote
    {
        return app(PlanChangeService::class)->quote(self::OWNER, Package::find($packageId), $duration);
    }

    private function live(): object
    {
        return DB::table('owner_packages')->where('user_id', self::OWNER)->where('status', ACTIVE)->orderByDesc('id')->first();
    }

    private function order(array $attrs): SubscriptionOrder
    {
        $id = DB::table('subscription_orders')->insertGetId(array_merge([
            'user_id' => self::OWNER, 'gateway_id' => 3, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING,
            'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY, 'quantity' => 1, 'created_at' => now(),
        ], $attrs));

        return SubscriptionOrder::find($id);
    }

    // ── pricing ────────────────────────────────────────────────────────────────────────────────

    public function test_upgrading_half_way_pays_only_the_difference_and_keeps_the_renewal_date(): void
    {
        $this->onPlan(self::STARTER, 15);   // the example: A 2,000, B 3,000, 15 of 30 days left
        $q = $this->quote(self::GROWTH);

        $this->assertSame(PlanChangeQuote::UPGRADE, $q->kind);
        $this->assertEqualsWithDelta(500.0, $q->charge, 0.001);     // (3,000 − 2,000) × 15/30
        $this->assertEqualsWithDelta(1000.0, $q->credit, 0.001);    // 2,000 × 15/30 unused
        $this->assertTrue($q->endsAt->equalTo(Carbon::parse($this->live()->end_date)));
    }

    public function test_upgrading_from_monthly_to_yearly_credits_the_unused_days_against_a_full_year(): void
    {
        $this->onPlan(self::STARTER, 15);
        $q = $this->quote(self::GROWTH, PACKAGE_DURATION_TYPE_YEARLY);

        $this->assertSame(PlanChangeQuote::UPGRADE, $q->kind);
        $this->assertEqualsWithDelta(29000.0, $q->charge, 0.001);   // 30,000 − 1,000 credit
        $this->assertSame(365, (int) round(now()->diffInDays($q->endsAt)));
    }

    public function test_a_cheaper_plan_waits_for_renewal_and_costs_nothing_now(): void
    {
        $this->onPlan(self::GROWTH, 10);
        $q = $this->quote(self::STARTER);

        $this->assertSame(PlanChangeQuote::AT_RENEWAL, $q->kind);
        $this->assertFalse($q->isPayableNow());
        $this->assertStringContainsString('the days left on Growth are kept', \App\Http\Controllers\PaymentSubscriptionController::atRenewalMessage($q));
    }

    public function test_inside_the_renewal_window_a_cheaper_plan_is_bought_to_start_when_the_current_one_ends(): void
    {
        $this->onPlan(self::GROWTH, 2);
        $q = $this->quote(self::STARTER);

        $this->assertSame(PlanChangeQuote::RENEW_INTO, $q->kind);
        $this->assertEqualsWithDelta(2000.0, $q->charge, 0.001);
        $this->assertTrue($q->startsAt->equalTo(Carbon::parse($this->live()->end_date)));
    }

    public function test_without_a_live_paid_plan_it_is_a_plain_purchase_from_today(): void
    {
        $q = $this->quote(self::GROWTH);

        $this->assertSame(PlanChangeQuote::NEW, $q->kind);
        $this->assertEqualsWithDelta(3000.0, $q->charge, 0.001);
    }

    // ── checkout + activation ──────────────────────────────────────────────────────────────────

    public function test_checkout_charges_the_prorated_amount_and_records_the_change(): void
    {
        $this->onPlan(self::STARTER, 15);
        $this->mock(\App\Centresidence\Services\InfraBillPaymentService::class)
            ->shouldReceive('outstanding')->andReturn(['total' => 0, 'invoices' => collect()]);
        $this->actingAs(User::find(self::OWNER));

        $order = app(\App\Http\Controllers\PaymentSubscriptionController::class)->placeOrder(
            Package::find(self::GROWTH), PACKAGE_DURATION_TYPE_MONTHLY, 1, \App\Models\Gateway::find(3),
            new \App\Models\GatewayCurrency(['currency' => 'KES', 'conversion_rate' => 1])
        );

        $this->assertEqualsWithDelta(500.0, (float) $order->total, 0.001);
        $this->assertSame(PlanChangeQuote::UPGRADE, $order->change_type);
        $this->assertTrue(Carbon::parse($order->period_end_at)->equalTo(Carbon::parse($this->live()->end_date)));
        $this->assertEqualsWithDelta(500.0, \App\Http\Controllers\PaymentSubscriptionController::chargeAmount($order), 0.001);
    }

    public function test_the_payment_prompt_includes_a_bundled_infrastructure_bill(): void
    {
        // Until 2026-12-14 only the plan was charged, yet the paid order cleared the bundled infra bill.
        $order = $this->order(['package_id' => self::GROWTH, 'total' => 3000, 'infra_amount' => 750, 'conversion_rate' => 1]);

        $this->assertEqualsWithDelta(3750.0, \App\Http\Controllers\PaymentSubscriptionController::chargeAmount($order), 0.001);
    }

    public function test_a_paid_upgrade_starts_now_and_keeps_the_renewal_date(): void
    {
        $this->onPlan(self::STARTER, 15);
        $end = Carbon::parse($this->live()->end_date);
        $order = $this->order(['package_id' => self::GROWTH, 'change_type' => PlanChangeQuote::UPGRADE, 'period_end_at' => $end, 'total' => 500]);

        app(SubscriptionOrderSettler::class)->settle($order);

        $live = $this->live();
        $this->assertSame(self::GROWTH, (int) $live->package_id);
        $this->assertTrue(Carbon::parse($live->end_date)->equalTo($end));
        $this->assertSame(1, DB::table('owner_packages')->where('user_id', self::OWNER)->where('status', ACTIVE)->count());
    }

    public function test_an_upgrade_approved_after_its_renewal_date_still_gives_the_days_paid_for(): void
    {
        $order = $this->order(['package_id' => self::GROWTH, 'change_type' => PlanChangeQuote::UPGRADE,
            'period_end_at' => now()->subDays(2), 'created_at' => now()->subDays(17), 'total' => 500]); // paid for 15 days

        app(SubscriptionOrderSettler::class)->settle($order);

        $this->assertSame(15, (int) round(now()->diffInDays(Carbon::parse($this->live()->end_date))));
    }

    public function test_renewing_onto_a_cheaper_plan_in_the_window_starts_it_where_the_current_one_ends(): void
    {
        $this->onPlan(self::GROWTH, 2);
        $end = Carbon::parse($this->live()->end_date);
        $order = $this->order(['package_id' => self::STARTER, 'change_type' => PlanChangeQuote::RENEW_INTO, 'total' => 2000]);

        app(SubscriptionOrderSettler::class)->settle($order);

        $this->assertTrue(Carbon::parse($this->live()->end_date)->equalTo($end->copy()->addDays(30)));
    }

    // ── to Transaction / Free: the owner chooses ───────────────────────────────────────────────

    public function test_the_confirmation_asks_when_only_if_paid_days_are_left(): void
    {
        $this->actingAs(User::find(self::OWNER));
        $none = $this->get(route('owner.subscription.confirm.free.view', ['package_id' => self::TX]))->getContent();
        $this->assertStringNotContainsString('When should the switch happen?', $none);

        $this->onPlan(self::GROWTH, 12);
        $html = $this->get(route('owner.subscription.confirm.free.view', ['package_id' => self::TX]))->getContent();
        $this->assertStringContainsString('When should the switch happen?', $html);
        $this->assertStringContainsString('12 paid days left on Growth are given up', $html);
        $this->assertStringNotContainsString('checked', substr($html, strpos($html, 'cfmWhen'), 1500)); // nothing pre-chosen
    }

    public function test_with_paid_days_left_the_owner_must_choose_when(): void
    {
        $this->onPlan(self::GROWTH, 12);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::TX, 'confirmed' => 1])
            ->assertSessionHasErrors('when');

        $this->assertSame(self::GROWTH, (int) $this->live()->package_id);
    }

    public function test_switching_to_transaction_now_gives_up_the_days_and_switches_at_once(): void
    {
        $this->onPlan(self::GROWTH, 12);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::TX, 'confirmed' => 1, 'when' => 'now']);

        $this->assertSame(self::TX, (int) $this->live()->package_id);
        $this->assertSame(0, DB::table('scheduled_plan_changes')->where('status', 'pending')->count());
        $this->assertSame(1, DB::table('transaction_mode_consents')->count());
    }

    public function test_switching_to_transaction_at_renewal_keeps_the_plan_then_switches_when_it_ends(): void
    {
        $this->onPlan(self::GROWTH, 12);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::TX, 'confirmed' => 1, 'when' => 'renewal']);

        $this->assertSame(self::GROWTH, (int) $this->live()->package_id);          // nothing changes yet
        $this->assertSame(1, DB::table('scheduled_plan_changes')->where('status', 'pending')->count());
        $this->assertSame(1, DB::table('transaction_mode_consents')->count());     // consent given when choosing

        $this->assertSame(0, app(PlanChangeService::class)->applyDue()['applied']); // not yet due

        Carbon::setTestNow(now()->addDays(12)->addMinutes(5));
        $this->artisan('plans:apply-scheduled')->assertExitCode(0);

        $this->assertSame(self::TX, (int) $this->live()->package_id);
        $this->assertSame('applied', DB::table('scheduled_plan_changes')->value('status'));
        $this->assertSame(1, DB::table('notifications')->where('user_id', self::OWNER)->count());

        $this->assertSame(0, app(PlanChangeService::class)->applyDue()['applied']); // once only
    }

    public function test_the_owner_can_keep_their_plan_instead(): void
    {
        $this->onPlan(self::GROWTH, 12);
        app(PlanChangeService::class)->scheduleNoFeeSwitch(self::OWNER, Package::find(self::TX));

        $this->actingAs(User::find(self::OWNER))->post(route('owner.subscription.scheduled.cancel'));

        $this->assertSame('cancelled', DB::table('scheduled_plan_changes')->value('status'));
        Carbon::setTestNow(now()->addDays(13));
        app(PlanChangeService::class)->applyDue();
        $this->assertSame(self::GROWTH, (int) DB::table('owner_packages')->where('user_id', self::OWNER)->orderByDesc('id')->value('package_id'));
    }

    public function test_buying_a_paid_plan_meanwhile_supersedes_the_scheduled_switch(): void
    {
        $this->onPlan(self::GROWTH, 2);
        app(PlanChangeService::class)->scheduleNoFeeSwitch(self::OWNER, Package::find(self::FREE));

        app(SubscriptionOrderSettler::class)->settle($this->order(['package_id' => self::GROWTH, 'change_type' => PlanChangeQuote::RENEW, 'total' => 3000]));

        $this->assertSame('superseded', DB::table('scheduled_plan_changes')->value('cancel_reason'));
        Carbon::setTestNow(now()->addDays(3));
        app(PlanChangeService::class)->applyDue();
        $this->assertSame(self::GROWTH, (int) $this->live()->package_id); // the renewal stands
    }
}
