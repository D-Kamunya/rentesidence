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

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->softDeletes(); $t->timestamps(); });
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
        Schema::create('wallet_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_wallet_id'); foreach (['gross_amount', 'commission_amount', 'net_amount'] as $c) { $t->decimal($c, 14, 2)->nullable(); } $t->string('transaction_source')->default('rent'); $t->decimal('commission_rate', 5, 2)->nullable(); $t->string('type')->nullable(); $t->text('description')->nullable(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->string('referral_code')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamps(); $t->softDeletes(); });
        // The "Waiting for M-Pesa" tab counts in-flight refunds and referral rewards too (ledger 2026-12-26).
        Schema::create('product_orders', function ($t) { $t->id(); $t->string('refund_status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('referral_payouts', function ($t) { $t->id(); $t->string('status')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->string('phone')->nullable(); $t->integer('status')->default(0); $t->string('settlement_method')->nullable(); $t->string('mpesa_reference')->nullable(); $t->text('notes')->nullable(); $t->timestamp('processed_at')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_commission_payments', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month')->default(1); $t->integer('period_year')->default(2026); foreach (['total_commission_payout', 'new_commission_payout', 'recurring_commission_payout', 'rent_commission_payout', 'marketplace_commission_payout'] as $c) { $t->decimal($c, 14, 2)->default(0); } $t->timestamps(); });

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

        // Third tab: B2C payouts waiting for M-Pesa, badge = how many (ledger 2026-12-26).
        $waiting = route('admin.wallet.payouts-waiting');
        \Illuminate\Support\Facades\DB::table('product_orders')->insert(['refund_status' => REFUND_STATUS_PROCESSING]);
        $html = app(AffiliateWithdrawalController::class)->adminIndex()->render();
        $this->assertMatchesRegularExpression('#<a href="' . preg_quote($waiting, '#') . '" class="adm-tab "[^>]*>\\s*Waiting for M-Pesa\\s*(?:<span[^>]*>\\s*)?<span[^>]*data-n="1"#', $html);
    }

    // ── Balances list + drawer ───────────────────────────────────────────────

    /** Render a tab at ?… exactly as a browser asks for it. */
    private function walletPage(string $tab, array $query = []): \Illuminate\Contracts\View\View
    {
        $this->app->instance('request', Request::create($tab === 'owners' ? route('admin.wallet.commissions') : route('admin.affiliate.withdrawals'), 'GET', $query));
        \Illuminate\Pagination\Paginator::currentPageResolver(fn ($name = 'page') => (int) ($query[$name] ?? 1));
        \Illuminate\Pagination\Paginator::queryStringResolver(fn () => $query);

        return $tab === 'owners' ? app(OwnerWalletController::class)->adminDashboard() : app(AffiliateWithdrawalController::class)->adminIndex();
    }

    private function names(\Illuminate\Contracts\View\View $view): array
    {
        return collect($view->getData()['accounts']->items())->map(fn ($a) => $a->user?->first_name)->all();
    }

    private function owner(string $first, string $last, float $balance, string $phone = '', int $role = USER_ROLE_OWNER): int
    {
        $uid = DB::table('users')->insertGetId(['first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@mail.test', 'contact_number' => $phone, 'role' => $role]);

        return DB::table('owner_wallets')->insertGetId(['user_id' => $uid, 'balance' => $balance]);
    }

    private function affiliate(string $first, float $earned, float $withdrawn = 0, ?string $code = null): int
    {
        $uid = DB::table('users')->insertGetId(['first_name' => $first, 'last_name' => 'Partner', 'email' => strtolower($first) . '@mail.test', 'role' => USER_ROLE_AFFILIATE]);
        $id  = DB::table('affiliates')->insertGetId(['user_id' => $uid, 'referral_code' => $code]);
        if ($earned)    { DB::table('affiliate_commission_payments')->insert(['affiliate_id' => $id, 'total_commission_payout' => $earned]); }
        if ($withdrawn) { DB::table('affiliate_withdrawals')->insert(['affiliate_id' => $id, 'amount' => $withdrawn, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'created_at' => now()]); }

        return $id;
    }

    public function test_owner_balances_are_paged_biggest_first_and_collapsed_until_asked_for(): void
    {
        $this->seedWithdrawals(); // Olive, 500
        foreach (range(1, 20) as $i) { $this->owner("Own{$i}", 'Er', $i); }

        $view = $this->walletPage('owners');
        $this->assertSame(21, $view->getData()['accounts']->total());
        $this->assertCount(15, $view->getData()['accounts']->items());
        $this->assertSame('Olive', $this->names($view)[0]);
        $this->assertStringContainsString('id="accountsBody"  hidden', $view->render());

        $page2 = $this->walletPage('owners', ['accounts' => 2]);
        $this->assertCount(6, $page2->getData()['accounts']->items());
        $this->assertStringNotContainsString('id="accountsBody"  hidden', $page2->render(), 'paging keeps the list open');
        $this->assertSame(1, $page2->getData()['allTransactions']->currentPage(), 'transactions page separately');
        $this->assertEquals(710, $page2->getData()['totalOwnerBalance'], 'totals ignore the page');
    }

    public function test_owner_search_matches_full_name_email_and_phone_in_any_saved_form(): void
    {
        $this->seedWithdrawals();
        $this->owner('Ada', 'Mwangi', 10, '+254712000111');
        $this->owner('Ada', 'Otieno', 20, '0733000222');

        $this->assertSame(['Ada'], $this->names($this->walletPage('owners', ['q' => 'ada mwangi'])));
        $this->assertSame(['Ada'], $this->names($this->walletPage('owners', ['q' => ' mwangi ADA '])));
        $this->assertSame(['Ada'], $this->names($this->walletPage('owners', ['q' => '0712000111'])));
        $this->assertSame(['Ada'], $this->names($this->walletPage('owners', ['q' => '+254733000222'])));
        $this->assertSame(['Olive'], $this->names($this->walletPage('owners', ['q' => 'Olive'])));

        $none = $this->walletPage('owners', ['q' => 'zzz']);
        $this->assertSame([], $this->names($none));
        $this->assertStringContainsString('Nobody matches', $none->render());
        $this->assertEquals(530, $none->getData()['totalOwnerBalance'], 'searching never changes the totals');
        $this->assertCount(3, $this->names($this->walletPage('owners', ['q' => ['x']])), 'tampered search is ignored');
    }

    public function test_empty_non_owner_wallets_stay_hidden_but_money_never_does(): void
    {
        $this->seedWithdrawals();
        $this->owner('Emptyadmin', 'X', 0, '', USER_ROLE_ADMIN);
        $this->owner('Richadmin', 'X', 5, '', USER_ROLE_ADMIN);
        $history = $this->owner('Histadmin', 'X', 0, '', USER_ROLE_ADMIN);
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => $history, 'net_amount' => 1, 'type' => 'credit']);

        $this->assertSame(['Olive', 'Richadmin', 'Histadmin'], $this->names($this->walletPage('owners')));
        $this->assertSame([], $this->names($this->walletPage('owners', ['q' => 'emptyadmin'])), 'search cannot widen the list');
    }

    public function test_affiliate_balances_include_those_who_never_withdrew_and_match_the_commission_service(): void
    {
        $this->seedWithdrawals();                       // Ada: nothing earned, 2 × 50 pending
        $never = $this->affiliate('Never', 300);        // earned, never withdrew: invisible before
        $some  = $this->affiliate('Some', 900, 100, 'CODE77');
        $this->affiliate('Zero', 0);                    // no money at all

        $view = $this->walletPage('affiliates');
        $this->assertSame(['Some', 'Never', 'Ada'], $this->names($view));
        $svc = app(\App\Services\AffiliateCommissionService::class);
        foreach ($view->getData()['accounts'] as $a) {
            $this->assertSame($svc->getAvailableBalance($a->id), (float) $a->balance, "affiliate {$a->id}");
        }
        $this->assertSame(['earned' => 1200.0, 'balance' => 1000.0, 'withdrawn' => 100.0], $view->getData()['totals']);
        $this->assertSame(['Some'], $this->names($this->walletPage('affiliates', ['q' => 'code77'])));
        $this->assertSame(['Never'], $this->names($this->walletPage('affiliates', ['q' => 'never partner'])));
    }

    public function test_both_drawers_answer_in_the_same_shape(): void
    {
        $this->seedWithdrawals();
        DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'gross_amount' => 612, 'net_amount' => 600, 'commission_amount' => 12, 'type' => 'credit', 'description' => 'Rent', 'created_at' => now()]);
        $affiliate = $this->affiliate('Some', 900, 100, 'CODE77');

        $owner = app(OwnerWalletController::class)->adminOwnerSummary(\App\Models\OwnerWallet::find(1))->getData(true)['data'];
        $aff   = app(AffiliateWithdrawalController::class)->affiliateEarnings($affiliate)->getData(true)['data'];

        $this->assertSame(array_keys($owner), array_keys($aff));
        $this->assertSame(['KSh 500.00', 'KSh 600.00', 'KSh 0.00', 'KSh 12.00'], array_column($owner['stats'], 'value'));
        $this->assertStringContainsString('1 withdrawal(s)', $owner['pending']);
        $this->assertSame(route('admin.wallet.owner', 1), $owner['link']['url']);
        $this->assertSame(['KSh 800.00', 'KSh 900.00', 'KSh 100.00'], array_slice(array_column($aff['stats'], 'value'), 0, 3));
        $this->assertNull($aff['pending']);
        $this->assertSame('Approved', $aff['sections'][1]['rows'][0][2]['text'], 'a word, not the raw status code');
        foreach ([$owner, $aff] as $data) {
            foreach ($data['sections'] as $section) {
                foreach ($section['rows'] as $row) { $this->assertCount(count($section['head']), $row); }
            }
        }
    }

    public function test_an_owner_name_cannot_break_or_inject_into_the_payout_buttons(): void
    {
        $this->seedWithdrawals();
        DB::table('users')->where('first_name', 'Olive')->update(['first_name' => "O'Brien');alert(1);//", 'last_name' => '<b>x</b>']);
        $html = $this->walletPage('owners')->render();

        preg_match('/onclick="(triggerMarkPaid[^"]*)"/', $html, $m);
        $js = html_entity_decode($m[1], ENT_QUOTES);             // what the browser actually runs
        $this->assertStringNotContainsString("');alert(1)", $js);
        $this->assertStringContainsString('\\u0027', $js);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function test_the_owner_payout_popup_never_destroys_its_own_button_label(): void
    {
        // Resetting the button with innerHTML deleted #apvConfirmLabel before it was looked up, so
        // "Mark paid" threw on null and the pop-up never opened (owner tab, found 2026-12-20).
        $script = \Illuminate\Support\Str::after(file_get_contents(resource_path('views/admin/wallet/commissions.blade.php')), "@push('script')");

        $this->assertStringNotContainsString('confirmBtn.innerHTML', $script);
        $this->assertLessThan(strpos($script, "\n    closeApprove();"), strpos($script, "getElementById('apvConfirmLabel')"), 'label is looked up before the first reset');
    }

    public function test_a_withdrawal_is_labelled_as_one_not_as_a_marketplace_sale(): void
    {
        $this->seedWithdrawals();
        foreach ([['debit', null, 'marketplace'], ['credit', null, 'marketplace'], ['credit', 200, 'rent'], ['credit', 300, 'token'], ['credit', 400, 'marketplace'], ['refund', -400, 'marketplace']] as $i => [$type, $gross, $source]) {
            DB::table('wallet_transactions')->insert(['owner_wallet_id' => 1, 'gross_amount' => $gross, 'net_amount' => 100, 'type' => $type, 'transaction_source' => $source, 'created_at' => now()->subMinutes($i)]);
        }
        $expected = ['Withdrawal', 'Withdrawal', 'Rent', 'Utility tokens', 'Marketplace', 'Marketplace'];

        foreach ([$this->walletPage('owners')->render(), app(OwnerWalletController::class)->adminOwnerWallet(\App\Models\OwnerWallet::find(1))->render()] as $html) {
            preg_match_all('/source-badge--(\w+)">.*?<\/svg>\s*([^<]+?)\s*<\/span>/s', $html, $m);
            $this->assertSame($expected, $m[2]);
            $this->assertStringContainsString('data-source="withdrawal"', $html);
            $this->assertStringContainsString('<option value="withdrawal">', $html);
        }
        $drawer = app(OwnerWalletController::class)->adminOwnerSummary(\App\Models\OwnerWallet::find(1))->getData(true)['data'];
        $this->assertSame($expected, array_column($drawer['sections'][0]['rows'], 1));
    }

    public function test_the_owner_summary_is_admin_only(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.wallet.owner.summary');
        $this->assertContains('admin', $route->gatherMiddleware());
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
    }

    public function test_sidebar_has_one_withdrawals_entry_with_the_combined_badge(): void
    {
        $sidebar = file_get_contents(resource_path('views/admin/layouts/sidebar.blade.php'));

        $this->assertSame(1, substr_count($sidebar, "route('admin.wallet.commissions')"));
        $this->assertStringNotContainsString("route('admin.affiliate.withdrawals')", $sidebar, 'reached through the tab now');
        $this->assertStringContainsString("(\$navBadges['owner_withdrawals'] ?? 0) + (\$navBadges['affiliate_withdrawals'] ?? 0)", $sidebar);
    }
}
