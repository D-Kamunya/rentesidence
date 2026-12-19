<?php

namespace Tests\Feature\Affiliate;

use App\Http\Controllers\Admin\AffiliateApplicationController;
use App\Http\Controllers\Admin\AffiliateController;
use App\Http\Middleware\Affiliate as AffiliateMiddleware;
use App\Models\Affiliate;
use App\Models\AffiliateApplication;
use App\Models\AffiliateCommission;
use App\Models\Owner;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Services\AffiliateService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Archive / suspend / delete-permanently (fixed 2026-12-19). Before this, "Archive" HARD-deleted the
 * affiliate (the model had no SoftDeletes) and the FKs cascaded their commission ledger away.
 *
 * Rules under test:
 *  - ARCHIVE is a soft delete: hidden from default queries, ALL history kept (commissions, payouts,
 *    withdrawals, owner attribution), money-guarded, restorable;
 *  - SUSPENDED and ARCHIVED affiliates accrue NO new commission (one gate in recordEvent), while
 *    reversals/clawbacks still land; reinstating/restoring earns again from then on;
 *  - DELETE PERMANENTLY only for an archived record with no history; anything with history is refused;
 *  - an archived affiliate who re-applies is never silently revived or duplicated;
 *  - an archived affiliate's login lands on "account closed", a suspended one on "suspended".
 */
class AffiliateArchiveTest extends AffiliateDatabaseTestCase
{
    private const AFF = 1, AFF_USER = 100, OWNER = 10, OWNER_USER = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        config(['settings.RECURRING_COMMISSION_MONTHS' => 24, 'settings.FIRST_TIME_COMMISSION_RATE' => 40, 'settings.RECURRING_COMMISSION_RATE' => 10]);

        Schema::create('users', function ($t) {
            $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable();
            $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable();
            $t->integer('status')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->boolean('must_change_password')->default(0);
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('leads', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_products', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->string('product')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->integer('is_seen')->default(0); $t->timestamps(); });
        Schema::create('affiliate_applications', function ($t) {
            $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('phone')->nullable();
            $t->string('country')->nullable(); $t->string('county')->nullable(); $t->string('town')->nullable(); $t->string('status')->default('pending');
            $t->unsignedBigInteger('converted_user_id')->nullable(); $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->string('source')->nullable();
            $t->timestamps(); $t->softDeletes();
        });

        DB::table('users')->insert([
            ['id' => self::AFF_USER, 'first_name' => 'Ada', 'last_name' => 'Affiliate', 'email' => 'ada@example.test', 'contact_number' => '0711000100', 'role' => USER_ROLE_AFFILIATE],
            ['id' => self::OWNER_USER, 'first_name' => 'Olu', 'last_name' => 'Owner', 'email' => 'olu@example.test', 'contact_number' => '0711000999', 'role' => 1],
        ]);
        DB::table('affiliates')->insert(['id' => self::AFF, 'user_id' => self::AFF_USER, 'referral_code' => 'ADA1', 'status' => AFFILIATE_STATUS_ACTIVE]);
        DB::table('owners')->insert(['id' => self::OWNER, 'user_id' => self::OWNER_USER, 'affiliate_id' => self::AFF]);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function svc(): AffiliateCommissionService
    {
        return app(AffiliateCommissionService::class);
    }

    private function admin(): AffiliateController
    {
        return new AffiliateController();
    }

    private function earn(string $ref, float $amount, int $affiliateId = self::AFF): ?AffiliateCommission
    {
        return $this->svc()->recordEvent([
            'affiliate_id' => $affiliateId, 'owner_id' => self::OWNER, 'source' => AFFILIATE_COMMISSION_SOURCE_RENT,
            'external_ref' => $ref, 'commission_rate' => 0.15, 'commission_amount' => $amount, 'currency' => 'KES',
            'cadence' => 'recurring', 'period_month' => (int) now()->format('n'), 'period_year' => (int) now()->format('Y'),
        ]);
    }

    /** An affiliate with real history and a zero balance: earned 150, all 150 paid out. */
    private function giveSettledHistory(): void
    {
        $this->earn('order-1', 150);
        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => self::AFF, 'amount' => 150, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'phone' => '0711000100', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function newCleanAffiliate(int $id, int $userId, array $extra = []): void
    {
        DB::table('users')->insert(['id' => $userId, 'first_name' => 'Test', 'last_name' => 'Row', 'email' => "t{$userId}@example.test", 'role' => USER_ROLE_AFFILIATE]);
        DB::table('affiliates')->insert($extra + ['id' => $id, 'user_id' => $userId, 'referral_code' => "T{$id}", 'status' => AFFILIATE_STATUS_ACTIVE]);
    }

    // ── archive keeps history ──────────────────────────────────────────────

    public function test_archive_is_a_soft_delete_that_keeps_all_money_history_and_attribution(): void
    {
        $this->giveSettledHistory();

        $this->admin()->destroy(self::AFF);

        $this->assertSame('Affiliate archived. They no longer have access or earn commission. All their history is kept, and you can restore them from the Archived list.', session('success'));
        $this->assertNull(Affiliate::find(self::AFF), 'hidden from default queries');
        $row = Affiliate::withTrashed()->find(self::AFF);
        $this->assertNotNull($row, 'the row still exists');
        $this->assertTrue($row->trashed());
        $this->assertSame(AFFILIATE_STATUS_INACTIVE, (int) $row->status);

        $this->assertSame(1, DB::table('affiliate_commissions')->where('affiliate_id', self::AFF)->count(), 'commission ledger kept');
        $this->assertSame(1, DB::table('affiliate_commission_payments')->where('affiliate_id', self::AFF)->count(), 'payout rollup kept');
        $this->assertSame(1, DB::table('affiliate_withdrawals')->where('affiliate_id', self::AFF)->count(), 'withdrawal still linked');
        $this->assertSame(self::AFF, (int) DB::table('owners')->where('id', self::OWNER)->value('affiliate_id'), 'owner stays attributed');
        $this->assertSame(self::AFF, (int) Owner::find(self::OWNER)->affiliate?->id, 'owner→affiliate still resolves for history');
        $this->assertNotNull(User::find(self::AFF_USER), 'login row kept (lands on "account closed")');
    }

    public function test_archive_is_still_refused_while_money_is_owed(): void
    {
        $this->earn('order-1', 150); // 150 earned, nothing paid

        $this->admin()->destroy(self::AFF);

        $this->assertStringContainsString('unpaid balance', session('error'));
        $this->assertFalse(Affiliate::withTrashed()->find(self::AFF)->trashed());
    }

    public function test_archived_earnings_page_still_opens(): void
    {
        $this->giveSettledHistory();
        $this->admin()->destroy(self::AFF);

        $view = $this->admin()->earnings(self::AFF);

        $this->assertSame(self::AFF, (int) $view->getData()['affiliate']->id);
        $this->assertSame(150.0, (float) $view->getData()['lifetimeEarned']);
    }

    // ── the commission gate ────────────────────────────────────────────────

    public function test_an_active_affiliate_earns(): void
    {
        $this->assertNotNull($this->earn('order-1', 150));
        $this->assertSame(150.0, $this->svc()->getLifeTimeGrossCommissions(self::AFF));
    }

    public function test_a_suspended_affiliate_accrues_no_new_commission(): void
    {
        $this->admin()->suspend(self::AFF);

        $this->assertNull($this->earn('order-1', 150));
        $this->assertSame(0, AffiliateCommission::count());
        $this->assertSame(0.0, $this->svc()->getLifeTimeGrossCommissions(self::AFF));
    }

    public function test_an_archived_affiliate_accrues_no_new_commission(): void
    {
        $this->admin()->destroy(self::AFF); // zero balance → allowed

        $this->assertNull($this->earn('order-1', 150));
        $this->assertSame(0, AffiliateCommission::count());
    }

    public function test_reinstating_earns_again_from_then_on_without_back_pay(): void
    {
        $this->admin()->suspend(self::AFF);
        $this->earn('while-suspended', 100);
        $this->admin()->reinstate(self::AFF);
        $this->earn('after-reinstate', 60);

        $this->assertSame(['after-reinstate'], AffiliateCommission::pluck('external_ref')->all());
        $this->assertSame(60.0, $this->svc()->getLifeTimeGrossCommissions(self::AFF));
    }

    public function test_a_clawback_still_lands_on_a_suspended_affiliate(): void
    {
        $this->earn('order-1', 150);
        $this->admin()->suspend(self::AFF);

        $reversal = $this->earn('order-1-reversal', -150);

        $this->assertNotNull($reversal, 'negative amounts are never gated');
        $this->assertSame(0.0, $this->svc()->getLifeTimeGrossCommissions(self::AFF));
    }

    public function test_a_clawback_still_lands_on_an_archived_affiliate(): void
    {
        $this->giveSettledHistory();         // earned 150, paid 150
        $this->admin()->destroy(self::AFF);

        $this->assertNotNull($this->earn('order-1-reversal', -150));
        $this->assertSame(-150.0, $this->svc()->getAvailableBalance(self::AFF), 'debt recorded against the archived record');
    }

    public function test_a_repeat_of_an_already_recorded_event_still_returns_the_existing_row_after_suspension(): void
    {
        $first = $this->earn('order-1', 150);
        $this->admin()->suspend(self::AFF);

        $this->assertSame($first->id, $this->earn('order-1', 150)?->id, 'idempotency answers before the gate');
    }

    public function test_usage_line_sends_no_bounty_and_records_nothing_while_suspended(): void
    {
        $this->admin()->suspend(self::AFF);

        $this->svc()->handleUsageCommission(self::OWNER_USER, AFFILIATE_COMMISSION_SOURCE_SCREENING, 100, 'screening-1');

        $this->assertSame(0, AffiliateCommission::count());
        $this->assertSame(0, DB::table('notifications')->count(), 'no "first commission" bounty');
    }

    // ── restore ────────────────────────────────────────────────────────────

    public function test_restore_brings_an_archived_affiliate_back_active_with_history(): void
    {
        $this->giveSettledHistory();
        $this->admin()->destroy(self::AFF);

        $this->admin()->restore(self::AFF);

        $aff = Affiliate::find(self::AFF);
        $this->assertNotNull($aff);
        $this->assertSame(AFFILIATE_STATUS_ACTIVE, (int) $aff->status);
        $this->assertSame(150.0, $this->svc()->getLifeTimeGrossCommissions(self::AFF), 'history comes back with them');
        $this->assertNotNull($this->earn('after-restore', 20), 'earns again');
    }

    public function test_restore_is_refused_when_the_login_no_longer_exists(): void
    {
        $this->admin()->destroy(self::AFF);
        User::find(self::AFF_USER)->delete();

        $this->admin()->restore(self::AFF);

        $this->assertStringContainsString('login account no longer exists', session('error'));
        $this->assertTrue(Affiliate::withTrashed()->find(self::AFF)->trashed());
    }

    public function test_restore_only_targets_archived_records(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->admin()->restore(self::AFF); // live, not archived
    }

    // ── delete permanently ─────────────────────────────────────────────────

    public function test_delete_permanently_is_refused_when_there_is_any_history(): void
    {
        $this->giveSettledHistory();
        $this->admin()->destroy(self::AFF);

        $this->admin()->purge(self::AFF);

        $this->assertStringContainsString('commissions', session('error'));
        $this->assertStringContainsString('owners', session('error'));
        $this->assertNotNull(Affiliate::withTrashed()->find(self::AFF), 'stays archived');
        $this->assertSame(1, DB::table('affiliate_commissions')->count());
    }

    /** @dataProvider historyKinds */
    public function test_each_kind_of_history_blocks_a_permanent_delete(string $label, \Closure $make): void
    {
        $this->newCleanAffiliate(5, 500);
        $make();

        $this->assertSame([$label], app(AffiliateService::class)->historyReasons(5, 500));
    }

    public static function historyKinds(): array
    {
        return [
            'commission'  => ['commissions', fn () => DB::table('affiliate_commissions')->insert(['affiliate_id' => 5, 'source' => 'rent', 'external_ref' => 'x', 'period_month' => 1, 'period_year' => 2026])],
            'as recruit'  => ['commissions', fn () => DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'recruit_affiliate_id' => 5, 'source' => 'team_override', 'external_ref' => 'ovr-x', 'period_month' => 1, 'period_year' => 2026])],
            'payout'      => ['payout records', fn () => DB::table('affiliate_commission_payments')->insert(['affiliate_id' => 5, 'period_month' => 1, 'period_year' => 2026])],
            'withdrawal'  => ['withdrawals', fn () => DB::table('affiliate_withdrawals')->insert(['affiliate_id' => 5, 'amount' => 0, 'status' => 3])],
            'owner'       => ['owners', fn () => DB::table('owners')->insert(['user_id' => 9999, 'affiliate_id' => 5, 'deleted_at' => now()])], // soft-deleted owner still counts
            'recruit'     => ['team recruits', fn () => DB::table('affiliates')->insert(['id' => 6, 'user_id' => 600, 'referral_code' => 'R6', 'recruited_by_affiliate_id' => 5])],
            'lead'        => ['leads', fn () => DB::table('leads')->insert(['affiliate_id' => 500])],
        ];
    }

    public function test_delete_permanently_removes_a_clean_archived_record_and_closes_its_login(): void
    {
        $this->newCleanAffiliate(5, 500);
        DB::table('affiliate_products')->insert(['affiliate_id' => 5, 'product' => 'property_management']);
        $this->admin()->destroy(5);

        $this->admin()->purge(5);

        $this->assertSame('Affiliate deleted permanently.', session('success'));
        $this->assertNull(Affiliate::withTrashed()->find(5), 'row is gone for good');
        $this->assertSame(0, DB::table('affiliate_products')->where('affiliate_id', 5)->count());
        $this->assertTrue(User::withTrashed()->find(500)->trashed(), 'standalone login soft-deleted');
        $this->assertNotNull(Affiliate::find(self::AFF), 'nobody else touched');
    }

    public function test_delete_permanently_removes_a_graduates_alias_login_and_never_touches_their_tenant_account(): void
    {
        // Current graduation: a SEPARATE alias login (user 500) linked to the tenant's own account (user 900).
        DB::table('users')->insert(['id' => 900, 'first_name' => 'Tia', 'last_name' => 'Tenant', 'email' => 'tia@example.test', 'role' => USER_ROLE_TENANT]);
        $this->newCleanAffiliate(5, 500, ['origin_tenant_user_id' => 900]);
        $this->admin()->destroy(5);

        $this->admin()->purge(5);

        $this->assertTrue(User::withTrashed()->find(500)->trashed(), 'alias affiliate login closed');
        $tenant = User::find(900);
        $this->assertNotNull($tenant, 'tenant account untouched');
        $this->assertSame(USER_ROLE_TENANT, (int) $tenant->role);
    }

    public function test_delete_permanently_reverts_an_older_shared_login_graduate_to_tenant(): void
    {
        $this->newCleanAffiliate(5, 500, ['origin_tenant_user_id' => 500]); // same login for both roles
        $this->admin()->destroy(5);

        $this->admin()->purge(5);

        $user = User::find(500);
        $this->assertNotNull($user, 'shared login kept');
        $this->assertSame(USER_ROLE_TENANT, (int) $user->role);
    }

    // ── graduation can't bypass an archive ─────────────────────────────────

    public function test_a_tenant_whose_affiliate_account_was_archived_cannot_graduate_into_a_new_one(): void
    {
        DB::table('users')->insert(['id' => 900, 'first_name' => 'Tia', 'last_name' => 'Tenant', 'email' => 'tia@example.test', 'role' => USER_ROLE_TENANT]);
        $this->newCleanAffiliate(5, 500, ['origin_tenant_user_id' => 900]);
        $this->admin()->destroy(5);
        $grad = app(\App\Services\AffiliateGraduationService::class);

        $this->assertTrue($grad->hasGraduated(900), 'the archived account still counts');
        $this->assertTrue($grad->affiliateClosedFor(900));
        $this->assertNull($grad->switchTargetFor(User::find(900)), 'no "Switch to affiliate" into a closed account');

        $again = $grad->graduate(User::find(900));
        $this->assertSame(5, (int) $again->id, 'returns the archived record, creates nothing');
        $this->assertSame(1, Affiliate::withTrashed()->where('origin_tenant_user_id', 900)->count());
        $this->assertSame(2, User::where('role', USER_ROLE_AFFILIATE)->count(), 'no new alias login (only users 100 + 500)');
    }

    // ── "Commission while suspended" setting ───────────────────────────────

    public function test_with_accrual_on_a_suspended_affiliate_keeps_earning_but_an_archived_one_never_does(): void
    {
        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 1]);
        $this->admin()->suspend(self::AFF);

        $this->assertNotNull($this->earn('while-suspended', 100));
        $this->assertSame(100.0, $this->svc()->getAvailableBalance(self::AFF));

        $this->admin()->destroy(self::AFF);
        $this->assertStringContainsString('unpaid balance', session('error'), 'cannot archive until the accrued money is settled');

        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => self::AFF, 'amount' => 100, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'phone' => '0711000100']);
        $this->admin()->destroy(self::AFF);
        $this->assertNull($this->earn('after-archive', 100), 'archived never earns, whatever the setting');
    }

    public function test_with_accrual_on_a_suspended_affiliate_gets_no_first_commission_ping(): void
    {
        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 1]);
        $this->admin()->suspend(self::AFF);

        $this->svc()->handleUsageCommission(self::OWNER_USER, AFFILIATE_COMMISSION_SOURCE_SCREENING, 100, 'screening-1');

        $this->assertSame(1, AffiliateCommission::count(), 'accrued');
        $this->assertSame(0, DB::table('notifications')->count(), 'but no bounty ping to a dashboard they cannot open');
    }

    public function test_the_suspended_page_and_admin_copy_follow_the_setting(): void
    {
        Auth::login(User::find(self::AFF_USER));

        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 1]);
        $page = view('affiliate.suspended', ['closed' => false])->render();
        $this->assertStringContainsString('keeps building in your balance', $page);
        $this->admin()->suspend(self::AFF);
        $this->assertStringContainsString('commission keeps building', session('success'));

        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 0]);
        $page = view('affiliate.suspended', ['closed' => false])->render();
        $this->assertStringContainsString('do not earn new commission while your account is suspended', $page);
        $this->admin()->reinstate(self::AFF);
        $this->assertStringContainsString('earn commission from now on', session('success'));
    }

    public function test_the_commissions_help_article_states_the_current_rule(): void
    {
        // The token renderer reads live plan + marketplace figures for its other tokens.
        Schema::create('packages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->decimal('per_monthly_price', 12, 2)->default(0); $t->decimal('sms_price_per_credit', 8, 2)->nullable(); $t->decimal('commission_markup', 8, 2)->nullable(); $t->integer('max_unit')->nullable(); $t->integer('monthly_sms_credits')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('product_categories', function ($t) { $t->id(); $t->decimal('affiliate_commission', 8, 2)->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSh', 'currency_placement' => 'before', 'current_currency' => 'on']);
        $body = '<p>{{suspension_rule}}</p>';

        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 0]);
        $this->assertStringContainsString('earns no new commission', \App\Services\AcademyContentService::render($body));

        config(['settings.AFFILIATE_SUSPENDED_ACCRUES' => 1]);
        $this->assertStringContainsString('keeps building in the balance', \App\Services\AcademyContentService::render($body));

        $seeded = file_get_contents(base_path('database/seeders/AffiliateKnowledgeBaseSeeder.php'));
        $this->assertStringContainsString('If your account is suspended or closed</h3><p>', $seeded);
        $this->assertStringContainsString('{{suspension_rule}}', $seeded);
    }

    public function test_the_withdrawals_earnings_panel_opens_for_an_archived_affiliate(): void
    {
        $this->giveSettledHistory();
        $this->admin()->destroy(self::AFF);

        $res = app(\App\Http\Controllers\Affiliates\AffiliateWithdrawalController::class)->affiliateEarnings(self::AFF);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('150', $res->getContent());
    }

    public function test_delete_permanently_requires_archiving_first(): void
    {
        $this->newCleanAffiliate(5, 500);

        $this->expectException(ModelNotFoundException::class);
        $this->admin()->purge(5);
    }

    // ── admin list ─────────────────────────────────────────────────────────

    private function listRows(?string $view = null): array
    {
        $request = Request::create('/admin/affiliates', 'GET', array_filter(['view' => $view, 'draw' => 1, 'start' => 0, 'length' => 25]));
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $this->app->instance('request', $request);

        return json_decode(app(AffiliateService::class)->getAllData($request)->getContent(), true)['data'];
    }

    public function test_the_archived_tab_lists_only_archived_with_restore_and_purge_only_when_clean(): void
    {
        $this->giveSettledHistory();
        $this->admin()->destroy(self::AFF);          // has history
        $this->newCleanAffiliate(5, 500);
        $this->admin()->destroy(5);                  // clean
        $this->newCleanAffiliate(7, 700);            // still active

        $active = $this->listRows();
        $this->assertSame(['t700@example.test'], array_column($active, 'email'), 'archived drop out of the working list');

        $archived = collect($this->listRows('archived'))->keyBy('email');
        $this->assertEqualsCanonicalizing(['t500@example.test', 'ada@example.test'], $archived->keys()->all(), 'only archived; the active one is not here');

        $withHistory = $archived['ada@example.test']['status'];
        $this->assertStringContainsString('/affiliates/1/restore', $withHistory);
        $this->assertStringNotContainsString('/purge', $withHistory, 'no permanent delete when there is history');
        $this->assertStringContainsString('History kept', $withHistory);

        $clean = $archived['t500@example.test']['status'];
        $this->assertStringContainsString('/affiliates/5/restore', $clean);
        $this->assertStringContainsString('/affiliates/5/purge', $clean);
    }

    // ── re-application ─────────────────────────────────────────────────────

    public function test_an_archived_affiliate_who_reapplies_is_not_revived_or_duplicated(): void
    {
        $this->admin()->destroy(self::AFF);
        $app = AffiliateApplication::create(['first_name' => 'Ada', 'last_name' => 'Affiliate', 'email' => 'ada@example.test', 'phone' => '0711000100', 'status' => AffiliateApplication::STATUS_PENDING]);

        app(AffiliateApplicationController::class)->approve($app);

        $this->assertStringContainsString('archived affiliate', session('error'));
        $this->assertSame(1, Affiliate::withTrashed()->where('user_id', self::AFF_USER)->count(), 'no second affiliate record');
        $this->assertTrue(Affiliate::withTrashed()->find(self::AFF)->trashed(), 'not silently revived');
        $this->assertSame(AffiliateApplication::STATUS_PENDING, $app->fresh()->status);
    }

    // ── login: suspended vs closed ─────────────────────────────────────────

    private function hitAffiliateArea(bool $json = false)
    {
        Auth::login(User::find(self::AFF_USER));
        $request = Request::create('/affiliate/dashboard', 'GET');
        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }

        return (new AffiliateMiddleware())->handle($request, fn () => response('through'));
    }

    public function test_active_affiliate_passes_the_middleware(): void
    {
        $this->assertSame('through', $this->hitAffiliateArea()->getContent());
    }

    public function test_suspended_and_archived_affiliates_are_stopped_with_the_right_message(): void
    {
        $this->admin()->suspend(self::AFF);
        $this->assertStringContainsString('account/suspended', $this->hitAffiliateArea()->headers->get('Location'));
        $this->assertStringContainsString('suspended', $this->hitAffiliateArea(true)->getContent());

        $this->admin()->reinstate(self::AFF);
        $this->admin()->destroy(self::AFF);
        $this->assertStringContainsString('account/suspended', $this->hitAffiliateArea()->headers->get('Location'));
        $this->assertStringContainsString('closed', $this->hitAffiliateArea(true)->getContent());
    }

    public function test_the_landing_page_says_closed_or_suspended_honestly(): void
    {
        Auth::login(User::find(self::AFF_USER));

        $closed = view('affiliate.suspended', ['closed' => true])->render();
        $this->assertStringContainsString('has been closed', $closed);
        $this->assertStringNotContainsString('temporarily suspended', $closed);

        $suspended = view('affiliate.suspended', ['closed' => false])->render();
        $this->assertStringContainsString('temporarily suspended', $suspended);
        $this->assertStringContainsString('do not earn new commission while your account is suspended', $suspended);
        $this->assertStringNotContainsString('only your access is restricted', $suspended, 'old promise removed');
    }
}
