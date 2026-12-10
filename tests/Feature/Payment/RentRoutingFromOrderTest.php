<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Money-routing sweep (2026-12-10): where a rent payment's money went is fixed by the gateway its
 * order was placed on (the platform's rent gateway vs the owner's own till) — never by a request
 * flag, never by the owner's plan at callback time.
 *
 * Old bugs these pin down:
 *  - verify() trusted `is_rent_transaction` from the browser URL, so a forged =1 on a payment into
 *    an owner's OWN till credited that owner's Centresidence wallet with money we never received;
 *  - the STK callback re-read the owner's CURRENT plan, so a plan switch mid-STK credited the wallet
 *    for till money, or left platform money uncredited.
 */
class RentRoutingFromOrderTest extends RentPaymentTestCase
{
    public function test_routing_is_read_from_the_orders_gateway(): void
    {
        $this->assertTrue($this->pendingOrder(3, 'a')->isPlatformRoutedRent());
        $this->assertFalse($this->pendingOrder(7, 'b')->isPlatformRoutedRent());
    }

    public function test_the_callback_never_credits_the_wallet_for_money_paid_into_the_owners_own_till(): void
    {
        $this->ownerPlanIs('transaction'); // the owner switched to transaction mode while the STK was in flight
        $order = $this->pendingOrder(7);

        $this->stkCallback($order);

        $this->assertSame(INVOICE_STATUS_PAID, (int) $order->fresh()->payment_status); // the rent is still recorded as paid
        $this->assertSame(0, $this->walletCredits());                                  // …but nobody is paid twice
    }

    public function test_the_callback_credits_the_owner_for_platform_money_even_after_a_plan_switch(): void
    {
        $this->ownerPlanIs('subscription'); // switched away from transaction mode mid-STK
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);

        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001); // 10,000 − 1%
    }

    public function test_a_forged_platform_flag_on_the_verify_page_credits_nothing_for_till_money(): void
    {
        $this->safaricomSaysPaid();         // the tenant genuinely paid — into the owner's own till
        $order = $this->pendingOrder(7);

        // A logged-in tenant session (an owner controls their tenants' logins); guests never reach
        // this path's settlement (it needs the session's owner to build the gateway).
        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1&is_rent_transaction=1');

        $this->assertSame(INVOICE_STATUS_PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_forged_owner_flag_on_the_verify_page_cannot_withhold_the_owners_platform_money(): void
    {
        $this->safaricomSaysPaid();
        $order = $this->pendingOrder(3);

        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1&is_rent_transaction=0');

        $this->assertSame(1, $this->walletCredits());
    }

    // ── Exactly-once settlement (RentOrderSettler, 2026-12-10) ─────────────────────────────────

    public function test_two_paths_racing_on_the_same_paid_order_credit_the_owner_once(): void
    {
        $order = $this->pendingOrder(3);
        // Both paths loaded the order while it was still pending (the old check-then-save race).
        $callbackCopy = Order::find($order->id);
        $browserCopy  = Order::find($order->id);
        $settler = app(\App\Services\Payment\RentOrderSettler::class);

        $this->assertTrue($settler->settle($callbackCopy, 'ws_CO_TEST_1', 'TST123ABC'));
        $this->assertFalse($settler->settle($browserCopy));            // lost the claim: changes nothing

        $this->assertSame(1, $this->walletCredits());
        $this->assertEqualsWithDelta(9900.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001);
        $this->assertSame('TST123ABC', $order->fresh()->mpesa_transaction_code); // the loser didn't overwrite the winner
        $this->assertSame(INVOICE_STATUS_PAID, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('status'));
    }

    public function test_a_repeated_callback_settles_and_notifies_once(): void
    {
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);
        $this->stkCallback($order);   // Safaricom retry

        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->count());
        Event::assertDispatchedTimes(\App\Events\MpesaTransactionProcessed::class, 1);
    }

    public function test_an_order_credited_before_the_settler_existed_is_never_credited_again(): void
    {
        $order = $this->pendingOrder(3);
        DB::table('wallet_transactions')->insert(['invoice_order_id' => $order->id, 'type' => 'credit', 'net_amount' => 9900]);

        app(\App\Services\Payment\RentOrderSettler::class)->settle($order);

        $this->assertSame(1, $this->walletCredits());
    }

    public function test_the_callback_winning_first_leaves_the_verify_page_nothing_to_do(): void
    {
        $this->safaricomSaysPaid();
        $order = $this->pendingOrder(3);

        $this->stkCallback($order);
        $this->actingAs(\App\Models\User::find(31))
            ->get('/payment/verify?id=' . $order->id . '&gateway=mpesa&payment_token=tok-ws_CO_TEST_1');

        $this->assertSame(1, $this->walletCredits());
        $this->assertSame(1, DB::table('notifications')->count());
    }
}
