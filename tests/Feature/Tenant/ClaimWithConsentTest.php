<?php

namespace Tests\Feature\Tenant;

use App\Jobs\SendSmsJob;
use App\Models\AccountClaim;
use App\Models\HouseHuntApplication;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountClaimService;
use App\Services\TenantApplicationService;
use App\Services\TenantService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Claim with consent (ledger 2026-12-28). An existing tenant account is linked to a landlord only with proof
 * its holder agrees: logged in as it, or "Yes, this is me" on a link sent to the account's OWN email + phone.
 *
 * The hole this closes: a guest applying with another person's email got that person's account linked AND
 * its phone replaced by the applicant's, so the owner's "resend login details" texted a new password to the
 * applicant (account takeover). Owner-add's dead end for a Helper / another landlord's moved-out tenant is
 * replaced by the same consent request. A consent-linked account stays the holder's: the owner can't change
 * its name/email/phone or reset its login, and deleting/discarding the tenancy never deletes the account.
 */
class ClaimWithConsentTest extends TestCase
{
    use Concerns\MoveInHarness;

    private User $owner;
    private User $otherOwner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.claim_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'claim_sqlite']);
        DB::purge('claim_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-12-28 09:00:00'));
        config(['settings' => ['send_email_status' => 0, 'application_payment_days' => 3, 'application_hold_days' => 7]]);
        config(['mail.status' => 0]); // SMS carries the link in these tests (the job is faked and inspected)

        $this->schema();
        Schema::table('users', function ($t) {
            $t->string('password')->nullable(); $t->boolean('must_change_password')->default(false);
            $t->timestamp('last_login_at')->nullable();
        });
        Schema::table('tenants', function ($t) {
            $t->string('job')->nullable(); $t->integer('age')->nullable(); $t->integer('family_member')->nullable();
            $t->date('lease_end_date')->nullable(); $t->integer('due_date')->nullable();
            $t->unsignedTinyInteger('late_fee_type')->nullable(); $t->decimal('late_fee', 14, 2)->nullable();
            $t->decimal('incident_receipt', 14, 2)->nullable(); $t->unsignedBigInteger('image_id')->nullable();
            $t->date('rent_bills_from')->nullable();
        });
        Schema::table('tenant_details', function ($t) {
            foreach (['permanent', 'previous'] as $k) {
                $t->string("{$k}_address")->nullable(); $t->string("{$k}_country_id")->nullable();
                $t->string("{$k}_state_id")->nullable(); $t->string("{$k}_city_id")->nullable(); $t->string("{$k}_zip_code")->nullable();
            }
        });
        Schema::table('house_hunt_applications', function ($t) {
            $t->timestamp('account_confirmed_at')->nullable();
            $t->string('job')->nullable(); $t->integer('age')->nullable(); $t->integer('family_member')->nullable();
            $t->string('permanent_address')->nullable(); $t->string('permanent_country_id')->nullable();
            $t->string('permanent_state_id')->nullable(); $t->string('permanent_city_id')->nullable(); $t->string('permanent_zip_code')->nullable();
            $t->date('preferred_move_in')->nullable(); $t->string('source')->nullable(); $t->boolean('similar_homes_opt_in')->default(false);
        });
        // (SQLite reads an unknown double-quoted column as a string, so the "listing hidden" check needs the real column.)
        Schema::table('property_units', function ($t) {
            $t->timestamp('listing_hidden_until')->nullable();
        });
        Schema::create('currencies', function ($t) {
            $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable();
            $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->timestamps();
        });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES', 'currency_placement' => 'before', 'current_currency' => 'on']);
        Schema::create('file_managers', function ($t) {
            $t->id(); $t->string('file_type')->nullable(); $t->string('storage_type')->nullable(); $t->string('original_name')->nullable();
            $t->string('file_name')->nullable(); $t->string('folder_name')->nullable(); $t->string('origin_type')->nullable();
            $t->unsignedBigInteger('origin_id')->nullable(); $t->string('file_size')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('account_claims', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20);
            $t->unsignedBigInteger('house_hunt_application_id')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable();
            $t->json('payload')->nullable(); $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending');
            $t->timestamp('sent_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });

        $this->owner      = User::create(['first_name' => 'Olive', 'last_name' => 'Owner', 'email' => 'owner@example.test', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        $this->otherOwner = User::create(['first_name' => 'Other', 'last_name' => 'Owner', 'email' => 'other@example.test', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        User::create(['first_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN, 'status' => 1]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => $this->owner->id, 'name' => 'Block A']);
        DB::table('property_units')->insert([
            'id' => 7, 'property_id' => 1, 'unit_name' => 'A1', 'general_rent' => 30000,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 5,
        ]);
        RateLimiter::clear('account-claim-send:*');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ─────────────── helpers ─────────────── */

    /** The owner put someone else in A1 by another route, so a yes can only make a draft. */
    private function letA1Meanwhile(): void
    {
        $other = User::create(['first_name' => 'Otto', 'email' => 'otto' . uniqid() . '@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        Tenant::create(['user_id' => $other->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7, 'status' => TENANT_STATUS_ACTIVE]);
    }

    private function helper(array $attrs = []): User
    {
        return User::create(array_merge([
            'first_name' => 'Hana', 'last_name' => 'Helper', 'email' => 'hana@example.test',
            'contact_number' => '0712345678', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => null,
        ], $attrs));
    }

    /** Another landlord's tenant, with a tenancy in $status. */
    private function otherLandlordsTenant(int $status, array $attrs = []): User
    {
        $u = $this->helper(array_merge(['owner_user_id' => $this->otherOwner->id], $attrs));
        Tenant::create(['user_id' => $u->id, 'owner_user_id' => $this->otherOwner->id, 'status' => $status]);
        return $u;
    }

    private function apply(array $attrs = []): HouseHuntApplication
    {
        return HouseHuntApplication::create(array_merge([
            'property_unit_id' => 7, 'first_name' => 'Ivan', 'last_name' => 'Imposter', 'email' => 'ivan@example.test',
            'contact_number' => '0799000111', 'status' => HOUSE_HUNT_APPLICATION_PENDING,
        ], $attrs));
    }

    private function terms(): array
    {
        return ['unit_id' => 7, 'lease_start_date' => '2027-01-01', 'general_rent' => 30000, 'due_date' => 5];
    }

    private function approve(HouseHuntApplication $app): array
    {
        return app(TenantApplicationService::class)->approve($this->owner->id, $app->id, $this->terms(), false);
    }

    /** The plain token, read from the SMS the holder was sent (only the hash is stored). */
    private function tokenSentTo(string $phone): string
    {
        $token = null;
        Queue::assertPushed(SendSmsJob::class, function ($job) use ($phone, &$token) {
            if ($this->prop($job, 'numbers') !== [$phone] || ! preg_match('#/account/confirm/([A-Za-z0-9]+)#', $this->prop($job, 'message'), $m)) {
                return false;
            }
            $token = $m[1];
            return true;
        });
        return $token;
    }

    private function smsTo(string $phone): int
    {
        return Queue::pushed(SendSmsJob::class, fn ($job) => $this->prop($job, 'numbers') === [$phone])->count();
    }

    private function prop(object $o, string $name)
    {
        $r = new \ReflectionProperty($o, $name);
        $r->setAccessible(true);
        return $r->getValue($o);
    }

    private function svc(): AccountClaimService
    {
        return app(AccountClaimService::class);
    }

    /* ─────────────── House hunt: guests are never linked silently ─────────────── */

    public function test_a_guest_using_someone_elses_email_is_not_linked_and_the_phone_is_never_replaced(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['email' => 'hana@example.test']); // imposter's phone 0799000111

        try {
            $this->approve($app);
            $this->fail('Approval must wait for the account holder.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('confirm it’s them', $e->getMessage());
        }

        $hana->refresh();
        $this->assertSame('0712345678', $hana->contact_number); // the takeover path: never replaced
        $this->assertSame('Hana', $hana->first_name);
        $this->assertNull($hana->owner_user_id);
        $this->assertSame(0, Tenant::count());
        $this->assertNull($app->fresh()->user_id);

        // The holder was asked on the account's OWN phone, never the typed one.
        $claim = AccountClaim::first();
        $this->assertSame(AccountClaim::STATUS_PENDING, $claim->status);
        $this->assertSame($hana->id, (int) $claim->user_id);
        $this->assertSame($app->id, (int) $claim->house_hunt_application_id);
        $this->assertSame(1, $this->smsTo('0712345678'));
        $this->assertSame(0, $this->smsTo('0799000111'));
    }

    public function test_a_guest_matched_by_phone_line_in_another_spelling_is_asked_too(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['contact_number' => '+254 712 345 678']); // different email, Hana's line

        $this->expectExceptionMessage('confirm it’s them');
        try {
            $this->approve($app);
        } finally {
            $this->assertSame(1, User::where('role', USER_ROLE_TENANT)->count()); // no second account on the line
            $this->assertSame($hana->id, (int) AccountClaim::first()->user_id);
        }
    }

    public function test_email_and_phone_on_two_different_accounts_is_refused_and_nobody_is_messaged(): void
    {
        $this->helper();
        $this->helper(['email' => 'bob@example.test', 'contact_number' => '0722000222', 'first_name' => 'Bob']);
        $app = $this->apply(['email' => 'hana@example.test', 'contact_number' => '0722000222']);

        $this->expectExceptionMessage('two different accounts');
        try {
            $this->approve($app);
        } finally {
            $this->assertSame(0, AccountClaim::count());
            Queue::assertNotPushed(SendSmsJob::class);
        }
    }

    public function test_a_non_tenant_account_behind_the_email_is_refused_without_a_request(): void
    {
        $app = $this->apply(['email' => 'other@example.test']); // a landlord's email

        $this->expectExceptionMessage('can’t be a tenant');
        try {
            $this->approve($app);
        } finally {
            $this->assertSame(0, AccountClaim::count());
            $this->assertSame(USER_ROLE_OWNER, (int) $this->otherOwner->fresh()->role);
        }
    }

    public function test_a_soft_deleted_account_with_the_email_is_asked_instead_of_crashing_on_a_duplicate(): void
    {
        $hana = $this->helper();
        $hana->delete();
        $app = $this->apply(['email' => 'hana@example.test']);

        $this->expectExceptionMessage('confirm it’s them');
        try {
            $this->approve($app);
        } finally {
            $this->assertSame($hana->id, (int) AccountClaim::first()->user_id);
        }
    }

    public function test_the_application_form_asks_the_holder_and_tells_the_applicant_nothing_different(): void
    {
        $this->helper();
        // Guest submits through the real controller.
        $req = \App\Http\Requests\HouseApplicationRequest::create('/house-hunt/apply', 'POST', [
            'property_unit_id' => 7, 'first_name' => 'Ivan', 'last_name' => 'I', 'email' => 'hana@example.test', 'contact_number' => '0799000111',
        ]);
        $req->setContainer($this->app)->setRedirector($this->app['redirect'])->validateResolved();
        $plain = \App\Http\Requests\HouseApplicationRequest::create('/house-hunt/apply', 'POST', [
            'property_unit_id' => 7, 'first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.test', 'contact_number' => '0733000333',
        ]);
        $plain->setContainer($this->app)->setRedirector($this->app['redirect'])->validateResolved();

        $ctrl = app(\App\Http\Controllers\Listing\HouseHuntController::class);
        $matched = $ctrl->applicationStore($req)->getData(true);
        $fresh   = $ctrl->applicationStore($plain)->getData(true);

        $this->assertTrue($matched['status']);
        $this->assertTrue($fresh['status']);
        $this->assertSame($fresh['message'], $matched['message']); // no hint an account exists
        $this->assertSame(1, AccountClaim::count());
        $this->assertSame(1, $this->smsTo('0712345678'));
    }

    /* ─────────────── House hunt: "Already have an account? Sign in" (2026-12-28) ─────────────── */

    public function test_a_signed_in_applicant_applies_with_their_own_accounts_details(): void
    {
        $hana = $this->helper();
        $this->be($hana);
        $req = \App\Http\Requests\HouseApplicationRequest::create('/house-hunt/apply', 'POST', [
            'property_unit_id' => 7, 'first_name' => 'Typo', 'last_name' => 'Other', 'email' => 'hana.new@example.test', 'contact_number' => '0799000111',
        ]);
        $req->setContainer($this->app)->setRedirector($this->app['redirect'])->validateResolved();
        $r = app(\App\Http\Controllers\Listing\HouseHuntController::class)->applicationStore($req)->getData(true);

        $this->assertTrue($r['status']);
        $app = HouseHuntApplication::latest('id')->first();
        $this->assertSame([(int) $hana->id, 'Hana', 'Helper', 'hana@example.test', '0712345678'],
            [(int) $app->user_id, $app->first_name, $app->last_name, $app->email, $app->contact_number]);
        $this->assertSame(0, AccountClaim::count()); // signed in = proof; nobody is asked
    }

    public function test_sign_in_to_apply_comes_back_to_the_same_listing_and_unit(): void
    {
        $ctrl = app(\App\Http\Controllers\Listing\HouseHuntController::class);

        $r = $ctrl->signInToApply(Request::create('/house-hunt/apply/sign-in', 'GET', ['from' => '/house-hunt/view/5', 'unit' => 7]));
        $this->assertSame(route('login'), $r->getTargetUrl());
        $this->assertSame(url('/house-hunt/view/5') . '?apply=7', session('url.intended'));

        $ctrl->signInToApply(Request::create('/house-hunt/apply/sign-in', 'GET', ['from' => '/vacancies/o/' . str_repeat('aB3', 13) . 'x', 'unit' => 9]));
        $this->assertSame(url('/vacancies/o/' . str_repeat('aB3', 13) . 'x') . '?apply=9', session('url.intended'));

        // Never somewhere else: another site, or any other page of ours.
        foreach (['https://evil.example/x', '//evil.example', '/owner/dashboard', '/house-hunt/view/5/../../owner'] as $from) {
            $ctrl->signInToApply(Request::create('/house-hunt/apply/sign-in', 'GET', ['from' => $from, 'unit' => 7]));
            $this->assertSame(url('/house-hunt'), session('url.intended'), $from);
        }
    }

    public function test_the_form_offers_guests_a_sign_in_and_shows_a_signed_in_tenant_their_own_details(): void
    {
        $guest = view('listing.partials.apply-account-band')->render();
        $this->assertStringContainsString('Already have a Centresidence account?', $guest);
        $this->assertStringContainsString(route('house-hunt.apply.sign-in'), $guest);

        $this->be($this->helper());
        $mine = view('listing.partials.apply-account-band')->render();
        $this->assertStringNotContainsString('Already have a Centresidence account?', $mine);
        $this->assertStringContainsString('from your account', $mine);
    }

    /* ─────────────── House hunt: proof of ownership links ─────────────── */

    public function test_confirming_links_the_application_and_approval_keeps_the_accounts_own_details(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}

        $r = $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->assertTrue($r['ok']);
        $app->refresh();
        $this->assertSame($hana->id, (int) $app->user_id);
        $this->assertNotNull($app->account_confirmed_at);
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('title', 'like', '%confirmed their account%')->exists());

        $result = $this->approve($app);
        $this->assertSame($hana->id, (int) $result['tenant']->user_id);
        $hana->refresh();
        $this->assertSame('0712345678', $hana->contact_number);
        $this->assertSame('Hana', $hana->first_name);
        $this->assertSame('hana@example.test', $hana->email);
        $this->assertSame($this->owner->id, (int) $hana->owner_user_id);
    }

    public function test_a_used_link_cannot_be_used_again(): void
    {
        $this->helper();
        $app = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}
        $token = $this->tokenSentTo('0712345678');

        $this->assertTrue($this->svc()->accept($token)['ok']);
        $this->assertFalse($this->svc()->accept($token)['ok']);
        $this->assertFalse($this->svc()->decline($token)['ok']);
    }

    public function test_an_expired_link_links_nothing(): void
    {
        $this->helper();
        $app = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}
        $token = $this->tokenSentTo('0712345678');

        Carbon::setTestNow(now()->addDays(AccountClaimService::TTL_DAYS)->addMinute());
        $this->assertFalse($this->svc()->accept($token)['ok']);
        $this->assertNull($app->fresh()->user_id);
    }

    public function test_this_wasnt_me_links_nothing_and_tells_the_owner(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}

        $this->assertTrue($this->svc()->decline($this->tokenSentTo('0712345678'))['ok']);
        $this->assertNull($app->fresh()->user_id);
        $this->assertSame(AccountClaim::STATUS_DECLINED, AccountClaim::first()->status);
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('title', 'An applicant could not be confirmed')->exists());

        // Still can't be approved onto Hana's account (a declined request is not consent).
        $this->expectExceptionMessage('confirm it’s them');
        $this->approve($app->fresh());
    }

    public function test_dropping_the_application_kills_its_link(): void
    {
        $this->helper();
        $app = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}
        $token = $this->tokenSentTo('0712345678');

        app(TenantApplicationService::class)->drop($this->owner->id, $app->id);

        $this->assertSame(AccountClaim::STATUS_CANCELLED, AccountClaim::first()->status);
        $this->assertFalse($this->svc()->accept($token)['ok']);
    }

    public function test_opening_the_link_changes_nothing(): void
    {
        $this->helper();
        $app = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}

        // Mail scanners GET links: the page only shows the question.
        $view = app(\App\Http\Controllers\AccountClaimController::class)->show($this->tokenSentTo('0712345678'));
        $this->assertSame('ask', $view->getData()['state']);
        $this->assertSame(AccountClaim::STATUS_PENDING, AccountClaim::first()->status);
        $this->assertNull($app->fresh()->user_id);
    }

    public function test_a_logged_in_applicant_is_linked_without_their_details_being_overwritten(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['user_id' => $hana->id, 'first_name' => 'Typo', 'email' => 'hana@example.test', 'contact_number' => '0799000111']);

        $r = $this->approve($app);
        $this->assertSame($hana->id, (int) $r['tenant']->user_id);
        $hana->refresh();
        $this->assertSame('0712345678', $hana->contact_number);
        $this->assertSame('Hana', $hana->first_name);
        // Logged in = proof: recorded so the account stays the holder's own (no edit, no reset, no delete by the owner).
        $this->assertTrue($this->svc()->isConsentLinked($hana->id, $this->owner->id));
    }

    public function test_another_landlords_moved_out_tenant_can_now_be_approved_with_proof(): void
    {
        $tom = $this->otherLandlordsTenant(TENANT_STATUS_CLOSE, ['first_name' => 'Tom']);
        $app = $this->apply(['user_id' => $tom->id, 'email' => 'hana@example.test']);

        $r = $this->approve($app);
        $this->assertSame($tom->id, (int) $r['tenant']->user_id);
        $this->assertSame($this->owner->id, (int) $tom->fresh()->owner_user_id);
    }

    public function test_a_person_still_renting_elsewhere_is_refused_even_logged_in(): void
    {
        $amos = $this->otherLandlordsTenant(TENANT_STATUS_ACTIVE);
        $app  = $this->apply(['user_id' => $amos->id, 'email' => 'hana@example.test']);

        $this->expectExceptionMessage('still linked to a current tenancy');
        try {
            $this->approve($app);
        } finally {
            $this->assertSame($this->otherOwner->id, (int) $amos->fresh()->owner_user_id);
            $this->assertSame(1, Tenant::count());
        }
    }

    public function test_a_confirmation_is_refused_if_they_started_renting_elsewhere_meanwhile(): void
    {
        $hana = $this->helper();
        $app  = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}
        Tenant::create(['user_id' => $hana->id, 'owner_user_id' => $this->otherOwner->id, 'status' => TENANT_STATUS_ACTIVE]);

        $r = $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->assertFalse($r['ok']);
        $this->assertNull($app->fresh()->user_id);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, AccountClaim::first()->status);
    }

    public function test_one_account_gets_at_most_three_messages_a_day(): void
    {
        $this->helper();
        foreach (range(1, 4) as $i) {
            $app = $this->apply(['email' => 'hana@example.test', 'contact_number' => '07990001' . $i . '0']);
            try { $this->approve($app); } catch (\RuntimeException $e) {}
        }
        $this->assertSame(3, $this->smsTo('0712345678'));
        $this->assertSame(4, AccountClaim::count());
    }

    /* ─────────────── Owner-add: claim with consent ─────────────── */

    private function step1(array $fields, ?int $id = null): array
    {
        $this->be($this->owner);
        $req = Request::create('/owner/tenant/store', 'POST', array_merge([
            'step' => FORM_STEP_ONE, 'first_name' => 'Hannah', 'last_name' => 'Typed', 'email' => 'hana@example.test',
            'contact_number' => '0712345678', 'job' => 'Nurse', 'permanent_address' => '12 Elm Rd',
        ], $fields, $id ? ['id' => $id] : []));
        $this->app->instance('request', $req);
        return (new TenantService())->step1($req)->getData(true);
    }

    /** Add Tenant step 2 (unit + terms); on a held request when $claimId is given. */
    private function step2(array $fields = [], ?int $claimId = null, ?int $tenantId = null): array
    {
        $this->be($this->owner);
        $req = Request::create('/owner/tenant/store', 'POST', array_merge([
            'step' => FORM_STEP_TWO, 'property_id' => 1, 'unit_id' => 7, 'lease_start_date' => '2026-12-15',
            'general_rent' => 30000, 'security_deposit_type' => TYPE_FIXED, 'security_deposit' => 10000,
            'late_fee_type' => TYPE_FIXED, 'late_fee' => 0, 'incident_receipt' => 0, 'due_date' => 5,
            'claim_id' => $claimId, 'id' => $tenantId,
        ], $fields));
        $this->app->instance('request', $req);
        return (new TenantService())->step2($req)->getData(true);
    }

    /** Add Tenant step 3 (Save): on a held request it sends the link. */
    private function step3(?int $claimId, ?int $tenantId = null): array
    {
        $this->be($this->owner);
        $req = Request::create('/owner/tenant/store', 'POST', ['step' => FORM_STEP_THREE, 'claim_id' => $claimId, 'id' => $tenantId]);
        $this->app->instance('request', $req);
        return (new TenantService())->step3($req)->getData(true);
    }

    /**
     * The owner adds someone who already has an account and SAVES the wizard (which sends the request).
     * Without $unit the setup stops at step 1 (the person lands as a draft when they accept).
     */
    private function ownerAdd(array $fields = [], bool $unit = true, array $unitFields = []): AccountClaim
    {
        $r = $this->step1($fields);
        $this->assertTrue($r['status'], $r['message']);
        $claimId = (int) $r['data']['claim_id'];
        if ($unit) {
            $r2 = $this->step2($unitFields, $claimId);
            $this->assertTrue($r2['status'], $r2['message']);
        }
        $r3 = $this->step3($claimId);
        $this->assertTrue($r3['status'], $r3['message']);

        return AccountClaim::find($claimId);
    }

    public function test_owner_add_of_a_helper_holds_a_request_and_creates_nothing(): void
    {
        $hana = $this->helper();

        $r = $this->step1([]);
        $this->assertTrue($r['status']);
        $this->assertNotEmpty($r['data']['claim_id']);
        $this->assertSame('nextStep1', $r['data']['step']); // the owner carries on with the setup
        $this->assertStringContainsString('already has a Centresidence account', $r['message']);
        $this->assertSame(0, $this->smsTo('0712345678')); // nothing is sent until the setup is saved

        $this->assertSame(0, Tenant::count());
        $hana->refresh();
        $this->assertSame('Hana', $hana->first_name); // the owner's typed name is never written onto the account
        $this->assertNull($hana->owner_user_id);
        $claim = AccountClaim::first();
        $this->assertSame(AccountClaim::KIND_OWNER_ADD, $claim->kind);
        $this->assertSame('Nurse', $claim->payload['job']);

        $this->assertTrue($this->step2([], $claim->id)['status']); // the home and rent
        $this->assertTrue($this->step3($claim->id)['status']); // Save
        $this->assertSame(1, $this->smsTo('0712345678'));
        $this->assertSame(0, Tenant::count());
    }

    public function test_accepting_carries_what_the_owner_typed_into_the_tenancy(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        $this->letA1Meanwhile(); // the draft path, where what was typed is all there is

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);

        $tenant = Tenant::where('user_id', $hana->id)->first();
        $this->assertSame($hana->id, (int) $tenant->user_id);
        $this->assertSame($this->owner->id, (int) $tenant->owner_user_id);
        $this->assertSame(TENANT_STATUS_DRAFT, (int) $tenant->status);
        $this->assertSame('Nurse', $tenant->job);
        $this->assertSame('12 Elm Rd', DB::table('tenant_details')->where('tenant_id', $tenant->id)->value('permanent_address'));
        $hana->refresh();
        $this->assertSame($this->owner->id, (int) $hana->owner_user_id);
        $this->assertSame('Hana', $hana->first_name);
        $this->assertSame($tenant->id, (int) AccountClaim::first()->tenant_id);
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('title', 'like', '%finish adding them%')->exists());
    }

    public function test_owner_add_of_someone_renting_elsewhere_is_refused_without_a_request(): void
    {
        $this->otherLandlordsTenant(TENANT_STATUS_ACTIVE);

        $r = $this->step1([]);
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('still linked to a current tenancy', $r['message']);
        $this->assertSame(0, AccountClaim::count());
    }

    public function test_owner_add_of_another_landlords_moved_out_tenant_asks_them(): void
    {
        $this->otherLandlordsTenant(TENANT_STATUS_CLOSE);

        $r = $this->step1([]);
        $this->assertNotEmpty($r['data']['claim_id']);
        $this->assertSame(1, AccountClaim::count());
    }

    public function test_the_owners_own_returning_tenant_is_still_reconnected_without_a_request(): void
    {
        $back = $this->helper(['owner_user_id' => $this->owner->id]);
        Tenant::create(['user_id' => $back->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_CLOSE]);

        $r = $this->step1([]);
        $this->assertTrue($r['status']);
        $this->assertArrayNotHasKey('claim_id', $r['data']);
        $this->assertSame(0, AccountClaim::count());
        $this->assertSame(2, Tenant::where('user_id', $back->id)->count());
    }

    /* ─── Signed in, the holder answers from their dashboard (2026-12-28) ─── */

    public function test_a_signed_in_holder_sees_the_request_and_yes_makes_them_the_tenant(): void
    {
        $hana = $this->helper();
        $claim = $this->heldForA1();

        $this->assertSame([$claim->id], $this->svc()->pendingForHolder($hana)->pluck('id')->all());
        $r = $this->svc()->acceptForHolder((int) $claim->id, $hana);
        $this->assertTrue($r['ok'], $r['message']);

        $t = Tenant::where('user_id', $hana->id)->first();
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) $t->status);
        $this->assertSame(7, (int) $t->unit_id);
        $this->assertSame(AccountClaim::STATUS_ACCEPTED, $claim->fresh()->status);
        $this->assertCount(0, $this->svc()->pendingForHolder($hana));
    }

    public function test_the_request_also_rings_their_bell_and_opens_their_dashboard(): void
    {
        $hana = $this->helper();
        $this->heldForA1();

        $bell = DB::table('notifications')->where('user_id', $hana->id)->get();
        $this->assertCount(1, $bell);
        $this->assertSame(route('tenant.dashboard'), $bell[0]->url);
        $this->assertStringContainsString('wants to add you as their tenant', $bell[0]->title);
        $this->assertNotNull($bell[0]->sender_id); // a null sender never shows in the bell
        $this->assertSame(1, $this->smsTo('0712345678')); // and the text still goes
    }

    public function test_an_account_with_no_email_or_phone_still_gets_the_request_on_its_dashboard(): void
    {
        $hana = $this->helper(['email' => null, 'contact_number' => null]);
        $claim = $this->svc()->holdForOwnerAdd((int) $this->owner->id, $hana, ['first_name' => 'Hana', 'last_name' => 'H']);
        $claim->forceFill(['unit_id' => 7, 'property_id' => 1])->save();
        $this->svc()->finishHold($claim, null);

        $this->assertSame([$claim->id], $this->svc()->pendingForHolder($hana)->pluck('id')->all());
        $this->assertSame(1, DB::table('notifications')->where('user_id', $hana->id)->count());
    }

    public function test_a_request_is_only_sent_once_its_home_is_chosen(): void
    {
        $hana = $this->helper();
        $claimId = (int) $this->step1([])['data']['claim_id'];

        $r = $this->step3($claimId); // straight to Save, no unit
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('Choose the unit and rent first', $r['message']);
        $this->assertNull(AccountClaim::find($claimId)->sent_at);
        $this->assertSame(0, $this->smsTo('0712345678'));

        $this->expectException(\App\Exceptions\AccountClaimRefused::class);
        $this->svc()->resend(AccountClaim::find($claimId)); // the "Send" button can't skip it either
    }

    public function test_a_setup_the_landlord_has_not_sent_is_neither_shown_nor_answerable(): void
    {
        $hana = $this->helper();
        $claimId = (int) $this->step1([])['data']['claim_id']; // landlord still on step 1: nothing sent yet

        $this->assertCount(0, $this->svc()->pendingForHolder($hana));
        $this->assertFalse($this->svc()->acceptForHolder($claimId, $hana)['ok']);
        $this->assertFalse($this->svc()->declineForHolder($claimId, $hana)['ok']);
        $this->assertSame(AccountClaim::STATUS_PENDING, AccountClaim::find($claimId)->status);
        $this->assertSame(0, Tenant::where('user_id', $hana->id)->count());
    }

    public function test_nobody_else_can_answer_my_request_from_their_dashboard(): void
    {
        $hana = $this->helper();
        $claim = $this->heldForA1();
        $ivan = $this->helper(['email' => 'ivan@example.test', 'contact_number' => '0733000444', 'first_name' => 'Ivan']);

        $this->assertCount(0, $this->svc()->pendingForHolder($ivan));
        $this->assertFalse($this->svc()->acceptForHolder((int) $claim->id, $ivan)['ok']);
        $this->assertFalse($this->svc()->declineForHolder((int) $claim->id, $ivan)['ok']);
        $this->assertSame(AccountClaim::STATUS_PENDING, $claim->fresh()->status);
        $this->assertSame(0, Tenant::count());
    }

    public function test_an_expired_request_is_not_shown_or_answerable(): void
    {
        $hana = $this->helper();
        $claim = $this->heldForA1();
        $claim->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->assertCount(0, $this->svc()->pendingForHolder($hana));
        $this->assertFalse($this->svc()->acceptForHolder((int) $claim->id, $hana)['ok']);
    }

    public function test_a_signed_in_holder_can_say_this_wasnt_me(): void
    {
        $hana = $this->helper();
        $claim = $this->heldForA1();

        $this->assertTrue($this->svc()->declineForHolder((int) $claim->id, $hana)['ok']);
        $this->assertSame(AccountClaim::STATUS_DECLINED, $claim->fresh()->status);
        $this->assertSame(0, Tenant::count());
    }

    public function test_the_dashboard_answers_through_the_tenants_own_routes(): void
    {
        $hana = $this->helper();
        $claim = $this->heldForA1();
        $this->be($hana);

        $html = view('tenant.partials.account-requests')->render();
        $this->assertStringContainsString('wants to add you as their tenant', $html);
        $this->assertStringContainsString(route('tenant.account-request.accept', $claim->id), $html);
        $this->assertStringContainsString('A1', $html);

        $res = app(\App\Http\Controllers\Tenant\AccountRequestController::class)->accept((int) $claim->id);
        $this->assertSame(route('tenant.dashboard'), $res->getTargetUrl());
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::where('user_id', $hana->id)->value('status'));
    }

    /* ─── The account is constant, the tenancy comes and goes (user decision 2026-12-28) ─── */

    /** My moved-out tenant, matched later by phone only (the owner typed a new email). */
    private function myPastTenant(): User
    {
        $back = $this->helper(['owner_user_id' => $this->owner->id, 'first_name' => 'Hana', 'last_name' => 'Helper',
            'password' => \Illuminate\Support\Facades\Hash::make('her-own-secret')]);
        Tenant::create(['user_id' => $back->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_CLOSE]);
        return $back;
    }

    public function test_reconnecting_my_past_tenant_never_changes_their_name_email_phone_or_password(): void
    {
        $back = $this->myPastTenant();

        $r = $this->step1(['first_name' => 'Someone', 'last_name' => 'Else', 'email' => 'tempmail@example.test', 'contact_number' => '+254 712 345 678']);
        $this->assertTrue($r['status']);
        $this->assertStringContainsString('kept', $r['message']);

        $u = $back->fresh();
        $this->assertSame('Hana', $u->first_name);
        $this->assertSame('Helper', $u->last_name);
        $this->assertSame('hana@example.test', $u->email);           // before: replaced by the typed email
        $this->assertSame('0712345678', $u->contact_number);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('her-own-secret', $u->password));
        $this->assertSame(2, Tenant::where('user_id', $back->id)->count()); // a NEW tenancy on the same account
        $this->assertSame('hana@example.test', $r['data']['account']['email']); // the wizard shows the account's own
    }

    public function test_after_reconnecting_the_owner_cannot_edit_their_details_or_reset_their_login(): void
    {
        $back = $this->myPastTenant();
        $r = $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper']);
        $tenancy = (int) $r['data']['id'];

        $r = $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper', 'contact_number' => '0799000111'], $tenancy);
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('manages their own', $r['message']);
        $this->assertSame('0712345678', $back->fresh()->contact_number);

        $r = $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper', 'password' => 'owner-knows-it'], $tenancy);
        $this->assertFalse($r['status']);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('her-own-secret', $back->fresh()->password));

        $this->be($this->owner);
        $reset = (new TenantService())->resendLogin($tenancy);
        $this->assertFalse($reset['ok']);
        $this->assertStringContainsString('manages their own login', $reset['message']);
    }

    public function test_an_account_made_for_this_tenancy_alone_is_still_the_owners_to_correct(): void
    {
        $r = $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222']);
        $this->assertTrue($r['status']);
        $tenancy = (int) $r['data']['id'];
        // She signs in and sets her own password (so this isn't the never-used rule): still this tenancy alone.
        Tenant::find($tenancy)->user->forceFill(['last_login_at' => now(), 'must_change_password' => 0])->saveQuietly();

        $r = $this->step1(['first_name' => 'Norah', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000333'], $tenancy);
        $this->assertTrue($r['status']);
        $u = Tenant::find($tenancy)->user;
        $this->assertSame('Norah', $u->first_name);
        $this->assertSame('0711000333', $u->contact_number);
    }

    public function test_the_edit_page_locks_a_reconnected_accounts_details(): void
    {
        $back = $this->myPastTenant();
        $tenancy = (int) $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper'])['data']['id'];

        $this->assertTrue($this->svc()->isPersonsOwnAccount((int) $back->id, (int) $this->owner->id, $tenancy));
        $fresh = (int) $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222'])['data']['id'];
        $this->assertFalse($this->svc()->isPersonsOwnAccount((int) Tenant::find($fresh)->user_id, (int) $this->owner->id, $fresh));
    }

    /* ─── Never-used accounts stay correctable by the owner who made them (user 2026-12-28) ─── */

    /** Nora added with a typo'd phone, then her tenancy deleted: the account stays (owners delete tenancies only). */
    private function mistakenEntry(): User
    {
        $tenancy = (int) $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222'])['data']['id'];
        $this->be($this->owner);
        (new TenantService())->delete(new Request(['tenant_id' => $tenancy, 'email' => 'nora@example.test']));
        return Tenant::withTrashed()->find($tenancy)->user;
    }

    public function test_re_adding_a_mistaken_entry_nobody_used_corrects_it_and_sends_a_fresh_login(): void
    {
        $nora = $this->mistakenEntry();
        Queue::fake();

        $r = $this->step1(['first_name' => 'Norah', 'last_name' => 'Newton', 'email' => 'nora@example.test', 'contact_number' => '0711000333']);

        $this->assertTrue($r['status'], $r['message']);
        $this->assertStringContainsString('never used', $r['message']);
        $u = $nora->fresh();
        $this->assertSame(['Norah', 'Newton', '0711000333'], [$u->first_name, $u->last_name, $u->contact_number]); // before: kept the typo
        $this->assertArrayNotHasKey('account', $r['data']);                         // the form isn't locked
        Queue::assertPushed(\App\Jobs\SendTenantCredentialsJob::class, fn ($j) => true); // the first login went to the wrong number
        $tenancy = (int) $r['data']['id'];
        $this->assertFalse($this->svc()->isPersonsOwnAccount((int) $u->id, (int) $this->owner->id, $tenancy)); // edit + resend allowed
    }

    /** A discarded draft leaves an account with no tenancy at all: still only the owner who made it may correct it. */
    public function test_a_discarded_drafts_account_is_correctable_only_by_the_owner_who_made_it(): void
    {
        $tenancy = (int) $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222'])['data']['id'];
        $userId = (int) Tenant::find($tenancy)->user_id;
        $this->be($this->owner);
        $this->assertTrue((new TenantService())->discardDraft($tenancy)->getData(true)['status']);
        $this->assertSame(0, Tenant::withTrashed()->where('user_id', $userId)->count());

        $this->assertTrue($this->svc()->isNeverUsedAccountOf($userId, (int) $this->owner->id));
        $this->assertFalse($this->svc()->isNeverUsedAccountOf($userId, (int) $this->otherOwner->id));
    }

    public function test_once_the_account_was_signed_in_it_is_kept_as_it_is(): void
    {
        $nora = $this->mistakenEntry();
        $nora->forceFill(['last_login_at' => now()->subDay()])->saveQuietly();

        $r = $this->step1(['first_name' => 'Norah', 'last_name' => 'Newton', 'email' => 'nora@example.test', 'contact_number' => '0711000333']);

        $this->assertTrue($r['status'], $r['message']);
        $this->assertSame(['Nora', '0711000222'], [$nora->fresh()->first_name, $nora->fresh()->contact_number]);
        $this->assertSame('nora@example.test', $r['data']['account']['email']);
    }

    public function test_an_account_with_its_own_password_or_a_payment_or_from_before_sign_ins_were_recorded_is_kept(): void
    {
        $nora = $this->mistakenEntry();
        $svc = $this->svc();
        $owner = (int) $this->owner->id;
        $this->assertTrue($svc->isNeverUsedAccountOf((int) $nora->id, $owner));

        $nora->forceFill(['must_change_password' => 0])->saveQuietly();          // they set their own password
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));
        $nora->forceFill(['must_change_password' => 1])->saveQuietly();

        $inv = \App\Models\Invoice::create(['tenant_id' => Tenant::withTrashed()->where('user_id', $nora->id)->value('id'), 'owner_user_id' => $owner,
            'amount' => 100, 'status' => INVOICE_STATUS_PAID]);                     // money was paid on it
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));
        $inv->forceDelete();

        DB::table('users')->where('id', $nora->id)->update(['created_at' => '2026-09-15 10:00:00']); // sign-ins weren't recorded yet
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));
        DB::table('users')->where('id', $nora->id)->update(['created_at' => now()]);

        $claim = AccountClaim::create(['user_id' => $nora->id, 'owner_user_id' => $owner, 'kind' => AccountClaim::KIND_OWNER_ADD,
            'token_hash' => str_repeat('n', 64), 'status' => AccountClaim::STATUS_ACCEPTED]);   // she said yes to someone
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));
        $claim->delete();
        $app = HouseHuntApplication::create(['user_id' => $nora->id, 'property_unit_id' => 7, 'first_name' => 'Nora', 'status' => HOUSE_HUNT_APPLICATION_PENDING]); // she typed them herself
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));
        $app->forceDelete();
        $this->assertTrue($svc->isNeverUsedAccountOf((int) $nora->id, $owner));

        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, (int) $this->otherOwner->id)); // only the owner who made it
        Tenant::create(['user_id' => $nora->id, 'owner_user_id' => $this->otherOwner->id, 'status' => TENANT_STATUS_CLOSE]);
        $this->assertFalse($svc->isNeverUsedAccountOf((int) $nora->id, $owner));  // it has a life with another landlord
    }

    /** An owner only ever deletes a tenancy, never the account (user 2026-12-28), even a mistaken entry. */
    public function test_deleting_a_tenancy_never_deletes_the_account_even_a_mistaken_entry(): void
    {
        $tenancy = (int) $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222'])['data']['id'];
        $userId = (int) Tenant::find($tenancy)->user_id;

        $this->be($this->owner);
        $r = (new TenantService())->delete(new Request(['tenant_id' => $tenancy, 'email' => 'nora@example.test']))->getData(true);
        $this->assertTrue($r['status']);

        $u = User::withTrashed()->find($userId);
        $this->assertFalse($u->trashed()); // before: deleted with a "bare mis-entry"
        $u->ensureStandaloneTenancy();
        $this->assertTrue($u->fresh()->canSignInAsTenant()); // the account works with no tenancy
        $this->assertNotNull(Tenant::withTrashed()->find($tenancy)->deleted_at); // the tenancy is what goes
    }

    public function test_discarding_a_draft_never_deletes_the_account(): void
    {
        $tenancy = (int) $this->step1(['first_name' => 'Nora', 'last_name' => 'New', 'email' => 'nora@example.test', 'contact_number' => '0711000222'])['data']['id'];
        $userId = (int) Tenant::find($tenancy)->user_id;

        $this->be($this->owner);
        $this->assertTrue((new TenantService())->discardDraft($tenancy)->getData(true)['status']);

        $u = User::withTrashed()->find($userId);
        $this->assertNotNull($u); // before: force-deleted
        $this->assertFalse($u->trashed());
        $this->assertNull(Tenant::withTrashed()->find($tenancy));
        $u->ensureStandaloneTenancy();
        $this->assertTrue($u->fresh()->canSignInAsTenant());
    }

    public function test_discarding_a_consent_draft_never_deletes_the_holders_account(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        $this->letA1Meanwhile();
        $this->svc()->accept($this->tokenSentTo('0712345678'));
        $tenant = Tenant::where('user_id', $hana->id)->first();

        $this->be($this->owner);
        $r = (new TenantService())->discardDraft($tenant->id)->getData(true);
        $this->assertTrue($r['status']);

        $this->assertNotNull(User::withTrashed()->find($hana->id)); // before: force-deleted with the draft
        $this->assertFalse(User::withTrashed()->find($hana->id)->trashed());
        $this->assertNull(User::find($hana->id)->owner_user_id);
    }

    public function test_deleting_a_consent_tenant_never_deletes_the_holders_account(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        $this->svc()->accept($this->tokenSentTo('0712345678'));
        $tenant = Tenant::first();

        $this->be($this->owner);
        $r = (new TenantService())->delete(new Request(['tenant_id' => $tenant->id, 'email' => 'hana@example.test']))->getData(true);
        $this->assertTrue($r['status']);
        $this->assertFalse(User::withTrashed()->find($hana->id)->trashed());
    }

    public function test_the_owner_cannot_change_a_consent_tenants_phone_or_reset_their_login(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        $this->svc()->accept($this->tokenSentTo('0712345678'));
        $tenant = Tenant::first();

        // Changing the phone (the "resend login" SMS path) is refused.
        $r = $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper', 'contact_number' => '0799000111'], $tenant->id);
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('manages their own', $r['message']);
        $this->assertSame('0712345678', $hana->fresh()->contact_number);

        // Saving with the details unchanged still works (job etc. are the owner's to keep).
        $r = $this->step1(['first_name' => 'Hana', 'last_name' => 'Helper', 'contact_number' => '+254712345678', 'job' => 'Doctor'], $tenant->id);
        $this->assertTrue($r['status']);
        $this->assertSame('Doctor', $tenant->fresh()->job);

        $this->be($this->owner);
        $reset = (new TenantService())->resendLogin($tenant->id);
        $this->assertFalse($reset['ok']);
        $this->assertStringContainsString('manages their own login', $reset['message']);
    }

    public function test_another_owner_cannot_resend_or_withdraw_my_request(): void
    {
        $this->helper();
        $this->ownerAdd();
        $claim = AccountClaim::first();

        $this->be($this->otherOwner);
        $ctrl = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class);
        $this->assertFalse($ctrl->resend($claim->id)->getData(true)['status']);
        $this->assertFalse($ctrl->cancel($claim->id)->getData(true)['status']);
        $this->assertSame(AccountClaim::STATUS_PENDING, $claim->fresh()->status);

        $this->be($this->owner);
        $this->assertTrue($ctrl->cancel($claim->id)->getData(true)['status']);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, $claim->fresh()->status);
    }

    public function test_resend_rotates_the_link_and_waits_out_a_cooldown(): void
    {
        $this->helper();
        $this->ownerAdd();
        $claim = AccountClaim::first();
        $old = $this->tokenSentTo('0712345678');

        $this->expectExceptionMessage('a few minutes ago');
        try {
            $this->svc()->resend($claim);
        } finally {
            Carbon::setTestNow(now()->addMinutes(AccountClaimService::RESEND_COOLDOWN_MINUTES + 1));
            $this->assertTrue($this->svc()->resend($claim->fresh()));
            $this->assertFalse($this->svc()->accept($old)['ok']); // the old link stopped working
        }
    }

    /** The owner reads the cooldown in plain words; an unexpected failure is logged, never shown raw. */
    public function test_the_owner_sees_a_plain_reason_and_never_a_raw_error(): void
    {
        $this->helper();
        $this->ownerAdd();
        $claim = AccountClaim::first();
        $this->be($this->owner);
        $ctrl = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class);

        $r = $ctrl->resend($claim->id)->getData(true);
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('a few minutes ago', $r['message']);

        Carbon::setTestNow(now()->addMinutes(AccountClaimService::RESEND_COOLDOWN_MINUTES + 1));
        $this->mock(AccountClaimService::class, fn ($m) => $m->shouldReceive('resend')
            ->andThrow(new \Illuminate\Database\QueryException('select * from secret_table', [], new \Exception('SQLSTATE[HY000]: boom'))));
        $r = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class)->resend($claim->id)->getData(true);
        $this->assertFalse($r['status']);
        $this->assertStringNotContainsString('secret_table', $r['message']);
        $this->assertStringNotContainsString('SQLSTATE', $r['message']);
    }

    /* ─────────────── Guard-removal additions (each guard below was watched by no test) ─────────────── */

    public function test_a_confirmation_for_an_application_that_moved_on_links_nothing(): void
    {
        $this->helper();
        $app = $this->apply(['email' => 'hana@example.test']);
        try { $this->approve($app); } catch (\RuntimeException $e) {}
        $app->update(['status' => HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE]); // no longer waiting for approval

        $this->assertFalse($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $this->assertNull($app->fresh()->user_id);
    }

    public function test_accepting_an_owner_add_never_makes_a_second_tenancy(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        // Meanwhile they became this owner's tenant another way (e.g. booked through house hunt, logged in).
        Tenant::create(['user_id' => $hana->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_ACTIVE]);

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $this->assertSame(1, Tenant::where('user_id', $hana->id)->count());
    }

    public function test_an_answered_request_cannot_be_resent(): void
    {
        $this->helper();
        $this->ownerAdd();
        $this->svc()->accept($this->tokenSentTo('0712345678'));
        Carbon::setTestNow(now()->addHour());

        $this->expectExceptionMessage('already been answered');
        $this->svc()->resend(AccountClaim::first());
    }

    public function test_owner_add_with_email_and_phone_on_two_accounts_is_refused(): void
    {
        $this->helper();
        $this->helper(['email' => 'bob@example.test', 'contact_number' => '0722000222', 'first_name' => 'Bob']);

        $r = $this->step1(['contact_number' => '0722000222']);
        $this->assertFalse($r['status']);
        $this->assertStringContainsString('two different accounts', $r['message']);
        $this->assertSame(0, AccountClaim::count());
    }

    public function test_an_answered_request_cannot_be_withdrawn(): void
    {
        $this->helper();
        $this->ownerAdd();
        $this->svc()->accept($this->tokenSentTo('0712345678'));

        $this->be($this->owner);
        $r = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class)->cancel(AccountClaim::first()->id)->getData(true);
        $this->assertFalse($r['status']);
        $this->assertSame(AccountClaim::STATUS_ACCEPTED, AccountClaim::first()->status);
    }

    /* ─────────────── The owner finishes first; the holder's yes makes the tenancy active ─────────────── */

    /** A Peter-style moved-out tenant (or any Helper) the owner adds for unit A1, with the first invoice chosen. */
    private function heldForA1(array $unitFields = [], ?array $firstInvoice = ['mode' => 'prorate', 'deposit' => 10000]): AccountClaim
    {
        $r = $this->step1([]);
        $claimId = (int) $r['data']['claim_id'];
        $r2 = $this->step2($unitFields, $claimId);
        $this->assertTrue($r2['status'], $r2['message']);
        if ($firstInvoice) {
            $res = $this->svc()->holdFirstInvoice(AccountClaim::find($claimId), $firstInvoice['mode'],
                $firstInvoice['custom'] ?? null, $firstInvoice['deposit'] ?? null);
            $this->assertTrue($res['ok'], $res['message']);
        }
        $r3 = $this->step3($claimId);
        $this->assertTrue($r3['status'], $r3['message']);

        return AccountClaim::find($claimId);
    }

    public function test_the_whole_setup_is_held_and_nothing_touches_the_account_before_the_yes(): void
    {
        $hana = $this->otherLandlordsTenant(TENANT_STATUS_CLOSE); // Tom's case: another landlord's moved-out tenant
        $claim = $this->heldForA1(['general_rent' => 32000]);

        $this->assertSame(7, (int) $claim->unit_id);
        $this->assertSame(32000, (int) $claim->placement()['general_rent']);
        $this->assertSame('prorate', $claim->payload['first_invoice']['mode']);
        // Their account, their tenancies, their current landlord link: all untouched while waiting.
        $this->assertSame(1, Tenant::where('user_id', $hana->id)->count());
        $this->assertSame($this->otherOwner->id, (int) $hana->fresh()->owner_user_id);
        $this->assertSame(TENANT_STATUS_CLOSE, (int) $hana->fresh()->tenant->status);
        $this->assertSame(0, \App\Models\Invoice::count());
        $this->assertSame(30000, (int) DB::table('property_units')->where('id', 7)->value('general_rent')); // unit rent unchanged until the yes
    }

    public function test_the_yes_makes_them_active_in_the_unit_and_raises_the_chosen_first_invoice(): void
    {
        $hana = $this->otherLandlordsTenant(TENANT_STATUS_CLOSE);
        $this->heldForA1(['general_rent' => 32000]);

        $r = $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->assertTrue($r['ok']);
        $this->assertSame('placed', $r['outcome']);
        $this->assertSame('A1', $r['unit']);

        $t = Tenant::where('user_id', $hana->id)->where('owner_user_id', $this->owner->id)->first();
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) $t->status);
        $this->assertSame(7, (int) $t->unit_id);
        $this->assertSame(1, (int) $t->property_id);
        $this->assertSame(32000, (int) $t->general_rent);
        $this->assertSame('2026-12-15', substr((string) $t->lease_start_date, 0, 10));
        $this->assertSame(32000, (int) DB::table('property_units')->where('id', 7)->value('general_rent')); // the unit follows, as in step 2
        $this->assertSame($t->id, (int) $hana->fresh()->tenant->id); // their newest tenancy now
        $this->assertSame('Hana', $hana->fresh()->first_name);

        // Billing switched on, and the first invoice raised exactly as the owner chose: pro-rated from the
        // lease start (15 Dec: 17 of 31 days of 32,000) plus the deposit.
        $this->assertSame(1, DB::table('invoice_recurring_settings')->where('property_unit_id', 7)->where('status', ACTIVE)->count());
        $inv = \App\Models\Invoice::where('tenant_id', $t->id)->first();
        $this->assertNotNull($inv);
        $this->assertEqualsWithDelta(round(32000 / 31 * 17, 2) + 10000, (float) $inv->amount, 0.01);
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('title', 'like', '%now your tenant in A1%')->exists());
    }

    public function test_a_skipped_first_invoice_raises_nothing_and_rent_waits_for_the_next_cycle(): void
    {
        $this->helper();
        $this->heldForA1([], ['mode' => 'skip']);

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::first()->status);
        $this->assertSame(0, \App\Models\Invoice::count());
        // No charge for the first period really means none: the rent run waits for the next one.
        $this->assertNotNull(Tenant::first()->rent_bills_from);
        $this->assertTrue(DB::table('notifications')->where('body', 'like', '%Rent bills from%')->exists());
    }

    /** A request from a bulk import: its answer for the import month's rent and its opening balance, as the import holds them. */
    private function heldFromImport(string $mode, float $openingBalance = 0): AccountClaim
    {
        $claim = $this->heldForA1([], null);
        $p = (array) $claim->payload;
        $p['first_invoice'] = ['mode' => $mode, 'custom_amount' => null, 'deposit_amount' => null, 'import_period' => '2026-12-01'];
        if ($openingBalance > 0) {
            $p['opening_balance'] = $openingBalance;
        }
        $claim->payload = $p;
        $claim->save();

        return $claim;
    }

    public function test_an_import_request_accepted_in_the_import_month_skips_it_and_raises_the_opening_balance(): void
    {
        $this->helper();
        $claim = $this->heldFromImport('skip', 4500);
        $this->assertSame('KES 4,500.00', $this->svc()->describe($claim)['terms']['openingBalance'] ?? null); // shown before the yes

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $t = Tenant::where('owner_user_id', $this->owner->id)->first();
        $this->assertSame('2027-01-01', substr((string) $t->rent_bills_from, 0, 10));
        $invoices = \App\Models\Invoice::where('tenant_id', $t->id)->get();
        $this->assertCount(1, $invoices);                       // the balance, no rent for December
        $this->assertEquals(4500, $invoices[0]->amount);
        $this->assertNull($invoices[0]->billing_period);
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('body', 'like', '%opening balance%')->exists());
    }

    /** "Already collected" was said of the import month: accepted in January, January's rent is owed and billed. */
    public function test_an_import_request_accepted_in_a_later_month_bills_that_month(): void
    {
        $this->helper();
        $claim = $this->heldFromImport('skip');
        Carbon::setTestNow(Carbon::parse('2027-01-03 09:00:00'));
        $this->assertStringContainsString('rent', $this->svc()->describe($claim->fresh())['terms']['firstInvoice']); // not "no charge"
        $this->assertStringNotContainsString('no charge', $this->svc()->describe($claim->fresh())['terms']['firstInvoice']);

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $t = Tenant::where('owner_user_id', $this->owner->id)->first();
        $this->assertNull($t->rent_bills_from);
        $inv = \App\Models\Invoice::where('tenant_id', $t->id)->first();
        $this->assertNotNull($inv);
        $this->assertSame('2027-01-01', substr((string) $inv->billing_period, 0, 10));
    }

    public function test_an_unbilled_import_month_before_a_late_yes_is_named_to_the_owner(): void
    {
        $this->helper();
        $this->heldFromImport('full');
        Carbon::setTestNow(Carbon::parse('2027-01-03 09:00:00'));

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $t = Tenant::where('owner_user_id', $this->owner->id)->first();
        $this->assertSame(1, \App\Models\Invoice::where('tenant_id', $t->id)->count()); // January, never December silently
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)
            ->where('body', 'like', '%Rent for December 2026 wasn’t billed%')->exists());
    }

    public function test_no_choice_made_means_no_invoice_and_the_owner_is_pointed_to_raise_one(): void
    {
        $this->helper();
        $this->heldForA1([], null);

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);
        $t = Tenant::first();
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) $t->status);
        $this->assertSame(0, \App\Models\Invoice::count());
        $this->assertTrue(DB::table('notifications')->where('url', 'like', '%first_invoice=' . $t->id . '%')->exists());
    }

    public function test_a_unit_let_meanwhile_lands_as_a_draft_never_a_second_tenant_in_the_unit(): void
    {
        $hana = $this->helper();
        $this->heldForA1();
        // Meanwhile the owner put someone else in A1 by another route.
        $other = User::create(['first_name' => 'Otto', 'email' => 'otto@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        Tenant::create(['user_id' => $other->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7, 'status' => TENANT_STATUS_ACTIVE]);

        $r = $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->assertTrue($r['ok']);
        $this->assertSame('unit_taken', $r['outcome']);

        $t = Tenant::where('user_id', $hana->id)->first();
        $this->assertSame(TENANT_STATUS_DRAFT, (int) $t->status);
        $this->assertNull($t->unit_id);
        $this->assertNull($t->property_id); // the "awaiting landlord" view, never a half-placed tenancy
        $this->assertSame(1, Tenant::where('unit_id', 7)->where('status', TENANT_STATUS_ACTIVE)->count());
        $this->assertSame(0, \App\Models\Invoice::count());
        $this->assertTrue(DB::table('notifications')->where('body', 'like', '%was let to someone else%')->exists());
    }

    public function test_the_confirm_page_shows_the_home_rent_and_first_invoice_they_agree_to(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $d = $this->svc()->describe($claim->fresh());

        $this->assertSame('A1', $d['unit']);
        $this->assertSame('Block A', $d['property']);
        $this->assertNotEmpty($d['terms']['rent']);
        $this->assertStringContainsString('deposit', $d['terms']['firstInvoice']);
    }

    public function test_changing_the_unit_or_rent_asks_for_the_first_invoice_again(): void
    {
        $this->helper();
        $r = $this->step1([]);
        $claimId = (int) $r['data']['claim_id'];
        $this->step2([], $claimId);
        $this->svc()->holdFirstInvoice(AccountClaim::find($claimId), 'full', null, null);
        $this->step2(['general_rent' => 35000], $claimId); // went back and changed the rent

        $this->assertArrayNotHasKey('first_invoice', AccountClaim::find($claimId)->payload);
    }

    public function test_a_choice_made_after_they_already_accepted_is_raised_at_once(): void
    {
        $this->helper();
        $claim = $this->heldForA1([], null);
        $this->svc()->accept($this->tokenSentTo('0712345678'));

        $res = $this->svc()->holdFirstInvoice($claim->fresh(), 'full', null, null);
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(1, \App\Models\Invoice::count());
    }

    public function test_another_owner_cannot_touch_my_held_setup(): void
    {
        $this->helper();
        $r = $this->step1([]);
        $claimId = (int) $r['data']['claim_id'];
        $this->step2([], $claimId); // my unit is chosen, so only ownership can stop them

        $this->be($this->otherOwner);
        $req = Request::create('/x', 'POST', ['step' => FORM_STEP_TWO, 'claim_id' => $claimId, 'property_id' => 1, 'unit_id' => 7, 'general_rent' => 1]);
        $this->assertFalse((new TenantService())->step2($req)->getData(true)['status']);
        $req3 = Request::create('/x', 'POST', ['step' => FORM_STEP_THREE, 'claim_id' => $claimId]);
        $this->assertFalse((new TenantService())->step3($req3)->getData(true)['status']);
        $ctrl = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class);
        $this->assertNull($ctrl->firstInvoicePreview($claimId)->getData(true)['data']['context']);
        // (a fresh controller, as each real request gets: an error response doesn't reset an earlier success's status)
        $res = app(\App\Http\Controllers\Owner\TenantJoinRequestController::class)->firstInvoiceStore(Request::create('/x', 'POST', ['mode' => 'full']), $claimId)->getData(true);
        $this->assertFalse($res['status'] ?? false);
        $this->assertNull(AccountClaim::find($claimId)->payload['first_invoice'] ?? null);
        $this->assertSame(7, (int) AccountClaim::find($claimId)->unit_id); // unchanged by them
        $this->assertSame(0, $this->smsTo('0712345678'));
    }

    public function test_a_held_setup_cannot_take_another_owners_unit(): void
    {
        $this->helper();
        DB::table('properties')->insert(['id' => 2, 'owner_user_id' => $this->otherOwner->id, 'name' => 'Theirs']);
        DB::table('property_units')->insert(['id' => 9, 'property_id' => 2, 'unit_name' => 'T1', 'general_rent' => 1000]);
        $claimId = (int) $this->step1([])['data']['claim_id'];

        $r = $this->step2(['property_id' => 2, 'unit_id' => 9], $claimId);
        $this->assertFalse($r['status']);
        $this->assertNull(AccountClaim::find($claimId)->unit_id);
    }

    public function test_going_back_and_typing_someone_else_voids_the_held_request(): void
    {
        $this->helper();
        $claimId = (int) $this->step1([])['data']['claim_id'];
        $r = $this->step1(['email' => 'new.person@example.test', 'contact_number' => '0700999888', 'claim_id' => $claimId]);

        $this->assertTrue($r['status']);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, AccountClaim::find($claimId)->status);
    }

    public function test_going_back_and_typing_another_account_holder_voids_the_first_request(): void
    {
        $this->helper();
        $first = (int) $this->step1([])['data']['claim_id'];
        User::create(['first_name' => 'Gus', 'email' => 'gus@example.test', 'contact_number' => '0711222333', 'role' => USER_ROLE_TENANT, 'status' => 1]);
        $second = (int) $this->step1(['email' => 'gus@example.test', 'contact_number' => '0711222333', 'claim_id' => $first])['data']['claim_id'];

        $this->assertNotSame($first, $second);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, AccountClaim::find($first)->status);
        $this->assertTrue(AccountClaim::find($second)->isPending());
    }

    public function test_a_held_setup_cannot_take_a_unit_that_already_has_a_tenant(): void
    {
        $this->helper();
        $occ = User::create(['first_name' => 'Occ', 'email' => 'occ@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1]);
        Tenant::create(['user_id' => $occ->id, 'owner_user_id' => $this->owner->id, 'unit_id' => 7, 'property_id' => 1, 'status' => TENANT_STATUS_ACTIVE]);
        $claimId = (int) $this->step1([])['data']['claim_id'];

        $r = $this->step2([], $claimId);
        $this->assertFalse($r['status']);
        $this->assertNull(AccountClaim::find($claimId)->unit_id);
    }

    public function test_acceptance_never_places_them_in_a_unit_that_is_not_the_requesting_owners(): void
    {
        $hana = $this->helper();
        DB::table('properties')->insert(['id' => 2, 'owner_user_id' => $this->otherOwner->id, 'name' => 'Theirs']);
        DB::table('property_units')->insert(['id' => 9, 'property_id' => 2, 'unit_name' => 'T1', 'general_rent' => 1000]);
        $claim = $this->heldForA1([], null);
        $claim->update(['unit_id' => 9, 'property_id' => 2]); // a forged / stale held unit

        $r = $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->assertNotSame('placed', $r['outcome']);
        $this->assertSame(0, Tenant::where('unit_id', 9)->count());
        $this->assertSame(TENANT_STATUS_DRAFT, (int) Tenant::where('user_id', $hana->id)->first()->status);
    }

    public function test_releasing_a_unit_never_withdraws_another_owners_request(): void
    {
        $this->helper();
        DB::table('account_claims')->insert(['user_id' => 99, 'owner_user_id' => $this->otherOwner->id, 'kind' => 'owner_add', 'unit_id' => 7,
            'token_hash' => str_repeat('d', 64), 'status' => 'pending', 'expires_at' => now()->addDays(3)]);

        $this->assertSame([], $this->svc()->releaseUnitHold(7, $this->owner->id));
        $this->assertSame('pending', DB::table('account_claims')->where('owner_user_id', $this->otherOwner->id)->value('status'));
    }

    /* ─────────────── The soft hold on the unit ─────────────── */

    public function test_giving_a_held_unit_to_someone_else_warns_first_then_withdraws_the_request(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $token = $this->tokenSentTo('0712345678');

        // The owner adds a brand-new tenant and picks A1: warned, nothing saved.
        $new = $this->step1(['first_name' => 'Nina', 'email' => 'nina@example.test', 'contact_number' => '0700555444']);
        $tid = (int) $new['data']['id'];
        $warn = $this->step2([], null, $tid);
        $this->assertFalse($warn['status']);
        $this->assertStringContainsString('waiting for Hannah Typed to confirm', $warn['data']['hold_warning']);
        $this->assertNull(Tenant::find($tid)->unit_id);
        $this->assertTrue($claim->fresh()->isPending());

        // They go ahead: placed, and the request is withdrawn (its link stops working).
        $ok = $this->step2(['release_hold' => 1], null, $tid);
        $this->assertTrue($ok['status']);
        $this->assertSame(7, (int) Tenant::find($tid)->unit_id);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, $claim->fresh()->status);
        $this->assertFalse($this->svc()->accept($token)['ok']);
    }

    public function test_two_held_requests_for_one_unit_warn_too(): void
    {
        $this->helper();
        $first = $this->heldForA1();
        User::create(['first_name' => 'Gus', 'email' => 'gus@example.test', 'contact_number' => '0711222333', 'role' => USER_ROLE_TENANT, 'status' => 1]);
        $second = (int) $this->step1(['email' => 'gus@example.test', 'contact_number' => '0711222333'])['data']['claim_id'];

        $this->assertFalse($this->step2([], $second)['status']);
        $this->assertTrue($this->step2(['release_hold' => 1], $second)['status']);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, $first->fresh()->status);
    }

    public function test_an_expired_request_no_longer_holds_the_unit(): void
    {
        $this->helper();
        $this->heldForA1();
        Carbon::setTestNow(now()->addDays(AccountClaimService::TTL_DAYS + 1));

        $this->assertNull($this->svc()->heldClaimForUnit(7, $this->owner->id));
    }

    public function test_approving_an_application_for_a_held_unit_withdraws_the_request(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $app = $this->apply(['email' => 'ivy@example.test', 'contact_number' => '0733444555']);

        $this->approve($app);
        $this->assertSame(AccountClaim::STATUS_CANCELLED, $claim->fresh()->status);
    }

    public function test_a_failed_approval_keeps_the_hold(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $app = $this->apply(['email' => 'ivy@example.test', 'contact_number' => '0733444555']);
        $occupant = User::create(['first_name' => 'Occ', 'email' => 'occ@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1]);
        Tenant::create(['user_id' => $occupant->id, 'owner_user_id' => $this->owner->id, 'unit_id' => 7, 'property_id' => 1, 'status' => TENANT_STATUS_ACTIVE]);

        try { $this->approve($app); } catch (\Throwable $e) {}
        $this->assertTrue($claim->fresh()->isPending());
    }

    public function test_an_expired_request_comes_back_only_with_a_new_link(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $old = $this->tokenSentTo('0712345678');
        Carbon::setTestNow(now()->addDays(AccountClaimService::TTL_DAYS + 1));

        $claimId = (int) $this->step1([])['data']['claim_id']; // the owner starts again for the same person
        $this->assertSame($claim->id, $claimId);               // the same request comes back…
        $this->assertFalse($this->svc()->accept($old)['ok']);  // …but the old link never works again
        $this->assertTrue(AccountClaim::find($claimId)->isLive());
    }

    public function test_saving_the_setup_twice_never_texts_them_twice(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $this->assertTrue($this->step3($claim->id)['status']); // the owner went back and saved again

        $this->assertSame(1, $this->smsTo('0712345678'));
        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']); // the first link still works
    }

    public function test_a_placed_tenant_signs_in_to_their_new_home(): void
    {
        $hana = $this->helper();
        $this->heldForA1();
        $this->svc()->accept($this->tokenSentTo('0712345678'));

        $u = $hana->fresh();
        $this->assertTrue($u->canSignInAsTenant());
        $this->assertFalse($u->isAwaitingLandlord());
        $this->assertFalse($u->isOwnerlessTenant());
    }

    public function test_a_withdrawal_that_is_rolled_back_keeps_the_document(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $fileId = DB::table('file_managers')->insertGetId(['origin_type' => AccountClaim::class, 'origin_id' => $claim->id, 'file_name' => 'id.pdf', 'folder_name' => 'tenant']);
        $disk = \Illuminate\Support\Facades\Storage::fake(config('app.STORAGE_DRIVER'));
        $disk->put('tenant/id.pdf', 'the tenant ID');

        try {
            DB::transaction(function () {
                $this->svc()->releaseUnitHold(7, $this->owner->id);
                throw new \RuntimeException('the approval failed after the release');
            });
        } catch (\RuntimeException $e) {}
        $this->assertTrue($claim->fresh()->isPending());
        $this->assertNotNull(DB::table('file_managers')->where('id', $fileId)->whereNull('deleted_at')->first());
        $disk->assertExists('tenant/id.pdf'); // the stored file can't be rolled back, so it must not have gone

        $this->svc()->releaseUnitHold(7, $this->owner->id); // committed this time
        $this->assertNull(DB::table('file_managers')->where('id', $fileId)->whereNull('deleted_at')->first());
        $disk->assertMissing('tenant/id.pdf');
    }

    public function test_the_document_attached_while_waiting_moves_to_the_tenancy(): void
    {
        $this->helper();
        $claim = $this->heldForA1();
        $fileId = DB::table('file_managers')->insertGetId(['origin_type' => AccountClaim::class, 'origin_id' => $claim->id, 'file_name' => 'id.pdf', 'folder_name' => 'tenant']);
        $this->svc()->accept($this->tokenSentTo('0712345678'));

        $f = DB::table('file_managers')->find($fileId);
        $this->assertSame('App\\Models\\Tenant', $f->origin_type);
        $this->assertSame((int) Tenant::first()->id, (int) $f->origin_id);
    }

    /* ─────────────── "Not finished yet" ─────────────── */

    public function test_finishing_a_draft_without_a_unit_is_refused(): void
    {
        $new = $this->step1(['first_name' => 'Dora', 'email' => 'dora@example.test', 'contact_number' => '0700555666']);
        $tid = (int) $new['data']['id'];

        $r = $this->step3(null, $tid); // Save pressed (or posted) before a unit was chosen
        $this->assertFalse($r['status']);
        $this->assertSame(TENANT_STATUS_DRAFT, (int) Tenant::find($tid)->status);

        $this->assertTrue($this->step2([], null, $tid)['status']);
        $this->assertTrue($this->step3(null, $tid)['status']);
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::find($tid)->status);
    }

    public function test_the_drafts_band_opens_three_and_counts_them_all(): void
    {
        foreach (range(1, 5) as $i) {
            $u = User::create(['first_name' => 'Draft' . $i, 'email' => "d{$i}@example.test", 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
            Tenant::create(['user_id' => $u->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_DRAFT]);
        }
        $this->be($this->owner);
        $html = view('owner.partials.drafts-note')->render();

        $this->assertStringContainsString('5 tenants not finished yet', $html);
        $this->assertSame(2, substr_count($html, 'data-draft-more hidden'));
        $this->assertStringContainsString('Show all 5', $html);
    }

    public function test_drafts_are_listed_with_finish_and_discard(): void
    {
        $hana = $this->helper();
        $this->ownerAdd();
        $this->letA1Meanwhile();
        $this->svc()->accept($this->tokenSentTo('0712345678'));
        $this->be($this->owner);

        $html = view('owner.partials.drafts-note')->render();
        $this->assertStringContainsString('Hana Helper', $html);
        $this->assertStringContainsString(route('owner.tenant.edit', Tenant::where('user_id', $hana->id)->first()->id), $html);
        $this->assertStringContainsString(route('owner.tenant.draft.discard'), $html);

        $this->be($this->otherOwner); // never another owner's drafts
        $this->assertStringNotContainsString('Hana', view('owner.partials.drafts-note')->render());
    }

    /* ─────────────── One person, one tenancy at a time; a booked unit isn't given away (user 2026-12-28) ───────────────
       Live: a house-hunt booking (draft tenancy + move-in invoice: pro-rated rent + deposit) was waiting on its payment
       when the owner added the same person again. A second tenancy went onto the same unit, active, and the next 06:00
       run billed it the whole month: two open invoices for one person's December. */

    /** The house-hunt approval's draft for Hana on A1, its booking waiting on the move-in payment (hold lapsed). */
    private function bookingDraftForHana(): array
    {
        $hana  = $this->helper(['owner_user_id' => $this->owner->id]);
        $draft = Tenant::create(['user_id' => $hana->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7,
            'status' => TENANT_STATUS_DRAFT, 'lease_start_date' => '2026-12-26', 'general_rent' => 30000]);
        $app = $this->apply(['first_name' => 'Hana', 'last_name' => 'Helper', 'email' => 'hana@example.test', 'contact_number' => '0712345678',
            'status' => HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT, 'tenant_id' => $draft->id, 'created_user_id' => $hana->id,
            'require_payment' => 1, 'first_month_mode' => 'prorate', 'hold_expires_at' => now()->subDay()]);

        return [$hana, $draft, $app];
    }

    public function test_re_adding_a_person_whose_booking_waits_on_payment_is_refused_not_duplicated(): void
    {
        [$hana] = $this->bookingDraftForHana();

        $r = $this->step1([]); // her email + phone

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('booking with you waiting on their move-in payment', $r['message']);
        $this->assertStringContainsString('Tenant Applications', $r['message']);
        $this->assertSame(1, Tenant::where('user_id', $hana->id)->count()); // before: a second tenancy on the same account
    }

    public function test_re_adding_a_person_with_an_unfinished_setup_points_to_the_draft(): void
    {
        $hana = $this->helper(['owner_user_id' => $this->owner->id]);
        Tenant::create(['user_id' => $hana->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_DRAFT]);

        $r = $this->step1([]);

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('unfinished setup', $r['message']);
        $this->assertSame(1, Tenant::where('user_id', $hana->id)->count());
    }

    public function test_a_unit_with_an_open_booking_is_not_given_to_another_tenancy(): void
    {
        $this->bookingDraftForHana();
        $otto  = User::create(['first_name' => 'Otto', 'email' => 'otto@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        $draft = Tenant::create(['user_id' => $otto->id, 'owner_user_id' => $this->owner->id, 'status' => TENANT_STATUS_DRAFT]);

        $r = $this->step2([], null, $draft->id);

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('open booking for Hana Helper', $r['message']);
        $this->assertNull($draft->fresh()->unit_id);
    }

    public function test_the_bookings_own_draft_and_a_tenant_already_on_the_unit_can_still_be_edited(): void
    {
        [, $draft] = $this->bookingDraftForHana();
        $r = $this->step2(['lease_start_date' => '2026-12-26'], null, $draft->id);
        $this->assertTrue($r['status'], $r['message']); // the booking's own tenancy

        // The live state: someone already active on A1 beside a lapsed booking; editing them moves nothing.
        $otto = User::create(['first_name' => 'Otto', 'email' => 'otto@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        $here = Tenant::create(['user_id' => $otto->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7, 'status' => TENANT_STATUS_DRAFT]);
        $r = $this->step2(['general_rent' => 30000], null, $here->id);
        $this->assertTrue($r['status'], $r['message']);
    }

    public function test_held_add_request_cannot_place_on_a_booked_unit(): void
    {
        $this->bookingDraftForHana();
        $this->helper(['first_name' => 'Zawadi', 'email' => 'zawadi@example.test', 'contact_number' => '0733000222']); // her own account
        $r = $this->step1(['email' => 'zawadi@example.test', 'contact_number' => '0733000222']);
        $this->assertTrue($r['status'], $r['message']);
        $r = $this->step2([], (int) $r['data']['claim_id']);

        $this->assertFalse($r['status']);
        $this->assertStringContainsString('open booking for Hana Helper', $r['message']);
    }

    public function test_a_tenant_is_not_transferred_onto_a_booked_unit(): void
    {
        $this->bookingDraftForHana();
        DB::table('property_units')->insert(['id' => 8, 'property_id' => 1, 'unit_name' => 'A2', 'general_rent' => 30000, 'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY]);
        $otto  = User::create(['first_name' => 'Otto', 'email' => 'otto@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        $tenant = Tenant::create(['user_id' => $otto->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 8, 'status' => TENANT_STATUS_ACTIVE]);

        $this->be($this->owner);
        try {
            (new TenantService())->transferUnit($tenant, \App\Models\PropertyUnit::find(7), null);
            $this->fail('A booked unit was transferred onto.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('open booking for Hana Helper', $e->getMessage());
        }
        $this->assertSame(8, (int) $tenant->fresh()->unit_id);
    }

    public function test_a_yes_after_a_booking_was_approved_on_the_unit_lands_as_a_draft_not_beside_it(): void
    {
        $hana = $this->helper();
        $this->ownerAdd(); // held on A1
        // Meanwhile a house-hunt booking for someone else was approved on A1 and waits on its payment.
        $ivan  = User::create(['first_name' => 'Ivan', 'email' => 'ivan@example.test', 'role' => USER_ROLE_TENANT, 'status' => 1, 'owner_user_id' => $this->owner->id]);
        $draft = Tenant::create(['user_id' => $ivan->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7, 'status' => TENANT_STATUS_DRAFT]);
        $this->apply(['status' => HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT, 'tenant_id' => $draft->id, 'hold_expires_at' => now()->addDays(2)]);

        $this->assertTrue($this->svc()->accept($this->tokenSentTo('0712345678'))['ok']);

        $this->assertSame(TENANT_STATUS_DRAFT, (int) Tenant::where('user_id', $hana->id)->value('status'));
        $this->assertSame(0, Tenant::where('unit_id', 7)->where('status', TENANT_STATUS_ACTIVE)->count());
    }
}
