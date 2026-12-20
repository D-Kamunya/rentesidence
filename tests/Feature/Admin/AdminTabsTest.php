<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\SupportController;
use App\Http\Controllers\Affiliates\AffiliateWithdrawalController;
use App\Http\Controllers\Owner\OwnerWalletController;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Admin tabs: the support inbox split by account type, and the owner + affiliate withdrawal pages
 * joined under one menu entry. Counts must match the list they sit above, and switching tabs must
 * never drop the other filters.
 */
class AdminTabsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tabs_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'tabs_sqlite']);
        DB::purge('tabs_sqlite');
        Model::unguard();
        View::getFinder()->prependLocation(dirname(__DIR__) . '/Affiliate/dashboard-views');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();
    }

    private function ticket(string $name, ?int $role, string $status, bool $adminUnread = false): SupportTicket
    {
        $id = DB::table('users')->insertGetId(['first_name' => $name, 'last_name' => 'Test', 'email' => strtolower($name) . '@example.test', 'role' => $role]);

        return SupportTicket::create(['requester_user_id' => $id, 'requester_role' => $role, 'subject' => "Welcome {$name}", 'status' => $status, 'admin_unread' => $adminUnread, 'last_reply_at' => now()]);
    }

    private function inbox(array $query = [])
    {
        $request = Request::create('/admin/support', 'GET', $query);
        $this->app->instance('request', $request);

        return app(SupportController::class)->index($request);
    }

    private function seedInbox(): void
    {
        $this->ticket('Olive', USER_ROLE_OWNER, 'open', true);
        $this->ticket('Oscar', USER_ROLE_OWNER, 'answered');
        $this->ticket('Orla', USER_ROLE_OWNER, 'closed', true);      // closed never counts as waiting
        $this->ticket('Ada', USER_ROLE_AFFILIATE, 'answered');
        $this->ticket('Abel', USER_ROLE_AFFILIATE, 'open', true);
        $this->ticket('Tina', USER_ROLE_TENANT, 'resolved');
        $this->ticket('Nora', null, 'answered');                     // no stored role → All only
    }

    private function subjects($view): array
    {
        return collect($view->getData()['tickets']->items())->pluck('subject')->sort()->values()->all();
    }

    public function test_each_tab_lists_only_that_account_type(): void
    {
        $this->seedInbox();

        $this->assertCount(7, $this->subjects($this->inbox()));
        $this->assertSame(['Welcome Olive', 'Welcome Orla', 'Welcome Oscar'], $this->subjects($this->inbox(['role' => 'owners'])));
        $this->assertSame(['Welcome Abel', 'Welcome Ada'], $this->subjects($this->inbox(['role' => 'affiliates'])));
        $this->assertSame(['Welcome Tina'], $this->subjects($this->inbox(['role' => 'tenants'])));
        $this->assertSame([], $this->subjects($this->inbox(['role' => 'finance-partners'])));
    }

    public function test_tab_combines_with_status_and_search_and_status_counts_follow_the_tab(): void
    {
        $this->seedInbox();

        $view = $this->inbox(['role' => 'owners', 'status' => 'answered']);
        $this->assertSame(['Welcome Oscar'], $this->subjects($view));
        $this->assertSame(['open' => 1, 'answered' => 1, 'resolved' => 0, 'closed' => 1], $view->getData()['counts']);

        $this->assertSame(['Welcome Ada'], $this->subjects($this->inbox(['role' => 'affiliates', 'search' => 'ada@example'])));
        $this->assertSame([], $this->subjects($this->inbox(['role' => 'tenants', 'search' => 'ada@example'])));
    }

    public function test_tab_totals_and_waiting_badges(): void
    {
        $this->seedInbox();
        $tabs = $this->inbox()->getData()['roleTabs'];

        $this->assertSame(7, $tabs['']['total']);
        $this->assertSame(2, $tabs['']['waiting']);
        $this->assertSame(app(\App\Services\SupportTicketService::class)->adminOpenCount(), $tabs['']['waiting'], 'same number as the sidebar badge');
        $this->assertSame([3, 1], [$tabs['owners']['total'], $tabs['owners']['waiting']]);
        $this->assertSame([2, 1], [$tabs['affiliates']['total'], $tabs['affiliates']['waiting']]);
        $this->assertArrayNotHasKey('maintainers', $tabs);

        $this->ticket('Moses', USER_ROLE_MAINTAINER, 'open', true);
        $this->assertSame(1, $this->inbox()->getData()['roleTabs']['maintainers']['total']);
    }

    public function test_unknown_or_tampered_filters_fall_back_to_all(): void
    {
        $this->seedInbox();
        foreach (['nonsense', '4', ['owners']] as $bad) {
            $view = $this->inbox(['role' => $bad]);
            $this->assertNull($view->getData()['roleTab']);
            $this->assertCount(7, $this->subjects($view));
        }
        $this->assertCount(7, $this->subjects($this->inbox(['status' => ['open'], 'search' => ['x']])));
    }

    public function test_inbox_links_keep_the_other_filters(): void
    {
        $this->seedInbox();
        $html = $this->inbox(['role' => 'owners', 'status' => 'answered'])->render();

        $this->assertStringContainsString(e(route('admin.support.index', ['role' => 'affiliates', 'status' => 'answered'])), $html);
        $this->assertStringContainsString(e(route('admin.support.index', ['role' => 'owners', 'status' => 'closed'])), $html);
        $this->assertStringContainsString('name="role" value="owners"', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertStringContainsString('Welcome Oscar', $html);
        $this->assertStringNotContainsString('Welcome Ada', $html);
    }

    public function test_pagination_stays_inside_the_tab(): void
    {
        foreach (range(1, 21) as $i) {
            $this->ticket('Owner' . $i, USER_ROLE_OWNER, 'answered');
        }
        $this->assertStringContainsString('role=owners', $this->inbox(['role' => 'owners'])->getData()['tickets']->nextPageUrl());
    }

    private function seedWithdrawals(): void
    {
        Schema::create('owner_wallets', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->decimal('balance', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('withdrawal_requests', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); $t->decimal('amount', 14, 2); $t->string('phone')->nullable(); $t->string('status')->default('pending'); $t->timestamp('processed_at')->nullable(); $t->string('mpesa_reference')->nullable(); $t->timestamps(); });
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); foreach (['gross_amount', 'commission_amount', 'net_amount'] as $c) { $t->decimal($c, 14, 2)->default(0); } $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->string('referral_code')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamps(); $t->softDeletes(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->string('phone')->nullable(); $t->integer('status')->default(0); $t->string('settlement_method')->nullable(); $t->string('mpesa_reference')->nullable(); $t->text('notes')->nullable(); $t->timestamp('processed_at')->nullable(); $t->timestamps(); });

        $owner = DB::table('users')->insertGetId(['first_name' => 'Olive', 'last_name' => 'Owner', 'role' => USER_ROLE_OWNER]);
        $aff   = DB::table('users')->insertGetId(['first_name' => 'Ada', 'last_name' => 'Affiliate', 'role' => USER_ROLE_AFFILIATE]);
        DB::table('owner_wallets')->insert(['id' => 1, 'user_id' => $owner, 'balance' => 500]);
        DB::table('affiliates')->insert(['id' => 1, 'user_id' => $aff]);
        DB::table('withdrawal_requests')->insert(['owner_wallet_id' => 1, 'amount' => 100, 'phone' => '+254700000001', 'status' => 'pending', 'created_at' => now()]);
        foreach ([1, 2] as $i) {
            DB::table('affiliate_withdrawals')->insert(['affiliate_id' => 1, 'amount' => 50, 'phone' => '+254700000002', 'status' => AFFILIATE_WITHDRAWAL_PENDING, 'created_at' => now()]);
        }
    }

    public function test_both_withdrawal_pages_carry_the_same_tabs_with_the_right_one_active(): void
    {
        $this->seedWithdrawals();
        $owners     = route('admin.wallet.commissions');
        $affiliates = route('admin.affiliate.withdrawals');

        $html = app(OwnerWalletController::class)->adminDashboard()->render();
        $this->assertStringContainsString('<a href="' . $owners . '" class="adm-tab is-active"', $html);
        $this->assertStringContainsString('<a href="' . $affiliates . '" class="adm-tab "', $html);
        $this->assertStringContainsString('data-n="1"', $html);
        $this->assertStringContainsString('data-n="2"', $html);

        $html = app(AffiliateWithdrawalController::class)->adminIndex()->render();
        $this->assertStringContainsString('<a href="' . $affiliates . '" class="adm-tab is-active"', $html);
        $this->assertStringContainsString('<a href="' . $owners . '" class="adm-tab "', $html);
    }

    public function test_sidebar_has_one_withdrawals_entry_with_the_combined_badge(): void
    {
        $sidebar = file_get_contents(resource_path('views/admin/layouts/sidebar.blade.php'));

        $this->assertSame(1, substr_count($sidebar, "route('admin.wallet.commissions')"));
        $this->assertStringNotContainsString("route('admin.affiliate.withdrawals')", $sidebar, 'reached through the tab now');
        $this->assertStringContainsString("(\$navBadges['owner_withdrawals'] ?? 0) + (\$navBadges['affiliate_withdrawals'] ?? 0)", $sidebar);
    }
}
