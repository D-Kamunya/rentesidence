<?php

namespace Tests\Feature\Marketplace;

use App\Http\Controllers\Admin\MarketplaceRefundController;
use App\Http\Controllers\Owner\ProductOrderController as OwnerOrders;
use App\Http\Controllers\ProductPaymentController;
use App\Http\Controllers\Tenant\ProductOrderController as TenantOrders;
use App\Http\Requests\CheckoutRequest;
use App\Models\ProductOrder;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\DispatchService;
use App\Services\NavBadgeService;
use App\Services\Payment\MpesaB2CService;
use App\Services\Payment\ProductOrderSettler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Marketplace recheck, pass 2 (2026-12-26): from the rules, not from pass 1's conclusions.
 *
 * test_every_state_actor_action_cell walks every order state × every action any actor (tenant, owner,
 * caretaker, admin, scheduler, M-Pesa) can take, and checks each cell is allowed or refused as the rules
 * say, plus the money invariants after every allowed action. The named tests below it are the findings.
 */
class MarketplaceRecheckPass2Test extends TestCase
{
    use Concerns\MarketplaceFixture;

    private object $b2c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();

        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('maintainer_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('users')->insert([
            ['id' => 30, 'first_name' => 'Kim', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10, 'contact_number' => '0700000030'],
            ['id' => 31, 'first_name' => 'Kip', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10, 'contact_number' => '0700000031'],
        ]);
        DB::table('properties')->insert([['id' => 1, 'owner_user_id' => 10, 'maintainer_id' => 30], ['id' => 2, 'owner_user_id' => 10, 'maintainer_id' => 31]]);
        DB::table('tenants')->insert(['id' => 1, 'user_id' => 20, 'property_id' => 1]);

        $this->b2c = new class extends MpesaB2CService {
            public int $sent = 0;
            public function __construct() {}
            public function send(string $phone, float $amount, string $remarks = '', string $occasion = '', ?string $reference = null): array
            {
                $this->sent++;
                return ['outcome' => self::ACCEPTED, 'success' => true, 'message' => 'x', 'reference' => $reference];
            }
        };
        $this->app->instance(MpesaB2CService::class, $this->b2c);
        config(['settings.withdrawal_payout_mode' => 'auto_b2c']); // the cells approve refunds by B2C
    }

    // ── The order states ───────────────────────────────────────────────────────────────────────────

    private function states(): array
    {
        $paid = ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'order_status' => ORDER_STATUS_PENDING, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'payment_id' => 'ws_CO_OK', 'mpesa_transaction_code' => 'RCPT1'];
        $dispatched = ['fulfilment_status' => FULFILMENT_DISPATCHED] + $paid;
        $delivered = ['order_status' => ORDER_STATUS_COMPLETED, 'fulfilment_status' => FULFILMENT_DELIVERED, 'delivered_at' => now()->subHour()] + $paid;
        $asked = ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'refund_status' => REFUND_STATUS_REQUESTED];

        return [
            'unpaid'            => [],
            'unpaid_inflight'   => ['payment_id' => 'ws_CO_OUT'],
            'paid'              => $paid,
            'dispatched'        => $dispatched,
            'delivered'         => $delivered,
            'delivered_old'     => ['delivered_at' => now()->subDays(5)] + $delivered,
            'released'          => ['settlement_status' => SETTLEMENT_STATUS_RELEASED, 'settlement_released_at' => now()->subDay()] + $delivered,
            'cancel_requested'  => $asked + $paid,             // the buyer cancelled before dispatch: refund asked, order still open
            'refund_requested'  => $asked + $dispatched,
            'refund_agreed'     => ['refund_seller_agreed_at' => now()] + $asked + $dispatched,
            'refund_processing' => ['refund_status' => REFUND_STATUS_PROCESSING, 'refund_reference' => 'CONV0'] + $asked + $dispatched,
            'refund_failed'     => ['refund_status' => REFUND_STATUS_FAILED] + $asked + $delivered,
            'refunded'          => ['payment_status' => PRODUCT_ORDER_STATUS_CANCELLED, 'order_status' => ORDER_STATUS_CANCELLED, 'settlement_status' => SETTLEMENT_STATUS_REFUNDED, 'refund_status' => REFUND_STATUS_REFUNDED, 'refunded_at' => now()] + $dispatched,
            'cancelled'         => ['payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'order_status' => ORDER_STATUS_CANCELLED, 'payment_id' => 'ws_CO_OUT'],
            // Orders paid, then completed or cancelled before the dispatch stage existed (pre-escrow): still in the
            // tables (6 locally; live test orders), with fulfilment "none" and no settlement.
            'legacy_completed'  => ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'order_status' => ORDER_STATUS_COMPLETED, 'payment_id' => 'ws_CO_OLD', 'updated_at' => now()->subDays(60)],
            'legacy_cancelled'  => ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'order_status' => ORDER_STATUS_CANCELLED, 'payment_id' => 'ws_CO_OLD', 'updated_at' => now()->subDays(60)],
            'paid_after_cancel' => ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'order_status' => ORDER_STATUS_CANCELLED, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED, 'payment_id' => 'ws_CO_OUT', 'mpesa_transaction_code' => 'RCPT2'],
        ];
    }

    // ── The actions, by actor ──────────────────────────────────────────────────────────────────────

    private function actions(): array
    {
        $json = fn () => Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [
            'tenant: cancel'           => function ($o) use ($json) { $this->as(20); return (new TenantOrders)->cancel($json(), $o->id); },
            'tenant: request refund'   => function ($o) use ($json) { $this->as(20); return (new TenantOrders)->requestRefund($json(), $o->id); },
            'tenant: confirm receipt'  => function ($o) use ($json) { $this->as(20); return (new TenantOrders)->confirmReceipt($json(), $o->id); },
            'owner: mark delivered'    => function ($o) { $this->as(10); return (new OwnerOrders)->markComplete(Request::create('/', 'POST'), $o->id); },
            'owner: cancel'            => function ($o) { $this->as(10); return (new OwnerOrders)->cancel(Request::create('/', 'POST'), $o->id); },
            'owner: agree to refund'   => function ($o) { $this->as(10); return (new OwnerOrders)->confirmRefund(Request::create('/', 'POST'), $o->id); },
            'caretaker: dispatch'      => fn ($o) => app(DispatchService::class)->markDispatched($o, 30),
            'caretaker: deliver'       => fn ($o) => app(DispatchService::class)->markDelivered($o, 30),
            'admin: approve refund'    => function ($o) { $this->as(1); return (new MarketplaceRefundController)->approve($o->id, app(CommissionService::class)); },
            'admin: decline refund'    => function ($o) { $this->as(1); return (new MarketplaceRefundController)->decline($o->id, app(CommissionService::class)); },
            'scheduler: auto-release'  => fn ($o) => $this->artisan('marketplace:auto-release-settlements')->run(),
            'mpesa: payment confirmed' => fn ($o) => app(ProductOrderSettler::class)->settle($o, $o->payment_id ?: 'ws_CO_NEW', 'RCPTX'),
            'mpesa: refund sent'       => fn ($o) => app(CommissionService::class)->handleRefundResult($o, true, 'B2CRCPT'),
            'mpesa: refund failed'     => fn ($o) => app(CommissionService::class)->handleRefundResult($o, false),
        ];
    }

    /** Where each action is ALLOWED, by the rules. Every other state must be refused (nothing changes). */
    private function allowed(): array
    {
        return [
            'tenant: cancel'           => ['unpaid', 'paid'],                       // not once it's on its way, nor while a prompt is out
            'tenant: request refund'   => ['paid', 'dispatched', 'delivered'],      // paid, not confirmed, inside the return window
            'tenant: confirm receipt'  => ['delivered', 'delivered_old'],           // delivered, held, no refund in play (FAILED included)
            'owner: mark delivered'    => ['paid', 'dispatched'],                   // paid and still open
            'owner: cancel'            => ['unpaid', 'paid', 'dispatched', 'cancel_requested', 'refund_requested', 'refund_agreed', 'refund_processing'], // open orders; paid ones queue a refund
            'owner: agree to refund'   => ['cancel_requested', 'refund_requested', 'paid_after_cancel'], // a requested refund not yet agreed
            'caretaker: dispatch'      => ['paid'],
            'caretaker: deliver'       => ['dispatched'],
            'admin: approve refund'    => ['cancel_requested', 'refund_requested', 'refund_agreed', 'refund_failed', 'paid_after_cancel'],
            'admin: decline refund'    => ['cancel_requested', 'refund_requested', 'refund_agreed'],    // never a cancelled order's (it will never be delivered)
            'scheduler: auto-release'  => ['delivered_old'],                        // delivered + window closed; undelivered never
            'mpesa: payment confirmed' => ['unpaid', 'unpaid_inflight', 'cancelled'], // cancelled → on record and queued for refund
            'mpesa: refund sent'       => ['refund_processing'],
            'mpesa: refund failed'     => ['refund_processing'],
        ];
    }

    /** Everything about the order and its money that an action could change. */
    private function snapshot(int $orderId): array
    {
        $row = (array) DB::table('product_orders')->where('id', $orderId)->first();
        unset($row['updated_at'], $row['transaction_id']);

        return [
            'order'      => $row,
            'wallet'     => DB::table('wallet_transactions')->where('product_order_id', $orderId)->get(['type', 'net_amount'])->map(fn ($r) => (array) $r)->all(),
            'balance'    => (float) DB::table('owner_wallets')->where('user_id', 10)->value('balance'),
            'affiliate'  => DB::table('affiliate_commissions')->where('order_id', $orderId)->count(),
            'b2c_sent'   => $this->b2c->sent,
        ];
    }

    /** The money rules that must hold after any action. Returns the broken ones. */
    private function brokenInvariants(int $orderId): array
    {
        $o = ProductOrder::find($orderId);
        $credits = DB::table('wallet_transactions')->where('product_order_id', $orderId)->where('type', 'credit')->count();
        $net = (float) DB::table('wallet_transactions')->where('product_order_id', $orderId)->sum('net_amount');
        $broken = [];

        if ($credits > 1) {
            $broken[] = 'credited more than once';
        }
        if ($credits && $o->settlement_status !== SETTLEMENT_STATUS_RELEASED && $o->settlement_status !== SETTLEMENT_STATUS_REFUNDED) {
            $broken[] = 'seller credited while the money is ' . ($o->settlement_status ?: 'not received');
        }
        if ($o->settlement_status === SETTLEMENT_STATUS_RELEASED && ! $credits) {
            $broken[] = 'released but never credited';
        }
        if ($o->settlement_status === SETTLEMENT_STATUS_RELEASED && in_array($o->refund_status, [REFUND_STATUS_REQUESTED, REFUND_STATUS_PROCESSING, REFUND_STATUS_FAILED], true)) {
            $broken[] = 'seller paid while a refund is ' . $o->refund_status;
        }
        if ($o->refund_status === REFUND_STATUS_REFUNDED && abs($net) > 0.001) {
            $broken[] = 'buyer refunded but the seller keeps ' . $net;
        }
        if ((int) $o->order_status === ORDER_STATUS_COMPLETED && (int) $o->payment_status === ORDER_PAYMENT_STATUS_CANCELLED) {
            $broken[] = 'completed although the payment was cancelled';
        }

        return $broken;
    }

    /** What the actor was told: 'done', 'refused', or null when the action answers nobody (callbacks, jobs). */
    private function answer($r): ?string
    {
        if ($r instanceof \Illuminate\Http\RedirectResponse) {
            return session('error') ? 'refused' : 'done';
        }
        if ($r instanceof \Symfony\Component\HttpFoundation\Response) {
            $data = json_decode((string) $r->getContent(), true) ?: [];
            $ok = $data['success'] ?? $data['status'] ?? null;
            return $r->getStatusCode() >= 400 || $ok === false ? 'refused' : 'done';
        }
        if (is_array($r) && array_key_exists('ok', $r)) {
            return $r['ok'] ? 'done' : 'refused';
        }

        return null;
    }

    public function test_every_state_actor_action_cell(): void
    {
        $wrong = [];
        $cells = 0;
        foreach ($this->actions() as $action => $run) {
            foreach ($this->states() as $state => $attrs) {
                $cells++;
                // Each cell gets its own order; the scheduler acts on every order, so park the others.
                DB::table('product_orders')->update(['deleted_at' => now()]);
                $order = $this->order($attrs);
                if (in_array($state, ['delivered_old', 'released'], true)) {
                    ProductOrder::whereKey($order->id)->update(['created_at' => now()->subDays(6)]);
                }
                if ($state === 'released') {
                    $wt = DB::table('owner_wallets')->insertGetId(['user_id' => 10, 'balance' => 0]);
                    DB::table('wallet_transactions')->insert(['owner_wallet_id' => $wt, 'product_order_id' => $order->id, 'transaction_source' => 'marketplace', 'gross_amount' => 1000, 'net_amount' => 960, 'commission_amount' => 40, 'type' => 'credit']);
                }
                $order = $order->fresh();

                $before = $this->snapshot($order->id);
                $error = null;
                $answer = null;
                session()->forget(['error', 'success']);
                try {
                    $answer = $this->answer($run($order));
                } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $answer = 'refused'; // by scoping (404/403)
                } catch (\Throwable $e) {
                    $error = class_basename($e) . ': ' . $e->getMessage();
                }
                $changed = $before !== $this->snapshot($order->id);
                $expected = in_array($state, $this->allowed()[$action], true);

                if ($error) {
                    $wrong[] = sprintf('%-26s × %-18s threw %s', $action, $state, $error);
                } elseif ($changed !== $expected) {
                    $wrong[] = sprintf('%-26s × %-18s %s', $action, $state, $expected ? 'should be ALLOWED, nothing changed' : 'should be REFUSED, but it changed the order/money');
                } elseif ($answer !== null && $answer !== ($expected ? 'done' : 'refused')) {
                    // The person acting must be told the truth: a refusal that answers "done" hides it.
                    $wrong[] = sprintf('%-26s × %-18s answered "%s" but should be %s', $action, $state, $answer, $expected ? 'done' : 'refused');
                }
                foreach ($this->brokenInvariants($order->id) as $b) {
                    $wrong[] = sprintf('%-26s × %-18s money rule broken: %s', $action, $state, $b);
                }
            }
        }

        $this->assertSame(14 * 17, $cells);
        $this->assertSame([], $wrong, "Cells that broke the rules:\n" . implode("\n", $wrong));
    }

    // ── Findings ───────────────────────────────────────────────────────────────────────────────────

    public function test_the_buyer_cannot_confirm_receipt_while_an_approved_refund_awaits_retry(): void
    {
        // Delivered, the buyer asked for a refund inside the window, the admin approved it, the B2C payout
        // failed. The admin will retry: confirming now paid the seller, and the retry clawed it back.
        $order = $this->order($this->states()['refund_failed']);
        $this->as(20);

        $res = (new TenantOrders)->confirmReceipt(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(SETTLEMENT_STATUS_HELD, $order->fresh()->settlement_status);
        $this->assertSame(0, DB::table('wallet_transactions')->count(), 'the seller is not paid');
    }

    public function test_nothing_releases_the_seller_s_money_while_a_refund_payout_failed(): void
    {
        $order = $this->order($this->states()['refund_failed']);

        $this->assertNull(app(CommissionService::class)->releaseSettlement($order->load('orderItems.product')));
        $this->assertSame(SETTLEMENT_STATUS_HELD, $order->fresh()->settlement_status);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_delivery_on_a_stale_page_cannot_complete_an_order_cancelled_meanwhile(): void
    {
        // The caretaker's page loaded the order on its way; the owner then cancelled it (refund queued).
        $order = $this->order($this->states()['dispatched']);
        $stale = ProductOrder::find($order->id);
        $this->as(10);
        (new OwnerOrders)->cancel(Request::create('/', 'POST'), $order->id);

        $res = app(DispatchService::class)->markDelivered($stale, 30);

        $this->assertFalse($res['ok']);
        $o = $order->fresh();
        $this->assertSame(ORDER_STATUS_CANCELLED, (int) $o->order_status, 'stays cancelled');
        $this->assertSame(FULFILMENT_DISPATCHED, (int) $o->fulfilment_status);
        $this->assertSame(REFUND_STATUS_REQUESTED, $o->refund_status);
    }

    public function test_dispatch_on_a_stale_page_cannot_move_an_order_whose_refund_was_asked_for(): void
    {
        $order = $this->order($this->states()['paid']);
        $stale = ProductOrder::find($order->id);
        $this->as(20);
        (new TenantOrders)->cancel(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $res = app(DispatchService::class)->markDispatched($stale, 30);

        $this->assertFalse($res['ok']);
        $this->assertSame(FULFILMENT_NONE, (int) $order->fresh()->fulfilment_status);

        // Loaded fresh (the usual case: the page is refreshed), the caretaker is told why, truthfully.
        $res = app(DispatchService::class)->markDispatched($order->fresh(), 30);
        $this->assertStringContainsString('cancelled', $res['message'], 'not "only a paid order"');
    }

    public function test_the_owner_badge_counts_only_open_orders_waiting_for_dispatch(): void
    {
        $paid = $this->states()['paid'];
        $this->order($paid);                                                      // waiting: counts
        $this->order(['order_status' => ORDER_STATUS_COMPLETED] + $paid);         // completed before dispatch existed
        $this->order(['order_status' => ORDER_STATUS_CANCELLED] + $paid);         // cancelled long ago
        $this->order($this->states()['dispatched']);                              // already on its way
        $this->order($this->states()['legacy_completed']);
        $this->order($this->states()['legacy_cancelled']);

        $this->assertSame(1, app(NavBadgeService::class)->forOwner(10)['orders_dispatch']);
    }

    public function test_the_caretaker_sees_a_badge_for_their_own_dispatch_queue_only(): void
    {
        DB::table('owners')->where('id', 1)->update(['caretaker_dispatch_enabled' => 1]);
        $this->order($this->states()['paid']);
        $this->order($this->states()['dispatched']);
        $this->order($this->states()['delivered']);
        $this->order($this->states()['refund_requested']);
        $this->order($this->states()['legacy_completed']);
        $this->order($this->states()['legacy_cancelled']);

        $badges = app(NavBadgeService::class);
        $this->assertSame(2, $badges->forMaintainer(User::find(30))['dispatch'], 'to dispatch + to deliver');
        $this->assertSame(0, $badges->forMaintainer(User::find(31))['dispatch'], 'another property\'s caretaker');

        DB::table('owners')->where('id', 1)->update(['caretaker_dispatch_enabled' => 0]);
        $this->assertSame(0, $badges->forMaintainer(User::find(30))['dispatch'], 'the owner dispatches themselves');
    }

    public function test_the_tenant_sees_a_badge_for_deliveries_waiting_for_confirm_receipt(): void
    {
        $this->order($this->states()['delivered']);       // waiting for them
        $this->order($this->states()['dispatched']);      // not yet
        $this->order($this->states()['released']);        // already confirmed
        $this->order($this->states()['refund_failed']);   // refund in play: no button, no badge

        $this->assertSame(1, app(NavBadgeService::class)->forTenant(1, 20)['orders_to_confirm']);
    }

    public function test_the_confirm_receipt_popup_offers_ordinary_deliveries_and_never_a_failed_refund(): void
    {
        $waiting = $this->order($this->states()['delivered']);
        $failed = $this->order($this->states()['refund_failed']);
        $this->as(20);

        $view = view('tenant.partials.confirm-receipt-modal');
        $view->render();
        $offered = $view->getData()['pendingConfirmOrders']->pluck('id')->all();

        $this->assertSame([$waiting->id], $offered);
    }

    public function test_confirming_an_order_already_confirmed_says_so_and_moves_nothing(): void
    {
        // Confirmed in another tab (or released after the return window), then tapped again from a page
        // still showing the button: the buyer used to read "can't be confirmed right now".
        $order = $this->order($this->states()['released']);
        $this->as(20);

        $res = (new TenantOrders)->confirmReceipt(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertSame(422, $res->getStatusCode(), 'nothing was done by this tap');
        $this->assertTrue($res->getData(true)['already_confirmed']);
        $this->assertStringContainsString('already confirmed', $res->getData(true)['message']);
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\SendOrderStatusNotificationJob::class);
        $this->assertSame(0, DB::table('wallet_transactions')->count());

        // A refusal for another reason is not dressed up as "already confirmed".
        $failed = $this->order($this->states()['refund_failed']);
        $res = (new TenantOrders)->confirmReceipt(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $failed->id);
        $this->assertFalse($res->getData(true)['already_confirmed']);
    }

    public function test_the_confirm_popup_refreshes_the_page_after_a_confirm_and_shows_a_refusal(): void
    {
        // The popup confirmed in the background and left the page under it stale: the order still showed
        // its Confirm receipt button (user 2026-12-26). A refusal reset the button without a word.
        $this->order($this->states()['delivered']);
        $this->as(20);

        $html = view('tenant.partials.confirm-receipt-modal')->render();

        $this->assertStringContainsString('window.location.reload()', $html);
        $this->assertStringContainsString('res.already_confirmed', $html);
        $this->assertStringContainsString('showError(row, (res && res.message)', $html);
        $this->assertStringNotContainsString('&#039;', $html, 'script strings are JSON, not HTML-escaped');
    }

    public function test_only_a_tenant_can_check_out(): void
    {
        foreach ([10 => 'owner', 30 => 'caretaker'] as $userId => $who) {
            $this->as($userId);
            DB::table('users')->where('id', $userId)->update(['owner_user_id' => 10]);
            $request = CheckoutRequest::create('/', 'POST', ['products' => [['id' => 1, 'quantity' => 1]], 'cartTotal' => 1000, 'mpesa_number' => '0712345678']);
            $request->setUserResolver(fn () => User::find($userId));

            $res = (new ProductPaymentController)->checkout($request);

            $this->assertSame(403, $res->getStatusCode(), "the {$who} is refused");
        }
        $this->assertSame(0, ProductOrder::count(), 'no order placed');
    }

    // ── Second layers, each proved on its own ─────────────────────────────────────────────────────

    /** Make the NEXT load of this order see it, then change the row underneath (a concurrent actor). */
    private function meanwhile(int $orderId, array $changes): void
    {
        $done = false;
        ProductOrder::retrieved(function ($o) use (&$done, $orderId, $changes) {
            if (! $done && (int) $o->id === $orderId) {
                $done = true;
                DB::table('product_orders')->where('id', $orderId)->update($changes);
            }
        });
    }

    public function test_a_payment_landing_while_the_buyer_cancels_is_never_overwritten(): void
    {
        $order = $this->order(); // unpaid, no prompt out: cancellable
        $this->meanwhile($order->id, ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD]);
        $this->as(20);

        $res = (new TenantOrders)->cancel(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status, 'the payment stands');
    }

    public function test_a_payment_landing_while_the_owner_cancels_is_never_overwritten(): void
    {
        $order = $this->order();
        $this->meanwhile($order->id, ['payment_status' => ORDER_PAYMENT_STATUS_PAID, 'settlement_status' => SETTLEMENT_STATUS_HELD]);
        $this->as(10);

        $res = (new OwnerOrders)->cancel(Request::create('/', 'POST'), $order->id);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->fresh()->payment_status);
    }

    public function test_two_caretakers_dispatching_at_once_dispatch_it_once(): void
    {
        $order = $this->order($this->states()['paid']);
        $stale = ProductOrder::find($order->id);
        $this->assertTrue(app(DispatchService::class)->markDispatched(ProductOrder::find($order->id), 30)['ok']);

        $this->assertFalse(app(DispatchService::class)->markDispatched($stale, 31)['ok']);
        $this->assertSame(30, (int) $order->fresh()->dispatched_by, 'the first one stands');
    }

    public function test_delivery_on_a_stale_page_cannot_complete_an_order_whose_refund_was_asked_for(): void
    {
        $order = $this->order($this->states()['dispatched']);
        $stale = ProductOrder::find($order->id);
        $this->as(20);
        (new TenantOrders)->requestRefund(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertFalse(app(DispatchService::class)->markDelivered($stale, 30)['ok']);
        $this->assertSame(ORDER_STATUS_PENDING, (int) $order->fresh()->order_status, 'not completed under a pending refund');
    }

    public function test_a_double_tap_on_confirm_receipt_tells_the_owner_once(): void
    {
        // Two taps (or two devices) land together: both see the order held; the other one releases first.
        $order = $this->order($this->states()['delivered']);
        $this->meanwhile($order->id, ['settlement_status' => SETTLEMENT_STATUS_RELEASED]);
        $this->as(20);

        $res = (new TenantOrders)->confirmReceipt(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $this->assertSame(200, $res->getStatusCode(), 'the buyer still gets the thank-you');
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\SendOrderStatusNotificationJob::class);
        $this->assertSame(0, DB::table('wallet_transactions')->count(), 'and nothing more is paid');
    }

    public function test_cancelling_a_paid_order_tells_the_buyer_who_sends_the_refund(): void
    {
        $order = $this->order($this->states()['paid']);
        $this->as(20);

        $res = (new TenantOrders)->cancel(Request::create('/', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $order->id);

        $message = $res->getData(true)['message'];
        $this->assertStringContainsString('our team', $message, 'refunds are sent by our team after review');
        $this->assertStringNotContainsString('owner', $message);
    }

    public function test_the_seller_is_credited_once_however_often_release_is_called(): void
    {
        $order = $this->order($this->states()['delivered'])->load('orderItems.product');
        $cs = app(CommissionService::class);

        $cs->processOrderCommission($order);
        $cs->processOrderCommission($order);

        $this->assertSame(1, DB::table('wallet_transactions')->where('type', 'credit')->count());
        $this->assertEqualsWithDelta(950.0, (float) DB::table('owner_wallets')->where('user_id', 10)->value('balance'), 0.001);
    }

    public function test_holding_again_never_un_releases_an_order_or_re_alerts_the_seller(): void
    {
        $order = $this->order($this->states()['released']);
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'product_order_id' => $order->id, 'transaction_source' => 'marketplace', 'net_amount' => 950, 'type' => 'credit']);

        app(CommissionService::class)->holdOnPayment($order);

        $this->assertSame(SETTLEMENT_STATUS_RELEASED, $order->fresh()->settlement_status);
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\SendSellerDispatchAlertJob::class);
    }

    private function checkoutAsTina(array $products, float $cartTotal)
    {
        Schema::create('mpesa_accounts', function ($t) { $t->id(); $t->unsignedBigInteger('gateway_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->string('slug'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateway_currencies', function ($t) { $t->id(); $t->unsignedBigInteger('gateway_id'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('currency'); $t->decimal('conversion_rate', 8, 2)->default(1); $t->softDeletes(); $t->timestamps(); });
        DB::table('gateways')->insert(['id' => 7, 'slug' => 'no-such-gateway']); // the STK step fails; the order before it is what we check
        DB::table('mpesa_accounts')->insert(['id' => 999, 'gateway_id' => 7]);
        DB::table('gateway_currencies')->insert(['gateway_id' => 7, 'currency' => 'KES', 'conversion_rate' => 1]);
        DB::table('currencies')->insert(['currency_code' => 'KES', 'current_currency' => 'on']);
        config(['settings.centresidence_mpesa_account_id' => 999]);
        $this->as(20);
        $request = CheckoutRequest::create('/', 'POST', ['products' => $products, 'cartTotal' => $cartTotal, 'mpesa_number' => '0712345678']);
        $request->setUserResolver(fn () => User::find(20));
        try {
            return (new ProductPaymentController)->checkout($request);
        } catch (\Throwable $e) {
            return null; // the fake gateway
        }
    }

    public function test_checkout_charges_the_real_prices_whatever_total_the_browser_posts(): void
    {
        $this->checkoutAsTina([['id' => 1, 'quantity' => 2]], 1);

        $order = ProductOrder::first();
        $this->assertNotNull($order);
        $this->assertEqualsWithDelta(2000.0, (float) $order->total, 0.001);
        $this->assertEqualsWithDelta(2000.0, (float) $order->transaction_amount, 0.001);
    }

    public function test_checkout_refuses_a_suspended_shop(): void
    {
        Schema::table('owners', function ($t) { $t->timestamp('marketplace_suspended_at')->nullable(); });
        DB::table('owners')->where('id', 1)->update(['marketplace_suspended_at' => now()]);

        $res = $this->checkoutAsTina([['id' => 1, 'quantity' => 1]], 1000);

        $this->assertFalse((bool) ($res?->getData(true)['success'] ?? true));
        $this->assertSame(0, ProductOrder::count());
    }

    public function test_the_affiliate_marketplace_cut_ends_after_the_commission_window(): void
    {
        DB::table('affiliates')->insert(['id' => 5, 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 5]);
        config(['settings.RECURRING_COMMISSION_MONTHS' => 24]);
        // Their first marketplace commission on this owner was 25 months ago.
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 5, 'owner_id' => 1, 'product' => 'centresidence', 'source' => AFFILIATE_COMMISSION_SOURCE_MARKETPLACE, 'external_ref' => 'old', 'commission_amount' => 5, 'created_at' => now()->subMonths(25), 'period_month' => 1, 'period_year' => 2024]);
        $order = $this->order($this->states()['delivered'], [2 => 1])->load('orderItems.product');

        app(\App\Services\AffiliateCommissionService::class)->handleMarketplaceCommission($order, 100.0);
        $this->assertSame(1, DB::table('affiliate_commissions')->count(), 'nothing new after 24 months');

        DB::table('affiliate_commissions')->update(['created_at' => now()->subMonths(23)]);
        app(\App\Services\AffiliateCommissionService::class)->handleMarketplaceCommission($order, 100.0);
        $this->assertSame(2, DB::table('affiliate_commissions')->count(), 'still earning at 23 months');
    }
}
