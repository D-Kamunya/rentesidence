<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Affiliates\AffiliateWithdrawalController;
use App\Http\Controllers\Owner\OwnerWalletController;
use App\Mail\LifecycleMail;
use App\Mail\UserEmailVerification;
use App\Mail\WelcomeMail;
use App\Models\User;
use App\Services\AffiliateService;
use App\Services\OwnerSetupFollowupService;
use App\Services\UserEmailVerifyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Email confirmation, for everyone it touches: it never keeps anyone out, it only holds back taking money out.
 * (It used to come before signing in: in November 2026, 13 of 24 website sign-ups never got past it.)
 */
class EmailConfirmationTest extends TestCase
{
    private const EMAIL = 'wanjiku@mailbox.co.ke';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.signup_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'signup_sqlite', 'mail.status' => 1, 'mail.mailers.smtp.username' => 'x']);
        $this->confirmation(true);
        DB::purge('signup_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->string('remember_token')->nullable(); $t->string('verify_token')->nullable(); $t->string('otp')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->timestamp('last_login_at')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->boolean('must_change_password')->default(false); $t->string('date_of_birth')->nullable(); $t->string('nid_number')->nullable(); $t->string('terms_accepted_version')->nullable(); $t->timestamp('terms_accepted_at')->nullable(); $t->timestamp('otp_expire')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->integer('status')->default(1); $t->string('print_name')->nullable(); $t->string('print_address')->nullable(); $t->string('print_contact')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->unsignedInteger('setup_followup_count')->default(0); $t->string('setup_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); foreach (['referral_code', 'country', 'county', 'town', 'academy_status'] as $c) { $t->string($c)->nullable(); } $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->integer('status')->default(AFFILIATE_STATUS_ACTIVE); $t->timestamp('welcomed_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('pricing_model')->nullable(); $t->integer('status')->default(1); $t->integer('is_trail')->default(0); $t->integer('is_default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); foreach (['title', 'slug', 'image', 'url', 'key', 'secret'] as $c) { $t->string($c)->nullable(); } $t->integer('status')->nullable(); $t->integer('mode')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateway_currencies', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('currency')->nullable(); $t->decimal('conversion_rate', 12, 2)->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        foreach (['invoice_types' => ['tax'], 'maintenance_issues' => [], 'ticket_topics' => [], 'kyc_configs' => ['details', 'is_both', 'tenant_id']] as $table => $extra) {
            Schema::create($table, function ($t) use ($extra) { $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('status')->default(1); $t->boolean('is_default')->default(false); foreach ($extra as $c) { $t->string($c)->nullable(); } $t->softDeletes(); $t->timestamps(); });
        }
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mail_histories', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); foreach (['host', 'email', 'subject', 'message', 'error'] as $c) { $t->text($c)->nullable(); } $t->integer('status')->nullable(); $t->dateTime('date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('email_templates', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('category')->nullable(); $t->string('subject')->nullable(); $t->text('body')->nullable(); $t->integer('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('password_resets', function ($t) { $t->string('email'); $t->string('token'); $t->timestamp('created_at')->nullable(); });
        Schema::create('owner_wallets', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->decimal('balance', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->string('phone')->nullable(); $t->string('settlement_method')->nullable(); $t->integer('status')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_commission_payments', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month')->nullable(); $t->integer('period_year')->nullable(); $t->decimal('total_commission_payout', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('affiliate_applications', function ($t) { $t->id(); foreach (['first_name', 'last_name', 'email', 'phone', 'country', 'county', 'town', 'status'] as $c) { $t->string($c)->nullable(); } $t->unsignedBigInteger('converted_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('origin_type')->nullable(); $t->unsignedBigInteger('origin_id')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert(['id' => 1, 'first_name' => 'Admin', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN, 'password' => Hash::make('secret12')]);
    }

    private function confirmation(bool $on): void
    {
        config(['settings' => ['send_email_status' => 1, 'email_verification_status' => $on ? 1 : 0, 'support_whatsapp' => '0712345678']]);
    }

    private function signUp(array $with = [])
    {
        $r = $this->post(route('owner.register.store'), array_merge([
            'first_name' => 'Wanjiku', 'last_name' => 'Kamau', 'contact_number' => '0712000111', 'email' => self::EMAIL,
            'password' => 'secret12', 'password_confirmation' => 'secret12',
        ], $with));
        return $r;
    }

    private function owner(): User
    {
        return User::where('email', self::EMAIL)->firstOrFail();
    }

    private function confirmLink(): string
    {
        return route('user.email.verified', $this->owner()->verify_token);
    }

    /** Make the follow-up due, whatever was sent before. */
    private function due(): void
    {
        DB::table('owners')->update(['welcomed_at' => now()->subDays(30), 'setup_followup_at' => now()->subDays(8)]);
    }

    private function confirm(): UserEmailVerifyService
    {
        return app(UserEmailVerifyService::class);
    }

    private function person(int $role, array $with = []): User
    {
        $id = DB::table('users')->insertGetId($with + ['first_name' => 'Ada', 'last_name' => 'A', 'email' => self::EMAIL, 'contact_number' => '0712000111', 'password' => Hash::make('secret12'),
            'role' => $role, 'status' => USER_STATUS_ACTIVE, 'verify_token' => 'tok' . $role, 'terms_accepted_version' => '1.0']);
        if ($role === USER_ROLE_OWNER) {
            DB::table('owners')->insert(['user_id' => $id]);
        } elseif ($role === USER_ROLE_AFFILIATE) {
            DB::table('affiliates')->insert(['user_id' => $id, 'academy_status' => 'completed']);
        }

        return User::withTrashed()->findOrFail($id);
    }

    private function signIn(string $password = 'secret12')
    {
        return $this->post(route('login'), ['email' => self::EMAIL, 'password' => $password]);
    }

    /** What the real withdrawal code answers (its pages' own middleware needs far more schema). */
    private function withdraw(User $user, string $controller): ?string
    {
        $this->actingAs($user->fresh());

        return app($controller)->withdraw(new Request(['amount' => 100, 'phone' => '712345678']))->getData(true)['error'] ?? null;
    }

    private function reminder(User $user): string
    {
        $this->actingAs($user->fresh());

        return trim(view('common.partials.confirm-email')->render());
    }

    // ── Signing up ─────────────────────────────────────────────────────────────

    public function test_a_new_owner_is_in_at_once_and_gets_one_email_with_the_link(): void
    {
        // The terms page is their first page, and the only one that can report the sign-up to the ads.
        $this->signUp()->assertSessionHasNoErrors()->assertRedirect(route('owner.terms.show'))->assertSessionHas('fb_complete_registration');

        $this->assertAuthenticatedAs($this->owner());
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
        $this->assertNull($this->owner()->email_verified_at);
        $this->assertNotNull($this->owner()->last_login_at);
        Mail::assertSent(UserEmailVerification::class, 1);
        Mail::assertNotSent(WelcomeMail::class);
        $html = view('mail.email-verification', ['content' => ['message' => 'Hi', 'user' => $this->owner()]])->render();
        $this->assertStringContainsString($this->confirmLink(), $html);
    }

    public function test_the_terms_page_reports_the_sign_up_to_the_ads_once(): void
    {
        config(['app.url' => 'https://centresidence.com']);
        $this->actingAs($this->person(USER_ROLE_OWNER));
        $url = 'https://centresidence.com' . route('owner.terms.show', [], false);

        $this->withSession(['fb_complete_registration' => true])->get($url)->assertOk()->assertSee('CompleteRegistration');
        session()->forget('fb_complete_registration');
        $this->get($url)->assertOk()->assertDontSee('fbq');
    }

    public function test_with_confirmation_switched_off_nothing_is_asked_or_held_back(): void
    {
        $this->confirmation(false);
        $this->signUp()->assertRedirect(route('owner.terms.show'));

        $this->assertAuthenticatedAs($this->owner());
        $this->assertNotNull($this->owner()->email_verified_at);
        Mail::assertSent(WelcomeMail::class, 1);
        Mail::assertNotSent(UserEmailVerification::class);
        $this->assertSame('', $this->reminder($this->owner()));

        // Someone who was already unconfirmed when it was switched off isn't held back either.
        DB::table('users')->where('email', self::EMAIL)->update(['email_verified_at' => null]);
        $this->assertFalse($this->confirm()->needsConfirming($this->owner()));
    }

    public function test_nobody_is_asked_to_confirm_while_email_sending_is_off(): void
    {
        config(['settings' => ['send_email_status' => 0, 'email_verification_status' => 1]]);
        $this->signUp();
        $this->assertFalse($this->confirm()->needsConfirming($this->owner())); // the link could never reach them
        Mail::assertNothingSent();
    }

    public function test_a_bad_sign_up_creates_nothing(): void
    {
        $this->signUp(['password_confirmation' => 'different'])->assertSessionHasErrors('password');
        $this->signUp(['website' => 'http://spam.test'])->assertSessionHasErrors('website'); // the field only bots fill in
        $this->signUp(['email' => 'admin@site.test'])->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
        $this->assertGuest();
    }

    // ── Signing in, for each kind of account ───────────────────────────────────

    /** @return array<string, array{int, string}> */
    public function asked(): array
    {
        return ['owner' => [USER_ROLE_OWNER, 'owner.dashboard'], 'affiliate' => [USER_ROLE_AFFILIATE, 'affiliate.dashboard']];
    }

    /** @dataProvider asked */
    public function test_an_unconfirmed_person_signs_in_like_anyone_else(int $role, string $home): void
    {
        $this->person($role);
        $this->signIn()->assertRedirect(route($home));
        $this->assertAuthenticatedAs($this->owner());
        $this->assertNull($this->owner()->email_verified_at); // knowing the password proves nothing about the inbox
        $this->assertStringContainsString(self::EMAIL, $this->reminder($this->owner()));
        $this->get(route('login'))->assertRedirect(route($home)); // and opening the login page doesn't sign them out
        $this->assertAuthenticated();
    }

    /** @dataProvider asked */
    public function test_an_account_locked_under_the_old_rules_opens_on_sign_in(int $role, string $home): void
    {
        $this->person($role, ['status' => USER_STATUS_UNVERIFIED]);
        $this->signIn('wrong-one')->assertRedirect('login');
        $this->assertGuest();
        $this->assertSame(USER_STATUS_UNVERIFIED, (int) $this->owner()->status);

        $this->signIn()->assertRedirect(route($home));
        $this->assertAuthenticatedAs($this->owner());
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
        $this->assertTrue($this->confirm()->needsConfirming($this->owner()));
    }

    public function test_an_old_locked_account_opens_with_confirmation_off_too(): void
    {
        $this->person(USER_ROLE_OWNER, ['status' => USER_STATUS_UNVERIFIED]);
        $this->confirmation(false);
        $this->signIn()->assertRedirect(route('owner.dashboard')); // this used to be a blank page
        $this->assertAuthenticated();
    }

    public function test_people_who_are_never_asked_are_never_held_back(): void
    {
        foreach ([USER_ROLE_TENANT, USER_ROLE_MAINTAINER, USER_ROLE_ADMIN, USER_ROLE_FINANCE_PARTNER] as $i => $role) {
            $user = $this->person($role, ['email' => "p{$i}@site.test", 'contact_number' => "071200022{$i}"]);
            $this->assertFalse($this->confirm()->needsConfirming($user));
            $this->assertSame('', $this->reminder($user));
        }
        $this->assertFalse($this->confirm()->needsConfirming(null));
    }

    // ── Tenants signing in (claim with consent, 2026-12-28) ─────────────────────

    private function tenantTables(): void
    {
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->string('job')->nullable(); $t->integer('family_member')->nullable(); $t->unsignedTinyInteger('status')->nullable(); $t->string('pay_token')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('account_claims', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20); $t->unsignedBigInteger('house_hunt_application_id')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable(); $t->json('payload')->nullable(); $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending'); $t->timestamp('sent_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('responded_at')->nullable(); $t->timestamps(); });
    }

    /** A self-registered Tenant Helper (a CLOSE tenancy with no property) could never sign back in. */
    public function test_a_tenant_helper_signs_back_in(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT);
        DB::table('tenants')->insert(['user_id' => $u->id, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_CLOSE]);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertAuthenticatedAs($u);
    }

    /** "Already have an account? Sign in to apply": a tenant comes back to the listing they were applying on. */
    public function test_a_tenant_signing_in_to_apply_comes_back_to_the_listing(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT);
        DB::table('tenants')->insert(['user_id' => $u->id, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_CLOSE]);

        session(['url.intended' => url('/house-hunt/view/5') . '?apply=7']);
        $this->signIn()->assertRedirect(url('/house-hunt/view/5') . '?apply=7');
    }

    public function test_a_tenant_is_never_sent_anywhere_else_after_signing_in(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT);
        DB::table('tenants')->insert(['user_id' => $u->id, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_CLOSE]);

        foreach (['https://evil.example/house-hunt/view/5', url('/owner/dashboard'), url('/house-hunt/view/5') . '?apply=7&next=//evil'] as $intended) {
            session(['url.intended' => $intended]);
            $this->signIn()->assertRedirect(route('tenant.dashboard'));
            auth()->logout();
        }
    }

    /** They accepted to join a landlord: their own account stays usable while the landlord finishes the draft. */
    public function test_a_tenant_who_accepted_a_landlord_signs_in_while_the_draft_is_finished(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT, ['owner_user_id' => 1]);
        DB::table('tenants')->insert(['user_id' => $u->id, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_CLOSE, 'created_at' => now()->subYear()]);
        DB::table('tenants')->insert(['user_id' => $u->id, 'owner_user_id' => 1, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_DRAFT, 'created_at' => now()]);
        DB::table('account_claims')->insert(['user_id' => $u->id, 'owner_user_id' => 1, 'kind' => 'owner_add', 'token_hash' => str_repeat('b', 64), 'status' => 'accepted']);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertAuthenticatedAs($u);
    }

    /** An owner-made draft with no unit yet still waits (unchanged): the tenancy isn't ready. */
    /**
     * The account is the person's, whatever the tenancy's state (user rule 2026-12-28). A landlord's unfinished
     * draft already sent them their login: they sign in and see "your landlord is finishing your tenancy".
     */
    public function test_an_owner_made_draft_signs_in_and_waits_for_the_landlord(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT, ['owner_user_id' => 1]);
        DB::table('tenants')->insert(['user_id' => $u->id, 'owner_user_id' => 1, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_DRAFT]);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertAuthenticatedAs($u);
        $this->assertTrue($u->fresh()->isAwaitingLandlord());
    }

    /** No tenancy row at all (or only deleted ones): still their account. They get the standalone Helper baseline. */
    public function test_a_tenant_account_without_a_tenancy_signs_in_as_standalone(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertAuthenticatedAs($u);
        $t = DB::table('tenants')->where('user_id', $u->id)->whereNull('deleted_at')->first();
        $this->assertNotNull($t);
        $this->assertSame(TENANT_STATUS_CLOSE, (int) $t->status);
        $this->assertNull($t->owner_user_id);
        $this->assertNull($t->unit_id);
        $this->assertTrue($u->fresh()->isOwnerlessTenant());
    }

    public function test_a_tenant_whose_landlord_deleted_the_tenancy_still_signs_in(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT, ['owner_user_id' => 1]);
        DB::table('tenants')->insert(['user_id' => $u->id, 'owner_user_id' => 1, 'unit_id' => 5, 'property_id' => 3, 'job' => '', 'family_member' => 0,
            'status' => TENANT_STATUS_ACTIVE, 'deleted_at' => now()]);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertAuthenticatedAs($u);
        $this->assertSame(2, DB::table('tenants')->where('user_id', $u->id)->count()); // the deleted one stays deleted
        $this->assertTrue($u->fresh()->isOwnerlessTenant());
    }

    public function test_signing_in_never_adds_a_row_for_someone_who_already_has_a_tenancy(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT, ['owner_user_id' => 1]);
        DB::table('tenants')->insert(['user_id' => $u->id, 'owner_user_id' => 1, 'unit_id' => 5, 'property_id' => 3, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_ACTIVE]);

        $this->signIn()->assertRedirect(route('tenant.dashboard'));
        $this->assertSame(1, DB::table('tenants')->where('user_id', $u->id)->count());
    }

    public function test_a_non_tenant_account_never_gets_a_tenancy_row(): void
    {
        $this->tenantTables();
        foreach ([USER_ROLE_OWNER, USER_ROLE_MAINTAINER, USER_ROLE_ADMIN, USER_ROLE_AFFILIATE] as $i => $role) {
            $u = User::create(['first_name' => 'X', 'email' => "role{$i}@example.test", 'role' => $role, 'status' => USER_STATUS_ACTIVE]);
            $u->ensureStandaloneTenancy();
        }
        $this->assertSame(0, DB::table('tenants')->count());
    }

    /**
     * Once in, a tenant whose landlord is still finishing the draft (no unit yet) gets the
     * standalone view — owner-bound sections shut, never a crash on the missing unit — but is
     * never mistaken for a landlord-less Helper. A draft that has its unit is a normal tenancy.
     */
    public function test_a_tenant_awaiting_their_landlord_sees_the_standalone_view_not_the_helper_one(): void
    {
        $this->tenantTables();
        $u = $this->person(USER_ROLE_TENANT, ['owner_user_id' => 1]);
        $draftId = DB::table('tenants')->insertGetId(['user_id' => $u->id, 'owner_user_id' => 1, 'job' => '', 'family_member' => 0, 'status' => TENANT_STATUS_DRAFT]);

        $u = $u->fresh();
        $this->assertTrue($u->isAwaitingLandlord());
        $this->assertTrue($u->isOwnerlessTenant());
        $this->assertFalse($u->isHelperTenant());

        $u->forceFill(['owner_user_id' => null])->save(); // even with the link cleared, not a Helper
        $this->assertFalse($u->fresh()->isHelperTenant());

        DB::table('tenants')->where('id', $draftId)->update(['property_id' => 7]);
        $u = $u->fresh();
        $this->assertFalse($u->isAwaitingLandlord());
        $this->assertFalse($u->isOwnerlessTenant());
    }

    // ── The link ───────────────────────────────────────────────────────────────

    /** @dataProvider asked */
    public function test_the_link_confirms_and_signs_in_once(int $role, string $home): void
    {
        foreach ([USER_STATUS_ACTIVE, USER_STATUS_UNVERIFIED] as $i => $status) {
            DB::table('users')->where('email', self::EMAIL)->delete();
            $this->person($role, ['status' => $status]);
            $this->get($this->confirmLink())->assertRedirect(route($home));
            $this->assertAuthenticatedAs($this->owner());
            $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
            $this->assertNotNull($this->owner()->email_verified_at);
            $this->assertSame('', $this->reminder($this->owner()));
            $this->get($this->confirmLink())->assertRedirect(route($home)); // pressed twice: still fine

            Auth::logout();
            $this->get($this->confirmLink())->assertRedirect(route('login'))->assertSessionHas('success');
            $this->assertGuest(); // used: it never signs anyone in again
        }
    }

    public function test_the_link_does_not_reopen_a_suspended_or_closed_account(): void
    {
        $this->person(USER_ROLE_OWNER);
        foreach ([USER_STATUS_INACTIVE, USER_STATUS_DELETED] as $status) {
            DB::table('users')->where('email', self::EMAIL)->update(['status' => $status]);
            $this->get($this->confirmLink())->assertRedirect(route('login'))->assertSessionHas('error');
            $this->assertGuest();
            $this->assertSame($status, (int) $this->owner()->status);
        }
        $this->get(route('user.email.verified', 'made-up'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_someone_else_signed_in_on_the_browser_is_not_switched(): void
    {
        $this->person(USER_ROLE_OWNER);
        $this->actingAs(User::findOrFail(1))->get($this->confirmLink())->assertRedirect(route('login'));
        $this->assertAuthenticatedAs(User::findOrFail(1));
        $this->assertNotNull($this->owner()->email_verified_at);
    }

    public function test_the_signed_in_person_can_ask_for_it_again_but_is_never_shown_it(): void
    {
        $user = $this->person(USER_ROLE_OWNER);
        $this->assertStringNotContainsString($user->verify_token, $this->reminder($user));

        for ($i = 0; $i < 3; $i++) {
            $r = $this->post(route('confirm-email.resend'))->assertSessionHas('success');
            $this->assertStringNotContainsString($user->verify_token, $r->getContent() . json_encode(session()->all()));
        }
        $this->post(route('confirm-email.resend'))->assertSessionHas('error'); // enough for now
        Mail::assertSent(UserEmailVerification::class, 3);

        Auth::logout();
        $this->post(route('confirm-email.resend'))->assertRedirect(route('login'));
        // The old page carried the code in its address; anyone on it could confirm without the inbox.
        $this->get(url('/user/email/verify/' . $user->verify_token))->assertRedirect(route('login'));
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_an_address_we_cannot_reach_is_said_so(): void
    {
        $this->person(USER_ROLE_OWNER, ['email' => 'owner@gmail.com']); // on the never-send list
        $this->actingAs(User::where('email', 'owner@gmail.com')->first())->post(route('confirm-email.resend'))->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    // ── Money ──────────────────────────────────────────────────────────────────

    /** @return array<string, array{int, class-string}> */
    public function withdrawals(): array
    {
        return ['owner' => [USER_ROLE_OWNER, OwnerWalletController::class], 'affiliate' => [USER_ROLE_AFFILIATE, AffiliateWithdrawalController::class]];
    }

    /** @dataProvider withdrawals */
    public function test_money_waits_for_the_confirmation_and_for_nothing_else(int $role, string $controller): void
    {
        $user = $this->person($role);
        $this->assertStringContainsString('Confirm your email before you withdraw', $this->withdraw($user, $controller));
        $this->assertSame(0, DB::table('affiliate_withdrawals')->count() + DB::table('owner_wallets')->count()); // stopped before touching anything

        $this->confirmation(false);
        $this->assertSame('Amount exceeds your available balance.', $this->withdraw($user, $controller));
        $this->confirmation(true);
        $this->confirm()->confirm($user);
        $this->assertSame('Amount exceeds your available balance.', $this->withdraw($user, $controller)); // the normal rules from here
    }

    // ── Changing the email ─────────────────────────────────────────────────────

    public function test_a_changed_email_is_confirmed_again_and_the_old_links_die(): void
    {
        $user = $this->person(USER_ROLE_OWNER, ['email_verified_at' => now()]);
        $old  = $this->confirmLink();
        $post = fn ($email) => $this->actingAs($user->fresh())->post(route('profile.update'), ['first_name' => 'Ada', 'last_name' => 'A', 'email' => $email, 'contact_number' => '0712000111'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $post(strtoupper(self::EMAIL)); // same inbox
        $this->assertNotNull($user->fresh()->email_verified_at);
        Mail::assertNothingSent();

        $post('new@site.test');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertTrue($this->confirm()->needsConfirming($user->fresh()));
        Mail::assertSent(UserEmailVerification::class, fn ($m) => $m->hasTo('new@site.test'));
        Mail::assertSent(UserEmailVerification::class, 1);

        Auth::logout();
        $this->get($old)->assertRedirect(route('login'))->assertSessionHas('error'); // whoever reads the old inbox gets nothing
        $this->assertGuest();
        $this->get(route('user.email.verified', $user->fresh()->verify_token))->assertRedirect(route('owner.dashboard'));
    }

    public function test_a_tenant_changing_their_email_is_not_touched(): void
    {
        $user = $this->person(USER_ROLE_TENANT, ['email_verified_at' => now()]);
        $user->update(['email' => 'new@site.test']);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('tok' . USER_ROLE_TENANT, $user->fresh()->verify_token);
    }

    // ── Affiliates the admin lets in ───────────────────────────────────────────

    public function test_an_approved_affiliate_can_use_the_account_they_are_told_is_ready(): void
    {
        $user = app(AffiliateService::class)->registerAffiliate(['first_name' => 'Ada', 'last_name' => 'A', 'contact_number' => '0712000111', 'email' => self::EMAIL]);

        $this->assertSame(USER_STATUS_ACTIVE, (int) $user->fresh()->status);
        $this->assertTrue($this->confirm()->needsConfirming($user->fresh()));
        Mail::assertSent(WelcomeMail::class, 1);
        Mail::assertSent(UserEmailVerification::class, 1);

        $user->forceFill(['password' => Hash::make('secret12'), 'must_change_password' => 0])->save();
        $this->signIn()->assertRedirect(route('affiliate.dashboard'));
    }

    public function test_a_restored_affiliate_gets_in_and_gets_the_link(): void
    {
        $user = $this->person(USER_ROLE_AFFILIATE, ['deleted_at' => now(), 'status' => USER_STATUS_DELETED]);
        DB::table('affiliate_applications')->insert(['id' => 5, 'first_name' => 'Ada', 'last_name' => 'A', 'email' => self::EMAIL, 'phone' => '0712000111', 'status' => \App\Models\AffiliateApplication::STATUS_PENDING]);
        $this->actingAs(User::findOrFail(1));
        app()->call([app(\App\Http\Controllers\Admin\AffiliateApplicationController::class), 'approve'], ['application' => \App\Models\AffiliateApplication::find(5), 'id' => 5]);

        $this->assertSame(USER_STATUS_ACTIVE, (int) $user->fresh()->status);
        Mail::assertSent(UserEmailVerification::class, 1); // used to be told "we've sent a link" when none was sent
    }

    // ── Password reset and closed accounts ─────────────────────────────────────

    private function resetPassword(): void
    {
        Auth::logout();
        $this->post(route('password.update'), ['token' => Password::broker()->createToken($this->owner()), 'email' => self::EMAIL, 'password' => 'newsecret1', 'password_confirmation' => 'newsecret1'])->assertSessionHasNoErrors();
    }

    /** @dataProvider asked */
    public function test_a_password_reset_confirms_the_email(int $role, string $home): void
    {
        $this->person($role);
        $this->owner()->forceFill(['last_login_at' => null])->saveQuietly();
        $this->resetPassword();
        $this->assertNotNull($this->owner()->email_verified_at);
        $this->assertTrue(Hash::check('newsecret1', $this->owner()->password));
        $this->assertNotNull($this->owner()->last_login_at); // the reset signs them in: the account counts as used
    }

    public function test_a_closed_account_stays_closed_however_it_is_signed_in(): void
    {
        foreach ([USER_ROLE_OWNER, USER_ROLE_AFFILIATE, USER_ROLE_TENANT, USER_ROLE_MAINTAINER] as $role) {
            foreach ([USER_STATUS_INACTIVE, USER_STATUS_DELETED] as $status) {
                DB::table('users')->where('email', self::EMAIL)->delete();
                $user = $this->person($role, ['status' => $status]);

                $this->resetPassword();
                $this->assertSame($status, (int) $this->owner()->status);
                $this->get(route('profile'))->assertRedirect(route('login'))->assertSessionHas('error');
                $this->assertGuest();

                $this->actingAs($user); // a session that was already open
                $this->getJson(route('profile'))->assertStatus(401);
                $this->assertGuest();
            }
        }
    }

    public function test_the_old_mobile_sign_up_and_code_routes_are_gone(): void
    {
        // They skipped every sign-up guard and let anyone mail a code to any address (2026-12-25).
        $user = $this->person(USER_ROLE_TENANT, ['status' => USER_STATUS_DELETED, 'otp' => '123456', 'otp_expire' => now()->addMinutes(5)]);
        $this->postJson('/api/owner-register', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'x@example.com', 'contact_number' => '0711000000'])->assertNotFound();
        $this->postJson('/api/otp-verify', ['email' => self::EMAIL, 'otp' => '123456'])->assertNotFound();
        $this->postJson('/api/otp-re-send', ['email' => self::EMAIL])->assertNotFound();
        $this->assertSame(USER_STATUS_DELETED, (int) $user->fresh()->status);
        $this->assertSame(0, DB::table('users')->where('email', 'x@example.com')->count());
    }

    // ── The 13 who never got in ────────────────────────────────────────────────

    public function test_someone_who_never_got_in_is_sent_the_link_not_told_to_add_a_property(): void
    {
        $this->person(USER_ROLE_OWNER, ['status' => USER_STATUS_UNVERIFIED]);
        $this->due();
        // Already told "add a property" three times: the new step starts its own series, no restart needed.
        DB::table('owners')->update(['setup_followup_step' => 'property', 'setup_followup_count' => 3]);

        for ($i = 0; $i < 4; $i++) {
            $this->assertSame($i < 3, OwnerSetupFollowupService::send($this->owner()));
            $this->due();
        }
        Mail::assertQueued(LifecycleMail::class, 3);
        $subjects = [];
        foreach (Mail::queued(LifecycleMail::class) as $mail) {
            $this->assertTrue($mail->hasTo(self::EMAIL));
            $html = view('mail.lifecycle', ['m' => $mail->m])->render();
            $subjects[] = $mail->subject;
            $this->assertStringContainsString($this->confirmLink(), $html);
            $this->assertStringContainsString('wa.me/254712345678', $html);
            $this->assertStringNotContainsString("can't sign in", html_entity_decode($html, ENT_QUOTES)); // not true any more
            foreach ([route('next-step'), url('/support'), route('password.request')] as $needsAccount) {
                $this->assertStringNotContainsString($needsAccount . '"', $html);
                $this->assertStringNotContainsString($needsAccount . '/', $html);
            }
        }
        $this->assertCount(3, array_unique($subjects));
        $this->assertSame(0, DB::table('support_ticket_replies')->count() + DB::table('notifications')->count());

        $this->get($this->confirmLink())->assertRedirect(route('owner.dashboard'));
        $this->assertNotSame('confirm', OwnerSetupFollowupService::nextStep((int) $this->owner()->id)['key'] ?? null);
    }

    public function test_a_new_unconfirmed_owner_is_nudged_about_their_setup_like_anyone_else(): void
    {
        $this->signUp();
        $this->assertNotSame('confirm', OwnerSetupFollowupService::nextStep((int) $this->owner()->id)['key'] ?? null);
    }
}
