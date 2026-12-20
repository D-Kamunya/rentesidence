<?php

namespace Tests\Feature\Centresidence;

use App\Centresidence\Models\FacilityTransaction;
use App\Centresidence\Models\FinanceApplication;
use App\Centresidence\Models\FinanceFacility;
use App\Centresidence\Models\FinancePartner;
use App\Centresidence\Models\FinancePartnerModule;
use App\Centresidence\Models\Module;
use App\Centresidence\Models\PartnerRemittanceBatch;
use App\Centresidence\Models\SettlementTransaction;
use App\Centresidence\Services\DownPaymentCollectionService;
use App\Centresidence\Services\FinanceFacilityService;
use App\Centresidence\Services\PartnerPayoutService;
use App\Centresidence\Services\PartnerRemittanceService;
use Illuminate\Support\Facades\DB;

/**
 * Partner money moves exactly once, even when two runs overlap. `collide()` starts the second run in
 * the gap the bug lives in: after the first has read "pending", before it has written anything.
 */
class FinanceExactlyOnceTest extends CentresidenceDatabaseTestCase
{
    /** Run $second once, right after the first query matching $pattern has returned its rows. */
    private function collide(string $pattern, \Closure $second): void
    {
        DB::listen(function ($query) use ($pattern, &$second) {
            if ($second && preg_match($pattern, $query->sql)) {
                [$run, $second] = [$second, null];
                $run();
            }
        });
    }

    private function partner(): FinancePartner
    {
        return FinancePartner::create(['company_name' => 'Acme', 'status' => FinancePartner::STATUS_ACTIVE]);
    }

    private function facility(): FinanceFacility
    {
        $module  = Module::create(['key' => 'water_meter', 'name' => 'Water Meter', 'is_financeable' => true]);
        $partner = $this->partner();
        $product = FinancePartnerModule::create([
            'finance_partner_id' => $partner->id, 'module_id' => $module->id, 'product_name' => 'Loan',
            'interest_rate_type' => 'reducing_balance', 'interest_rate' => 18, 'interest_calculation_method' => 'monthly_rest',
            'min_repayment_months' => 12, 'max_repayment_months' => 36, 'early_repayment_allowed' => true, 'early_repayment_penalty_percentage' => 2.00,
        ]);

        return app(FinanceFacilityService::class)->createFromApplication(FinanceApplication::create([
            'owner_id' => 1, 'property_id' => 1, 'module_id' => $module->id, 'finance_partner_id' => $partner->id, 'finance_partner_module_id' => $product->id,
            'quantity' => 10, 'base_cost' => 35000, 'platform_fee_amount' => 3500, 'requested_amount' => 38500,
            'interest_rate_snapshot' => 18, 'repayment_months' => 12, 'status' => FinanceApplication::STATUS_APPROVED,
        ]));
    }

    private function repayment(int $partnerId, float $amount): void
    {
        SettlementTransaction::create([
            'transaction_type' => 'rent_deduction_principal', 'amount' => $amount, 'settlement_method' => 'mobile_money',
            'beneficiary_type' => SettlementTransaction::BENEFICIARY_PARTNER, 'beneficiary_id' => $partnerId,
            'reconciliation_status' => SettlementTransaction::RECON_PENDING, 'created_at' => now(),
        ]);
    }

    public function test_two_overlapping_remittance_runs_build_one_batch(): void
    {
        $partner = $this->partner();
        $this->repayment($partner->id, 1000);
        $this->repayment($partner->id, 500);
        $svc = app(PartnerRemittanceService::class);
        $this->collide('/^select \* from .settlement_transactions./', fn () => $svc->prepareBatchForPartner($partner->id));

        $this->assertNull($svc->prepareBatchForPartner($partner->id), 'the other run took them');

        $this->assertSame(1, PartnerRemittanceBatch::count());
        $this->assertSame(1500.0, (float) PartnerRemittanceBatch::sum('gross_amount'));
        $this->assertSame(0, SettlementTransaction::pendingForPartner($partner->id)->count());
    }

    public function test_a_repayment_arriving_mid_run_is_left_for_the_next_one(): void
    {
        $partner = $this->partner();
        $this->repayment($partner->id, 1000);
        $this->collide('/^select \* from .settlement_transactions./', fn () => $this->repayment($partner->id, 70));
        $svc = app(PartnerRemittanceService::class);

        $this->assertSame(1000.0, (float) $svc->prepareBatchForPartner($partner->id)->gross_amount);
        $this->assertSame(70.0, (float) $svc->prepareBatchForPartner($partner->id)->gross_amount);
    }

    public function test_a_batch_is_sent_once(): void
    {
        $payouts = new class extends PartnerPayoutService {
            public int $sent = 0;
            public bool $ok = true;
            public function pay(PartnerRemittanceBatch $batch): array { $this->sent++; return ['success' => $this->ok, 'reference' => 'R' . $this->sent, 'message' => 'x']; }
        };
        $svc = new PartnerRemittanceService($payouts);
        $id  = PartnerRemittanceBatch::create(['finance_partner_id' => $this->partner()->id, 'total_amount' => 900, 'status' => PartnerRemittanceBatch::STATUS_PREPARED])->id;
        [$a, $b] = [PartnerRemittanceBatch::find($id), PartnerRemittanceBatch::find($id)];

        $payouts->ok = false;
        $this->assertSame(PartnerRemittanceBatch::STATUS_FAILED, $svc->payBatch($a)->status); // can be retried
        $payouts->ok = true;
        $svc->payBatch($a);
        $svc->payBatch($b);

        $this->assertSame(2, $payouts->sent, 'one refused, one sent, none repeated');
        $this->assertSame([PartnerRemittanceBatch::STATUS_SENT, 'R2'], [$a->fresh()->status, $a->fresh()->reference]);
    }

    public function test_an_early_payoff_confirmed_twice_is_owed_to_the_partner_once(): void
    {
        $facility = $this->facility();
        $svc = app(FinanceFacilityService::class);
        $svc->initiateEarlySettlement($facility, 'manual', 'BANK-1');
        // The second confirmation lands once the first has worked out its quote and is about to book it.
        $seen = 0;
        $other = FinanceFacility::find($facility->id);
        $second = fn () => $svc->confirmEarlySettlement($other);
        DB::listen(function ($q) use (&$seen, &$second) {
            if ($second && preg_match('/^select .* from .finance_facilities./', $q->sql) && ++$seen === 1) {
                // run at the next write, i.e. after refresh() has read "active"
                DB::connection()->beforeExecuting(function ($sql) use (&$second) {
                    if ($second && preg_match('/^(insert into .facility_transactions.|update .finance_facilities. set .status.)/', $sql)) {
                        [$run, $second] = [$second, null];
                        $run();
                    }
                });
            }
        });

        $svc->confirmEarlySettlement(FinanceFacility::find($facility->id));

        $this->assertNull($second, 'the collision really happened');
        $this->assertSame(1, FacilityTransaction::where('finance_facility_id', $facility->id)->where('transaction_type', FacilityTransaction::TYPE_REPAYMENT_PRINCIPAL)->count());
        $this->assertSame(39270.0, (float) SettlementTransaction::pendingForPartner($facility->finance_partner_id)->sum('amount'));
        $this->assertSame(FinanceFacility::STATUS_COMPLETED, $facility->fresh()->status);
    }

    public function test_a_repeated_down_payment_callback_books_it_once(): void
    {
        $id = $this->facility()->id;
        FinanceFacility::whereKey($id)->update(['down_payment_status' => DownPaymentCollectionService::STATUS_PENDING, 'owner_contribution' => 5000]);
        [$a, $b] = [FinanceFacility::find($id), FinanceFacility::find($id)];
        $svc = app(DownPaymentCollectionService::class);

        $svc->markCollected($a, 'REC1');
        $svc->markCollected($b, 'REC1');

        $this->assertSame(1, FacilityTransaction::where('finance_facility_id', $id)->where('transaction_type', FacilityTransaction::TYPE_DOWN_PAYMENT)->count());
    }
}
