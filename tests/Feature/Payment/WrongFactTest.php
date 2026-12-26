<?php

namespace Tests\Feature\Payment;

use App\Models\SubscriptionOrder;
use App\Services\OwnerSubscriptionOrderService;
use App\Services\Payment\SubscriptionOrderSettler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Money sweep round 3: trusting the wrong fact (a status, or a value someone typed or posted, standing in for
 * money received). 2026-12-27, pass 1.
 *
 * Admin plan approvals (OwnerSubscriptionOrderService::orderPaymentStatusChange). The screen offers the
 * status change only on bank, cash and typed-in M-Pesa code orders; the server took any status on any order.
 */
class WrongFactTest extends RentPaymentTestCase
{
    use ShopAndPlanTables;

    private const BANK = 20;
    private const CASH = 21;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShopAndPlanTables();
        // The owner's affiliate link (no affiliate here): read by the commission step on every activation path.
        \Illuminate\Support\Facades\Schema::create('owners', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id'), $t->unsignedBigInteger('affiliate_id')->nullable(), $t->softDeletes(), $t->timestamps()]);
        DB::table('owners')->insert(['user_id' => self::OWNER]);
        DB::table('gateways')->insert([
            ['id' => self::BANK, 'owner_user_id' => self::PLATFORM, 'slug' => 'bank', 'status' => ACTIVE],
            ['id' => self::CASH, 'owner_user_id' => self::PLATFORM, 'slug' => 'cash', 'status' => ACTIVE],
        ]);
        $this->actingAs(\App\Models\User::find(self::PLATFORM));
    }

    private function order(int $gatewayId, array $extra = []): SubscriptionOrder
    {
        $id = DB::table('subscription_orders')->insertGetId(array_merge([
            'user_id' => self::OWNER, 'package_id' => 5, 'gateway_id' => $gatewayId,
            'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => null, 'duration_type' => PACKAGE_DURATION_TYPE_MONTHLY,
            'quantity' => 1, 'amount' => 2500, 'total' => 2500, 'transaction_amount' => 2500, 'gateway_currency' => 'KES',
        ], $extra));

        return SubscriptionOrder::find($id);
    }

    private function adminSets(SubscriptionOrder $order, int $status, ?string $code = null): array
    {
        $data = ['id' => $order->id, 'status' => $status];
        if ($code !== null) {
            $data['mpesa_transaction_code'] = $code;
        }

        return (array) app(OwnerSubscriptionOrderService::class)->orderPaymentStatusChange(new Request($data))->getData(true);
    }

    private function planRows(): int
    {
        return DB::table('owner_packages')->where('user_id', self::OWNER)->count();
    }

    private function status(SubscriptionOrder $order): int
    {
        return (int) $order->fresh()->payment_status;
    }

    // ── a paid order is final ─────────────────────────────────────────────────────────────────

    /** Old code: paid → pending → paid activated the plan a second time (a second period for one payment). */
    public function test_a_paid_bank_order_cannot_be_set_back_and_paid_again(): void
    {
        $order = $this->order(self::BANK);
        $this->assertTrue($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID)['status']);
        $end = DB::table('owner_packages')->where('user_id', self::OWNER)->where('status', ACTIVE)->value('end_date');

        $back = $this->adminSets($order, ORDER_PAYMENT_STATUS_PENDING);
        $this->assertFalse($back['status']);
        $this->assertStringContainsString('paid order can', $back['message']);
        $this->adminSets($order, ORDER_PAYMENT_STATUS_PAID);

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, $this->status($order));
        $this->assertSame(1, $this->planRows(), 'one payment, one activation');
        $this->assertSame($end, DB::table('owner_packages')->where('user_id', self::OWNER)->where('status', ACTIVE)->value('end_date'));
    }

    /** Old code: an M-Pesa-paid order set back to pending was picked up by reconcile and activated again. */
    public function test_an_mpesa_paid_order_cannot_be_reopened_for_reconcile_to_settle_again(): void
    {
        $order = $this->order(3, ['payment_id' => 'ws_CO_SUB_PAID']);
        app(SubscriptionOrderSettler::class)->settle($order, 'ws_CO_SUB_PAID', 'TSTREC01');

        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_PENDING)['status']);
        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_CANCELLED)['status']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, $this->status($order));

        // What reconcile would do with it: settles nothing, because it is not pending.
        $this->assertFalse(app(SubscriptionOrderSettler::class)->settle($order->fresh()));
        $this->assertSame(1, $this->planRows());
    }

    // ── M-Pesa prompt orders are settled only by M-Pesa ───────────────────────────────────────

    public function test_a_prompt_order_cannot_be_marked_paid_by_hand_without_a_receipt(): void
    {
        $order = $this->order(3, ['payment_id' => 'ws_CO_SUB_OPEN']);

        $r = $this->adminSets($order, ORDER_PAYMENT_STATUS_PAID);

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('only M-Pesa', $r['message']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, $this->status($order));
        $this->assertSame(0, $this->planRows());
    }

    /** Cancelled by hand while the prompt was open, a payment that then went through had no pending order to land on. */
    public function test_a_prompt_order_cannot_be_cancelled_by_hand_while_m_pesa_may_still_answer(): void
    {
        $order = $this->order(3, ['payment_id' => 'ws_CO_SUB_OPEN']);

        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_CANCELLED)['status']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, $this->status($order));
    }

    /** An unknown send outcome leaves a prompt order with no reference: still M-Pesa's to settle, not a typed code. */
    public function test_a_prompt_order_with_no_reference_is_still_not_by_hand(): void
    {
        $order = $this->order(3);

        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, '')['status']);
        $this->assertSame(0, $this->planRows());
    }

    /** A prompt order is M-Pesa's to settle even if a code got onto it: only an order with no prompt is by hand. */
    public function test_a_prompt_order_carrying_a_code_is_still_not_by_hand(): void
    {
        $order = $this->order(3, ['payment_id' => 'ws_CO_SUB_OPEN', 'mpesa_transaction_code' => 'TQK1ABC234']);

        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, 'TQK1ABC234')['status']);
        $this->assertSame(0, $this->planRows());
    }

    // ── typed-in M-Pesa codes ─────────────────────────────────────────────────────────────────

    public function test_a_typed_code_must_match_what_the_owner_submitted(): void
    {
        $order = $this->order(3, ['mpesa_transaction_code' => 'TQK1ABC234']);

        $this->assertFalse($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, 'TQK1ABC999')['status']);
        $this->assertSame(0, $this->planRows());

        $this->assertTrue($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, ' tqk1abc234 ')['status'], 'case and spaces do not matter');
        $this->assertSame(1, $this->planRows());
    }

    /** A wrong or fake code is what gets cancelled: cancelling needs no retyping. */
    public function test_a_typed_code_order_can_be_cancelled_without_retyping_the_code(): void
    {
        $order = $this->order(3, ['mpesa_transaction_code' => 'FAKE123']);

        $this->assertTrue($this->adminSets($order, ORDER_PAYMENT_STATUS_CANCELLED)['status']);
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, $this->status($order));
    }

    /** Old code: the same code on two orders bought two plans. */
    public function test_one_typed_code_cannot_pay_for_two_plans(): void
    {
        // Typed differently (case, a trailing space): still the same M-Pesa payment.
        $first  = $this->order(3, ['mpesa_transaction_code' => 'tqk1abc234 ']);
        $second = $this->order(3, ['mpesa_transaction_code' => 'TQK1ABC234']);

        $this->assertTrue($this->adminSets($first, ORDER_PAYMENT_STATUS_PAID, 'tqk1abc234')['status']);
        $r = $this->adminSets($second, ORDER_PAYMENT_STATUS_PAID, 'TQK1ABC234');

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('plan order #' . $first->id, $r['message']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, $this->status($second));
        $this->assertSame(1, $this->planRows());
    }

    public function test_a_typed_code_that_already_paid_rent_cannot_pay_for_a_plan(): void
    {
        $rent = $this->pendingOrder(7, 'ws_CO_X');
        DB::table('orders')->where('id', $rent->id)->update(['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'mpesa_transaction_code' => 'TQK1ABC234']);
        $order = $this->order(3, ['mpesa_transaction_code' => 'TQK1ABC234']);

        $r = $this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, 'TQK1ABC234');

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('rent payment #' . $rent->id, $r['message']);
    }

    /** A cancelled order holding the same code does not block (it paid for nothing). */
    public function test_a_code_on_a_cancelled_order_does_not_block(): void
    {
        $this->order(3, ['mpesa_transaction_code' => 'TQK1ABC234', 'payment_status' => ORDER_PAYMENT_STATUS_CANCELLED]);
        $order = $this->order(3, ['mpesa_transaction_code' => 'TQK1ABC234']);

        $this->assertTrue($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID, 'TQK1ABC234')['status']);
    }

    // ── approval = the same settlement as every M-Pesa path ───────────────────────────────────

    /** Old code activated the plan itself and skipped the landlord-referral confirmation the M-Pesa paths make. */
    public function test_an_approved_bank_payment_confirms_the_landlord_referral_like_m_pesa_does(): void
    {
        $this->mock(\App\Services\LandlordReferralService::class)
            ->shouldReceive('confirmForOwnerUser')->once()->with(self::OWNER, 'first_subscription');
        $order = $this->order(self::BANK);

        $this->assertTrue($this->adminSets($order, ORDER_PAYMENT_STATUS_PAID)['status']);
        $this->assertSame(1, $this->planRows());
        $this->assertSame(1, DB::table('notifications')->where('user_id', self::OWNER)->count(), 'the owner is told once');
    }

    public function test_a_pending_bank_order_can_still_be_cancelled_and_a_cash_one_approved(): void
    {
        $bank = $this->order(self::BANK);
        $cash = $this->order(self::CASH);

        $this->assertTrue($this->adminSets($bank, ORDER_PAYMENT_STATUS_CANCELLED)['status']);
        $this->assertTrue($this->adminSets($cash, ORDER_PAYMENT_STATUS_PAID)['status']);

        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, $this->status($bank));
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, $this->status($cash));
        $this->assertSame(1, $this->planRows());
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $order = $this->order(self::BANK);

        $this->assertFalse($this->adminSets($order, 7)['status']);
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, $this->status($order));
    }

    // ── the plan page reports the order, not the browser's flag ──────────────────────────────

    public function test_the_plan_page_does_not_say_renewed_on_the_browsers_flag_alone(): void
    {
        $order = $this->order(3, ['payment_id' => 'ws_CO_SUB_OPEN']);
        $this->actingAs(\App\Models\User::find(self::OWNER));

        $this->get('/payment/subscription/verify?id=' . $order->id . '&gateway=mpesa&callback=true&stk_success=true')
            ->assertSessionMissing('success')
            ->assertSessionHas('info');
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, $this->status($order));
    }
}
