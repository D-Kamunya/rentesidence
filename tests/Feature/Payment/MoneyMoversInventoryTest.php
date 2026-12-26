<?php

namespace Tests\Feature\Payment;

use PHPUnit\Framework\TestCase;

/**
 * The list of every place in the app that moves money, and the test that proves it moves once.
 *
 * If this fails you added (or moved) a money mover. Make it claim its row first (ClaimsStatus, or a
 * conditional UPDATE that must hit exactly one row), write a test that runs it twice from stale copies,
 * and only then add it here.
 */
class MoneyMoversInventoryTest extends TestCase
{
    private const PATTERN = '/(increment|decrement)\(\s*[\'"]balance[\'"]|WalletTransaction::(create|insert)|AffiliateCommissionPayment::(create|updateOrCreate|firstOrCreate)'
        . '|SettlementTransaction::(create|insert)|Mpesa(B2C|B2B)Service::class\)\s*->send\(/';

    /** file => [how many movers it holds, the tests that cover it] */
    private const KNOWN = [
        'Centresidence/Listeners/CreditOwnerWalletOnTokenPurchase.php' => [2, ['Centresidence/TokenEngineTest', 'Centresidence/TenantTokenPurchaseTest']],
        'Centresidence/Services/FinanceFacilityService.php'            => [1, ['Centresidence/FinanceExactlyOnceTest']],
        'Centresidence/Services/PartnerPayoutService.php'              => [2, ['Centresidence/FinanceExactlyOnceTest', 'Centresidence/PartnerRemittanceConfirmationTest']],
        'Centresidence/Services/RentSettlementService.php'             => [4, ['Centresidence/RentSettlementTest']],
        'Http/Controllers/Admin/ReferralPayoutController.php'          => [1, ['Payment/PayoutExactlyOnceTest']],
        'Http/Controllers/Affiliates/AffiliateWithdrawalController.php' => [1, ['Payment/PayoutExactlyOnceTest']],
        'Http/Controllers/Owner/OwnerWalletController.php'             => [5, ['Payment/PayoutExactlyOnceTest', 'Marketplace/WalletWithdrawRaceTest']],
        'Services/AffiliateCommissionService.php'                      => [1, ['Affiliate/PeriodSummaryTest', 'Affiliate/WithdrawalBalanceTest']],
        'Services/CommissionService.php'                               => [7, ['Payment/PayoutExactlyOnceTest', 'Marketplace/EscrowLifecycleTest', 'Payment/RentBundleTest']],
        // The B2C result/timeout reconcilers (owner + affiliate withdrawals), moved out of MpesaController 2026-12-26.
        'Services/Payment/B2CPayoutReconciler.php'                     => [2, ['Payment/PayoutExactlyOnceTest', 'Affiliate/WithdrawalBalanceTest']],
    ];

    public function test_every_money_mover_is_known_and_has_a_test(): void
    {
        $app   = dirname(__DIR__, 3) . '/app/';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ($n = preg_match_all(self::PATTERN, file_get_contents($file->getPathname())))) {
                $found[substr($file->getPathname(), strlen($app))] = $n;
            }
        }
        $known = array_map(fn ($k) => $k[0], self::KNOWN);
        ksort($found);
        ksort($known);
        $this->assertSame($known, $found, 'A money mover was added, moved or removed. Read the note at the top of this test.');

        foreach (self::KNOWN as $file => [, $tests]) {
            $this->assertNotEmpty($tests, $file);
            foreach ($tests as $test) {
                $this->assertFileExists(dirname(__DIR__) . "/{$test}.php", "{$file} names a test that does not exist");
            }
        }
    }
}
