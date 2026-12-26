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
        Schema::create('withdrawal_requests', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->decimal('amount', 14, 2); $t->string('phone')->nullable(); $t->string('status')->default('pending'); $t->timestamp('processed_at')->nullable(); $t->string('mpesa_reference')->nullable(); $t->string('transaction_id')->nullable(); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->unsignedBigInteger('product_order_id')->nullable(); $t->unsignedBigInteger('invoice_order_id')->nullable(); $t->string('transaction_source')->default('marketplace'); foreach (['gross_amount', 'commission_rate', 'commission_amount', 'net_amount'] as $c) { $t->decimal($c, 14, 2)->nullable(); } $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2); $t->string('phone')->nullable(); $t->integer('status')->default(0); $t->string('settlement_method')->nullable(); $t->string('mpesa_reference')->nullable(); $t->string('transaction_id')->nullable(); $t->timestamp('processed_at')->nullable(); $t->text('notes')->nullable(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_orders', function ($t) { $t->id(); $t->string('order_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->decimal('transaction_amount', 14, 2)->default(0); foreach (['refund_status', 'refund_reference', 'settlement_status', 'payment_status', 'order_status'] as $c) { $t->string($c)->nullable(); } $t->decimal('refund_amount', 14, 2)->nullable(); $t->timestamp('refunded_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('referral_payouts', function ($t) { $t->id(); $t->unsignedBigInteger('referrer_user_id'); $t->decimal('amount', 12, 2); foreach (['currency', 'phone', 'settlement_method', 'mpesa_reference', 'transaction_id'] as $c) { $t->string($c)->nullable(); } $t->string('status')->default('pending'); $t->timestamp('processed_at')->nullable(); $t->text('notes')->nullable(); $t->timestamps(); });
        Schema::create('landlord_referrals', function ($t) { $t->id(); $t->unsignedBigInteger('referrer_user_id'); $t->string('status')->default('confirmed'); $t->unsignedBigInteger('payout_id')->nullable(); $t->decimal('reward_amount', 12, 2)->default(0); $t->timestamp('paid_at')->nullable(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code'); $t->string('symbol'); $t->string('currency_placement')->default('before'); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSh', 'current_currency' => 'on']);
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type', 40); $t->string('severity', 12)->default('warning'); $t->string('status', 16)->default('open'); $t->string('title'); $t->text('message')->nullable(); $t->json('context')->nullable(); $t->string('dedup_key')->nullable(); $t->unsignedInteger('occurrences')->default(1); foreach (['first_seen_at', 'last_seen_at', 'alerted_at', 'resolved_at'] as $c) { $t->timestamp($c)->nullable(); } $t->unsignedBigInteger('acknowledged_by')->nullable(); $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamps(); });

        $this->b2c = new class extends MpesaB2CService {
            public int $sent = 0;
            public ?string $mode = null;
            public ?\Closure $during = null;
            public function __construct() {}
            public ?string $lastReference = null;
            public function send(string $phone, float $amount, string $remarks = '', string $occasion = '', ?string $reference = null): array
            {
                $this->sent++;
                $this->lastReference = $reference;
                if ($this->during) { $again = $this->during; $this->during = null; $again(); }
                // refuse = M-Pesa said no; throw = never left this server; unknown = the answer was lost.
                $outcome = ['refuse' => self::REJECTED, 'throw' => self::NOT_SENT, 'unknown' => self::UNKNOWN][$this->mode] ?? self::ACCEPTED;

                return ['outcome' => $outcome, 'success' => $outcome === self::ACCEPTED, 'message' => 'x', 'reference' => $reference];
            }
        };
        $this->app->instance(MpesaB2CService::class, $this->b2c);
        config(['settings.withdrawal_payout_mode' => 'auto_b2c']);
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
        $m = new \ReflectionMethod(\App\Services\Payment\B2CPayoutReconciler::class, ['reconcileOwnerB2C' => 'ownerWithdrawal', 'reconcileAffiliateB2C' => 'affiliateWithdrawal'][$method]);
        $m->setAccessible(true);
        $m->invoke(app(\App\Services\Payment\B2CPayoutReconciler::class), ...$args);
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
        // The reference was stored with the claim, before sending, and is the one M-Pesa was given.
        $this->assertSame('processing', $a->fresh()->status);
        $this->assertNotNull($this->b2c->lastReference);
        $this->assertSame($this->b2c->lastReference, $a->fresh()->mpesa_reference);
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

    /**
     * M-Pesa's result can come back before the sender has finished handling its own "accepted" answer.
     * Whatever the sender writes after the send must not undo a payout the result already settled.
     */
    public function test_a_result_that_beats_the_senders_own_answer_is_not_undone(): void
    {
        $paid = fn ($ref) => fn () => $this->postJson('/api/v1/b2c/result?token=' . b2cCallbackSecret(), ['Result' => ['OriginatorConversationID' => $this->b2c->lastReference, 'ResultCode' => 0, 'TransactionID' => $ref]])->assertOk();

        [, $r] = $this->referralPayout('pending');
        $this->b2c->during = $paid('QWE1000001');
        app(\App\Http\Controllers\Admin\ReferralPayoutController::class)->approvePayout($this->request(['method' => 'b2c']), $r);
        $this->assertSame(ReferralPayout::STATUS_PAID, $r->fresh()->status, 'referral reward');

        $this->wallet();
        [$o] = $this->ask(300);
        $this->b2c->during = $paid('QWE1000002');
        (new OwnerWalletController)->approveWithdrawal($o);
        $this->assertSame('approved', $o->fresh()->status, 'owner withdrawal');

        [$a] = $this->affiliateAsk();
        $this->b2c->during = $paid('QWE1000003');
        (new AffiliateWithdrawalController)->approve($this->request(['method' => 'b2c']), $a);
        $this->assertSame(AFFILIATE_WITHDRAWAL_APPROVED, (int) $a->fresh()->status, 'affiliate withdrawal');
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

    // ── Money sweep round 2 (2026-12-26): only a DEFINITE answer moves a B2C payout ──

    /** One in-flight payout of every kind, each with its own reference. Returns [kind => model]. */
    private function inFlightPayouts(): array
    {
        $wallet = $this->wallet();
        [$owner] = $this->ask(300);
        $owner->update(['status' => 'processing', 'mpesa_reference' => 'REF-OWNER']);
        [$affiliate] = $this->affiliateAsk(AFFILIATE_WITHDRAWAL_PROCESSING);
        $affiliate->update(['mpesa_reference' => 'REF-AFF']);
        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $refund = ProductOrder::create(['order_id' => 'O9', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_PROCESSING, 'refund_reference' => 'REF-REFUND']);
        [, $referral] = $this->referralPayout('processing');
        $referral->update(['mpesa_reference' => 'REF-REFERRAL']);

        return ['wallet' => $wallet, 'owner-withdrawal' => $owner, 'affiliate-withdrawal' => $affiliate, 'refund' => $refund, 'referral' => $referral];
    }

    private function inFlight($payout): bool
    {
        return app(\App\Services\Payment\B2CPayoutReconciler::class)->inFlight($payout->fresh());
    }

    public function test_a_queue_timeout_fails_nothing_and_raises_an_alert(): void
    {
        $p = $this->inFlightPayouts();
        foreach (['REF-OWNER', 'REF-AFF', 'REF-REFUND', 'REF-REFERRAL'] as $ref) {
            $this->postJson('/api/v1/b2c/timeout?token=' . b2cCallbackSecret(), ['Result' => ['OriginatorConversationID' => $ref, 'ResultCode' => 1]])->assertOk();
        }

        foreach (['owner-withdrawal', 'affiliate-withdrawal', 'refund', 'referral'] as $kind) {
            $this->assertTrue($this->inFlight($p[$kind]), "{$kind} must stay in progress after a timeout");
            $this->assertSame(1, \App\Models\SystemIncident::where('dedup_key', "payout_failure:unconfirmed:{$kind}:" . $p[$kind]->id)->where('severity', 'critical')->count(), $kind);
        }
        // The owner's money stays out (still in progress), nothing returned, no refund row.
        $this->assertWallet($p['wallet'], 990.0, 0.0, 300.0);
        $this->assertSame(0, WalletTransaction::where('description', 'like', 'Refund%')->count());
        // A refund still in progress can't be approved again.
        $this->assertFalse(app(CommissionService::class)->approveAndSendRefund($p['refund']->fresh())['ok']);
        $this->assertSame(0, $this->b2c->sent);
        // Its referral rewards stay reserved.
        $this->assertSame($p['referral']->id, (int) LandlordReferral::first()->payout_id);
    }

    public function test_a_late_result_after_a_timeout_still_settles_it_once_and_clears_the_alert(): void
    {
        $p = $this->inFlightPayouts();
        $token = '?token=' . b2cCallbackSecret();
        $this->postJson('/api/v1/b2c/timeout' . $token, ['Result' => ['OriginatorConversationID' => 'REF-OWNER']])->assertOk();
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['ConversationID' => 'AG_X', 'OriginatorConversationID' => 'REF-OWNER', 'ResultCode' => 0, 'TransactionID' => 'QWE1234567']])->assertOk();
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'REF-OWNER', 'ResultCode' => 1]])->assertOk(); // a stray late failure

        $this->assertSame('approved', $p['owner-withdrawal']->fresh()->status);
        $this->assertWallet($p['wallet'], 990.0, 300.0, 0.0);
        $this->assertSame('resolved', \App\Models\SystemIncident::where('dedup_key', 'payout_failure:unconfirmed:owner-withdrawal:' . $p['owner-withdrawal']->id)->value('status'));
    }

    public function test_a_send_whose_answer_was_lost_is_held_and_never_sent_again(): void
    {
        $wallet = $this->wallet();
        $this->b2c->mode = 'unknown';

        [$a, $b] = $this->ask(300);
        $this->assertFalse((new OwnerWalletController)->approveWithdrawal($a)->getData()->success);
        $this->assertSame(['processing', $this->b2c->lastReference], [$a->fresh()->status, $a->fresh()->mpesa_reference]);
        $this->assertFalse((new OwnerWalletController)->approveWithdrawal($b->fresh())->getData()->success);
        $this->assertFalse((new OwnerWalletController)->rejectWithdrawal($b->fresh())->getData()->success);
        $this->assertWallet($wallet, 990.0, 0.0, 300.0);

        $c = new AffiliateWithdrawalController;
        [$aw] = $this->affiliateAsk();
        $this->assertFalse($c->approve($this->request(['method' => 'b2c']), $aw)->getData()->success);
        $this->assertSame([AFFILIATE_WITHDRAWAL_PROCESSING, $this->b2c->lastReference], [(int) $aw->fresh()->status, $aw->fresh()->mpesa_reference]);
        $this->assertFalse($c->approve($this->request(['method' => 'b2c']), $aw->fresh())->getData()->success);

        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $order = ProductOrder::create(['order_id' => 'O7', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED]);
        $this->assertFalse(app(CommissionService::class)->approveAndSendRefund($order)['ok']);
        $this->assertSame([REFUND_STATUS_PROCESSING, $this->b2c->lastReference], [$order->fresh()->refund_status, $order->fresh()->refund_reference]);
        $this->assertFalse(app(CommissionService::class)->approveAndSendRefund($order->fresh())['ok']);
        $this->assertFalse(app(CommissionService::class)->markRefundedByHand($order->fresh(), 'QWE1234567')['ok']);

        [, $r] = $this->referralPayout('pending');
        app(\App\Http\Controllers\Admin\ReferralPayoutController::class)->approvePayout($this->request(['method' => 'b2c']), $r);
        $this->assertSame([ReferralPayout::STATUS_PROCESSING, $this->b2c->lastReference], [$r->fresh()->status, $r->fresh()->mpesa_reference]);

        $this->assertSame(4, $this->b2c->sent, 'each payout sent exactly once');
        $this->assertSame(4, \App\Models\SystemIncident::where('dedup_key', 'like', 'payout_failure:unconfirmed:%')->count());
    }

    public function test_a_payout_mpesa_refused_frees_its_reference(): void
    {
        $this->wallet();
        $this->b2c->mode = 'refuse';
        [$a] = $this->ask(300);
        (new OwnerWalletController)->approveWithdrawal($a);
        $this->assertSame(['pending', null], [$a->fresh()->status, $a->fresh()->mpesa_reference]);

        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $order = ProductOrder::create(['order_id' => 'O8', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED]);
        app(CommissionService::class)->approveAndSendRefund($order);
        $this->assertSame([REFUND_STATUS_FAILED, null], [$order->fresh()->refund_status, $order->fresh()->refund_reference]);
    }

    public function test_manual_mode_never_sends_money_by_b2c(): void
    {
        config(['settings.withdrawal_payout_mode' => 'manual']);
        $this->wallet();
        [$a] = $this->ask(300);
        $this->assertFalse((new OwnerWalletController)->approveWithdrawal($a)->getData()->success);
        [$aw] = $this->affiliateAsk();
        $this->assertFalse((new AffiliateWithdrawalController)->approve($this->request(['method' => 'b2c']), $aw)->getData()->success);
        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $order = ProductOrder::create(['order_id' => 'O6', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED]);
        $this->assertFalse(app(CommissionService::class)->approveAndSendRefund($order)['ok']);
        [, $r] = $this->referralPayout('pending');
        app(\App\Http\Controllers\Admin\ReferralPayoutController::class)->approvePayout($this->request(['method' => 'b2c']), $r);

        $this->assertSame(0, $this->b2c->sent);
        $this->assertSame(['pending', AFFILIATE_WITHDRAWAL_PENDING, REFUND_STATUS_REQUESTED, ReferralPayout::STATUS_PENDING],
            [$a->fresh()->status, (int) $aw->fresh()->status, $order->fresh()->refund_status, $r->fresh()->status]);

        // The manual legs still work.
        $this->assertTrue((new OwnerWalletController)->markPaidWithdrawal($this->request(['mpesa_reference' => 'QWE1234567']), $a->fresh())->getData()->success);
        $this->assertTrue((new AffiliateWithdrawalController)->approve($this->request(['method' => 'manual', 'notes' => 'QWE1234568']), $aw->fresh())->getData()->success);
        $this->assertTrue(app(CommissionService::class)->markRefundedByHand($order->fresh(), 'QWE1234569')['ok']);
    }

    public function test_a_refund_sent_by_hand_settles_like_a_confirmed_one(): void
    {
        config(['settings.withdrawal_payout_mode' => 'manual']);
        $svc = app(CommissionService::class);
        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $id = ProductOrder::create(['order_id' => 'O5', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_FAILED])->id;
        [$a, $b] = [ProductOrder::find($id), ProductOrder::find($id)];

        $this->assertFalse($svc->markRefundedByHand($a, 'not-a-code')['ok']);
        Queue::fake();
        $this->assertTrue($svc->markRefundedByHand($a, 'qwe1234567')['ok']);
        $this->assertFalse($svc->markRefundedByHand($b, 'QWE1234567')['ok'], 'a second click records nothing');

        $o = ProductOrder::find($id);
        $this->assertSame([REFUND_STATUS_REFUNDED, SETTLEMENT_STATUS_REFUNDED, 'QWE1234567', 500.0], [$o->refund_status, $o->settlement_status, $o->refund_reference, (float) $o->refund_amount]);
        Queue::assertPushed(\App\Jobs\SendOrderStatusNotificationJob::class, 1);
        $this->assertSame(0, WalletTransaction::count(), 'held, never credited: nothing to reverse');

        // The same M-Pesa code can't close a second refund; an order we never got money for can't be refunded.
        $other = ProductOrder::create(['order_id' => 'O4', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED]);
        $this->assertFalse($svc->markRefundedByHand($other, 'QWE1234567')['ok']);
        $never = ProductOrder::create(['order_id' => 'O3b', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'refund_status' => REFUND_STATUS_REQUESTED]);
        $this->assertFalse($svc->markRefundedByHand($never, 'QWE7654321')['ok']);
        $this->assertSame(REFUND_STATUS_REQUESTED, $never->fresh()->refund_status);
    }

    // ── Payout follow-ups (ledger 2026-12-26) ──

    public function test_an_owner_payout_mpesa_confirms_keeps_its_receipt(): void
    {
        $p = $this->inFlightPayouts();
        $this->postJson('/api/v1/b2c/result?token=' . b2cCallbackSecret(), ['Result' => ['OriginatorConversationID' => 'REF-OWNER', 'ResultCode' => 0, 'TransactionID' => 'QWE5550001']])->assertOk();

        $this->assertSame(['approved', 'QWE5550001'], [$p['owner-withdrawal']->fresh()->status, $p['owner-withdrawal']->fresh()->transaction_id]);
    }

    public function test_the_admin_screen_decides_an_unconfirmed_payout_with_the_same_rules_as_the_command(): void
    {
        $p = $this->inFlightPayouts();
        $c = app(\App\Http\Controllers\Admin\PayoutsWaitingController::class);
        $r = app(\App\Services\Payment\B2CPayoutReconciler::class);
        $settle = fn (string $kind, $payout, array $data) => $c->settle($this->request($data), $kind, $payout->id, $r);

        $this->assertCount(4, $r->waiting(), 'every kind is listed');
        $this->assertSame(4, $r->waitingCount(), 'the menu badge counts the same payouts');
        $this->assertFalse(collect($r->waiting())->contains('settleable', true), 'nothing can be decided inside the wait');
        $settle('owner-withdrawal', $p['owner-withdrawal'], ['outcome' => 'not_paid']);
        $this->assertTrue($this->inFlight($p['owner-withdrawal']), 'refused inside the wait');

        $this->travel(\App\Services\Payment\B2CPayoutReconciler::HAND_SETTLE_AFTER_MINUTES + 1)->minutes();
        $this->assertTrue(collect($r->waiting())->every('settleable'));

        Queue::fake();
        $settle('owner-withdrawal', $p['owner-withdrawal'], ['outcome' => 'paid', 'mpesa_code' => 'qwe5550002']);
        $this->assertSame(['approved', 'QWE5550002'], [$p['owner-withdrawal']->fresh()->status, $p['owner-withdrawal']->fresh()->transaction_id]);

        // One M-Pesa payment can't pay two records.
        $settle('affiliate-withdrawal', $p['affiliate-withdrawal'], ['outcome' => 'paid', 'mpesa_code' => 'QWE5550002']);
        $this->assertTrue($this->inFlight($p['affiliate-withdrawal']), 'a receipt already used elsewhere is refused');
        $settle('affiliate-withdrawal', $p['affiliate-withdrawal'], ['outcome' => 'paid', 'mpesa_code' => 'not-a-code']);
        $this->assertTrue($this->inFlight($p['affiliate-withdrawal']), 'a malformed code is refused');

        $settle('refund', $p['refund'], ['outcome' => 'not_paid']);
        $this->assertSame(REFUND_STATUS_FAILED, $p['refund']->fresh()->refund_status, 'not paid: the refund can be sent again');

        // Already decided: a second decision changes nothing, and the admin is told so (not "marked not paid").
        session()->forget(['success', 'error']);
        $settle('owner-withdrawal', $p['owner-withdrawal'], ['outcome' => 'not_paid']);
        $this->assertSame('approved', $p['owner-withdrawal']->fresh()->status);
        $this->assertStringContainsString('already has an outcome', (string) session('error'));
        $this->assertNull(session('success'));
        $this->assertCount(2, $r->waiting());
    }

    public function test_payouts_settle_decides_an_unconfirmed_payout_by_hand(): void
    {
        $p = $this->inFlightPayouts();
        $owner = $p['owner-withdrawal'];

        // Inside the wait M-Pesa's answer may still be coming: deciding now could pay twice.
        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $owner->id, '--failed' => true, '--force' => true])->assertExitCode(1);
        $this->assertTrue($this->inFlight($owner), 'refused inside the wait');
        $this->travel(\App\Services\Payment\B2CPayoutReconciler::HAND_SETTLE_AFTER_MINUTES + 1)->minutes();

        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $owner->id, '--failed' => true])->assertExitCode(0);
        $this->assertTrue($this->inFlight($owner), 'without --force nothing changes');
        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $owner->id, '--paid' => 'bad'])->assertExitCode(1);
        $this->artisan('payouts:settle', ['kind' => 'nonsense', 'id' => 1])->assertExitCode(1);

        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $owner->id, '--failed' => true, '--force' => true])->assertExitCode(0);
        $this->assertSame('failed', $owner->fresh()->status);
        $this->assertWallet($p['wallet'], 990.0, 0.0, 0.0);
        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $owner->id, '--failed' => true, '--force' => true])->assertExitCode(1);
        $this->assertSame(1, WalletTransaction::where('description', 'like', 'Refund%')->count(), 'refunded once');

        Queue::fake();
        $this->artisan('payouts:settle', ['kind' => 'refund', 'id' => $p['refund']->id, '--paid' => 'QWE1234567', '--force' => true])->assertExitCode(0);
        $this->assertSame([REFUND_STATUS_REFUNDED, 'QWE1234567'], [$p['refund']->fresh()->refund_status, $p['refund']->fresh()->refund_reference]);
        $this->artisan('payouts:settle', ['kind' => 'affiliate-withdrawal', 'id' => $p['affiliate-withdrawal']->id, '--paid' => 'QWE1234568', '--force' => true])->assertExitCode(0);
        $this->assertSame(AFFILIATE_WITHDRAWAL_APPROVED, (int) $p['affiliate-withdrawal']->fresh()->status);
        $this->artisan('payouts:settle', ['kind' => 'referral', 'id' => $p['referral']->id, '--failed' => true, '--force' => true])->assertExitCode(0);
        $this->assertSame([ReferralPayout::STATUS_FAILED, null], [$p['referral']->fresh()->status, LandlordReferral::first()->payout_id]);
    }

    public function test_the_books_check_lists_a_payout_waiting_over_a_day(): void
    {
        $p = $this->inFlightPayouts();
        $rule = fn () => collect(app(\App\Services\Ops\BooksCheck::class)->run('2000-01-01'))->firstWhere('rule', 'payouts_waiting');
        $this->assertSame('ok', $rule()['status']);

        $this->travel(25)->hours();
        $this->assertSame('mismatch', $rule()['status']);
        $this->assertEqualsCanonicalizing(["owner-withdrawal {$p['owner-withdrawal']->id}", "affiliate-withdrawal {$p['affiliate-withdrawal']->id}", "refund {$p['refund']->id}", "referral {$p['referral']->id}"], $rule()['ids']);
    }

    public function test_a_late_timeout_on_a_decided_payout_raises_no_alert(): void
    {
        $p = $this->inFlightPayouts();
        $token = '?token=' . b2cCallbackSecret();
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'REF-OWNER', 'ResultCode' => 0, 'TransactionID' => 'QWE1234567']])->assertOk();
        $this->postJson('/api/v1/b2c/timeout' . $token, ['Result' => ['OriginatorConversationID' => 'REF-OWNER']])->assertOk();

        $this->assertSame('approved', $p['owner-withdrawal']->fresh()->status);
        $this->assertSame(0, \App\Models\SystemIncident::count());
    }

    /** The reference is on the row WHILE M-Pesa is being asked, so a crash before its answer still leaves it matchable. */
    public function test_every_sender_stores_its_reference_before_the_request_leaves(): void
    {
        $seen = [];
        $peek = function ($model, $column) use (&$seen) {
            return function () use ($model, $column, &$seen) { $seen[] = [$model->fresh()->{$column}, $this->b2c->lastReference]; };
        };

        $this->wallet();
        [$a] = $this->ask(300);
        $this->b2c->during = $peek($a, 'mpesa_reference');
        (new OwnerWalletController)->approveWithdrawal($a);

        [$aw] = $this->affiliateAsk();
        $this->b2c->during = $peek($aw, 'mpesa_reference');
        (new AffiliateWithdrawalController)->approve($this->request(['method' => 'b2c']), $aw);

        $buyer = User::create(['first_name' => 'B', 'contact_number' => '0712000222']);
        $order = ProductOrder::create(['order_id' => 'O10', 'user_id' => $buyer->id, 'transaction_amount' => 500, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED]);
        $this->b2c->during = $peek($order, 'refund_reference');
        app(CommissionService::class)->approveAndSendRefund($order);

        [, $r] = $this->referralPayout('pending');
        $this->b2c->during = $peek($r, 'mpesa_reference');
        app(\App\Http\Controllers\Admin\ReferralPayoutController::class)->approvePayout($this->request(['method' => 'b2c']), $r);

        $this->assertCount(4, $seen);
        foreach ($seen as [$stored, $sent]) {
            $this->assertNotNull($sent);
            $this->assertSame($sent, $stored);
        }
    }

    public function test_a_result_contradicting_a_decided_payout_is_loud_and_a_repeat_is_not(): void
    {
        $p = $this->inFlightPayouts();
        $token = '?token=' . b2cCallbackSecret();
        // A person wrongly closed the owner's payout as not sent: the balance went back.
        $this->travel(\App\Services\Payment\B2CPayoutReconciler::HAND_SETTLE_AFTER_MINUTES + 1)->minutes();
        $this->artisan('payouts:settle', ['kind' => 'owner-withdrawal', 'id' => $p['owner-withdrawal']->id, '--failed' => true, '--force' => true]);
        // ...then M-Pesa confirms it WAS paid.
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'REF-OWNER', 'ResultCode' => 0, 'TransactionID' => 'QWE1234567']])->assertOk();

        $alert = \App\Models\SystemIncident::where('dedup_key', 'payout_failure:contradiction:owner-withdrawal:' . $p['owner-withdrawal']->id)->first();
        $this->assertNotNull($alert);
        $this->assertSame('critical', $alert->severity);
        $this->assertStringContainsString('QWE1234567', $alert->message);
        $this->assertSame('failed', $p['owner-withdrawal']->fresh()->status, 'the books are not rewritten by a callback: a person corrects them');

        // The same answer twice is just a repeat.
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'REF-AFF', 'ResultCode' => 0, 'TransactionID' => 'QWE1234568']])->assertOk();
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'REF-AFF', 'ResultCode' => 0, 'TransactionID' => 'QWE1234568']])->assertOk();
        $this->assertSame(0, \App\Models\SystemIncident::where('dedup_key', 'like', 'payout_failure:contradiction:affiliate-withdrawal:%')->count());
    }

    public function test_a_payment_out_that_matches_no_record_is_loud(): void
    {
        $token = '?token=' . b2cCallbackSecret();
        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'GONE-1', 'ResultCode' => 1]])->assertOk();
        $this->assertSame(0, \App\Models\SystemIncident::count(), 'an unmatched failure moved no money');

        $this->postJson('/api/v1/b2c/result' . $token, ['Result' => ['OriginatorConversationID' => 'GONE-2', 'ResultCode' => 0, 'TransactionID' => 'QWE7777777']])->assertOk();
        $alert = \App\Models\SystemIncident::sole();
        $this->assertSame(['critical', true], [$alert->severity, str_contains($alert->message, 'QWE7777777')]);
    }

    private function referralPayout(string $status): array
    {
        $id = ReferralPayout::create(['referrer_user_id' => 1, 'amount' => 600, 'phone' => '+254712000333', 'status' => $status])->id;
        LandlordReferral::create(['referrer_user_id' => 1, 'payout_id' => $id, 'reward_amount' => 600, 'status' => 'confirmed']);

        return [$id, ReferralPayout::find($id), ReferralPayout::find($id)];
    }
}
