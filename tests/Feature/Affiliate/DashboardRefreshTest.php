<?php

namespace Tests\Feature\Affiliate;

use App\Http\Controllers\Affiliates\DashboardController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Affiliate dashboard refresh (2026-12-18) — owner-dashboard pattern: dusk hero, stage-aware
 * journey strip (reusing AffiliateEngagementService::currentStage() so the dashboard and the
 * engagement-nudge emails never disagree), 4-KPI money picture with sparklines, a merged
 * "needs you" card, and the recurring-commission runway. See
 * affiliate-dashboard-refresh-scope.md for the confirmed design decisions.
 *
 * Own isolated sqlite schema (not AffiliateDatabaseTestCase — this needs leads/academy tables
 * that harness doesn't have, and a couple of its columns differ from what the dashboard reads).
 */
class DashboardRefreshTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings' => []]);

        // A bare stand-in for the real affiliate layout (sidebar/nav aren't under test here).
        View::getFinder()->prependLocation(__DIR__ . '/dashboard-views');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('referral_code')->nullable(); $t->string('academy_status')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->string('engagement_followup_step')->nullable(); $t->unsignedInteger('engagement_followup_count')->default(0); $t->timestamp('engagement_followup_at')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamps(); $t->softDeletes(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_commissions', function ($t) {
            $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('source')->nullable(); $t->string('type')->nullable(); $t->decimal('subscription_amount', 14, 2)->default(0);
            $t->unsignedBigInteger('subscription_id')->nullable(); $t->unsignedBigInteger('subscription_payment_id')->nullable(); $t->decimal('commission_amount', 14, 2)->default(0);
            $t->decimal('commission_rate', 8, 4)->default(0); $t->integer('period_month'); $t->integer('period_year');
            $t->timestamps();
        });
        Schema::create('affiliate_commission_payments', function ($t) {
            $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month'); $t->integer('period_year');
            $t->integer('total_new_clients')->default(0); $t->integer('total_recurring_clients')->default(0);
            $t->decimal('total_commission_payout', 14, 2)->default(0); $t->timestamps();
        });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->integer('status'); $t->timestamps(); });
        Schema::create('leads', function ($t) {
            $t->id(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->string('status')->nullable();
            $t->timestamp('ownership_expires_at')->nullable(); $t->timestamp('claimed_at')->nullable();
            $t->timestamp('free_invite_sent_at')->nullable(); $t->timestamp('free_invite_expires_at')->nullable();
            $t->timestamp('free_invite_accepted_at')->nullable(); $t->string('marketplace_status')->nullable();
            $t->string('source')->nullable(); $t->timestamps();
        });
        Schema::create('lead_suggestions', function ($t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->string('status')->nullable(); $t->string('priority')->nullable(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('subscription_orders', function ($t) { $t->id(); $t->unsignedBigInteger('package_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title')->nullable(); $t->integer('duration_minutes')->nullable(); $t->integer('module_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('affiliate_academy_progress', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('module_id')->nullable(); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });

        DB::table('users')->insert(['id' => 10, 'first_name' => 'Amina', 'last_name' => 'Affiliate']);
        DB::table('affiliates')->insert(['id' => 1, 'user_id' => 10, 'referral_code' => 'AMINA10', 'academy_status' => 'completed']);
    }

    private function dashboard(): \Illuminate\Contracts\View\View
    {
        Auth::login(User::find(10));

        return app(DashboardController::class)->dashboard(new Request());
    }

    public function test_the_journey_strip_shows_the_first_lead_stage_when_certified_with_no_leads(): void
    {
        $html = $this->dashboard()->render();

        $this->assertStringContainsString('class="afd-journey mb-4"', $html);
        $this->assertStringContainsString('Add your first landlord', $html);
        $this->assertStringContainsString('Add my first lead', $html);
    }

    public function test_at_the_lead_limit_the_buttons_lead_to_the_academy_not_a_closed_form(): void
    {
        $form = 'href="' . route('affiliate.leads.create') . '"';
        $leadsPage = fn () => view('affiliate.leads.index', [
            'leads' => new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10), 'leadSummary' => (object) [],
            'suggestionCounts' => collect(), 'totalSuggestions' => 0, 'urgentSuggestions' => 0, 'leadsWithSuggestions' => 0,
            'leadsLeft' => app(\App\Services\AcademyAccess::class)->leadsLeft(Auth::user()->affiliate),
        ])->render();
        DB::table('affiliates')->update(['academy_status' => 'in_progress']);
        DB::table('academy_modules')->insert(['id' => 1, 'title' => 'Welcome']);

        foreach ([1, 2] as $i) {
            DB::table('leads')->insert(['affiliate_id' => 10, 'status' => 'active', 'created_at' => now()]);
        }
        $this->assertStringContainsString($form, $this->dashboard()->render());
        $this->assertStringContainsString($form, $leadsPage());

        DB::table('leads')->insert(['affiliate_id' => 10, 'status' => 'active', 'created_at' => now()]);
        foreach ([$this->dashboard()->render(), $leadsPage()] as $html) {
            $this->assertStringNotContainsString($form, $html);
            $this->assertStringContainsString('Finish the academy</a>', $html);
        }

        DB::table('affiliates')->update(['academy_status' => 'completed']);
        $this->assertStringContainsString($form, $this->dashboard()->render()); // certified: no limit
    }

    public function test_the_journey_strip_hides_once_the_affiliate_has_a_real_win(): void
    {
        DB::table('owners')->insert(['id' => 1, 'user_id' => 20, 'affiliate_id' => 1]);

        $html = $this->dashboard()->render();

        // The CSS for .afd-journey lives in the page's always-present <style> block, so check for
        // the rendered markup (its exact class attribute), not the bare string.
        $this->assertStringNotContainsString('class="afd-journey mb-4"', $html);
    }

    public function test_the_referral_link_chip_uses_the_same_url_the_marketing_tools_page_builds(): void
    {
        $html = $this->dashboard()->render();

        $this->assertStringContainsString(route('frontend', ['referral' => 'AMINA10']) . '#contact-us', $html);
    }

    public function test_the_four_kpis_render_with_live_figures(): void
    {
        DB::table('affiliate_commissions')->insert([
            ['affiliate_id' => 1, 'owner_id' => 1, 'source' => AFFILIATE_COMMISSION_SOURCE_SUBSCRIPTION, 'type' => NEW_CLIENT, 'commission_amount' => 500, 'commission_rate' => 10, 'period_month' => now()->format('n'), 'period_year' => now()->format('Y'), 'created_at' => now()],
        ]);
        DB::table('leads')->insert(['id' => 1, 'affiliate_id' => 10, 'status' => 'active', 'created_at' => now()]);
        DB::table('owners')->insert(['id' => 1, 'user_id' => 20, 'affiliate_id' => 1]);

        $html = $this->dashboard()->render();

        $this->assertStringContainsString('Ksh 500.00', $html); // total earned this month
        $this->assertStringContainsString('In the pipeline', $html);
        $this->assertStringContainsString('My network', $html);
    }

    public function test_the_leaderboard_rank_chip_only_shows_inside_the_top_ten(): void
    {
        // 11 OTHER affiliates each out-earn affiliate 1 → rank 12, must stay hidden.
        for ($i = 2; $i <= 12; $i++) {
            DB::table('affiliates')->insert(['id' => $i, 'user_id' => 100 + $i, 'referral_code' => "R{$i}"]); // live rows (prod FK)
            DB::table('affiliate_commissions')->insert(['affiliate_id' => $i, 'commission_amount' => 10000, 'period_month' => 1, 'period_year' => 2026]);
        }
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'commission_amount' => 100, 'period_month' => 1, 'period_year' => 2026]);

        $html = $this->dashboard()->render();
        $this->assertStringNotContainsString('on the leaderboard', $html);
    }

    /**
     * Spotted while rebuilding this page: AffiliateCommission::owner() returns the Owner model,
     * which has no 'name' of its own (that's on the related user) — so "Recent Commissions" had
     * been showing "N/A" for every owner, always, in production. Fixed in the same pass.
     */
    public function test_recent_commissions_show_the_owners_real_name_not_na(): void
    {
        DB::table('users')->insert(['id' => 20, 'first_name' => 'Juma', 'last_name' => 'Owner']);
        DB::table('owners')->insert(['id' => 1, 'user_id' => 20, 'affiliate_id' => 1]);
        DB::table('affiliate_commissions')->insert([
            'affiliate_id' => 1, 'owner_id' => 1, 'source' => AFFILIATE_COMMISSION_SOURCE_RENT,
            'type' => NEW_CLIENT, 'commission_amount' => 60, 'commission_rate' => 0.15,
            'period_month' => now()->format('n'), 'period_year' => now()->format('Y'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->dashboard()->render();

        $this->assertStringContainsString('Juma Owner', $html);
    }

    /**
     * Regression: subscription_id holds the PACKAGE id, but the relation read a subscription ORDER by
     * it — so the "Subscription" column showed an unrelated order's plan. It must show the plan of
     * the order actually paid (subscription_payment_id).
     */
    public function test_recent_commissions_show_the_plan_of_the_order_actually_paid(): void
    {
        DB::table('packages')->insert([['id' => 2, 'name' => 'Starter'], ['id' => 3, 'name' => 'Growth']]);
        DB::table('subscription_orders')->insert([['id' => 3, 'package_id' => 2], ['id' => 38, 'package_id' => 3]]);
        DB::table('affiliate_commissions')->insert([
            'affiliate_id' => 1, 'source' => AFFILIATE_COMMISSION_SOURCE_SUBSCRIPTION, 'type' => NEW_CLIENT,
            'subscription_id' => 3, 'subscription_payment_id' => 38, // package 3, paid on order #38
            'commission_amount' => 400, 'commission_rate' => 40,
            'period_month' => now()->format('n'), 'period_year' => now()->format('Y'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->dashboard()->render();

        $this->assertStringContainsString('Growth', $html);
        $this->assertStringNotContainsString('Starter', $html);
    }

    public function test_the_leaderboard_rank_chip_shows_when_inside_the_top_ten(): void
    {
        DB::table('affiliates')->insert(['id' => 2, 'user_id' => 102, 'referral_code' => 'R2']);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 2, 'commission_amount' => 50, 'period_month' => 1, 'period_year' => 2026]);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'commission_amount' => 10000, 'period_month' => 1, 'period_year' => 2026]);

        $html = $this->dashboard()->render();
        $this->assertStringContainsString('#1 on the leaderboard', $html);
    }

    /** Team program: team income never lifts a leaderboard rank, and its rows read as "Team". */
    public function test_team_override_income_does_not_lift_the_rank_and_renders_as_team(): void
    {
        $now = ['period_month' => (int) now()->format('n'), 'period_year' => (int) now()->format('Y'), 'created_at' => now()];
        DB::table('affiliates')->insert(['id' => 2, 'user_id' => 102, 'referral_code' => 'R2']);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 2, 'source' => 'rent', 'commission_amount' => 500] + $now);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'source' => 'rent', 'commission_amount' => 100] + $now);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'source' => AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE, 'commission_amount' => 900] + $now);

        $html = $this->dashboard()->render();

        $this->assertStringContainsString('#2 on the leaderboard', $html); // 100 own sales < 500, despite 900 team income
        $this->assertStringContainsString('comm-badge--team', $html);
        $this->assertStringContainsString('Team · partner', $html);
    }

    /** An ARCHIVED affiliate who out-earned you no longer counts above you (matches the Leaderboard page). */
    public function test_an_archived_affiliate_does_not_count_towards_the_rank(): void
    {
        $now = ['period_month' => (int) now()->format('n'), 'period_year' => (int) now()->format('Y'), 'created_at' => now()];
        DB::table('affiliates')->insert(['id' => 2, 'user_id' => 102, 'referral_code' => 'R2']);
        DB::table('affiliates')->insert(['id' => 3, 'user_id' => 103, 'referral_code' => 'R3', 'deleted_at' => now()]); // archived
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 2, 'source' => 'rent', 'commission_amount' => 500] + $now);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 3, 'source' => 'rent', 'commission_amount' => 900] + $now);
        DB::table('affiliate_commissions')->insert(['affiliate_id' => 1, 'source' => 'rent', 'commission_amount' => 100] + $now);

        $html = $this->dashboard()->render();

        $this->assertStringContainsString('#2 on the leaderboard', $html); // only the live #2 is above; the archived 900 is not
    }
}
