<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\Admin\MarketplaceRefundController;
use App\Http\Controllers\Affiliates\AffiliateWithdrawalController;
use App\Http\Controllers\Api\MpesaController;
use App\Http\Controllers\Owner\OwnerWalletController;
use App\Jobs\SendWalletNotificationJob;
use App\Models\AffiliateWithdrawal;
use App\Models\LandlordReferral;
use App\Models\OwnerWallet;
use App\Models\ProductOrder;
use App\Models\ReferralPayout;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\AdminWalletAccountsService;
use App\Services\CommissionService;
use App\Services\LandlordReferralService;
use App\Services\Payment\MpesaB2CService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every payout action happens exactly once, and the wallet totals always add up.
 *
 * A double click or two admins means two requests that BOTH read "pending" before either writes. Each
 * test loads two copies of the row first and then acts with both: on the old read-then-write code four
 * quick "Reject" clicks refunded a withdrawal four times.
 */
class PayoutExactlyOnceTest extends TestCase
{
    private object $b2c;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.once_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'once_sqlite']);
        DB::purge('once_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        Queue::fake();

        Schema::create('users', function ($t) { $t->id(); foreach (['first_name', 'last_name', 'email', 'contact_number'] as $c) { $t->string($c)->nullable(); } $t->integer('role')->default(1); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_wallets', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->decimal('balance', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('withdrawal_requests', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->decimal('amount', 14, 2); $t->string('phone')->nullable(); $t->string('status')->default('pending'); $t->timestamp('processed_at')->nullable(); $t->string('mpesa_reference')->nullable(); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->unsignedBigInteger('product_order_id')->nullable(); $t->unsignedBigInteger('invoice_order_id')->nullable(); $t->string('transaction_source')->default('marketplace'); foreach (['gross_amount', 'commission_rate', 'commission_amount', 'net_amount'] as $c) { $t->decimal($c, 14, 2)->nullable(); } $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2); $t->string('phone')->nullable(); $t->integer('status')->default(0); $t->string('settlement_method')->nullable(); $t->string('mpesa_reference')->nullable(); $t->string('transaction_id')->nullable(); $t->timestamp('processed_at')->nullable(); $t->text('notes')->nullable(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_orders', function ($t) { $t->id(); $t->string('order_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->decimal('transaction_amount', 14, 2)->default(0); foreach (['refund_status', 'refund_reference', 'settlement_status', 'payment_status', 'order_status'] as $c) { $t->string($c)->nullable(); } $t->decimal('refund_amount', 14, 2)->nullable(); $t->timestamp('refunded_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('referral_payouts', function ($t) { $t->id(); $t->unsignedBigInteger('referrer_user_id'); $t->decimal('amount', 12, 2); foreach (['currency', 'phone', 'settlement_method', 'mpesa_reference', 'transaction_id'] as $c) { $t->string($c)->nullable(); } $t->string('status')->default('pending'); $t->timestamp('processed_at')->nullable(); $t->text('notes')->nullable(); $t->timestamps(); });
        Schema::create('landlord_referrals', function ($t) { $t->id(); $t->unsignedBigInteger('referrer_user_id'); $t->string('status')->default('confirmed'); $t->unsignedBigInteger('payout_id')->nullable(); $t->decimal('reward_amount', 12, 2)->default(0); $t->timestamp('paid_at')->nullable(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code'); $t->string('symbol'); $t->string('currency_placement')->default('before'); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSh', 'current_currency' => 'on']);
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });

        $this->b2c = new class extends MpesaB2CService {
            public int $sent = 0;
            public ?string $mode = null;
            public ?\Closure $during = null;
            public function __construct() {}
            public function send(string $phone, float $amount, string $remarks = '', string $occasion = ''): array
            {
                $this->sent++;
                if ($this->during) { $again = $this->during; $this->during = null; $again(); }
                if ($this->mode === 'throw') { throw new \RuntimeException('network'); }

                return ['success' => $this->mode !== 'refuse', 'message' => 'x', 'reference' => 'CONV' . $this->sent];
            }
        };
        $this->app->instance(MpesaB2CService::class, $this->b2c);
    }

    // ── helpers ──

    /** An owner who earned 990 (1,000 less 10 commission). */
    private function wallet(): OwnerWallet
    {
        $user = User::create(['first_name' => 'Conor', 'last_name' => 'Owner', 'email' => 'c@x.test', 'contact_number' => '0712000111']);
        $wallet = OwnerWallet::create(['user_id' => $user->id, 'balance' => 990]);
        WalletTransaction::create(['owner_wallet_id' => $wallet->id, 'transaction_source' => 'rent', 'gross_amount' => 1000, 'commission_amount' => 10, 'net_amount' => 990, 'type' => 'credit', 'description' => 'payment']);
        $this->actingAs($user);

        return $wallet;
    }

    private function request(array $data = []): Request
    {
        $request = Request::create('/', 'POST', $data);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);

        return $request;
    }

    /** The owner asks for money through the real endpoint. Returns two copies, both read while pending. */
    private function ask(float|string $amount): array
    {
        $res = (new OwnerWalletController)->withdraw($this->request(['amount' => $amount, 'phone' => '712000111']))->getData();
        $this->assertTrue($res->success, json_encode($res));
        $id = WithdrawalRequest::max('id');

        return [WithdrawalRequest::find($id), WithdrawalRequest::find($id)];
    }

    private function settle(string $method, ...$args): void
    {
        $m = new \ReflectionMethod(MpesaController::class, $method);
        $m->setAccessible(true);
        $m->invoke(app(MpesaController::class), ...$args);
    }

    private function assertWallet(OwnerWallet $wallet, float $earned, float $paid, float $inProgress): void
    {
        $wallet = $wallet->fresh();
        $this->assertSame([$earned, $paid, $inProgress], [$wallet->earnedTotal(), $wallet->withdrawnTotal(), $wallet->inProgressTotal()]);
        $this->assertEqualsWithDelta($earned - $paid - $inProgress, (float) $wallet->balance, 0.001, 'balance = earned − paid − in progress');
    }

    // ── owner withdrawals ──

    public function test_a_double_reject_refunds_once(): void
    {
        $wallet = $this->wallet();
        [$a, $b] = $this->ask(300);

        $this->assertTrue((new OwnerWalletController)->rejectWithdrawal($a)->getData()->success);
        $this->assertFalse((new OwnerWalletController)->rejectWithdrawal($b)->getData()->success);

        $this->assertSame(990.0, (float) $wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::where('description', 'like', 'Refund%')->count());
    }

    public function test_a_payout_cannot_be_both_paid_and_rejected(): void
    {
        $wallet = $this->wallet();
        [$a, $b] = $this->ask(300);
        $this->assertTrue((new OwnerWalletController)->markPaidWithdrawal($this->request(), $a)->getData()->success);
        $this->assertFalse((new OwnerWalletController)->rejectWithdrawal($b)->getData()->success);
        $this->assertSame('approved', $a->fresh()->status);
        $this->assertSame(690.0, (float) $wallet->fresh()->balance);

        [$a, $b] = $this->ask(100);
        $this->assertTrue((new OwnerWalletController)->rejectWithdrawal($a)->getData()->success);
        $this->assertFalse((new OwnerWalletController)->markPaidWithdrawal($this->request(), $b)->getData()->success);
        $this->assertSame('rejected', $a->fresh()->status);
        $this->assertWallet($wallet, 990.0, 300.0, 0.0);
    }

    public function test_a_second_approval_while_mpesa_is_sending_does_not_send_again(): void
    {
        $this->wallet();
        [$a, $b] = $this->ask(300);
        $this->b2c->during = fn () => (new OwnerWalletController)->approveWithdrawal($b);

        $this->assertTrue((new OwnerWalletController)->approveWithdrawal($a)->getData()->success);

        $this->assertSame(1, $this->b2c->sent);
        $this->assertSame(['processing', 'CONV1'], [$a->fresh()->status, $a->fresh()->mpesa_reference]);
    }

    /** @dataProvider failures */
    public function test_a_payout_mpesa_never_took_can_be_retried(string $mode): void
    {
        $wallet = $this->wallet();
        [$a] = $this->ask(300);
        $this->b2c->mode = $mode;

        $this->assertFalse((new OwnerWalletController)->approveWithdrawal($a)->getData()->success);
        $this->assertSame('pending', $a->fresh()->status);
        $this->assertWallet($wallet, 990.0, 0.0, 300.0);
    }

    public function failures(): array
    {
        return ['refused' => ['refuse'], 'unreachable' => ['throw']];
    }

    public function test_a_failure_and_a_timeout_callback_refund_once(): void
    {
        $wallet = $this->wallet();
        [$a] = $this->ask(300);
        $a->update(['status' => 'processing']);
        $b = WithdrawalRequest::find($a->id);

        $this->settle('reconcileOwnerB2C', $a, false, 'failed', 1);
        $this->settle('reconcileOwnerB2C', $b, false, 'timeout', 'timeout');

        $this->assertSame('failed', $a->fresh()->status);
        $this->assertSame(1, WalletTransaction::where('description', 'like', 'Refund%')->count());
        $this->assertWallet($wallet, 990.0, 0.0, 0.0);
    }

    // ── totals ──

    public function test_totals_add_up_through_every_outcome(): void
    {
        $wallet = $this->wallet();
        [$paid] = $this->ask(200);
        $this->assertWallet($wallet, 990.0, 0.0, 200.0);           // requested is not yet withdrawn
        (new OwnerWalletController)->markPaidWithdrawal($this->request(), $paid);
        [$rejected] = $this->ask(150);
        (new OwnerWalletController)->rejectWithdrawal($rejected);  // money returning is not income
        $this->assertWallet($wallet, 990.0, 200.0, 0.0);

        // A marketplace sale later refunded to the buyer nets to nothing earned.
        foreach ([['credit', 1], ['refund', -1]] as [$type, $sign]) {
            WalletTransaction::create(['owner_wallet_id' => $wallet->id, 'gross_amount' => 100 * $sign, 'commission_amount' => 5 * $sign, 'net_amount' => 95 * $sign, 'type' => $type]);
        }
        $this->ask(90);
        $this->assertWallet($wallet, 990.0, 200.0, 90.0);

        $row = app(AdminWalletAccountsService::class)->owners('')->first();
        $this->assertSame([990.0, 200.0], [(float) $row->earned, (float) $row->withdrawn]);
        $values = implode(' ', array_column(app(AdminWalletAccountsService::class)->ownerDrawer($wallet->fresh())['stats'], 'value'));
        $this->assertStringContainsString('990.00', $values);
        $this->assertStringContainsString('200.00', $values);
    }

    public function test_the_owner_page_lists_each_movement_under_its_own_tab(): void
    {
        $wallet = $this->wallet();
        \Illuminate\Support\Facades\View::getFinder()->prependLocation(dirname(__DIR__) . '/Affiliate/dashboard-views');
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->softDeletes(); $t->timestamps(); });
        $this->mock(\App\Services\DepositService::class)->shouldReceive('totalHeldForOwner')->andReturn(0.0);
        WalletTransaction::create(['owner_wallet_id' => $wallet->id, 'transaction_source' => 'token', 'gross_amount' => 60, 'net_amount' => 55, 'type' => 'credit', 'description' => 'Token sale']);
        WalletTransaction::create(['owner_wallet_id' => $wallet->id, 'transaction_source' => 'marketplace', 'gross_amount' => 100, 'net_amount' => 97, 'type' => 'credit', 'description' => 'Shop sale']);
        [$a] = $this->ask(300);
        (new OwnerWalletController)->rejectWithdrawal($a);

        $html = (new OwnerWalletController)->index()->render();
        $dom  = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">' . $html);
        $rows = fn (string $tab) => array_map(
            fn ($td) => trim($td->textContent),
            iterator_to_array((new \DOMXPath($dom))->query("//div[@id='tab-{$tab}']//td[contains(@class,'wl-td-desc')]"))
        );
        $this->assertSame(['Shop sale'], $rows('marketplace'));
        $this->assertSame(['payment'], $rows('rent'));
        $this->assertSame(['Token sale'], $rows('token'));
        $this->assertSame(["Refund — rejected withdrawal #{$a->id}", "Withdrawal #{$a->id} — rejected (refunded)"], $rows('withdrawals'));
    }

    public function test_a_request_is_whole_cents(): void
    {
        $wallet = $this->wallet();
        $this->ask('100.456');

        $this->assertSame(889.54, round((float) DB::table('owner_wallets')->where('id', $wallet->id)->value('balance'), 4));
        $this->assertWallet($wallet, 990.0, 0.0, 100.46);
    }

    public function test_a_broken_queue_never_reports_a_money_action_as_failed(): void
    {
        $wallet = $this->wallet();
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new class ($this->app) extends \Illuminate\Bus\Dispatcher {
            public function dispatch($command) { throw new \RuntimeException('queue down'); }
        });
        SendWalletNotificationJob::notify(auth()->user(), (object) [], (object) []); // swallowed and logged

        [$a] = $this->ask(300); // asserts success
        $this->assertTrue((new OwnerWalletController)->rejectWithdrawal($a)->getData()->success);
        $this->assertWallet($wallet, 990.0, 0.0, 0.0);
    }

    // ── affiliate withdrawals ──

    private function affiliateAsk(int $status = AFFILIATE_WITHDRAWAL_PENDING): array
    {
        $id = AffiliateWithdrawal::create(['affiliate_id' => 1, 'amount' => 100, 'phone' => '+254733000222', 'status' => $status])->id;

        return [AffiliateWithdrawal::find($id), AffiliateWithdrawal::find($id)];
    }

    public function test_an_affiliate_payout_is_decided_once(): void
    {
        $c = new AffiliateWithdrawalController;
        [$a, $b] = $this->affiliateAsk();
        $this->assertTrue($c->approve($this->request(['method' => 'manual', 'notes' => 'REF']), $a)->getData()->success);
        $this->assertFalse($c->reject($this->request(['notes' => 'no']), $b)->getData()->success);
        $this->assertSame(AFFILIATE_WITHDRAWAL_APPROVED, (int) $a->fresh()->status);

        [$a, $b] = $this->affiliateAsk();
        $this->assertTrue($c->reject($this->request(['notes' => 'no']), $a)->getData()->success);
        $this->assertFalse($c->approve($this->request(['method' => 'manual', 'notes' => 'REF']), $b)->getData()->success);
        $this->assertSame(AFFILIATE_WITHDRAWAL_REJECTED, (int) $a->fresh()->status);

        [$a, $b] = $this->affiliateAsk();
        $this->b2c->during = fn () => $c->approve($this->request(['method' => 'b2c']), $b);
        $this->assertTrue($c->approve($this->request(['method' => 'b2c']), $a)->getData()->success);
        $this->assertSame(1, $this->b2c->sent);
    }

    public function test_a_late_timeout_cannot_undo_a_paid_affiliate_payout(): void
    {
        [$a, $b] = $this->affiliateAsk(AFFILIATE_WITHDRAWAL_PROCESSING);
        $this->settle('reconcileAffiliateB2C', $a, true, 'TX1', null, 0);
        $this->settle('reconcileAffiliateB2C', $b, false, null, 'timeout', 'timeout');
        $this->assertSame(AFFILIATE_WITHDRAWAL_APPROVED, (int) $a->fresh()->status);
    }

    /** A repeated callback must not tell anyone twice that they were paid, or that a payout failed. */
    public function test_repeated_callbacks_notify_once(): void
    {
        $user = $this->wallet()->user;
        \App\Models\Affiliate::create(['id' => 1, 'user_id' => $user->id]);

        foreach ([[true, 'TX', null, 0], [false, null, 'failed', 1]] as $result) {
            Queue::fake();
            [$a, $b] = $this->affiliateAsk(AFFILIATE_WITHDRAWAL_PROCESSING);
            $a->load('affiliate.user');
            $this->settle('reconcileAffiliateB2C', $a, ...$result);
            $this->settle('reconcileAffiliateB2C', $b, ...$result);
            Queue::assertPushed(SendWalletNotificationJob::class, 1);
        }

        [$a] = $this->ask(100);
        $a->update(['status' => 'processing']);
        $b = WithdrawalRequest::find($a->id);
        Queue::fake();
        $this->settle('reconcileOwnerB2C', $a, true, null, 0);
        $this->settle('reconcileOwnerB2C', $b, true, null, 0);
        Queue::assertPushed(SendWalletNotificationJob::class, 1);
    }

    // ── the two other payouts on the same M-Pesa rail ──

    public function test_a_marketplace_refund_is_sent_once(): void
    {
        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $id = ProductOrder::create(['order_id' => 'O1', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'refund_status' => REFUND_STATUS_REQUESTED, 'settlement_status' => SETTLEMENT_STATUS_HELD])->id;
        [$a, $b] = [ProductOrder::find($id), ProductOrder::find($id)];
        $svc = app(CommissionService::class);
        $this->b2c->during = fn () => $this->assertFalse($svc->approveAndSendRefund($b)['ok']);

        $this->assertTrue($svc->approveAndSendRefund($a)['ok']);

        $this->assertSame(1, $this->b2c->sent);
        (new MarketplaceRefundController)->decline($id, $svc); // too late: it is already on its way
        $this->assertSame(REFUND_STATUS_PROCESSING, ProductOrder::find($id)->refund_status);

        [$a, $b] = [ProductOrder::find($id), ProductOrder::find($id)];
        [$a, $b, $c] = [ProductOrder::find($id), ProductOrder::find($id), ProductOrder::find($id)];
        Queue::fake();
        $svc->handleRefundResult($a, true, 'TX');
        $svc->handleRefundResult($c, true, 'TX'); // repeated callback
        Queue::assertPushed(\App\Jobs\SendOrderStatusNotificationJob::class, 1);
        $svc->handleRefundResult($b, false); // late timeout
        $this->assertSame(REFUND_STATUS_REFUNDED, ProductOrder::find($id)->refund_status);
    }

    public function test_no_refund_is_paid_for_money_that_never_arrived(): void
    {
        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        // Never paid for: the owner marked it delivered, which alone sets it to "paid".
        $order = ProductOrder::create(['order_id' => 'O2', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'refund_status' => REFUND_STATUS_REQUESTED]);

        $this->assertFalse(app(CommissionService::class)->approveAndSendRefund($order)['ok']);
        $this->assertSame(0, $this->b2c->sent);
        $this->assertSame(REFUND_STATUS_REQUESTED, $order->fresh()->refund_status, 'still there for the admin to decline');
    }

    public function test_a_stale_page_cannot_requeue_a_refund_being_sent_or_release_a_refunded_sale(): void
    {
        $id = ProductOrder::create(['order_id' => 'O3', 'user_id' => 1, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD])->id;
        $stale = [ProductOrder::find($id), ProductOrder::find($id)];
        ProductOrder::whereKey($id)->update(['refund_status' => REFUND_STATUS_PROCESSING]);

        app(CommissionService::class)->requestRefund($stale[0]);
        $this->assertSame(REFUND_STATUS_PROCESSING, ProductOrder::find($id)->refund_status);

        ProductOrder::whereKey($id)->update(['refund_status' => REFUND_STATUS_REFUNDED, 'settlement_status' => SETTLEMENT_STATUS_REFUNDED]);
        $this->assertNull(app(CommissionService::class)->releaseSettlement($stale[1]));
        $this->assertSame(SETTLEMENT_STATUS_REFUNDED, ProductOrder::find($id)->settlement_status);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_a_referral_reward_is_settled_once(): void
    {
        $id = ReferralPayout::create(['referrer_user_id' => 1, 'amount' => 600, 'status' => 'pending'])->id;
        LandlordReferral::create(['referrer_user_id' => 1, 'payout_id' => $id, 'reward_amount' => 600, 'status' => 'confirmed']);
        [$a, $b] = [ReferralPayout::find($id), ReferralPayout::find($id)];
        $svc = new LandlordReferralService;

        $this->assertTrue($svc->settlePayoutManually($a, 'cash'));
        $this->assertFalse($svc->cancelPayout($b, 'declined'));

        $this->assertSame(ReferralPayout::STATUS_PAID, ReferralPayout::find($id)->status);
        $this->assertSame($id, (int) LandlordReferral::first()->payout_id);
    }

    public function test_a_declined_referral_reward_cannot_also_be_settled(): void
    {
        [$id, $a, $b] = $this->referralPayout('pending');
        $svc = new LandlordReferralService;

        $this->assertTrue($svc->cancelPayout($a, 'declined'));
        $this->assertFalse($svc->settlePayoutManually($b, 'cash'));
        $this->assertSame(ReferralPayout::STATUS_CANCELLED, ReferralPayout::find($id)->status);
    }

    public function test_referral_reward_callbacks_settle_once(): void
    {
        $svc = new LandlordReferralService;
        [$id, $a, $b] = $this->referralPayout('processing');
        $c = ReferralPayout::find($id);

        $svc->reconcilePayout($a, true, 'TX');
        $paidAt = (string) LandlordReferral::first()->paid_at;
        $this->travel(1)->hours();
        $svc->reconcilePayout($b, true, 'TX');          // repeated callback
        $svc->reconcilePayout($c, false, null, 'late'); // late timeout: must not make the reward payable again

        $this->assertSame(ReferralPayout::STATUS_PAID, ReferralPayout::find($id)->status);
        $this->assertSame([$id, $paidAt], [(int) LandlordReferral::first()->payout_id, (string) LandlordReferral::first()->paid_at]);
    }

    public function test_a_referral_reward_is_sent_once(): void
    {
        [, $a, $b] = $this->referralPayout('pending');
        $c = app(\App\Http\Controllers\Admin\ReferralPayoutController::class);
        $this->b2c->during = fn () => $c->approvePayout($this->request(['method' => 'b2c']), $b);

        $c->approvePayout($this->request(['method' => 'b2c']), $a);

        $this->assertSame(1, $this->b2c->sent);
        $this->assertSame(ReferralPayout::STATUS_PROCESSING, $a->fresh()->status);
    }

    private function referralPayout(string $status): array
    {
        $id = ReferralPayout::create(['referrer_user_id' => 1, 'amount' => 600, 'phone' => '+254712000333', 'status' => $status])->id;
        LandlordReferral::create(['referrer_user_id' => 1, 'payout_id' => $id, 'reward_amount' => 600, 'status' => 'confirmed']);

        return [$id, ReferralPayout::find($id), ReferralPayout::find($id)];
    }
}
