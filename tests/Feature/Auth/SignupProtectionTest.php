<?php

namespace Tests\Feature\Auth;

use App\Jobs\SendTenantCredentialsJob;
use App\Jobs\SendTenantImportInvite;
use App\Models\Owner;
use App\Models\SystemIncident;
use App\Models\User;
use App\Services\InstantBookService;
use App\Services\OwnerPublicCheck;
use App\Services\PropertyService;
use App\Services\TenantLoginHold;
use App\Services\UserEmailVerifyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Sign-up protection (user, 2026-12-25). The website sign-up stays instant, for the ads; what a made-up
 * account could do to strangers waits: its homes go public only after an admin's check, and logins to its
 * tenants past the first few wait for the email to be confirmed. Nobody already on the system changes,
 * and nobody legitimate is left waiting unseen: the queue is counted, warned about and texted.
 */
class SignupProtectionTest extends TestCase
{
    private const EMAIL = 'wanjiku@mailbox.co.ke';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.protect_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'protect_sqlite', 'mail.status' => 1, 'mail.mailers.smtp.username' => 'x']);
        $this->settings();
        DB::purge('protect_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->string('remember_token')->nullable(); $t->string('verify_token')->nullable(); $t->string('otp')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->timestamp('last_login_at')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->boolean('must_change_password')->default(false); $t->string('date_of_birth')->nullable(); $t->string('nid_number')->nullable(); $t->string('terms_accepted_version')->nullable(); $t->timestamp('terms_accepted_at')->nullable(); $t->timestamp('otp_expire')->nullable(); $t->string('storefront_token')->nullable(); $t->timestamp('credentials_held_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('signup_source', 20)->nullable(); $t->timestamp('public_verified_at')->nullable(); $t->unsignedBigInteger('public_verified_by')->nullable(); $t->integer('status')->default(1); $t->string('print_name')->nullable(); $t->string('print_address')->nullable(); $t->string('print_contact')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->unsignedInteger('setup_followup_count')->default(0); $t->string('setup_followup_step')->nullable(); $t->integer('sms_credits')->default(0); $t->integer('sms_granted_credits')->default(0); $t->integer('sms_purchased_credits')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); foreach (['referral_code', 'country', 'county', 'town', 'academy_status'] as $c) { $t->string($c)->nullable(); } $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->integer('status')->default(AFFILIATE_STATUS_ACTIVE); $t->timestamp('welcomed_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->integer('status')->default(1); $t->integer('is_trail')->default(0); $t->integer('is_default')->default(0); foreach (['max_maintainer', 'max_property', 'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price', 'per_yearly_price', 'quantity'] as $c) { $t->integer($c)->nullable(); } $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); foreach (['package_type', 'pricing_model', 'name'] as $c) { $t->string($c)->nullable(); } foreach (['quantity', 'max_maintainer', 'max_property', 'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price', 'per_yearly_price', 'order_id', 'is_trail', 'status'] as $c) { $t->integer($c)->nullable(); } $t->dateTime('start_date')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_credit_transactions', function ($t) { $t->id(); $t->string('bucket'); $t->unsignedBigInteger('owner_user_id'); foreach (['type', 'reference', 'payment_id', 'description', 'status'] as $c) { $t->string($c)->nullable(); } foreach (['quantity', 'balance_before', 'balance_after'] as $c) { $t->integer($c)->default(0); } $t->decimal('amount_paid', 12, 2)->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps(); });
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
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('origin_type')->nullable(); $t->unsignedBigInteger('origin_id')->nullable(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();
        (require database_path('migrations/2026_09_21_000002_create_system_incidents_table.php'))->up();

        // Homes, for the public side.
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name'); $t->text('description')->nullable(); $t->unsignedBigInteger('thumbnail_image_id')->nullable(); $t->unsignedBigInteger('maintainer_id')->nullable(); $t->text('features')->nullable(); $t->string('features_other')->nullable(); $t->text('house_rules')->nullable(); $t->string('public_contact', 12)->default('owner'); $t->string('public_code', 12)->nullable(); $t->boolean('instant_book')->default(false); $t->tinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_details', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('city_id')->nullable(); $t->string('state_id')->nullable(); $t->string('country_id')->nullable(); $t->text('address')->nullable(); $t->text('map_link')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable(); $t->integer('bedroom')->nullable(); $t->integer('bath')->nullable(); $t->decimal('general_rent', 14, 2)->default(0); $t->timestamp('listing_hidden_until')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_unit_images', function ($t) { $t->id(); $t->unsignedBigInteger('unit_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('house_hunt_applications', function ($t) { $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('email')->nullable(); $t->tinyInteger('status')->default(2); $t->timestamp('hold_expires_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('listings', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->string('slug')->nullable(); foreach (['address', 'zip_code', 'country', 'state', 'city', 'bed_room', 'bath_room', 'kitchen_room'] as $c) { $t->string($c)->nullable(); } $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('listing_images', function ($t) { $t->id(); $t->unsignedBigInteger('listing_id'); $t->softDeletes(); $t->timestamps(); });

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert(['id' => 1, 'first_name' => 'Admin', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN, 'password' => Hash::make('secret12')]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────

    private function settings(array $extra = []): void
    {
        config(['settings' => $extra + ['send_email_status' => 1, 'email_verification_status' => 1, 'support_whatsapp' => '0712345678', 'owner_public_check' => 1, 'unconfirmed_owner_login_sends' => 2]]);
    }

    private function signUp(array $with = [])
    {
        return $this->post(route('owner.register.store'), array_merge([
            'first_name' => 'Wanjiku', 'last_name' => 'Kamau', 'contact_number' => '0712000111', 'email' => self::EMAIL,
            'password' => 'secret12', 'password_confirmation' => 'secret12',
        ], $with));
    }

    private function newOwner(): ?User
    {
        return User::where('email', self::EMAIL)->first();
    }

    /** An owner row as the website sign-up leaves it: self-signed, waiting, email not confirmed. */
    private function waitingOwner(int $id = 10, array $user = [], array $owner = []): User
    {
        DB::table('users')->insert($user + ['id' => $id, 'first_name' => 'Ann', 'last_name' => 'Owner', 'email' => "owner{$id}@x.test", 'contact_number' => '07000000' . $id, 'role' => USER_ROLE_OWNER, 'storefront_token' => "tok{$id}", 'password' => Hash::make('secret12'), 'terms_accepted_version' => '1.0']);
        DB::table('owners')->insert($owner + ['user_id' => $id, 'signup_source' => 'self', 'public_verified_at' => null, 'created_at' => now()]);

        return User::find($id);
    }

    private function home(int $ownerId, int $propertyId = 1, int $units = 2): void
    {
        DB::table('properties')->insert(['id' => $propertyId, 'owner_user_id' => $ownerId, 'name' => 'Riverside ' . $propertyId, 'public_code' => 'ABC' . $propertyId . 'XY', 'instant_book' => true]);
        DB::table('property_details')->insert(['property_id' => $propertyId, 'city_id' => 'nairobi']);
        for ($i = 1; $i <= $units; $i++) {
            DB::table('property_units')->insert(['property_id' => $propertyId, 'unit_name' => 'A' . $i, 'bedroom' => 1, 'general_rent' => 15000]);
        }
    }

    private function tenantOf(int $ownerId, int $n): array
    {
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ids[] = DB::table('users')->insertGetId(['first_name' => 'T' . $i, 'email' => "t{$ownerId}_{$i}@x.test", 'contact_number' => '0711' . $ownerId . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'role' => USER_ROLE_TENANT, 'owner_user_id' => $ownerId, 'must_change_password' => 1, 'password' => Hash::make('x')]);
        }

        return $ids;
    }

    private function check(): OwnerPublicCheck
    {
        return app(OwnerPublicCheck::class);
    }

    // ── 1. reCAPTCHA: a missing answer no longer slips through ───────────────────

    public function test_with_recaptcha_on_a_sign_up_without_an_answer_is_refused(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1, 'GOOGLE_RECAPTCHA_SECRET' => 's']);
        Http::fake(['www.google.com/*' => Http::response(['success' => true])]);

        $this->signUp()->assertSessionHasErrors('g-recaptcha-response');
        $this->assertNull($this->newOwner());

        $this->signUp(['g-recaptcha-response' => ''])->assertSessionHasErrors('g-recaptcha-response');
        $this->assertNull($this->newOwner());

        $this->signUp(['g-recaptcha-response' => 'good-token']);
        $this->assertNotNull($this->newOwner());
    }

    public function test_a_wrong_recaptcha_answer_or_google_down_is_refused_and_off_means_no_check(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);
        $this->signUp(['g-recaptcha-response' => 'bad'])->assertSessionHasErrors('g-recaptcha-response');

        Http::fake(['www.google.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);
        $this->signUp(['g-recaptcha-response' => 'x'])->assertSessionHasErrors('g-recaptcha-response');
        $this->assertNull($this->newOwner());

        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 0]);
        $this->signUp();
        $this->assertNotNull($this->newOwner());
    }

    public function test_sign_in_with_recaptcha_on_needs_the_answer_except_for_admins(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => true])]);
        $this->waitingOwner(10, ['email' => 'ann@x.test']);

        $this->post(route('login'), ['email' => 'ann@x.test', 'password' => 'secret12'])->assertSessionHasErrors('g-recaptcha-response');
        $this->assertGuest();

        $this->post(route('login'), ['email' => 'admin@site.test', 'password' => 'secret12'])->assertSessionDoesntHaveErrors('g-recaptcha-response');
    }

    // ── reCAPTCHA wording: say what to do, and tell "not ticked" from "tick rejected" ──

    private const TICK_IT = 'Please tick "I\'m not a robot".';
    private const TICK_AGAIN = 'The "I\'m not a robot" check didn\'t go through. Please tick it again.';

    public function test_sign_in_says_to_tick_the_box_when_it_was_left_empty(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        $this->waitingOwner(10, ['email' => 'ann@x.test']);

        $this->post(route('login'), ['email' => 'ann@x.test', 'password' => 'secret12'])
            ->assertSessionHasErrors(['g-recaptcha-response' => self::TICK_IT]);
    }

    public function test_sign_in_says_to_tick_again_when_google_rejects_the_tick(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);
        $this->waitingOwner(10, ['email' => 'ann@x.test']);

        $this->post(route('login'), ['email' => 'ann@x.test', 'password' => 'secret12', 'g-recaptcha-response' => 'stale'])
            ->assertSessionHasErrors(['g-recaptcha-response' => self::TICK_AGAIN]);
        $this->assertGuest();
    }

    public function test_sign_up_says_to_tick_again_when_google_rejects_the_tick(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);

        $this->signUp()->assertSessionHasErrors(['g-recaptcha-response' => self::TICK_IT]);
        $this->signUp(['g-recaptcha-response' => 'stale'])->assertSessionHasErrors(['g-recaptcha-response' => self::TICK_AGAIN]);
    }

    public function test_the_add_owner_form_says_to_tick_again_when_google_rejects_the_tick(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);
        $request = new \App\Http\Requests\OwnerRegisterRequest();

        $v = \Illuminate\Support\Facades\Validator::make(
            ['first_name' => 'A', 'last_name' => 'B', 'contact_number' => '0712000555', 'email' => 'new@x.test', 'g-recaptcha-response' => 'stale'],
            $request->rules(),
            $request->messages()
        );

        $this->assertSame(self::TICK_AGAIN, $v->errors()->first('g-recaptcha-response'));
    }

    // ── Signing in with a phone number ──────────────────────────────────────────

    public function test_a_phone_number_signs_in_however_it_is_typed(): void
    {
        $owner = $this->waitingOwner(10, ['contact_number' => '0712 000 999']);

        $res = $this->post(route('login'), ['email' => '+254712000999', 'password' => 'secret12']);

        $this->assertAuthenticatedAs($owner);
        $this->assertNotSame(url('login'), $res->headers->get('Location'));     // landed, not bounced back
        $this->assertNull(session('error'));
    }

    public function test_a_phone_sign_in_with_the_wrong_password_or_an_unknown_number_is_refused_plainly(): void
    {
        $this->waitingOwner(10, ['contact_number' => '0712000999']);

        $this->post(route('login'), ['email' => '0712000999', 'password' => 'wrong-one'])->assertSessionHas('error', 'Email or password is incorrect');
        $this->assertGuest();
        $this->post(route('login'), ['email' => '0799999999', 'password' => 'secret12'])->assertSessionHas('error', 'Email or password is incorrect');
        $this->assertGuest();
    }

    public function test_a_phone_on_two_live_accounts_asks_for_the_email_and_a_deleted_account_never_signs_in(): void
    {
        $this->waitingOwner(10, ['contact_number' => '0712000999']);
        $this->waitingOwner(11, ['contact_number' => '+254 712 000 999']);

        $this->post(route('login'), ['email' => '0712000999', 'password' => 'secret12'])
            ->assertSessionHas('error', 'That phone number is on more than one account. Please sign in with your email.');
        $this->assertGuest();

        User::whereKey(11)->update(['deleted_at' => now()]);                    // only one live account now
        $this->post(route('login'), ['email' => '0712000999', 'password' => 'secret12']);
        $this->assertAuthenticatedAs(User::find(10));

        auth()->logout();
        User::whereKey(10)->update(['deleted_at' => now()]);
        $this->post(route('login'), ['email' => '0712000999', 'password' => 'secret12'])->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_a_number_in_another_country_format_signs_in_and_counts_as_taken_typed_as_stored(): void
    {
        // Not a Kenyan line: the leading 0 must not be swapped for 254 and then miss the stored digits.
        $owner = $this->waitingOwner(10, ['contact_number' => '01951973806']);

        $this->assertTrue(\App\Support\PhoneNumber::taken('01951973806'));
        $this->post(route('login'), ['email' => '01951973806', 'password' => 'secret12']);
        $this->assertAuthenticatedAs($owner);
    }

    public function test_a_phone_sign_in_needs_the_recaptcha_answer_when_it_is_on(): void
    {
        $this->settings(['GOOGLE_RECAPTCHA_MAIL_STATUS' => 1]);
        Http::fake(['www.google.com/*' => Http::response(['success' => true])]);
        $this->waitingOwner(10, ['contact_number' => '0712000999']);

        $this->post(route('login'), ['email' => '0712000999', 'password' => 'secret12'])->assertSessionHasErrors('g-recaptcha-response');
        $this->assertGuest();

        $this->post(route('login'), ['email' => '0712000999', 'password' => 'secret12', 'g-recaptcha-response' => 'ok']);
        $this->assertAuthenticated();
    }

    public function test_email_sign_in_still_lands_the_account_that_signed_in(): void
    {
        $owner = $this->waitingOwner(10, ['email' => 'ann@x.test']);

        $this->post(route('login'), ['email' => 'ann@x.test', 'password' => 'secret12']);

        $this->assertAuthenticatedAs($owner);
        $this->assertNull(session('error'));
    }

    // ── 5. One phone line, one account, however it's typed ──────────────────────

    public function test_the_same_phone_line_in_another_spelling_is_taken_and_nonsense_is_refused(): void
    {
        DB::table('users')->insert(['first_name' => 'X', 'email' => 'x@x.test', 'contact_number' => '0712 000 111', 'role' => USER_ROLE_TENANT]);

        foreach (['+254712000111', '254712000111', '712000111', '0712-000-111'] as $spelling) {
            $this->signUp(['contact_number' => $spelling])->assertSessionHasErrors('contact_number');
        }
        $this->signUp(['contact_number' => '12345'])->assertSessionHasErrors('contact_number');
        $this->assertNull($this->newOwner());

        $this->signUp(['contact_number' => '0722 333 444'])->assertSessionDoesntHaveErrors();
        $this->assertNotNull($this->newOwner());
    }

    // ── 2. The affiliate who referred a sign-up is credited ──────────────────────

    public function test_a_sign_up_through_an_affiliates_link_is_credited_to_them(): void
    {
        $affUser = DB::table('users')->insertGetId(['first_name' => 'Aff', 'email' => 'aff@x.test', 'role' => USER_ROLE_AFFILIATE]);
        $affId = DB::table('affiliates')->insertGetId(['user_id' => $affUser, 'referral_code' => 'REFCODE123', 'status' => ACTIVE]);

        $this->get('/?referral=REFCODE123');           // the affiliate's link, remembered in the session
        $this->signUp();

        $owner = Owner::where('user_id', $this->newOwner()->id)->first();
        $this->assertSame($affId, (int) $owner->affiliate_id);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $affUser)->where('title', 'Someone you referred just signed up')->count());
    }

    public function test_an_inactive_affiliates_code_credits_nobody(): void
    {
        $affUser = DB::table('users')->insertGetId(['first_name' => 'Aff', 'email' => 'aff@x.test', 'role' => USER_ROLE_AFFILIATE]);
        DB::table('affiliates')->insert(['user_id' => $affUser, 'referral_code' => 'OLDCODE123', 'status' => 0]);

        $this->get('/?referral=OLDCODE123');
        $this->signUp();

        $this->assertNull(Owner::where('user_id', $this->newOwner()->id)->value('affiliate_id'));
    }

    // ── 3. Self-signed owners wait for the check; everyone else doesn't ──────────

    public function test_a_website_sign_up_waits_for_the_check_and_the_admin_bell_opens_the_queue(): void
    {
        $this->signUp();
        $owner = Owner::where('user_id', $this->newOwner()->id)->first();

        $this->assertSame('self', $owner->signup_source);
        $this->assertNull($owner->public_verified_at);
        // The name is in the title, so several sign-ups from one ad can be told apart in the bell list.
        $bell = DB::table('notifications')->where('user_id', 1)->where('title', 'New landlord signup: Wanjiku Kamau')->first();
        $this->assertSame(route('admin.owner.awaiting-check'), $bell->url);
        $this->assertStringContainsString('stay off House Hunt', $bell->body);
    }

    public function test_with_the_check_off_a_sign_up_is_public_at_once(): void
    {
        $this->settings(['owner_public_check' => 0]);
        $this->signUp();
        $owner = Owner::where('user_id', $this->newOwner()->id)->first();

        $this->assertSame('self', $owner->signup_source);
        $this->assertNotNull($owner->public_verified_at);
    }

    public function test_owners_made_by_a_person_are_public_from_the_start(): void
    {
        $id = DB::table('users')->insertGetId(['first_name' => 'B', 'email' => 'b@x.test', 'role' => USER_ROLE_OWNER]);
        $owner = Owner::create(['user_id' => $id]);       // admin, affiliate, invite: no signup_source

        $this->assertNotNull($owner->fresh()->public_verified_at);
        $this->assertTrue($this->check()->isPublic($id));
    }

    public function test_without_the_new_columns_everyone_is_public_as_before(): void
    {
        Schema::table('owners', fn ($t) => $t->dropColumn(['signup_source', 'public_verified_by']));
        Schema::table('owners', fn ($t) => $t->dropColumn('public_verified_at'));
        $this->app->forgetScopedInstances();
        $this->waitingOwnerWithoutColumns();

        $this->assertTrue($this->check()->isPublic(10));
        $this->assertSame(0, $this->check()->pendingCount());
    }

    private function waitingOwnerWithoutColumns(): void
    {
        DB::table('users')->insert(['id' => 10, 'first_name' => 'Ann', 'email' => 'o@x.test', 'role' => USER_ROLE_OWNER]);
        DB::table('owners')->insert(['user_id' => 10]);
    }

    // ── The free welcome SMS waits for a confirmed email ─────────────────────────

    public function test_the_welcome_sms_arrives_with_the_email_confirmation_not_before(): void
    {
        DB::table('packages')->insert(['name' => 'Free', 'pricing_model' => 'free', 'status' => ACTIVE, 'is_default' => 1, 'max_unit' => 30]);
        $this->signUp();
        $owner = $this->newOwner();
        $grants = fn () => DB::table('owner_credit_transactions')->where('reference', 'welcome-sms-' . $owner->id)->count();

        $this->assertSame(0, $grants());
        $this->get(route('user.email.verified', $owner->fresh()->verify_token));
        $this->assertSame(1, $grants());
        app(UserEmailVerifyService::class)->confirm($owner->fresh());   // a second confirm grants nothing more
        $this->assertSame(1, $grants());
    }

    public function test_with_confirmation_off_the_welcome_sms_comes_at_sign_up_as_before(): void
    {
        $this->settings(['email_verification_status' => 0]);
        DB::table('packages')->insert(['name' => 'Free', 'pricing_model' => 'free', 'status' => ACTIVE, 'is_default' => 1, 'max_unit' => 30]);
        $this->signUp();

        $this->assertSame(1, DB::table('owner_credit_transactions')->where('reference', 'welcome-sms-' . $this->newOwner()->id)->count());
    }

    // ── What the public can see of a waiting owner ───────────────────────────────

    public function test_a_waiting_owners_homes_are_off_every_public_list_until_checked(): void
    {
        $this->waitingOwner(10);
        $this->home(10, 1, 2);
        DB::table('users')->insert(['id' => 20, 'first_name' => 'Ben', 'email' => 'ben@x.test', 'role' => USER_ROLE_OWNER]);
        DB::table('owners')->insert(['user_id' => 20, 'public_verified_at' => now()]);
        $this->home(20, 2, 1);
        $svc = app(PropertyService::class);

        $this->assertSame([2], collect($svc->getEmptyUnitsGroupedByProperty(false))->pluck('property_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $this->assertCount(0, $svc->getVacantUnitsGroupedForOwner(10));
        $this->assertCount(0, $svc->getVacantUnitsForProperty(1));
        $this->assertSame(1, \App\Models\PropertyUnit::listable()->count());                       // only Ben's
        $this->assertSame(2, \App\Models\PropertyUnit::listable(false)->where('property_id', 1)->count());
        // The owner's own view still has them.
        $this->assertCount(2, $svc->getVacantUnitsGroupedForOwner(10, false)->flatten());

        $this->check()->verify(10, 1);
        $this->app->forgetScopedInstances();
        $this->assertCount(2, app(PropertyService::class)->getVacantUnitsGroupedForOwner(10)->flatten());
    }

    public function test_a_waiting_owners_storefront_and_qr_pages_are_not_found_by_the_public(): void
    {
        $this->waitingOwner(10);
        $this->home(10, 1, 2);
        Schema::create('property_page_scans', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->date('day'); $t->unsignedInteger('scans')->default(0); $t->timestamps(); });

        $this->get(route('storefront.owner', 'tok10'))->assertNotFound();
        $this->get(route('storefront.property', 1))->assertNotFound();
        $this->get(route('storefront.short', 'ABC1XY'))->assertNotFound();
        $this->assertSame(0, (int) DB::table('property_page_scans')->count());
    }

    public function test_the_owner_sees_their_own_pages_as_a_private_preview(): void
    {
        $this->waitingOwner(10);
        $this->home(10, 1, 2);
        $this->actingAs(User::find(10));

        $data = app(\App\Http\Controllers\Storefront\VacancyStorefrontController::class)->property(1)->getData();
        $this->assertTrue($data['ownerPreview']);
        $this->assertCount(2, $data['groups']->first()->units);
    }

    public function test_a_waiting_owners_home_takes_no_applications_however_the_request_is_made(): void
    {
        $this->waitingOwner(10);
        $this->home(10, 1, 1);
        $unitId = (int) DB::table('property_units')->value('id');

        $r = $this->postJson(route('tenant.house-hunt.application.submit'), ['property_unit_id' => $unitId, 'first_name' => 'Joy', 'last_name' => 'W', 'email' => 'joy@x.test', 'contact_number' => '0733000000']);

        $this->assertStringContainsString('no longer available', (string) $r->json('message'));
        $this->assertSame(0, DB::table('house_hunt_applications')->count());
    }

    public function test_instant_booking_is_never_advertised_or_used_for_a_waiting_owner(): void
    {
        $this->waitingOwner(10);
        $this->home(10, 1, 1);
        $app = new \App\Models\HouseHuntApplication(['property_unit_id' => (int) DB::table('property_units')->value('id')]);
        // Not paused, so the check is the only thing that can say no here.
        $this->mock(\App\Services\OwnerStandingService::class, fn ($m) => $m->shouldReceive('isPaused')->andReturn(false));

        $this->assertFalse(InstantBookService::advertised(1));
        $res = app(InstantBookService::class)->attempt($app);
        $this->assertFalse($res['booked']);
        $this->assertStringContainsString('check', (string) $res['reason']);

        $this->check()->verify(10, 1);                                       // the check was the only reason
        $this->app->forgetScopedInstances();
        $this->assertTrue(InstantBookService::advertised(1));
    }

    public function test_the_team_check_shows_on_the_booking_list_as_waiting_on_us_not_as_a_mistake(): void
    {
        $this->waitingOwner(10);
        $row = collect(app(InstantBookService::class)->readiness(10)['checks'])->firstWhere('key', 'public_check');

        $this->assertNotNull($row);
        $this->assertFalse($row['ok']);
        $this->assertTrue($row['waiting'] ?? false);                         // amber "In progress", not a red cross

        $this->check()->verify(10, 1);
        $this->app->forgetScopedInstances();
        $this->assertNull(collect(app(InstantBookService::class)->readiness(10)['checks'])->firstWhere('key', 'public_check'));
    }

    public function test_a_waiting_owners_sale_listing_is_hidden_and_takes_no_enquiries(): void
    {
        $this->waitingOwner(10);
        DB::table('listings')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Plot', 'slug' => 'plot', 'city' => 'nairobi']);
        $svc = new \App\Services\Listing\ListingService;

        $this->assertCount(0, $svc->getAllActive(new \Illuminate\Http\Request, false));
        $this->assertCount(0, $svc->getByCity('nairobi'));
        try {
            $svc->getBySlug('plot');
            $this->fail('A waiting owner\'s listing must not be public.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->check()->verify(10, 1);
        $this->app->forgetScopedInstances();
        $this->assertCount(1, (new \App\Services\Listing\ListingService)->getAllActive(new \Illuminate\Http\Request, false));
    }

    // ── The admin side: check, queue, switch ─────────────────────────────────────

    public function test_verifying_makes_the_homes_public_tells_the_owner_and_only_counts_once(): void
    {
        $this->waitingOwner(10);
        $this->actingAs(User::find(1));

        $this->post(route('admin.owner.public-check', 10))->assertSessionHas('success');
        $owner = Owner::where('user_id', 10)->first();
        $this->assertNotNull($owner->public_verified_at);
        $this->assertSame(1, (int) $owner->public_verified_by);
        $this->assertSame(1, DB::table('notifications')->where('user_id', 10)->where('title', 'Your homes are now public')->count());

        $this->post(route('admin.owner.public-check', 10))->assertSessionHas('info');
        $this->assertSame(1, DB::table('notifications')->where('user_id', 10)->where('title', 'Your homes are now public')->count());
    }

    public function test_only_an_admin_can_verify(): void
    {
        $this->waitingOwner(10);
        $this->waitingOwner(11);
        $this->actingAs(User::find(11));

        $this->post(route('admin.owner.public-check', 10));
        $this->assertNull(Owner::where('user_id', 10)->value('public_verified_at'));
    }

    public function test_the_queue_page_lists_who_waits_and_the_menu_counts_them(): void
    {
        $this->waitingOwner(10);
        $this->actingAs(User::find(1));

        $this->assertSame(1, app(\App\Services\NavBadgeService::class)->forAdmin()['owner_check']);
        $data = app(\App\Http\Controllers\Admin\OwnerController::class)->awaitingCheck()->getData();
        $this->assertSame([10], $data['pending']->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_system_health_warns_then_texts_then_clears_itself(): void
    {
        config(['settings.owner_public_check_warn_hours' => 4, 'settings.owner_public_check_alert_hours' => 24]);
        $this->waitingOwner(10, [], ['created_at' => now()->subHours(2)]);
        $open = fn () => SystemIncident::where('dedup_key', OwnerPublicCheck::INCIDENT_KEY)->where('status', '!=', SystemIncident::STATUS_RESOLVED)->first();

        $this->artisan('owners:public-check')->assertSuccessful();
        $this->assertNull($open());                                         // 2 hours: not late yet

        DB::table('owners')->update(['created_at' => now()->subHours(5)]);
        $this->artisan('owners:public-check');
        $this->assertSame(SystemIncident::SEVERITY_WARNING, $open()->severity);

        DB::table('owners')->update(['created_at' => now()->subHours(25)]);
        $this->artisan('owners:public-check');
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $open()->severity);

        $this->check()->verify(10, 1);                                      // nobody waits: it clears
        $this->assertNull($open());
    }

    public function test_switching_the_check_off_releases_everyone_waiting_and_on_again_holds_new_ones(): void
    {
        $this->waitingOwner(10);
        $this->waitingOwner(11);
        $this->actingAs(User::find(1));

        $this->post(route('admin.owner.awaiting-check.setting'), ['enabled' => '0'])->assertSessionHas('success');
        $this->assertSame(0, Owner::whereNull('public_verified_at')->count());
        $this->assertSame('0', (string) getOption('owner_public_check'));

        $this->post(route('admin.owner.awaiting-check.setting'), ['enabled' => '1']);
        $this->assertSame('1', (string) getOption('owner_public_check'));
    }

    // ── 4. Tenant logins past the first few wait for the email ───────────────────

    public function test_past_the_first_few_tenants_logins_wait_for_the_landlords_email(): void
    {
        $this->waitingOwner(10);
        [$t1, $t2, $t3] = $this->tenantOf(10, 3);                          // limit is 2 in these settings
        Bus::fake([\App\Jobs\SendSmsJob::class]);

        foreach ([$t1, $t2, $t3] as $t) {
            (new SendTenantCredentialsJob($t, 'pw', 'both'))->handle();
        }

        $this->assertNull(User::find($t1)->credentials_held_at);
        $this->assertNull(User::find($t2)->credentials_held_at);
        $this->assertNotNull(User::find($t3)->credentials_held_at);
        Bus::assertDispatchedTimes(\App\Jobs\SendSmsJob::class, 2);       // the held one sent nothing
        $this->assertSame(1, app(TenantLoginHold::class)->heldCount(10));
    }

    public function test_held_logins_show_on_the_tenants_and_sms_pages_and_on_that_tenants_own_page(): void
    {
        $owner = $this->waitingOwner(10);
        [$t1, $t2, $t3] = $this->tenantOf(10, 3);
        User::whereKey([$t2, $t3])->update(['credentials_held_at' => now()]);
        $this->actingAs($owner);
        $note = fn (array $with) => view('owner.partials.held-logins-note', $with)->render();

        $tenants = $note(['context' => 'tenants']);
        $this->assertStringContainsString('csHeldLoginsNote', $tenants);
        $this->assertStringContainsString('2 tenant logins are on hold', $tenants);

        $sms = $note(['context' => 'sms']);
        $this->assertStringContainsString('Not sent and not charged yet', $sms);

        $this->assertStringContainsString('Login on hold', $note(['context' => 'tenant', 'tenantUserId' => $t3, 'tenantName' => 'T3']));
        $this->assertStringNotContainsString('Login on hold', $note(['context' => 'tenant', 'tenantUserId' => $t1, 'tenantName' => 'T1']));

        // The pages that send or charge logins carry the notice (a page losing its include fails here).
        foreach (['owner/tenants/index', 'owner/sms-credits/index', 'owner/tenants/details/profile'] as $page) {
            $this->assertStringContainsString("owner.partials.held-logins-note", file_get_contents(resource_path("views/{$page}.blade.php")), $page);
        }
    }

    public function test_the_hold_notice_never_counts_or_flags_another_landlords_tenants(): void
    {
        $this->waitingOwner(10);
        $other = $this->waitingOwner(11);
        [$theirs] = $this->tenantOf(10, 1);
        User::whereKey($theirs)->update(['credentials_held_at' => now()]);
        $this->actingAs($other);

        $this->assertSame('', trim(view('owner.partials.held-logins-note', ['context' => 'tenants'])->render()));
        $this->assertSame('', trim(view('owner.partials.held-logins-note', ['context' => 'tenant', 'tenantUserId' => $theirs])->render()));
        $this->assertFalse(app(TenantLoginHold::class)->isHeld($theirs, 11));
        $this->assertTrue(app(TenantLoginHold::class)->isHeld($theirs, 10));
    }

    public function test_the_property_pages_header_doesnt_call_waiting_homes_live(): void
    {
        $src = file_get_contents(resource_path('views/owner/storefront/share.blade.php'));
        $this->assertMatchesRegularExpression('/!\s*empty\(\$awaitingCheck\)\s*\?\s*__\(\'— they go live after our check\'\)/', $src);
    }

    public function test_confirming_the_email_sends_the_held_logins_with_a_fresh_password(): void
    {
        $owner = $this->waitingOwner(10, ['verify_token' => 'vt10']);
        [, , $t3] = $this->tenantOf(10, 3);
        DB::table('users')->where('id', $t3)->update(['credentials_held_at' => now(), 'password' => 'old-hash']);
        Bus::fake([SendTenantCredentialsJob::class]);

        app(UserEmailVerifyService::class)->confirm($owner);

        Bus::assertDispatched(SendTenantCredentialsJob::class, fn ($job) => $job->userId === $t3);
        $this->assertNull(User::find($t3)->credentials_held_at);
        $this->assertNotSame('old-hash', User::find($t3)->password);
    }

    public function test_the_admins_check_also_sends_the_held_logins(): void
    {
        $this->waitingOwner(10);
        [, , $t3] = $this->tenantOf(10, 3);
        DB::table('users')->where('id', $t3)->update(['credentials_held_at' => now()]);
        Bus::fake([SendTenantCredentialsJob::class]);

        $this->check()->verify(10, 1);

        Bus::assertDispatched(SendTenantCredentialsJob::class, fn ($job) => $job->userId === $t3);
    }

    public function test_no_hold_for_confirmed_checked_or_person_made_landlords_or_when_confirmation_is_off(): void
    {
        $hold = fn () => app(TenantLoginHold::class);
        $this->waitingOwner(10, ['email_verified_at' => now()]);          // confirmed
        $this->waitingOwner(11, [], ['public_verified_at' => now()]);     // checked
        $this->waitingOwner(12, [], ['signup_source' => null]);           // made by a person
        $this->waitingOwner(13);                                          // the one that is held
        foreach ([10, 11, 12, 13] as $o) {
            $this->tenantOf($o, 3);
        }
        $third = fn ($o) => (int) User::where('owner_user_id', $o)->orderBy('id')->skip(2)->value('id');

        $this->assertFalse($hold()->shouldHold(10, $third(10)));
        $this->assertFalse($hold()->shouldHold(11, $third(11)));
        $this->assertFalse($hold()->shouldHold(12, $third(12)));
        $this->assertTrue($hold()->shouldHold(13, $third(13)));

        $this->settings(['email_verification_status' => 0]);
        $this->assertFalse($hold()->shouldHold(13, $third(13)));
    }

    public function test_resend_login_says_honestly_that_the_login_waits(): void
    {
        $this->waitingOwner(10);
        $ids = $this->tenantOf(10, 3);
        foreach ($ids as $uid) {
            DB::table('tenants')->insert(['user_id' => $uid, 'owner_user_id' => 10, 'status' => TENANT_STATUS_ACTIVE]);
        }
        $this->actingAs(User::find(10));
        Bus::fake([SendTenantCredentialsJob::class]);
        $third = (int) DB::table('tenants')->where('user_id', $ids[2])->value('id');

        $res = app(\App\Services\TenantService::class)->resendLogin($third);
        $this->assertStringContainsString('as soon as you confirm your email', $res['message']);
        $this->assertNotNull(User::find($ids[2])->credentials_held_at);
        Bus::assertNotDispatched(SendTenantCredentialsJob::class);

        $bulk = app(\App\Services\TenantService::class)->bulkResendLogins();
        $this->assertSame(2, $bulk['count']);                                // the first two go out
        $this->assertSame(1, $bulk['held']);
        $this->assertStringContainsString('as soon as you confirm your email', (string) $bulk['warning']);
        Bus::assertDispatchedTimes(SendTenantCredentialsJob::class, 2);
    }

    public function test_an_import_counts_a_held_invite_so_its_progress_still_finishes(): void
    {
        (require database_path('migrations/2026_08_17_000003_create_tenant_imports_table.php'))->up();
        (require database_path('migrations/2026_08_17_000004_add_invite_counters_to_tenant_imports.php'))->up();
        Schema::table('tenant_imports', fn ($t) => $t->unsignedInteger('invites_held')->default(0));
        $this->waitingOwner(10);
        [, , $t3] = $this->tenantOf(10, 3);
        $importId = DB::table('tenant_imports')->insertGetId(['owner_user_id' => 10, 'original_filename' => 't.csv', 'stored_path' => 'x/t.csv', 'invites_queued' => 1]);

        (new SendTenantImportInvite($importId, $t3, 'pw', 'both'))->handle();

        $row = DB::table('tenant_imports')->find($importId);
        $this->assertSame(1, (int) $row->invites_held);
        $this->assertSame(0, (int) $row->invites_sent + (int) $row->invites_failed);
        $this->assertNotNull(User::find($t3)->credentials_held_at);
    }

    // ── Nothing changes for anyone already here ──────────────────────────────────

    public function test_the_migration_marks_every_existing_owner_checked(): void
    {
        Schema::table('owners', fn ($t) => $t->dropColumn(['signup_source', 'public_verified_by']));
        Schema::table('owners', fn ($t) => $t->dropColumn('public_verified_at'));
        Schema::table('users', fn ($t) => $t->dropColumn('credentials_held_at'));
        DB::table('users')->insert(['id' => 10, 'first_name' => 'Old', 'email' => 'old@x.test', 'role' => USER_ROLE_OWNER]);
        DB::table('owners')->insert(['user_id' => 10]);

        // Not set yet on a fresh install: the migration plants it.
        config(['settings' => array_diff_key(config('settings'), ['owner_public_check' => 1])]);
        (require database_path('migrations/2026_12_25_000001_add_owner_public_check.php'))->up();
        $this->app->forgetScopedInstances();

        $this->assertNotNull(DB::table('owners')->where('user_id', 10)->value('public_verified_at'));
        $this->assertTrue($this->check()->isPublic(10));
        $this->assertSame('1', (string) DB::table('settings')->where('option_key', 'owner_public_check')->value('option_value'));
    }
}
