<?php

namespace Tests\Feature\Owner;

use App\Http\Middleware\EnforceOwnerStanding;
use App\Models\Owner;
use App\Models\User;
use App\Services\MarketplaceSuspensionService;
use App\Services\OwnerStandingNotifier;
use App\Services\OwnerStandingService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Lapsed plan → grace → pause (decided 2026-12-05) and the admin marketplace suspension.
 * One source of truth (OwnerStandingService); every gate asks it.
 */
class OwnerStandingTest extends TestCase
{
    private const OWNER = 10;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.standing_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'standing_sqlite']);
        DB::purge('standing_sqlite');
        config(['settings' => ['owner_lapse_grace_days' => 5]]);
        \Illuminate\Database\Eloquent\Model::unguard();
        OwnerStandingService::forget();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->tinyInteger('role')->default(1); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('name'); $t->string('pricing_model'); $t->tinyInteger('type')->default(2); $t->integer('max_unit')->default(0); $t->decimal('monthly_price', 10, 2)->default(0); $t->tinyInteger('status')->default(1); $t->tinyInteger('is_trail')->default(0); $t->tinyInteger('is_default')->default(0); $t->integer('max_maintainer')->default(0); $t->integer('max_property')->default(0); $t->integer('max_tenant')->default(0); $t->integer('max_invoice')->default(0); $t->integer('max_auto_invoice')->default(0); $t->tinyInteger('ticket_support')->default(1); $t->tinyInteger('notice_support')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->tinyInteger('package_type')->default(2); $t->integer('quantity')->default(0); $t->tinyInteger('status')->default(1); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->tinyInteger('status')->default(1); $t->decimal('general_rent', 12, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('standing', 10)->default('active'); $t->dateTime('standing_cycle')->nullable();
            $t->dateTime('lapse_grace_notified_at')->nullable(); $t->dateTime('lapse_midgrace_notified_at')->nullable(); $t->dateTime('lapse_paused_notified_at')->nullable();
            $t->dateTime('marketplace_suspended_at')->nullable(); $t->string('marketplace_suspended_reason', 500)->nullable(); $t->unsignedBigInteger('marketplace_suspended_by')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('marketplace_suspensions', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('action', 12); $t->string('reason', 500)->nullable(); $t->unsignedBigInteger('admin_user_id')->nullable(); $t->timestamps(); });

        DB::table('packages')->insert([
            ['id' => 1, 'name' => 'Free', 'pricing_model' => 'free', 'max_unit' => 30, 'monthly_price' => 0],
            ['id' => 2, 'name' => 'Growth', 'pricing_model' => 'subscription', 'max_unit' => 100, 'monthly_price' => 4000],
            ['id' => 3, 'name' => 'Business', 'pricing_model' => 'subscription', 'max_unit' => 200, 'monthly_price' => 7600],
        ]);
        DB::table('users')->insert(['id' => self::OWNER, 'first_name' => 'Ann', 'email' => 'ann@example.test', 'contact_number' => '0712345678', 'role' => USER_ROLE_OWNER]);
        DB::table('users')->insert(['id' => 1, 'first_name' => 'Admin', 'role' => USER_ROLE_ADMIN]);
        DB::table('owners')->insert(['user_id' => self::OWNER]);
    }

    protected function tearDown(): void
    {
        OwnerStandingService::forget();
        Mockery::close();
        parent::tearDown();
    }

    private function units(int $n): void
    {
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => self::OWNER, 'name' => 'Block A']);
        DB::table('property_units')->insert(array_fill(0, $n, ['property_id' => 1]));
    }

    private function plan(string $endDate, int $status = ACTIVE): void
    {
        DB::table('owner_packages')->insert(['user_id' => self::OWNER, 'package_id' => 2, 'name' => 'Growth', 'pricing_model' => 'subscription',
            'status' => $status, 'end_date' => $endDate, 'updated_at' => now()]);
    }

    private function svc(): OwnerStandingService
    {
        OwnerStandingService::forget();
        return app(OwnerStandingService::class);
    }

    // ── States ────────────────────────────────────────────────────────────────────────────────

    public function test_a_live_plan_is_active(): void
    {
        $this->units(80);
        $this->plan(now()->addDays(10)->toDateTimeString());
        $this->assertSame('active', $this->svc()->state(self::OWNER));
    }

    public function test_a_lapsed_owner_within_the_free_cap_stays_active_on_free_terms(): void
    {
        $this->units(20);
        $this->plan(now()->subDays(30)->toDateTimeString());
        $this->assertSame('active', $this->svc()->state(self::OWNER));
        $this->assertTrue((bool) effectiveOwnerPackage(self::OWNER)?->is_lapsed_free_terms);
    }

    public function test_over_the_cap_a_lapse_gives_grace_on_the_lapsed_plans_terms(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(2)->toDateTimeString());

        $s = $this->svc()->standing(self::OWNER);
        $this->assertSame('grace', $s['state']);
        $this->assertSame(4, $s['days_left']); // ended at the end of 2 days ago + 5 days
        $terms = effectiveOwnerPackage(self::OWNER);
        $this->assertTrue((bool) $terms?->is_in_grace);
        $this->assertSame('Growth', $terms->name);
    }

    public function test_after_grace_the_account_pauses_and_limits_drop_to_zero(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(6)->toDateTimeString());

        $this->assertSame('paused', $this->svc()->state(self::OWNER));
        $this->assertNull(effectiveOwnerPackage(self::OWNER));
    }

    public function test_grace_length_is_the_admin_setting(): void
    {
        config(['settings' => ['owner_lapse_grace_days' => 10]]);
        $this->units(80);
        $this->plan(now()->subDays(6)->toDateTimeString());
        $this->assertSame('grace', $this->svc()->state(self::OWNER));
    }

    public function test_renewing_ends_the_pause_at_once(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());
        $this->assertSame('paused', $this->svc()->state(self::OWNER));

        $this->plan(now()->addDays(30)->toDateTimeString());
        $this->assertSame('active', $this->svc()->state(self::OWNER));
    }

    public function test_a_cancelled_plan_lapses_from_the_cancellation(): void
    {
        $this->units(80);
        DB::table('owner_packages')->insert(['user_id' => self::OWNER, 'name' => 'Growth', 'pricing_model' => 'subscription',
            'status' => DEACTIVATE, 'end_date' => now()->addDays(20), 'updated_at' => now()->subDays(8)]);
        $this->assertSame('paused', $this->svc()->state(self::OWNER));
    }

    public function test_an_owner_who_never_had_a_plan_is_paused_straight_away_once_over_the_free_cap(): void
    {
        // Within the cap: Free terms, active.
        $this->units(30);
        $this->assertSame('active', $this->svc()->state(self::OWNER));

        // Over it with no plan ever (legacy / admin-made): paused at once, no grace, reason says why.
        DB::table('property_units')->insert(['property_id' => 1, 'created_at' => now()->subDays(40)]);
        $s = $this->svc()->standing(self::OWNER);
        $this->assertSame('paused', $s['state']);
        $this->assertSame(OwnerStandingService::REASON_OVER_FREE_CAP, $s['reason']);
        $this->assertNull($s['plan']);
        $this->assertNull(effectiveOwnerPackage(self::OWNER));

        // Choosing any plan lifts it.
        $this->plan(now()->addDays(30)->toDateTimeString());
        $this->assertSame('active', $this->svc()->state(self::OWNER));
    }

    public function test_the_sweep_finds_and_messages_a_never_had_a_plan_owner_over_the_cap_once(): void
    {
        $this->units(31);
        $notifier = Mockery::mock(OwnerStandingNotifier::class);
        $notifier->shouldReceive('paused')->once()
            ->withArgs(fn ($user, $s) => (int) $user->id === self::OWNER && $s['reason'] === OwnerStandingService::REASON_OVER_FREE_CAP);
        $this->app->instance(OwnerStandingNotifier::class, $notifier);

        Artisan::call('owner:standing');
        Artisan::call('owner:standing'); // never twice
        $this->assertSame('paused', DB::table('owners')->where('user_id', self::OWNER)->value('standing'));
    }

    public function test_a_lapsed_plan_still_reports_the_lapsed_reason(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(10)->toDateTimeString());
        $this->assertSame(OwnerStandingService::REASON_LAPSED, $this->svc()->standing(self::OWNER)['reason']);
    }

    // ── The HTTP gate (allow-list) ────────────────────────────────────────────────────────────

    private function hit(string $routeName, string $method = 'POST')
    {
        $u = User::find(self::OWNER);
        $this->be($u);
        $request = Request::create('/x', $method);
        $request->setRouteResolver(fn () => (new Route($method, 'x', []))->name($routeName));
        OwnerStandingService::forget();
        return (new EnforceOwnerStanding())->handle($request, fn () => response('passed'));
    }

    public function test_a_paused_owner_is_blocked_from_new_activity_but_not_from_what_keeps_running(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());

        foreach (['owner.invoice.store', 'owner.property.unit.store', 'owner.tenant.store', 'owner.tenant.applications.assign',
                  'owner.agreement.send', 'owner.products.store', 'sms-mail.sms.send', 'owner.listing.store',
                  'owner.booking.instant-book.toggle', 'owner.maintainer.store', 'owner.something-built-later'] as $blocked) {
            $this->assertSame(302, $this->hit($blocked)->getStatusCode(), "$blocked should be blocked");
        }
        foreach (['owner.invoice.payment.status', 'owner.wallet.withdraw', 'owner.ticket.reply', 'owner.noticeboard.store',
                  'owner.maintenance-request.status.change', 'owner.devices.tariff.update', 'owner.tenant.deposit-settlement.store',
                  'owner.productOrder.confirmRefund', 'owner.setting.gateway.store', 'owner.infra-bill.pay', 'owner.terms.accept'] as $open) {
            $this->assertSame('passed', $this->hit($open)->getContent(), "$open should stay open");
        }
        $this->assertSame('passed', $this->hit('owner.invoice.index', 'GET')->getContent(), 'reads always pass');
    }

    public function test_grace_blocks_nothing(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(1)->toDateTimeString());
        $this->assertSame('passed', $this->hit('owner.invoice.store')->getContent());
    }

    public function test_a_blocked_ajax_write_gets_423_with_the_renew_link(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());
        $this->be(User::find(self::OWNER));
        $request = Request::create('/x', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $request->setRouteResolver(fn () => (new Route('POST', 'x', []))->name('owner.invoice.store'));
        $res = (new EnforceOwnerStanding())->handle($request, fn () => response('passed'));
        $this->assertSame(423, $res->getStatusCode());
        $this->assertStringContainsString('paused', $res->getData(true)['message']);
    }

    // ── The daily job: each message exactly once per lapse ────────────────────────────────────

    private function notifier()
    {
        $m = Mockery::mock(OwnerStandingNotifier::class);
        $this->app->instance(OwnerStandingNotifier::class, $m);
        return $m;
    }

    public function test_grace_start_mid_grace_and_pause_are_each_sent_once(): void
    {
        $this->units(80);
        $this->plan(now()->subDay()->toDateTimeString()); // 5-day grace, 5 days left (ends tonight + 5)
        $n = $this->notifier();
        $n->shouldReceive('graceStarted')->once();
        $n->shouldReceive('graceMidway')->once();
        $n->shouldReceive('paused')->once();

        Artisan::call('owner:standing');
        Artisan::call('owner:standing'); // same day again → nothing new
        $this->assertSame('grace', Owner::where('user_id', self::OWNER)->value('standing'));

        $this->travel(3)->days();   // 2 days left → mid-grace
        Artisan::call('owner:standing');
        Artisan::call('owner:standing');

        $this->travel(4)->days();   // grace over → paused
        Artisan::call('owner:standing');
        Artisan::call('owner:standing');
        $this->assertSame('paused', Owner::where('user_id', self::OWNER)->value('standing'));
    }

    public function test_renewal_resets_the_cycle_so_a_later_lapse_messages_again(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());
        $n = $this->notifier();
        $n->shouldReceive('paused')->twice();

        Artisan::call('owner:standing');
        $this->plan(now()->addDays(2)->toDateTimeString()); // renewed for a short plan
        Artisan::call('owner:standing');
        $this->assertNull(Owner::where('user_id', self::OWNER)->value('standing_cycle'));
        $this->assertSame('active', Owner::where('user_id', self::OWNER)->value('standing'));

        $this->travel(12)->days(); // lapses again, grace over
        $n->shouldReceive('graceStarted')->never();
        Artisan::call('owner:standing');
    }

    public function test_a_late_detected_pause_sends_only_the_pause(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(30)->toDateTimeString());
        $n = $this->notifier();
        $n->shouldReceive('paused')->once();
        $n->shouldReceive('graceStarted')->never();
        $n->shouldReceive('graceMidway')->never();
        Artisan::call('owner:standing');
        Artisan::call('owner:standing');
        $this->assertNotNull(Owner::where('user_id', self::OWNER)->value('lapse_paused_notified_at'));
    }

    // ── Marketplace gate + admin suspension ───────────────────────────────────────────────────

    public function test_marketplace_block_reasons(): void
    {
        $this->units(10);
        $this->assertNull($this->svc()->marketplaceBlock(self::OWNER));

        DB::table('owners')->where('user_id', self::OWNER)->update(['marketplace_suspended_at' => now()]);
        $this->assertSame('suspended', $this->svc()->marketplaceBlock(self::OWNER));
    }

    public function test_a_paused_owners_marketplace_is_closed_and_reopens_on_renewal(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());
        $this->assertSame('paused', $this->svc()->marketplaceBlock(self::OWNER));

        $this->plan(now()->addDays(30)->toDateTimeString());
        $this->assertNull($this->svc()->marketplaceBlock(self::OWNER));
    }

    public function test_a_suspension_survives_renewal_and_is_audited(): void
    {
        $this->units(80);
        $this->plan(now()->addDays(30)->toDateTimeString());
        $n = $this->notifier();
        $n->shouldReceive('marketplaceSuspended')->once()->withArgs(fn ($u, $reason) => $reason === 'Selling counterfeit goods');
        $n->shouldReceive('marketplaceLifted')->once();

        app(MarketplaceSuspensionService::class)->suspend(self::OWNER, 'Selling counterfeit goods', 1);
        $this->assertSame('suspended', $this->svc()->marketplaceBlock(self::OWNER)); // live plan doesn't lift it

        app(MarketplaceSuspensionService::class)->lift(self::OWNER, 1, 'Resolved after review');
        $this->assertNull($this->svc()->marketplaceBlock(self::OWNER));
        $this->assertSame(['suspended', 'lifted'], DB::table('marketplace_suspensions')->orderBy('id')->pluck('action')->all());
        $this->assertSame(1, (int) DB::table('marketplace_suspensions')->value('admin_user_id'));
    }

    // ── Lists + value guide ───────────────────────────────────────────────────────────────────

    public function test_paused_owner_ids_query_follows_the_snapshot(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(20)->toDateTimeString());
        $this->assertSame([], DB::table('owners')->whereIn('user_id', OwnerStandingService::pausedOwnerIdsQuery())->pluck('user_id')->all());

        $this->svc()->refreshSnapshot(self::OWNER);
        $this->assertSame([self::OWNER], DB::table('owners')->whereIn('user_id', OwnerStandingService::pausedOwnerIdsQuery())->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_value_guide_compares_transaction_with_the_cheapest_fitting_subscription(): void
    {
        $this->units(80);
        DB::table('tenants')->insert(array_fill(0, 40, ['owner_user_id' => self::OWNER, 'status' => TENANT_STATUS_ACTIVE, 'general_rent' => 10000]));

        $g = $this->svc()->valueGuide(self::OWNER);
        $this->assertSame(80, $g['units']);
        $this->assertEquals(400000.0, $g['rent_roll']);
        $this->assertEquals(4000.0, $g['transaction']);   // 1% of 400,000
        $this->assertSame('Growth', $g['subscription']['name']); // 100-unit plan fits 80
        $this->assertSame('either', $g['cheaper']);

        DB::table('tenants')->update(['general_rent' => 5000]);
        $this->assertSame('transaction', $this->svc()->valueGuide(self::OWNER)['cheaper']);
    }

    public function test_the_advisor_stays_quiet_while_the_plan_is_lapsed(): void
    {
        $this->units(80);
        $this->plan(now()->subDays(2)->toDateTimeString()); // grace
        $this->assertSame([], app(\App\Services\OwnerAdvisor\OwnerAdvisorService::class)->suggestionsFor(self::OWNER));

        $this->plan(now()->subDays(20)->toDateTimeString()); // a newer row, still lapsed → paused
        DB::table('owner_packages')->where('end_date', '>', now()->subDays(3))->delete();
        $this->assertSame([], app(\App\Services\OwnerAdvisor\OwnerAdvisorService::class)->suggestionsFor(self::OWNER));
    }

    // ── Captured demand → renewal nudge ──────────────────────────────────────────────────────

    private function demandTable(): void
    {
        Schema::create('vacancy_notify_requests', function ($t) {
            $t->id(); $t->string('name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable();
            $t->string('scope_type', 20)->default('general'); $t->unsignedBigInteger('scope_owner_user_id')->nullable(); $t->unsignedBigInteger('scope_property_id')->nullable();
            $t->string('area_city')->nullable(); $t->string('area_state')->nullable();
            $t->unsignedBigInteger('converted_user_id')->nullable(); $t->timestamp('converted_at')->nullable(); $t->timestamp('notified_at')->nullable();
            $t->timestamps();
        });
    }

    private function capture(array $row, $at): void
    {
        DB::table('vacancy_notify_requests')->insert($row + ['created_at' => $at, 'updated_at' => $at]);
    }

    public function test_captured_demand_counts_distinct_people_since_the_pause_per_property(): void
    {
        $this->demandTable();
        $this->units(80);                                                        // property 1 "Block A"
        DB::table('properties')->insert(['id' => 2, 'owner_user_id' => self::OWNER, 'name' => 'Riverside']);
        DB::table('properties')->insert(['id' => 3, 'owner_user_id' => 99, 'name' => 'Someone else']);
        $since = now()->subDays(3);

        $this->capture(['email' => 'a@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDay());
        $this->capture(['email' => 'A@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subHours(2)); // same person twice
        $this->capture(['contact_number' => '0711000000', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDay());
        $this->capture(['email' => 'b@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 2], now()->subDay());
        $this->capture(['email' => 'c@x.test', 'scope_type' => 'owner', 'scope_owner_user_id' => self::OWNER], now()->subDay());       // all-properties page
        $this->capture(['email' => 'old@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDays(10)); // before the pause
        $this->capture(['email' => 'z@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 3], now()->subDay()); // forged owner on another's property
        $this->capture(['email' => 'g@x.test', 'scope_type' => 'general'], now()->subDay());

        $d = $this->svc()->capturedDemand(self::OWNER, $since);
        $this->assertSame(4, $d['total']); // a, 0711…, b, c
        $this->assertSame([['name' => 'Block A', 'count' => 2], ['name' => 'Riverside', 'count' => 1]], $d['properties']);
    }

    public function test_captured_demand_is_zero_without_captures_or_table(): void
    {
        $this->assertSame(['total' => 0, 'properties' => [], 'applications' => 0], $this->svc()->capturedDemand(self::OWNER, now()->subDays(3)));
        $this->demandTable();
        $this->units(80);
        $this->assertSame(0, $this->svc()->capturedDemand(self::OWNER, now()->subDays(3))['total']);
    }

    public function test_notify_ignores_a_forged_owner_id_and_takes_the_owner_from_the_property(): void
    {
        $this->demandTable();
        $this->units(10);
        DB::table('users')->insert(['id' => 99, 'first_name' => 'Other', 'role' => USER_ROLE_OWNER]);

        $post = fn (array $in) => app(\App\Http\Controllers\Storefront\VacancyStorefrontController::class)
            ->notify(Request::create('/storefront/notify', 'POST', $in));
        $post(['email' => 'p@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => 99, 'scope_property_id' => 1]);
        $post(['email' => 'q@x.test', 'scope_type' => 'owner', 'scope_owner_user_id' => 1]);   // the admin, not an owner
        $post(['email' => 'r@x.test', 'scope_type' => 'property', 'scope_property_id' => 555]); // no such property

        $rows = DB::table('vacancy_notify_requests')->orderBy('id')->get(['scope_type', 'scope_owner_user_id', 'scope_property_id']);
        $this->assertCount(3, $rows);
        $this->assertEquals(['property', self::OWNER, 1], array_values((array) $rows[0]));
        $this->assertEquals(['general', null, null], array_values((array) $rows[1]));
        $this->assertEquals(['general', null, null], array_values((array) $rows[2]));
    }

    public function test_the_paused_card_shows_the_captured_demand_nudge(): void
    {
        $this->demandTable();
        $this->units(80);
        $this->plan(now()->subDays(10)->toDateTimeString()); // paused since ~4 days ago
        $this->capture(['email' => 'a@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDay());
        $this->capture(['email' => 'b@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDay());
        $this->capture(['email' => 'early@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1], now()->subDays(8)); // in grace

        $this->actingAs(User::find(self::OWNER));
        OwnerStandingService::forget();
        $html = view('owner.partials.standing-card')->render();
        $this->assertStringContainsString('2 people asked about homes at your properties while you were paused', $html);
        $this->assertStringContainsString('Block A', $html);
    }

    public function test_the_paused_card_has_no_nudge_without_demand(): void
    {
        $this->demandTable();
        $this->units(80);
        $this->plan(now()->subDays(10)->toDateTimeString());
        $this->actingAs(User::find(self::OWNER));
        OwnerStandingService::forget();
        $html = view('owner.partials.standing-card')->render();
        $this->assertStringContainsString('Your account is paused', $html);
        $this->assertStringNotContainsString('while you were paused', $html);
    }
}
