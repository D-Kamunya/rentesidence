<?php

namespace Tests\Feature\Payment;

use Illuminate\Support\Facades\DB;

/**
 * A failed STK callback (1032 = the payer cancelled; others = timeout, wrong PIN) may only close an attempt that
 * is still PENDING on that very attempt (marketplace money sweep, 2026-12-26). The old read-then-save wrote the
 * order whatever its state: a 1032 arriving after the payment had been settled set a PAID order back to
 * cancelled, and any failure overwrote its receipt code. One helper serves rent, subscription and shop orders.
 */
class FailedStkCallbackTest extends RentPaymentTestCase
{
    private function failedCallback($order, int $code)
    {
        return $this->postJson('/api/payment/confirm?type=RentPayment&id=' . $order->id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => $code, 'CheckoutRequestID' => $order->payment_id,
        ]]]);
    }

    public function test_a_late_failure_callback_never_touches_a_settled_payment(): void
    {
        $order = $this->pendingOrder(7);
        $this->stkCallback($order)->assertOk();                 // paid: receipt TST123ABC
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);

        foreach ([1032, 1037] as $code) {
            $this->failedCallback($order, $code)->assertOk();
        }

        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame('TST123ABC', $order->fresh()->mpesa_transaction_code, 'the receipt code survives');
    }

    public function test_a_cancel_closes_a_pending_attempt_and_other_failures_leave_it_pending(): void
    {
        $a = $this->pendingOrder(7, 'ws_CO_A');
        $this->failedCallback($a, 1037)->assertOk();
        $this->assertSame(ORDER_PAYMENT_STATUS_PENDING, (int) $a->fresh()->payment_status, 'reconcile asks Safaricom later');

        $this->failedCallback($a, 1032)->assertOk();
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $a->fresh()->payment_status);
    }

    public function test_a_shop_order_already_paid_is_not_cancelled_by_a_late_1032(): void
    {
        DB::statement('CREATE TABLE product_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id VARCHAR, user_id INTEGER, gateway_id INTEGER, payment_id VARCHAR, transaction_id VARCHAR, mpesa_transaction_code VARCHAR, payment_status INTEGER DEFAULT 0, order_status INTEGER DEFAULT 0, deleted_at DATETIME, created_at DATETIME, updated_at DATETIME)');
        $id = DB::table('product_orders')->insertGetId(['user_id' => 31, 'gateway_id' => 7, 'payment_id' => 'ws_SHOP', 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'mpesa_transaction_code' => 'RCPT1']);
        $pending = DB::table('product_orders')->insertGetId(['user_id' => 31, 'gateway_id' => 7, 'payment_id' => 'ws_SHOP2', 'payment_status' => ORDER_PAYMENT_STATUS_PENDING]);

        foreach ([[$id, 'ws_SHOP'], [$pending, 'ws_SHOP2']] as [$orderId, $checkout]) {
            $this->postJson('/api/payment/confirm?type=ProductOrder&id=' . $orderId . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
                'ResultCode' => 1032, 'CheckoutRequestID' => $checkout,
            ]]])->assertOk();
        }

        $this->assertSame([ORDER_PAYMENT_STATUS_PAID, 'RCPT1'], [(int) DB::table('product_orders')->where('id', $id)->value('payment_status'), DB::table('product_orders')->where('id', $id)->value('mpesa_transaction_code')]);
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) DB::table('product_orders')->where('id', $pending)->value('payment_status'));
    }
}
