<?php

namespace Tests\Feature\Auth;

use App\Mail\LifecycleMail;
use App\Mail\UserEmailVerification;
use App\Mail\WelcomeMail;
use App\Models\User;
use App\Services\OwnerSetupFollowupService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A landlord signing up on the website, through the real form: sign up → confirm the email → in.
 * In November 2026, 13 of 24 sign-ups never confirmed, and were then told to "add a property" to an
 * account they couldn't open.
 */
class OwnerSignupTest extends TestCase
{
    private const EMAIL = 'wanjiku@site.test';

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

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->string('remember_token')->nullable(); $t->string('verify_token')->nullable(); $t->string('otp')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->timestamp('last_login_at')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->boolean('must_change_password')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->unsignedInteger('setup_followup_count')->default(0); $t->string('setup_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->softDeletes(); $t->timestamps(); });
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

    public function test_signing_up_sends_one_email_and_it_asks_them_to_confirm(): void
    {
        $this->signUp()->assertSessionHasNoErrors()->assertRedirect(route('user.email.verify', $this->owner()->verify_token));

        $this->assertSame(USER_STATUS_UNVERIFIED, (int) $this->owner()->status);
        $this->assertGuest();
        Mail::assertSent(UserEmailVerification::class, 1);
        Mail::assertNotSent(WelcomeMail::class); // it says "your account is ready, sign in": not yet
        $html = view('mail.email-verification', ['content' => ['message' => 'Hi', 'user' => $this->owner()]])->render();
        $this->assertStringContainsString($this->confirmLink(), $html);
        $this->get(route('user.email.verify', $this->owner()->verify_token))->assertOk()->assertSee('wa***@site.test');
    }

    public function test_with_confirmation_switched_off_they_are_in_at_once_with_the_welcome_email(): void
    {
        $this->confirmation(false);
        $this->signUp();

        $this->assertAuthenticatedAs($this->owner());
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
        Mail::assertSent(WelcomeMail::class, 1);
        Mail::assertNotSent(UserEmailVerification::class);
    }

    public function test_a_bad_sign_up_creates_nothing(): void
    {
        $this->signUp(['password_confirmation' => 'different'])->assertSessionHasErrors('password');
        $this->signUp(['website' => 'http://spam.test'])->assertSessionHasErrors('website'); // the field only bots fill in
        $this->signUp(['email' => 'admin@site.test'])->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    public function test_the_confirmation_link_takes_them_straight_in(): void
    {
        $this->signUp();
        $this->get($this->confirmLink())->assertRedirect(route('owner.dashboard'));

        $this->assertAuthenticatedAs($this->owner());
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
        $this->assertNotNull($this->owner()->email_verified_at);
        $this->assertNotNull($this->owner()->last_login_at);

        $this->get($this->confirmLink())->assertRedirect(route('owner.dashboard')); // pressed twice: still fine
    }

    public function test_a_used_link_never_signs_anyone_in_again(): void
    {
        $this->signUp();
        $this->get($this->confirmLink());
        Auth::logout();

        $this->get($this->confirmLink())->assertRedirect(route('login'))->assertSessionHas('success');
        $this->assertGuest();
    }

    public function test_an_old_link_does_not_reopen_a_suspended_account(): void
    {
        $this->signUp();
        foreach ([USER_STATUS_INACTIVE, USER_STATUS_DELETED] as $status) {
            DB::table('users')->where('email', self::EMAIL)->update(['status' => $status]);
            $this->get($this->confirmLink())->assertRedirect(route('login'))->assertSessionHas('error');
            $this->assertGuest();
            $this->assertSame($status, (int) $this->owner()->status);
        }
        $this->get(route('user.email.verified', 'made-up'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_someone_else_signed_in_on_the_browser_is_not_switched_to_the_new_account(): void
    {
        $this->signUp();
        $this->actingAs(User::findOrFail(1))->get($this->confirmLink())->assertRedirect(route('login'));

        $this->assertAuthenticatedAs(User::findOrFail(1));
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status); // confirmed all the same
    }

    public function test_other_kinds_of_account_confirm_and_then_sign_in_as_usual(): void
    {
        $this->signUp();
        DB::table('users')->where('email', self::EMAIL)->update(['role' => USER_ROLE_TENANT]);
        $this->get($this->confirmLink())->assertRedirect(route('login'))->assertSessionHas('success');
        $this->assertGuest();

        DB::table('users')->where('email', self::EMAIL)->update(['role' => USER_ROLE_AFFILIATE, 'status' => USER_STATUS_UNVERIFIED]);
        $this->get($this->confirmLink())->assertRedirect(route('affiliate.dashboard'));
        $this->assertAuthenticatedAs($this->owner());
    }

    public function test_a_password_reset_confirms_the_email_but_does_not_lift_a_suspension(): void
    {
        $this->signUp();
        $reset = function () {
            Auth::logout();
            $this->post(route('password.update'), ['token' => Password::broker()->createToken($this->owner()), 'email' => self::EMAIL, 'password' => 'newsecret1', 'password_confirmation' => 'newsecret1'])->assertSessionHasNoErrors();
        };
        $reset();
        $this->assertSame(USER_STATUS_ACTIVE, (int) $this->owner()->status);
        $this->assertTrue(Hash::check('newsecret1', $this->owner()->password));

        DB::table('users')->where('email', self::EMAIL)->update(['status' => USER_STATUS_INACTIVE]);
        $reset();
        $this->assertSame(USER_STATUS_INACTIVE, (int) $this->owner()->status);
    }

    public function test_an_unconfirmed_owner_is_asked_to_confirm_not_to_add_a_property(): void
    {
        $this->signUp();
        $threads = DB::table('support_ticket_replies')->count();
        $bells   = DB::table('notifications')->count();
        // Someone already told "add a property" three times: the new step starts its own series, no restart needed.
        $this->due();
        DB::table('owners')->update(['setup_followup_step' => 'property', 'setup_followup_count' => 3]);

        $subjects = [];
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame($i < 3, OwnerSetupFollowupService::send($this->owner()));
            $this->due();
        }
        Mail::assertQueued(LifecycleMail::class, 3);
        foreach (Mail::queued(LifecycleMail::class) as $mail) {
            $this->assertTrue($mail->hasTo(self::EMAIL));
            $html = view('mail.lifecycle', ['m' => $mail->m])->render();
            $subjects[] = $mail->subject;
            $this->assertStringContainsString($this->confirmLink(), $html);
            $this->assertStringContainsString('wa.me/254712345678', $html);
            foreach ([route('next-step'), url('/support'), route('password.request')] as $needsAccount) {
                $this->assertStringNotContainsString($needsAccount . '"', $html);
                $this->assertStringNotContainsString($needsAccount . '/', $html);
            }
        }
        $this->assertCount(3, array_unique($subjects));
        $this->assertSame($threads, DB::table('support_ticket_replies')->count()); // they can't open a thread yet
        $this->assertSame($bells, DB::table('notifications')->count());

        $this->get($this->confirmLink())->assertRedirect(route('owner.dashboard')); // the link in the last one works
        $this->assertNotSame('confirm', OwnerSetupFollowupService::nextStep((int) $this->owner()->id)['key'] ?? null);
    }

    public function test_with_confirmation_switched_off_nobody_is_asked_to_confirm(): void
    {
        $this->signUp();
        $this->confirmation(false);
        $this->assertNotSame('confirm', OwnerSetupFollowupService::nextStep((int) $this->owner()->id)['key'] ?? null);
    }
}
