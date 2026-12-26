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
            ['id' => self::STARTER, 'name' => 'Starter', 'pricing_model' => 'subscription', 'monthly_price' => 2000, 'yearly_price' => 20000, 'status' => ACTIVE, 'is_trail' => 0, 'max_unit' => 60],
            ['id' => self::GROWTH, 'name' => 'Growth', 'pricing_model' => 'subscription', 'monthly_price' => 3000, 'yearly_price' => 30000, 'status' => ACTIVE, 'is_trail' => 0, 'max_unit' => 100],
            ['id' => self::TX, 'name' => 'Transaction', 'pricing_model' => 'transaction', 'monthly_price' => 0, 'yearly_price' => 0, 'status' => ACTIVE, 'is_trail' => 0, 'max_unit' => 1000000],
            ['id' => self::FREE, 'name' => 'Free', 'pricing_model' => 'free', 'monthly_price' => 0, 'yearly_price' => 0, 'status' => ACTIVE, 'is_trail' => 0, 'max_unit' => 30],
        ]);
        \Illuminate\Support\Facades\Schema::create('property_units', fn ($t) => [$t->id(), $t->unsignedBigInteger('property_id'), $t->string('unit_name')->nullable(), $t->softDeletes(), $t->timestamps()]);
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

    /** The owner has $n units (in one property). */
    private function withUnits(int $n): void
    {
        $pid = DB::table('properties')->insertGetId(['owner_user_id' => self::OWNER, 'name' => 'Block A', 'created_at' => now()]);
        DB::table('property_units')->insert(array_map(fn ($i) => ['property_id' => $pid, 'unit_name' => "A$i", 'created_at' => now()], range(1, $n)));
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

    /** Round 2 pass 2 (2026-12-27): a prompt whose send timed out may still be paid, so its order must survive. */
    public function test_a_plan_checkout_whose_send_timed_out_keeps_the_order_for_its_callback(): void
    {
        $this->onPlan(self::STARTER, 15);
        $this->mock(\App\Centresidence\Services\InfraBillPaymentService::class)
            ->shouldReceive('outstanding')->andReturn(['total' => 0, 'invoices' => collect()]);
        DB::table('mpesa_accounts')->insert(['id' => 41, 'label' => 'Platform', 'account_type' => 'PAYBILL', 'gateway_id' => 3, 'owner_user_id' => self::PLATFORM, 'paybill' => '111', 'status' => ACTIVE, 'account_name' => 'CS']);
        config(['settings.centresidence_mpesa_account_id' => 41]);
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk']);
        $timeout = true;
        \Illuminate\Support\Facades\Http::fake(['*/oauth/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 't']),
            '*/processrequest' => function () use (&$timeout) {
                if ($timeout) {
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
                }

                return \Illuminate\Support\Facades\Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Invalid PhoneNumber'], 400);
            }]);
        $this->actingAs(User::find(self::OWNER));
        $checkout = fn () => app(\App\Http\Controllers\PaymentSubscriptionController::class)->checkout(\App\Http\Requests\CheckoutRequest::create('/', 'POST', [
            'package_id' => self::GROWTH, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY, 'quantity' => 1, 'gateway' => 'mpesa', 'currency' => 'KES', 'mpesa_number' => '0712345678',
        ]));

        $this->assertStringContainsString('Check your phone', $checkout()->getData(true)['error']);
        // Old code: rolled back, so a paid prompt had no order to land on.
        $this->assertSame(1, DB::table('subscription_orders')->where('user_id', self::OWNER)->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)->count());

        $timeout = false;   // a definite refusal still leaves nothing behind
        $checkout();
        $this->assertSame(1, DB::table('subscription_orders')->where('user_id', self::OWNER)->count());
    }

    /** Round 5 pass 1 (2026-12-27): the route only asked for a login, so any role could buy a plan on its own account. */
    public function test_only_an_owner_can_open_a_plan_checkout(): void
    {
        $this->mock(\App\Centresidence\Services\InfraBillPaymentService::class)
            ->shouldReceive('outstanding')->andReturn(['total' => 0, 'invoices' => collect()]);
        DB::table('mpesa_accounts')->insert(['id' => 41, 'label' => 'Platform', 'account_type' => 'PAYBILL', 'gateway_id' => 3, 'owner_user_id' => self::PLATFORM, 'paybill' => '111', 'status' => ACTIVE, 'account_name' => 'CS']);
        config(['settings.centresidence_mpesa_account_id' => 41]);
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk']);
        \Illuminate\Support\Facades\Http::fake(['*/oauth/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 't']),
            '*/processrequest' => \Illuminate\Support\Facades\Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_TENANT', 'MerchantRequestID' => 'm1'])]);
        $form = ['package_id' => self::GROWTH, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY, 'quantity' => 1, 'gateway' => 'mpesa', 'currency' => 'KES', 'mpesa_number' => '0712345678'];

        // A tenant (31): refused before anything is opened or any prompt is sent.
        $this->actingAs(User::find(31))->post(route('payment.subscription.checkout'), $form)->assertForbidden();
        $this->assertSame(0, DB::table('subscription_orders')->count(), 'old code opened a plan order on the tenant');
        \Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => str_contains($r->url(), 'processrequest'));

        // Positive control: the owner's same checkout still opens the order and sends the prompt.
        $this->actingAs(User::find(self::OWNER))->post(route('payment.subscription.checkout'), $form);
        $this->assertSame(1, DB::table('subscription_orders')->where('user_id', self::OWNER)->count());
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

    // ── a plan must cover the owner's units (found live 2026-12-20: 57 units, switched to Free) ──

    public function test_an_owner_over_the_free_cap_cannot_switch_to_free(): void
    {
        $this->withUnits(57);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::FREE, 'confirmed' => 1])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'You have 57 units, and the Free plan covers up to 30'));

        $this->assertSame(0, DB::table('owner_packages')->where('user_id', self::OWNER)->where('package_id', self::FREE)->count());
    }

    public function test_the_confirm_screen_refuses_free_before_the_owner_clicks_through(): void
    {
        $this->withUnits(57);
        $res = $this->actingAs(User::find(self::OWNER))
            ->get(route('owner.subscription.confirm.free.view', ['package_id' => self::FREE]));

        $this->assertFalse($res->json('status'));
        $this->assertStringContainsString('You have 57 units', $res->json('message'));
    }

    public function test_an_owner_within_the_free_cap_still_switches_to_free(): void
    {
        $this->withUnits(30);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::FREE, 'confirmed' => 1]);

        $this->assertSame(self::FREE, (int) $this->live()->package_id);
    }

    public function test_the_cap_comes_from_the_free_plan_itself_so_raising_it_lets_them_in(): void
    {
        $this->withUnits(57);
        DB::table('packages')->where('id', self::FREE)->update(['max_unit' => 60]); // admin raises the Free cap

        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::FREE, 'confirmed' => 1]);

        $this->assertSame(self::FREE, (int) $this->live()->package_id);
    }

    public function test_an_over_cap_owner_can_still_move_to_transaction(): void
    {
        $this->withUnits(57);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::TX, 'confirmed' => 1]);

        $this->assertSame(self::TX, (int) $this->live()->package_id);
    }

    public function test_an_over_cap_owner_in_grace_cannot_leave_it_by_picking_free(): void
    {
        // The real harm: any live plan row counts as ACTIVE standing, so Free was a way out of grace/pause.
        $this->withUnits(57);
        $this->onPlan(self::GROWTH, -2); // paid plan ended 2 days ago
        $standing = app(\App\Services\OwnerStandingService::class);
        $this->assertSame(\App\Services\OwnerStandingService::GRACE, $standing->state(self::OWNER));

        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::FREE, 'confirmed' => 1]);

        $this->assertSame(\App\Services\OwnerStandingService::GRACE, $standing->state(self::OWNER));
    }

    public function test_an_over_cap_owner_cannot_schedule_free_for_renewal_either(): void
    {
        $this->withUnits(57);
        $this->onPlan(self::GROWTH, 12);
        $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.activate.free'), ['package_id' => self::FREE, 'confirmed' => 1, 'when' => 'renewal'])
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('scheduled_plan_changes')->count());
    }

    public function test_a_scheduled_switch_to_free_does_not_apply_if_units_grew_past_the_cap(): void
    {
        $this->withUnits(20);
        $this->onPlan(self::GROWTH, 2);
        app(PlanChangeService::class)->scheduleNoFeeSwitch(self::OWNER, Package::find(self::FREE)); // fine when chosen
        $this->withUnits(15);                                                                         // 35 now

        Carbon::setTestNow(now()->addDays(3));
        $out = app(PlanChangeService::class)->applyDue();

        $this->assertSame(0, $out['applied']);
        $this->assertSame('over_unit_cap', DB::table('scheduled_plan_changes')->value('cancel_reason'));
        $this->assertSame(0, DB::table('owner_packages')->where('user_id', self::OWNER)->where('package_id', self::FREE)->count());
        $this->assertStringContainsString('You have 35 units', (string) DB::table('notifications')->where('user_id', self::OWNER)->value('body'));
        app(PlanChangeService::class)->applyDue();
        $this->assertSame(1, DB::table('notifications')->where('user_id', self::OWNER)->count()); // told once
    }

    public function test_a_paid_plan_smaller_than_the_owners_units_cannot_be_ordered(): void
    {
        $this->withUnits(70); // Starter covers 60
        $res = $this->actingAs(User::find(self::OWNER))
            ->post(route('owner.subscription.order'), ['id' => self::STARTER, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY]);

        $this->assertFalse($res->json('status'));
        $this->assertStringContainsString('the Starter plan covers up to 60', $res->json('message'));
    }

    public function test_checkout_refuses_a_paid_plan_smaller_than_the_owners_units(): void
    {
        $this->withUnits(70);
        $this->actingAs(User::find(self::OWNER))->post(route('payment.subscription.checkout'), [
            'package_id' => self::STARTER, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY, 'gateway' => 'mpesa', 'currency' => 'KES',
        ])->assertJson(['success' => false])->assertJsonFragment(['error' => 'Payment failed: You have 70 units, and the Starter plan covers up to 60. Choose a plan that covers all your units, or remove units first.']);

        $this->assertSame(0, DB::table('subscription_orders')->count());
    }

    public function test_the_plan_picker_marks_plans_too_small_for_the_owner_as_unavailable(): void
    {
        \Illuminate\Support\Facades\Schema::table('packages', fn ($t) => [$t->string('commission_markup')->nullable(), $t->string('commission_discount')->nullable(),
            $t->string('max_marketplace_listings')->nullable(), $t->string('description')->nullable(), $t->string('per_unit')->nullable()]);
        $this->withUnits(70);
        $html = $this->actingAs(User::find(self::OWNER))->get(route('owner.subscription.get_plan'))->getContent();

        $this->assertSame(2, substr_count($html, 'Too small for your units'));   // Free (30) + Starter (60)
        $this->assertStringContainsString('this plan covers up to 60', $html);
        $this->assertStringNotContainsString('data-pricing-model="free"', $html); // no Free button to press
        $this->assertStringContainsString('data-pricing-model="transaction"', $html);
    }

    // ── Assign Package = a gift (user, 2026-12-27) ─────────────────────────────────────────────

    /** The admin gives the owner $packageId through the real Assign Package action. */
    private function giftPlan(int $packageId): SubscriptionOrder
    {
        DB::table('gateways')->insert(['id' => 40, 'owner_user_id' => self::PLATFORM, 'slug' => 'cash', 'status' => ACTIVE]);
        // The owner is linked to an affiliate: a gift must still pay no commission.
        \Illuminate\Support\Facades\Schema::create('owners', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id'), $t->unsignedBigInteger('affiliate_id')->nullable(), $t->softDeletes(), $t->timestamps()]);
        DB::table('owners')->insert(['user_id' => self::OWNER, 'affiliate_id' => 1]);
        $this->mock(\App\Services\AffiliateCommissionService::class)->shouldReceive('handleSubscriptionPayment')
            ->andReturnUsing(fn ($order) => (float) $order->transaction_amount > 0 ? $this->fail('commission on a gift') : null);
        $this->actingAs(\App\Models\User::find(self::PLATFORM));
        $r = app(\App\Services\PackageService::class)->assignPackage(new \Illuminate\Http\Request([
            'package_id' => $packageId, 'user_id' => self::OWNER, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY,
        ]));
        $this->assertTrue($r->getData(true)['status'], json_encode($r->getData(true)));

        return SubscriptionOrder::where('user_id', self::OWNER)->latest('id')->first();
    }

    /** Old code recorded a cash payment at the full list price (commission and revenue on money never received). */
    public function test_an_assigned_plan_is_a_gift_recorded_at_nothing(): void
    {
        $order = $this->giftPlan(self::STARTER);

        $this->assertSame([PlanChangeQuote::GIFT, 0.0, 0.0], [$order->change_type, (float) $order->total, (float) $order->transaction_amount]);
        $this->assertSame(self::STARTER, (int) $this->live()->package_id);
        $this->assertSame(30, (int) round(now()->diffInDays(Carbon::parse($this->live()->end_date))));
    }

    /** Old code credited the gifted days against an upgrade, as if paid. */
    public function test_upgrading_from_a_gift_earns_no_credit_for_its_days(): void
    {
        $this->giftPlan(self::STARTER);

        $q = $this->quote(self::GROWTH);

        $this->assertSame(PlanChangeQuote::NEW, $q->kind);
        $this->assertEqualsWithDelta(0.0, $q->credit, 0.001);
        $this->assertEqualsWithDelta(3000.0, $q->charge, 0.001);
    }

    public function test_paying_for_the_gifted_plan_starts_when_the_gift_ends(): void
    {
        $this->giftPlan(self::STARTER);
        $giftEnd = Carbon::parse($this->live()->end_date);

        $q = $this->quote(self::STARTER);
        $this->assertSame(PlanChangeQuote::RENEW, $q->kind);
        $this->assertTrue($q->startsAt->equalTo($giftEnd));

        app(SubscriptionOrderSettler::class)->settle($this->order(['package_id' => self::STARTER, 'change_type' => PlanChangeQuote::RENEW, 'total' => 2000]));
        $this->assertTrue(Carbon::parse($this->live()->end_date)->equalTo($giftEnd->copy()->addDays(30)));
    }

    /** No paid days to keep: a switch to Transaction during a gift happens now, without asking when. */
    public function test_a_gift_is_not_paid_days_for_a_switch_either(): void
    {
        $this->giftPlan(self::STARTER);

        $this->assertNull(app(PlanChangeService::class)->livePaidPlan(self::OWNER));
    }
}
