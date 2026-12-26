<?php

namespace Tests\Feature\Affiliate;

use App\Models\AffiliateCommission;
use App\Models\SubscriptionOrder;
use App\Services\AffiliateCommissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money sweep round 3 (2026-12-27): the affiliate's plan commission is on the PLAN's price. A plan payment can
 * also carry the owner's module-infra bill (SubscriptionOrder.infra_amount, cost recovery for equipment); the
 * commission was computed on transaction_amount, which includes it, so the affiliate earned 40% of a cost.
 */
class SubscriptionCommissionBaseTest extends AffiliateDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('owners', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id'), $t->unsignedBigInteger('affiliate_id')->nullable(), $t->softDeletes(), $t->timestamps()]);
        DB::table('affiliates')->insert(['id' => 1, 'user_id' => 1, 'referral_code' => 'BASE1', 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->insert(['id' => 4, 'user_id' => 10, 'affiliate_id' => 1]);
        config(['settings.FIRST_TIME_COMMISSION_RATE' => 40, 'settings.RECURRING_COMMISSION_RATE' => 10, 'settings.RECURRING_COMMISSION_MONTHS' => 24]);
    }

    private function paidOrder(float $transactionAmount, ?float $infra): SubscriptionOrder
    {
        return (new SubscriptionOrder)->forceFill([
            'id' => 501, 'user_id' => 10, 'package_id' => 5, 'payment_status' => ORDER_PAYMENT_STATUS_PAID,
            'transaction_amount' => $transactionAmount, 'infra_amount' => $infra, 'created_at' => now(),
        ]);
    }

    public function test_commission_leaves_out_the_bundled_infra_bill(): void
    {
        app(AffiliateCommissionService::class)->handleSubscriptionPayment($this->paidOrder(3500, 1000));

        $row = AffiliateCommission::sole();
        $this->assertEquals(2500, (float) $row->subscription_amount);
        $this->assertEquals(1000, (float) $row->commission_amount, '40% of the 2,500 plan, not of 3,500');
    }

    public function test_a_plan_payment_without_infra_is_unchanged(): void
    {
        app(AffiliateCommissionService::class)->handleSubscriptionPayment($this->paidOrder(2500, null));

        $this->assertEquals(1000, (float) AffiliateCommission::sole()->commission_amount);
    }
}
