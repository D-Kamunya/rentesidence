<?php

namespace Tests\Feature\Reminders;

use App\Mail\LifecycleMail;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\AffiliateEngagementService;
use App\Services\OwnerSetupFollowupService;
use App\Services\SupportTicketService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The nudge series itself: who gets chased about what, what the email says and where its button goes.
 * Runs the REAL owner checklist, because the bugs it guards came from the checklist and cadence disagreeing.
 */
class NudgeSeriesTest extends TestCase
{
    private const ADMIN = 1, OWNER = 2, AFFILIATE = 3;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.series_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'series_sqlite']);
        DB::purge('series_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->string('remember_token')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->boolean('must_change_password')->default(false); $t->timestamp('last_login_at')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->string('verify_token')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('rtl')->default(0); $t->tinyInteger('default')->default(0); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->string('deposit_policy', 20)->nullable(); $t->decimal('deposit_policy_value', 12, 2)->nullable(); $t->timestamp('deposit_policy_set_at')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->unsignedInteger('setup_followup_count')->default(0); $t->string('setup_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('academy_status')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('engagement_followup_at')->nullable(); $t->unsignedInteger('engagement_followup_count')->default(0); $t->string('engagement_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('leads', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title'); $t->integer('duration_minutes')->nullable(); $t->integer('module_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('affiliate_academy_progress', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('module_id'); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->decimal('general_rent', 14, 2)->default(0); $t->unsignedTinyInteger('security_deposit_type')->default(0); $t->decimal('security_deposit', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedTinyInteger('status')->nullable(); $t->string('pay_token')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_recurring_settings', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_accounts', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('label', 40)->nullable(); $t->boolean('applies_to_all')->default(true); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_account_property', function ($t) { $t->id(); $t->unsignedBigInteger('mpesa_account_id'); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('owner_user_id'); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('user_tours', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('tour_key'); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();
        \App\Services\DepositPolicyService::flushCache();

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert([
            ['id' => self::ADMIN, 'first_name' => 'Admin', 'last_name' => 'A', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN, 'password' => Hash::make('secret1')],
            ['id' => self::OWNER, 'first_name' => 'Olive', 'last_name' => 'Otieno', 'email' => 'olive@site.test', 'role' => USER_ROLE_OWNER, 'password' => Hash::make('secret1')],
            ['id' => self::AFFILIATE, 'first_name' => 'Ada', 'last_name' => 'Achieng', 'email' => 'ada@site.test', 'role' => USER_ROLE_AFFILIATE, 'password' => Hash::make('secret1')],
        ]);
        DB::table('owners')->insert(['user_id' => self::OWNER, 'welcomed_at' => now()->subDays(30)]);
        DB::table('affiliates')->insert(['id' => 9, 'user_id' => self::AFFILIATE, 'academy_status' => 'in_progress', 'welcomed_at' => now()->subDays(30)]);
        foreach ([1 => 'Meet the product', 2 => 'Finding landlords', 3 => 'Closing'] as $i => $title) {
            DB::table('academy_modules')->insert(['id' => $i, 'title' => $title, 'module_order' => $i, 'duration_minutes' => 45]);
        }
    }

    private function user(int $id): User
    {
        return User::findOrFail($id);
    }

    private function welcome(int $id): SupportTicket
    {
        return app(SupportTicketService::class)->adminStartConversation($this->user($id), $this->user(self::ADMIN), 'Welcome', 'Welcome aboard', false);
    }

    /** Bring the owner up to (and including) the named pieces of setup. */
    private function ownerHas(string ...$done): void
    {
        $rows = [
            'property'  => ['properties', ['id' => 10, 'owner_user_id' => self::OWNER, 'name' => 'Riverside']],
            'units'     => ['property_units', ['property_id' => 10]],
            'tenant'    => ['tenants', ['owner_user_id' => self::OWNER, 'status' => 1]],
            'getpaid'   => ['mpesa_accounts', ['owner_user_id' => self::OWNER, 'status' => ACTIVE]],
            'recurring' => ['invoice_recurring_settings', ['owner_user_id' => self::OWNER]],
            'invoice'   => ['invoices', ['owner_user_id' => self::OWNER]],
        ];
        foreach ($done as $piece) {
            if ($piece === 'deposit') {
                app(\App\Services\DepositPolicyService::class)->apply(self::OWNER, 'none', null);
                continue;
            }
            DB::table($rows[$piece][0])->insert($rows[$piece][1]);
        }
    }

    private function ownerStep(): ?string
    {
        return OwnerSetupFollowupService::nextStep(self::OWNER)['key'] ?? null;
    }

    /** @return LifecycleMail[] */
    private function mails(): array
    {
        return Mail::queued(LifecycleMail::class)->values()->all();
    }

    private function html(LifecycleMail $mail): string
    {
        return view('mail.lifecycle', ['m' => $mail->m])->render();
    }

    // ── Who is chased, and about what ─────────────────────────────────────────

    public function test_an_owner_who_already_bills_is_not_told_setup_is_unfinished(): void
    {
        $this->ownerHas('property', 'units', 'tenant', 'getpaid', 'recurring', 'invoice'); // no deposit rule

        $this->assertNull($this->ownerStep());
        $this->assertFalse(OwnerSetupFollowupService::send($this->user(self::OWNER)));
        $this->assertFalse(OwnerSetupFollowupService::send($this->user(self::OWNER), true));
        $this->assertCount(0, $this->mails());
    }

    public function test_an_owner_who_bills_by_hand_is_not_chased_about_automatic_invoices(): void
    {
        $this->ownerHas('property', 'units', 'deposit', 'tenant', 'getpaid', 'invoice'); // no recurring setting

        $this->assertNull($this->ownerStep());
    }

    public function test_a_billing_owner_with_nowhere_for_the_money_to_land_is_still_told(): void
    {
        $this->ownerHas('property', 'units', 'tenant', 'recurring', 'invoice');
        $this->assertSame('getpaid', $this->ownerStep());
    }

    public function test_the_deposit_rule_is_chased_before_the_first_tenant_and_never_hides_a_later_step(): void
    {
        $this->ownerHas('property', 'units');
        $this->assertSame('deposit', $this->ownerStep());

        $this->ownerHas('tenant');
        $this->assertSame('getpaid', $this->ownerStep());

        $this->ownerHas('getpaid', 'recurring');
        $this->assertSame('transact', $this->ownerStep());
    }

    public function test_steps_are_chased_in_order(): void
    {
        $this->assertSame('property', $this->ownerStep());
        $this->ownerHas('property');
        $this->assertSame('units', $this->ownerStep());
        $this->ownerHas('units', 'deposit');
        $this->assertSame('tenant', $this->ownerStep());
        $this->ownerHas('tenant', 'getpaid');
        // Rent billing turns itself on with each tenant, so the next nudge is the first invoice, not
        // "turn on automatic invoices" (that step exists only for a tenant whose unit has no rent type).
        $this->assertSame('transact', $this->ownerStep());
    }

    // ── Timing ────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: class-string, 1: int, 2: string, 3: string}> */
    public function cadences(): array
    {
        return [
            'owner'     => [OwnerSetupFollowupService::class, self::OWNER, 'owners', 'setup_followup'],
            'affiliate' => [AffiliateEngagementService::class, self::AFFILIATE, 'affiliates', 'engagement_followup'],
        ];
    }

    /** @dataProvider cadences */
    public function test_next_weeks_run_is_not_skipped_when_it_starts_a_few_seconds_earlier(string $service, int $id): void
    {
        $this->travelTo('2026-12-09 10:45:09');
        $this->assertTrue($service::send($this->user($id)));

        $this->travelTo('2026-12-15 23:59:59');
        $this->assertFalse($service::send($this->user($id)), 'six days is too soon');

        $this->travelTo('2026-12-16 10:45:08');
        $this->assertTrue($service::send($this->user($id)));
    }

    /** @dataProvider cadences */
    public function test_three_different_messages_then_silence_until_a_restart(string $service, int $id, string $table, string $col): void
    {
        $this->welcome($id);
        $command = $table === 'owners' ? 'owner:setup-followup' : 'affiliate:engagement-followup';
        $this->travelTo('2026-12-02 10:45:00');
        foreach ([1, 2, 3] as $n) {
            $this->artisan($command);
            $this->travel(7)->days();
        }
        $this->artisan($command);

        $this->assertCount(3, $this->mails(), 'capped at three');
        $this->assertCount(3, array_unique(array_map(fn ($m) => $m->subject, $this->mails())));
        $this->assertCount(3, array_unique(array_map(fn ($m) => $m->m['blocks'][0]['html'], $this->mails())));

        $this->artisan($command, ['--restart' => true, '--yes' => true])->assertSuccessful();
        $this->assertCount(3, $this->mails(), 'a restart sends nothing itself');
        $this->assertSame(0, (int) DB::table($table)->where('user_id', $id)->value($col . '_count'));

        $this->artisan($command);
        $this->assertCount(4, $this->mails());
    }

    public function test_a_restart_leaves_people_still_inside_their_series_alone(): void
    {
        DB::table('owners')->update(['setup_followup_count' => 2, 'setup_followup_step' => 'property']);
        $this->artisan('owner:setup-followup', ['--restart' => true, '--yes' => true]);
        $this->assertSame(2, (int) DB::table('owners')->value('setup_followup_count'));
    }

    // ── What the message says ─────────────────────────────────────────────────

    /** @dataProvider cadences */
    public function test_the_email_names_the_step_opens_it_and_never_asks_for_an_email_reply(string $service, int $id): void
    {
        $ticket = $this->welcome($id);
        $service::send($this->user($id));

        [$mail] = $this->mails();
        $html   = $this->html($mail);
        $this->assertStringNotContainsString('New reply', $mail->subject);
        $this->assertStringNotContainsString('Welcome', $mail->subject);
        $this->assertStringContainsString('href="' . route('next-step') . '"', $html);
        $this->assertStringContainsString(route('support.show', $ticket->id), $html);
        $this->assertStringContainsString(route('password.request'), $html);
        $this->assertStringNotContainsStringIgnoringCase('reply here', $html);

        // In the thread they CAN reply, so there it says so.
        $this->assertStringContainsString('reply here', $ticket->replies()->latest('id')->first()->body);

        // The bell doesn't claim we answered a question they never asked.
        $bell = DB::table('notifications')->where('user_id', $id)->latest('id')->first();
        $this->assertSame($mail->subject, $bell->body);
    }

    public function test_the_email_offers_whatsapp_only_when_a_usable_number_is_set(): void
    {
        $this->assertStringContainsString('name="support_whatsapp"', file_get_contents(resource_path('views/admin/setting/general-setting.blade.php')));

        foreach (['' => false, 'ask us' => false, '0712 345 678' => true] as $number => $shown) {
            DB::table('settings')->updateOrInsert(['option_key' => 'support_whatsapp'], ['option_value' => $number]);
            config(['settings.support_whatsapp' => $number]);
            OwnerSetupFollowupService::send($this->user(self::OWNER), true);
            $html = $this->html(collect($this->mails())->last());

            $this->assertSame($shown, str_contains($html, 'https://wa.me/254712345678?text='), "'$number'");
            $this->assertSame($shown, str_contains($html, 'wa.me'), "'$number'");
            $this->assertStringContainsString('/support/', $html, 'the in-account route is always offered');
        }
    }

    public function test_every_step_has_three_distinct_messages(): void
    {
        $owner = new \ReflectionMethod(OwnerSetupFollowupService::class, 'copy');
        $aff   = new \ReflectionMethod(AffiliateEngagementService::class, 'copy');
        $owner->setAccessible(true);
        $aff->setAccessible(true);

        $series = [];
        foreach (['property', 'units', 'deposit', 'tenant', 'getpaid', 'recurring', 'transact'] as $key) {
            $series[$key] = $owner->invoke(null, ['key' => $key, 'partial' => false]);
        }
        $series['getpaid_partial'] = $owner->invoke(null, ['key' => 'getpaid', 'partial' => true]);
        foreach (['academy', 'first_lead', 'certify', 'convert'] as $stage) {
            $series[$stage] = $aff->invoke(null, $stage, \App\Models\Affiliate::first());
        }

        $subjects = [];
        foreach ($series as $key => $three) {
            $this->assertCount(3, array_unique(array_column($three, 'text')), $key);
            array_push($subjects, ...array_column($three, 'subject'));
            $this->assertStringNotContainsString('Settings', implode(' ', array_column($three, 'text')), $key);
        }
        $this->assertCount(36, array_unique($subjects), 'no two nudges share a subject');
    }

    public function test_an_admins_own_reply_still_emails_as_a_reply_to_the_thread(): void
    {
        $ticket = $this->welcome(self::OWNER);
        app(SupportTicketService::class)->reply($ticket, $this->user(self::ADMIN), 'Here is how.', true);

        $this->assertSame('New reply: Welcome', $this->mails()[0]->subject);
        $this->assertStringContainsString(route('support.show', $ticket->id), $this->html($this->mails()[0]));
    }

    public function test_the_academy_nudge_tells_the_truth_about_what_is_left(): void
    {
        AffiliateEngagementService::send($this->user(self::AFFILIATE));
        $text = $this->mails()[0]->m['blocks'][0]['html'];
        $this->assertStringContainsString('There are 3 modules to do, about 2 hours 15 minutes in all', $text);
        $this->assertStringContainsString('Meet the product', $text);

        DB::table('affiliate_academy_progress')->insert(['affiliate_id' => 9, 'module_id' => 1, 'completed_at' => now()]);
        AffiliateEngagementService::send($this->user(self::AFFILIATE), true);
        $text = $this->mails()[1]->m['blocks'][0]['html'];
        $this->assertStringContainsString('There are 2 modules to do, about 1 hour 30 minutes in all', $text);
        $this->assertStringContainsString('Finding landlords', $text);
    }

    public function test_a_salutation_is_not_used_as_a_first_name(): void
    {
        DB::table('users')->where('id', self::OWNER)->update(['first_name' => 'Mr']);
        OwnerSetupFollowupService::send($this->user(self::OWNER));
        $this->assertStringContainsString('Hi Mr Otieno,', $this->mails()[0]->m['blocks'][0]['html']);
    }

    // ── Where the button goes ─────────────────────────────────────────────────

    public function test_the_owner_button_opens_the_current_step(): void
    {
        $go = fn () => $this->actingAs($this->user(self::OWNER))->get(route('next-step'));

        $go()->assertRedirect(route('owner.property.allProperty'));
        $this->ownerHas('property', 'units');
        $go()->assertRedirect(route('owner.dashboard', ['setup' => 'deposit']));
        $this->ownerHas('deposit', 'tenant');
        $go()->assertRedirect(route('owner.dashboard', ['setup' => 'getpaid']));
        $this->ownerHas('getpaid', 'recurring');
        $go()->assertRedirect(route('owner.invoice.index'));
        $this->ownerHas('invoice');
        $go()->assertRedirect(route('owner.dashboard'));
    }

    public function test_the_affiliate_button_opens_the_current_stage(): void
    {
        $go = fn () => $this->actingAs($this->user(self::AFFILIATE))->get(route('next-step'));

        $go()->assertRedirect(route('affiliate.academy.index'));
        DB::table('affiliates')->update(['academy_status' => 'completed']);
        $go()->assertRedirect(route('affiliate.leads.create'));
        DB::table('leads')->insert(['affiliate_id' => self::AFFILIATE]);
        $go()->assertRedirect(route('affiliate.leads'));
        DB::table('owners')->update(['affiliate_id' => 9]);
        $go()->assertRedirect(route('affiliate.dashboard'));
    }

    public function test_signing_in_from_an_email_link_carries_on_to_it(): void
    {
        $own    = route('support.show', $this->welcome(self::OWNER)->id);
        $others = route('support.show', $this->welcome(self::AFFILIATE)->id);
        $dash   = route('owner.dashboard');

        foreach ([route('next-step') => route('next-step'), $own => $own, $others => $dash, route('profile') => $dash] as $from => $lands) {
            $this->get($from)->assertRedirect(route('login'));
            $this->post(route('login'), ['email' => 'olive@site.test', 'password' => 'secret1'])->assertRedirect($lands);
            auth()->logout();
            session()->flush();
        }
    }

    // ── The dashboard checklist the button lands on ───────────────────────────

    private function checklistHtml(?string $setup): string
    {
        $this->actingAs($this->user(self::OWNER));
        request()->query->set('setup', $setup);
        request()->merge(['setup' => $setup]);

        return view('owner.partials.setup-checklist')->render();
    }

    public function test_the_link_opens_the_form_even_when_the_checklist_was_dismissed(): void
    {
        $this->ownerHas('property', 'units', 'tenant');
        DB::table('user_tours')->insert(['user_id' => self::OWNER, 'tour_key' => 'owner_setup', 'completed_at' => now()]);

        $this->assertStringNotContainsString('id="csSetup"', $this->checklistHtml(null));
        $this->assertStringNotContainsString('id="csSetup"', $this->checklistHtml('property'), 'a finished step does not bring it back');
        $this->assertStringNotContainsString('id="csSetup"', $this->checklistHtml('"><script>'));

        $html = $this->checklistHtml('getpaid');
        $this->assertStringContainsString('id="csMpesa"', $html);
        $this->assertStringContainsString('window.csMpesaToggle ||', $html);
        $this->assertStringContainsString('window.csDepToggle ||', $this->checklistHtml('deposit'));
    }

    public function test_without_the_link_the_form_stays_closed(): void
    {
        $this->ownerHas('property', 'units', 'tenant');
        $html = $this->checklistHtml(null);
        $this->assertStringContainsString('id="csSetup"', $html);
        $this->assertStringNotContainsString('window.csMpesaToggle ||', $html);
    }
}
