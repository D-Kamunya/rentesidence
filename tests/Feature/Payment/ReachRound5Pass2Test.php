<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Money sweep round 5, pass 2 (2026-12-27): from the rule, by state. Pass 2 walked tenancy STATES (active,
 * closed, reconnected after a close) against the tenant's money doors and found two cells pass 1 missed.
 */
class ReachRound5Pass2Test extends RentPaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Schema::table('orders', function ($t) {
            foreach (['system_currency', 'conversion_rate', 'bank_id', 'bank_name', 'bank_account_number', 'deposit_by', 'deposit_slip_id', 'confirmed_by_user_id', 'bundle_id', 'payer_phone'] as $c) { $t->string($c)->nullable(); }
        });
        \Illuminate\Support\Facades\Schema::create('payment_bundles', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('status')->default(0); $t->string('payment_id')->nullable(); $t->timestamps(); });
        $this->mock(\App\Services\TenantApplicationService::class)->shouldReceive('moveInPaymentBlocker')->andReturn(null);
    }

    private function unpaidInvoice(int $tenantId): int
    {
        $id = DB::table('invoices')->insertGetId(['owner_user_id' => self::OWNER, 'tenant_id' => $tenantId, 'status' => INVOICE_STATUS_PENDING,
            'amount' => 10000, 'month' => 'December', 'invoice_no' => 'INV-' . $tenantId, 'name' => 'December']);
        DB::table('invoice_items')->insert(['invoice_id' => $id, 'invoice_type_id' => 1, 'amount' => 10000]);

        return $id;
    }

    private function mpesaAccepts(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']),
            '*/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_CO_NEW', 'MerchantRequestID' => 'm1']),
            '*' => Http::response([], 500)]);
    }

    /** Relink: the owner re-adds their own returning tenant → a NEW tenancy row; the old closed one stays. */
    public function test_a_reconnected_tenant_resolves_to_their_new_tenancy(): void
    {
        DB::table('tenants')->where('id', 1)->update(['status' => TENANT_STATUS_CLOSE]);
        DB::table('tenants')->insert(['id' => 2, 'user_id' => 31, 'owner_user_id' => self::OWNER, 'status' => TENANT_STATUS_ACTIVE]);

        $user = User::find(31);
        $this->assertSame(2, (int) $user->tenant->id, 'old code: the closed tenancy (1)');
        $this->assertFalse($user->isOwnerlessTenant(), 'old code: a reconnected tenant looked moved out');

        // A removed (soft-deleted) newer row is never picked.
        DB::table('tenants')->insert(['id' => 3, 'user_id' => 31, 'owner_user_id' => self::OWNER, 'status' => TENANT_STATUS_ACTIVE, 'deleted_at' => now()]);
        $this->assertSame(2, (int) User::find(31)->tenant->id);

        // And the money door follows: the NEW tenancy's invoice can be paid from the portal.
        $this->mpesaAccepts();
        $invoice = $this->unpaidInvoice(2);
        $this->actingAs(User::find(31))->postJson(route('payment.checkout'), ['invoice_id' => $invoice, 'gateway' => 'mpesa', 'currency' => 'KES', 'cart_total' => 10000]);
        $this->assertSame(1, DB::table('orders')->where('invoice_id', $invoice)->count(), 'old code: refused (or 404) the returning tenant\'s new rent');
    }

    /** The pay page, the pay link and the bundle refuse a closed tenancy; the logged-in checkout POST didn't. */
    public function test_the_logged_in_checkout_refuses_a_closed_tenancy(): void
    {
        $this->mpesaAccepts();
        $invoice = $this->unpaidInvoice(1);
        DB::table('tenants')->where('id', 1)->update(['status' => TENANT_STATUS_CLOSE]);

        $res = $this->actingAs(User::find(31))->postJson(route('payment.checkout'), ['invoice_id' => $invoice, 'gateway' => 'mpesa', 'currency' => 'KES', 'cart_total' => 10000]);

        $this->assertStringContainsString('your tenancy has ended', (string) $res->json('error'));
        $this->assertSame(0, DB::table('orders')->count(), 'old code: opened a payment into the closed tenancy');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'processrequest'));

        // Positive control: the same tenant, tenancy active, pays the same invoice.
        DB::table('tenants')->where('id', 1)->update(['status' => TENANT_STATUS_ACTIVE]);
        $this->actingAs(User::find(31))->postJson(route('payment.checkout'), ['invoice_id' => $invoice, 'gateway' => 'mpesa', 'currency' => 'KES', 'cart_total' => 10000]);
        $this->assertSame(1, DB::table('orders')->count());
    }
}
