<?php

namespace Tests\Feature\Marketplace;

use App\Http\Controllers\ProductController;
use App\Models\OwnerWallet;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Services\CommissionService;
use App\Services\Payment\MpesaB2CService;
use App\Services\Payment\ProductOrderSettler;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Marketplace money sweep (2026-12-26): the open items from the two rechecks. One test per finding; each
 * failed on the code before the fix. Cast as in MarketplaceFixture: owner Olive (user 10, owners.id 1)
 * sells, tenant Tina (user 20, account phone 0712345678) buys, admin (user 1).
 */
class MarketplaceMoneySweepTest extends TestCase
{
    use Concerns\MarketplaceFixture;

    private object $b2c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
        config(['settings.withdrawal_payout_mode' => 'auto_b2c']);
        $this->b2c = new class extends MpesaB2CService {
            public array $phones = [];
            public function __construct() {}
            public function send(string $phone, float $amount, string $remarks = '', string $occasion = '', ?string $reference = null): array
            {
                $this->phones[] = $phone;
                return ['outcome' => self::ACCEPTED, 'success' => true, 'message' => 'ok', 'reference' => $reference];
            }
        };
        $this->app->instance(MpesaB2CService::class, $this->b2c);
    }

    // ── A refund goes back to the number that paid ─────────────────────────────────────────────────

    public function test_a_refund_goes_to_the_number_that_paid_not_the_account_number(): void
    {
        $asked = ['payment_status' => PRODUCT_ORDER_STATUS_REFUND_PENDING, 'settlement_status' => SETTLEMENT_STATUS_HELD, 'refund_status' => REFUND_STATUS_REQUESTED];
        $paidFromAnother = $this->order(['payer_phone' => '0799000111'] + $asked);
        $older = $this->order($asked); // placed before the paying number was kept

        $this->assertTrue(app(CommissionService::class)->approveAndSendRefund($paidFromAnother)['ok']);
        $this->assertTrue(app(CommissionService::class)->approveAndSendRefund($older)['ok']);

        $this->assertSame(['0799000111', '0712345678'], $this->b2c->phones);
    }

    // ── The sale's rates are frozen when the payment arrives ───────────────────────────────────────

    public function test_release_pays_the_rates_in_force_when_the_money_arrived(): void
    {
        DB::table('affiliates')->insert(['id' => 70, 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 70]);
        config(['settings.RECURRING_COMMISSION_MONTHS' => 24]);
        $order = $this->order(['payment_id' => 'ws_1']); // gas 1000: 5% ours, affiliate 10% of ours

        app(ProductOrderSettler::class)->settle($order, 'ws_1', 'RCPT000001'); // paid → held, rates frozen
        $this->assertSame([5.0, 10.0], [(float) DB::table('product_order_items')->value('commission_rate'), (float) DB::table('product_order_items')->value('affiliate_rate')]);

        // Before the buyer confirms: the admin raises the gas rates, the owner's plan now adds a markup, and the
        // owner moves the product to the dearer category.
        DB::table('product_categories')->where('id', 1)->update(['base_commission' => 20, 'affiliate_commission' => 50]);
        DB::table('packages')->where('id', 1)->update(['commission_markup' => 3]);
        DB::table('products')->where('id', 1)->update(['product_category_id' => 2]);

        app(CommissionService::class)->releaseSettlement(ProductOrder::with('orderItems.product')->find($order->id));

        $credit = DB::table('wallet_transactions')->where('type', 'credit')->first();
        $this->assertEqualsWithDelta(50.0, (float) $credit->commission_amount, 0.001, 'still 5% of 1000');
        $this->assertEqualsWithDelta(950.0, (float) OwnerWallet::forUser(10)->balance, 0.001);
        $this->assertEqualsWithDelta(5.0, (float) DB::table('affiliate_commissions')->where('affiliate_id', 70)->sum('commission_amount'), 0.001, '10% of our 50');
    }

    public function test_a_payment_landing_after_cancel_freezes_nothing_and_credits_nobody(): void
    {
        $order = $this->order(['payment_id' => 'ws_2', 'payment_status' => ORDER_PAYMENT_STATUS_CANCELLED, 'order_status' => ORDER_STATUS_CANCELLED]);
        app(ProductOrderSettler::class)->settle($order, 'ws_2', 'RCPT000002');

        $this->assertNull(DB::table('product_order_items')->value('commission_rate'));
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_rates_once_frozen_are_never_frozen_again(): void
    {
        $order = $this->order(['payment_id' => 'ws_3']);
        app(ProductOrderSettler::class)->settle($order, 'ws_3', 'RCPT000003');
        DB::table('product_categories')->where('id', 1)->update(['base_commission' => 20]);

        app(CommissionService::class)->freezeRates(ProductOrder::with('orderItems.product')->find($order->id));

        $this->assertSame(5.0, (float) DB::table('product_order_items')->value('commission_rate'));
    }

    // ── Payout follow-ups (ledger 2026-12-26): the affiliate window is judged at the sale ─────────

    public function test_a_sale_inside_the_affiliate_window_keeps_its_commission_when_released_after_it_closes(): void
    {
        DB::table('affiliates')->insert(['id' => 70, 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->where('id', 1)->update(['affiliate_id' => 70]);
        config(['settings.RECURRING_COMMISSION_MONTHS' => 12]);
        // The affiliate's first marketplace commission from this owner: 11 months and 25 days ago.
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 70, 'owner_id' => 1, 'source' => AFFILIATE_COMMISSION_SOURCE_MARKETPLACE, 'order_id' => 999, 'commission_amount' => 1, 'created_at' => now()->subMonths(11)->subDays(25), 'updated_at' => now()]);

        $inside = $this->order(['payment_id' => 'ws_w1']);
        app(ProductOrderSettler::class)->settle($inside, 'ws_w1', 'RCPT0000W1'); // paid inside the window
        $this->assertNotNull($inside->fresh()->paid_at, 'paid_at is stamped when the money arrives');
        $paidAt = (string) $inside->fresh()->paid_at;

        $this->travel(10)->days(); // the buyer confirms after the window has closed
        app(CommissionService::class)->releaseSettlement(ProductOrder::with('orderItems.product')->find($inside->id));
        $this->assertSame(1, DB::table('affiliate_commissions')->where('order_id', $inside->id)->count(), 'the sale was made inside the window');
        $this->assertSame($paidAt, (string) $inside->fresh()->paid_at, 'release never moves paid_at');
        $row = DB::table('affiliate_commissions')->where('order_id', $inside->id)->first();
        $this->assertSame([(int) now()->format('n'), (int) now()->format('Y')], [(int) $row->period_month, (int) $row->period_year], 'booked to the release month');

        // A sale made after the window closed earns nothing.
        $after = $this->order(['payment_id' => 'ws_w2']);
        app(ProductOrderSettler::class)->settle($after, 'ws_w2', 'RCPT0000W2');
        app(CommissionService::class)->releaseSettlement(ProductOrder::with('orderItems.product')->find($after->id));
        $this->assertSame(0, DB::table('affiliate_commissions')->where('order_id', $after->id)->count());
    }

    public function test_orders_held_at_deploy_are_frozen_at_todays_rates_and_nothing_else_is_touched(): void
    {
        $held     = $this->order(['settlement_status' => SETTLEMENT_STATUS_HELD]);
        $released = $this->order(['settlement_status' => SETTLEMENT_STATUS_RELEASED]);
        $frozen   = $this->order(['settlement_status' => SETTLEMENT_STATUS_HELD]);
        DB::table('product_order_items')->where('product_order_id', $frozen->id)->update(['commission_rate' => 7, 'affiliate_rate' => 3]);

        (require base_path('database/migrations/2026_12_26_000040_marketplace_paid_at_and_held_rates.php'))->up();

        $rates = fn ($o) => array_map('floatval', (array) DB::table('product_order_items')->where('product_order_id', $o->id)->first(['commission_rate', 'affiliate_rate']));
        $this->assertSame(['commission_rate' => 5.0, 'affiliate_rate' => 10.0], $rates($held));
        $this->assertNull(DB::table('product_order_items')->where('product_order_id', $released->id)->value('commission_rate'), 'already paid out: left alone');
        $this->assertSame(['commission_rate' => 7.0, 'affiliate_rate' => 3.0], $rates($frozen), 'already frozen: left alone');
    }

    // ── The tenant's order list ────────────────────────────────────────────────────────────────────

    public function test_the_tenant_order_list_answers_an_ajax_request_with_the_page_not_an_error(): void
    {
        $this->as(20);
        $request = \Illuminate\Http\Request::create('/tenant/product-orders', 'GET');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $this->mock(\App\Services\TenantProductOrderService::class); // not used: the controller builds its own
        $controller = new \App\Http\Controllers\Tenant\ProductOrderController;
        $controller->productOrderService = new class extends \App\Services\TenantProductOrderService {
            public function getAllProductOrders(\Illuminate\Http\Request $request) { return ['pageTitle' => 'x']; }
        };

        $this->assertInstanceOf(\Illuminate\View\View::class, $controller->index($request));
    }

    // ── The plan's listing cap ─────────────────────────────────────────────────────────────────────

    public function test_a_listing_cap_set_by_the_admin_is_enforced_and_0_means_unlimited(): void
    {
        DB::statement('ALTER TABLE packages ADD COLUMN max_marketplace_listings INTEGER DEFAULT 0');
        DB::statement('ALTER TABLE packages ADD COLUMN status INTEGER DEFAULT 1');
        DB::statement("ALTER TABLE packages ADD COLUMN pricing_model VARCHAR DEFAULT 'free'");
        DB::statement('ALTER TABLE packages ADD COLUMN is_trail INTEGER DEFAULT 0');
        $this->as(10); // Olive has 2 products, no live plan → the Free plan's cap
        app()->instance(\App\Services\OwnerStandingService::class, new class extends \App\Services\OwnerStandingService {
            public function __construct() {}
            public function marketplaceBlock(int $ownerUserId): ?string { return null; }
        });

        $this->assertSame([0, 2], ProductController::listingCap(10));

        DB::table('packages')->update(['max_marketplace_listings' => 2]);
        $this->assertTrue($this->createRefused(), 'at the cap: no new listing');
        $store = (new ProductController)->store(\Illuminate\Http\Request::create('/', 'POST', ['name' => 'x']));
        $this->assertStringContainsString('allows 2 listings', (string) $store->getSession()?->get('error'));
        $this->assertSame(3, Product::withTrashed()->count(), 'nothing added');

        // Editing an existing listing is never capped: edit/update only ask whether the shop is open.
        $gate = new \ReflectionMethod(ProductController::class, 'sellingBlockedMessage');
        $gate->setAccessible(true);
        $this->assertNull($gate->invoke(new ProductController));

        // 0 = unlimited again.
        DB::table('packages')->update(['max_marketplace_listings' => 0]);
        $this->assertFalse($this->createRefused());
    }

    private function createRefused(): bool
    {
        session()->forget('error');
        $service = new class extends \App\Services\SubscriptionService {
            public function __construct() {}
            public function getCurrentPlan($userId = null) { return null; }
        };
        $res = (new ProductController)->create($service);

        return $res instanceof \Illuminate\Http\RedirectResponse && str_contains((string) $res->getSession()?->get('error'), 'listings');
    }
}
