<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Api\PaymentController::verify (route: payment-verify, no auth) used to let the caller post a
 * payment_id that got saved onto the order and verified as-is when the order's gateway was
 * MercadoPago — so anyone could submit any order id plus any payment id (their own unrelated
 * paid transaction, or one they guessed) and have OUR order/invoice marked paid against it.
 * Fixed 2026-12-18 (Board: "Dead mobile-API code") to always verify against the payment id the
 * order's own checkout already stored server-side, for every gateway including MercadoPago.
 */
class PaymentVerifyTrustTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::unguard();

        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('slug')->nullable(); $t->unsignedTinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('orders', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('gateway_currency')->nullable(); $t->string('payment_id')->nullable(); $t->unsignedTinyInteger('payment_status')->default(0); $t->decimal('amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('order_id')->nullable(); $t->unsignedTinyInteger('status')->default(0); $t->softDeletes(); $t->timestamps(); });
    }

    public function test_a_posted_payment_id_is_ignored_in_favour_of_the_orders_own_stored_one(): void
    {
        DB::table('gateways')->insert(['id' => 1, 'slug' => MERCADOPAGO, 'status' => ACTIVE]);
        DB::table('invoices')->insert(['id' => 501, 'status' => INVOICE_STATUS_PENDING]);
        DB::table('orders')->insert(['id' => 900, 'invoice_id' => 501, 'gateway_id' => 1, 'gateway_currency' => 'USD', 'payment_id' => 'server-stored-id', 'payment_status' => INVOICE_STATUS_PENDING]);

        // Simulates the real exploit: the gateway happily confirms WHATEVER payment id it's
        // asked about as genuinely paid (e.g. the attacker's own unrelated, legitimately-paid
        // transaction from elsewhere) — no `->with(...)` constraint, so this never itself decides
        // what counts as a match; only the assertions below do. Overloads only the MercadoPago
        // provider (not the generic Payment wrapper every other gateway shares) — nothing else in
        // the suite ever constructs this class, so there's no risk of leaking a stand-in into an
        // unrelated test.
        $mock = Mockery::mock('overload:' . \App\Services\Payment\MercadoPagoService::class);
        $mock->shouldReceive('paymentConfirmation')
            ->once()
            ->andReturn(['success' => true, 'data' => ['payment_status' => 'success']]);

        $response = $this->postJson('/api/payment-verify', [
            'id' => 900,
            'payment_id' => 'attacker-controlled-id',
            'PayerID' => 'any-payer',
        ]);

        $response->assertStatus(302); // redirect()->route('payment.verify.redirect', 'success')
        $this->assertSame('server-stored-id', DB::table('orders')->find(900)->payment_id); // untouched by the post
        $this->assertSame(INVOICE_STATUS_PAID, DB::table('orders')->find(900)->payment_status);
        $this->assertSame(INVOICE_STATUS_PAID, DB::table('invoices')->find(501)->status);
    }
}
