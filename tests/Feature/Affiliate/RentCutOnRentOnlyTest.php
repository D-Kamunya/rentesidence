<?php

namespace Tests\Feature\Affiliate;

use App\Models\Order;
use App\Services\AffiliateCommissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The affiliate's rent cut is a share of OUR rent commission (15% of our 1%), and our 1% is levied on
 * the RENT part of a payment only (CommissionService::processRentCommission). So the affiliate's cut
 * must be worked out on the rent part too: on a deposit-only payment the platform earns nothing and
 * the affiliate must earn nothing (money sweep round 4, found by the books check's affiliate rule,
 * 2026-12-26). Before: 0.15% of the WHOLE payment, deposits and late fees included.
 */
class RentCutOnRentOnlyTest extends AffiliateDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('invoice_no')->nullable(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('order_id')->nullable(); $t->integer('status')->default(1); $t->decimal('amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_types', function ($t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::create('invoice_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('invoice_type_id'); $t->decimal('amount', 14, 2); $t->timestamps(); });
        Schema::create('orders', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->decimal('transaction_amount', 14, 2); $t->integer('payment_status')->default(1); $t->softDeletes(); $t->timestamps(); });

        DB::table('affiliates')->insert(['id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('owners')->insert(['id' => 1, 'user_id' => 2, 'affiliate_id' => 1]);
        DB::table('invoice_types')->insert([['id' => 1, 'name' => 'Rent'], ['id' => 2, 'name' => 'Deposit'], ['id' => 3, 'name' => 'Late fee']]);
    }

    /** @param array<int, float> $items invoice_type_id => amount */
    private function pay(array $items, float $paid): ?float
    {
        $invoiceId = DB::table('invoices')->insertGetId(['owner_user_id' => 2, 'amount' => array_sum($items), 'created_at' => now(), 'updated_at' => now()]);
        foreach ($items as $type => $amount) {
            DB::table('invoice_items')->insert(['invoice_id' => $invoiceId, 'invoice_type_id' => $type, 'amount' => $amount]);
        }
        $orderId = DB::table('orders')->insertGetId(['invoice_id' => $invoiceId, 'transaction_amount' => $paid, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('invoices')->where('id', $invoiceId)->update(['order_id' => $orderId]);

        app(AffiliateCommissionService::class)->handleRentCommission(Order::find($orderId));

        $row = DB::table('affiliate_commissions')->where('order_id', $orderId)->first();

        return $row ? round((float) $row->commission_amount, 2) : null;
    }

    public function test_a_deposit_only_payment_earns_the_affiliate_nothing(): void
    {
        $this->assertNull($this->pay([2 => 10000], 10000));
    }

    public function test_rent_plus_deposit_pays_the_affiliate_on_the_rent_only(): void
    {
        $this->assertSame(7.5, $this->pay([1 => 5000, 2 => 5000], 10000));   // 0.15% of 5,000
    }

    public function test_a_late_fee_is_not_commissioned_either(): void
    {
        $this->assertSame(7.5, $this->pay([1 => 5000, 3 => 500], 5500));
    }

    public function test_rent_only_is_unchanged(): void
    {
        $this->assertSame(15.0, $this->pay([1 => 10000], 10000));
    }

    public function test_a_payment_smaller_than_the_rent_is_cut_on_what_was_paid(): void
    {
        $this->assertSame(4.5, $this->pay([1 => 5000], 3000));               // same min() as our own 1%
    }
}
