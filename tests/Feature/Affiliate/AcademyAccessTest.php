<?php

namespace Tests\Feature\Affiliate;

use App\Http\Controllers\Affiliates\AcademyController;
use App\Models\AcademyModule;
use App\Models\Affiliate;
use App\Models\User;
use App\Services\AcademyAccess;
use App\Services\AffiliateEngagementService;
use Database\Seeders\AcademyOpeningOrderSeeder;
use Database\Seeders\AffiliateAcademySeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The academy opens in two steps: the first modules open the dashboard and a few leads; certification
 * opens everything else, withdrawals included.
 */
class AcademyAccessTest extends TestCase
{
    private const USER = 10, AFF = 4;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.academy_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'academy_sqlite', 'settings' => []]);
        DB::purge('academy_sqlite');
        Model::unguard();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(1); $t->boolean('must_change_password')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('academy_status')->nullable(); $t->timestamp('academy_certified_at')->nullable(); $t->tinyInteger('status')->default(AFFILIATE_STATUS_ACTIVE); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('leads', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('content')->nullable(); $t->string('youtube_url')->nullable(); $t->integer('duration_minutes')->nullable(); $t->integer('module_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('academy_questions', function ($t) { $t->id(); $t->unsignedBigInteger('module_id'); $t->text('question')->nullable(); $t->integer('question_order')->default(0); $t->timestamps(); });
        Schema::create('academy_options', function ($t) { $t->id(); $t->unsignedBigInteger('question_id'); $t->text('option_text')->nullable(); $t->boolean('is_correct')->default(false); $t->timestamps(); });
        Schema::create('affiliate_academy_progress', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('module_id'); $t->integer('attempts')->default(0); $t->integer('score')->nullable(); $t->boolean('needs_review')->default(false); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert(['id' => self::USER, 'first_name' => 'Ada', 'role' => USER_ROLE_AFFILIATE]);
        DB::table('affiliates')->insert(['id' => self::AFF, 'user_id' => self::USER, 'academy_status' => 'not_started']);
        for ($i = 1; $i <= 5; $i++) {
            DB::table('academy_modules')->insert(['id' => $i, 'title' => "Module {$i}", 'module_order' => $i, 'duration_minutes' => 10]);
            DB::table('academy_questions')->insert(['id' => $i, 'module_id' => $i]);
            DB::table('academy_options')->insert(['id' => $i, 'question_id' => $i, 'is_correct' => true]);
        }

        // Stand-ins behind the REAL middleware and its two levels; the real pages need far more schema.
        Route::middleware(['web', 'auth', 'academy.completed:starter'])->get('/t/starter', fn () => 'open');
        Route::middleware(['web', 'auth', 'academy.completed'])->get('/t/certified', fn () => 'open');
    }

    private function affiliate(): Affiliate
    {
        return Affiliate::findOrFail(self::AFF);
    }

    private function access(): AcademyAccess
    {
        return app(AcademyAccess::class);
    }

    private function pass(int ...$modules): void
    {
        foreach ($modules as $id) {
            DB::table('affiliate_academy_progress')->insert(['affiliate_id' => self::AFF, 'module_id' => $id, 'completed_at' => now()]);
        }
    }

    private function leads(int $n, string $status = 'active'): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('leads')->insert(['affiliate_id' => self::USER, 'status' => $status]);
        }
    }

    private function open(string $level): bool
    {
        $r = $this->actingAs(User::findOrFail(self::USER))->get("/t/{$level}");
        if ($r->status() === 302) {
            $r->assertRedirect(route('affiliate.academy.index'));
        }

        return $r->status() === 200;
    }

    public function test_the_first_modules_open_the_dashboard_and_nothing_more(): void
    {
        $this->pass(1, 2);
        $this->assertFalse($this->open('starter'));

        $this->pass(3);
        $this->assertTrue($this->open('starter'));
        $this->assertFalse($this->open('certified'));

        DB::table('affiliates')->update(['academy_status' => 'completed']);
        $this->assertTrue($this->open('certified'));
    }

    public function test_it_has_to_be_the_opening_modules_not_any_three(): void
    {
        $this->pass(1, 3, 4, 5);
        $this->assertFalse($this->open('starter'));
    }

    public function test_the_admin_can_change_or_switch_off_the_early_opening(): void
    {
        $this->pass(1);
        config(['settings.affiliate_starter_modules' => 1]);
        $this->assertTrue($this->open('starter'));

        config(['settings.affiliate_starter_modules' => 0]);
        $this->pass(2, 3);
        $this->assertFalse($this->open('starter'));
        $this->assertSame('academy', AffiliateEngagementService::currentStage($this->affiliate()));
    }

    public function test_someone_already_working_leads_is_not_locked_out_by_a_reorder(): void
    {
        $this->pass(1, 2, 3);
        $this->leads(1);
        DB::table('academy_modules')->where('id', 5)->update(['module_order' => 0]);
        $this->assertTrue($this->open('starter'));
    }

    /** The real routes sit behind the level they're meant to. */
    public function test_money_and_tools_wait_for_certification_and_leads_do_not(): void
    {
        $mw = fn (string $n) => Route::getRoutes()->getByName("affiliate.{$n}")->gatherMiddleware();

        foreach (['dashboard', 'leads', 'leads.create', 'leads.store', 'leads.show', 'leads.setupfree', 'leads.requesttrial', 'action.whatsapp', 'suggestions.mine'] as $n) {
            $this->assertContains('academy.completed:starter', $mw($n), $n);
            $this->assertNotContains('academy.completed', $mw($n), $n);
        }
        foreach (['withdraw', 'commissions.index', 'marketplace.index', 'marketplace.claim', 'marketing-tools', 'materials.index', 'referrals.index', 'team.index', 'leaderboard', 'academy.certificate', 'kb.index'] as $n) {
            $this->assertContains('academy.completed', $mw($n), $n);
        }
    }

    public function test_leads_are_limited_until_certified_whatever_became_of_them(): void
    {
        $this->pass(1, 2, 3);
        $this->leads(2, 'lost');
        $this->assertSame(1, $this->access()->leadsLeft($this->affiliate()));
        $this->leads(1);
        $this->assertSame(0, $this->access()->leadsLeft($this->affiliate()));

        $this->actingAs(User::findOrFail(self::USER));
        $this->get(route('affiliate.leads.create'))->assertRedirect(route('affiliate.leads'))->assertSessionHas('error');
        $this->post(route('affiliate.leads.store'), [])->assertRedirect(route('affiliate.leads'))->assertSessionHas('error');
        $this->assertSame(3, DB::table('leads')->count());

        DB::table('affiliates')->update(['academy_status' => 'completed']);
        $this->assertNull($this->access()->leadsLeft($this->affiliate()));
        $this->actingAs(User::findOrFail(self::USER))->post(route('affiliate.leads.store'), [])->assertSessionHasErrors('company_name'); // past the limit, into the form rules
    }

    public function test_the_nudge_stage_follows_what_is_open(): void
    {
        $stage = fn () => AffiliateEngagementService::currentStage($this->affiliate());

        $this->assertSame('academy', $stage());
        $this->pass(1, 2, 3);
        $this->assertSame('first_lead', $stage());
        $this->leads(1);
        $this->assertSame('certify', $stage());

        DB::table('owners')->insert(['affiliate_id' => self::AFF]);
        $this->assertSame('certify', $stage(), 'earning, but the money cannot be withdrawn yet');

        DB::table('affiliates')->update(['academy_status' => 'completed']);
        $this->assertNull($stage());
        DB::table('owners')->delete();
        $this->assertSame('convert', $stage());
    }

    private function submit(int $module): array
    {
        $this->actingAs(User::findOrFail(self::USER));

        return app(AcademyController::class)
            ->submit(new Request(["question_{$module}" => $module]), AcademyModule::findOrFail($module))->getData();
    }

    public function test_passing_the_last_opening_module_says_the_dashboard_is_open_once(): void
    {
        $this->pass(1);
        $this->assertFalse($this->submit(2)['justOpened']);
        $this->assertTrue($this->submit(3)['justOpened']);
        $this->assertFalse($this->submit(4)['justOpened']);
        $last = $this->submit(5);
        $this->assertFalse($last['justOpened']);
        $this->assertNull($last['nextModule']);
        $this->assertSame('completed', $this->affiliate()->academy_status);
    }

    public function test_the_next_module_skips_ones_already_passed_in_an_older_order(): void
    {
        $this->pass(1, 3, 4);
        $this->assertSame(5, $this->submit(2)['nextModule']->id);
    }

    public function test_the_course_is_reordered_once_keeping_everything_else_in_place(): void
    {
        DB::table('academy_modules')->delete();
        $titles = ['Welcome', 'Product', 'Plans & pricing — Free, Trial, Transaction & Subscription', 'Earnings', 'Finding, qualifying & owning your leads', 'Demo'];
        foreach ($titles as $i => $t) {
            DB::table('academy_modules')->insert(['title' => $t, 'module_order' => $i + 1]);
        }
        $order = fn () => DB::table('academy_modules')->orderBy('module_order')->pluck('title')->all();

        (new AcademyOpeningOrderSeeder())->run();
        $this->assertSame([$titles[0], $titles[2], $titles[4], $titles[1], $titles[3], $titles[5]], $order());

        // An admin's own order afterwards is left alone.
        DB::table('academy_modules')->where('title', $titles[2])->update(['module_order' => 99]);
        (new AcademyOpeningOrderSeeder())->run();
        $this->assertSame($titles[2], $order()[5]);
    }

    public function test_a_full_course_rebuild_also_ends_in_the_opening_order(): void
    {
        $three = fn () => DB::table('academy_modules')->orderBy('module_order')->limit(3)->pluck('title')->map(fn ($t) => strtok($t, ' ,'))->all();

        (new AffiliateAcademySeeder())->run();   // fresh install
        $this->assertSame(['Welcome', 'Plans', 'Finding'], $three());

        config(['settings.affiliate_academy_v6' => null]);
        (new AffiliateAcademySeeder())->run();   // re-baseline of an install already in the opening order
        $this->assertSame(['Welcome', 'Plans', 'Finding'], $three());
    }
}
