<?php

namespace Tests\Feature\Owner;

use App\Http\Controllers\Listing\HouseHuntController;
use App\Http\Controllers\Owner\TenantApplicationController;
use App\Http\Requests\HouseApplicationRequest;
use App\Mail\LifecycleMail;
use App\Models\HouseHuntApplication;
use App\Models\User;
use App\Services\InstantBookService;
use App\Services\OwnerStandingService;
use App\Services\TenantApplicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

/**
 * Applications keep coming in while an owner is paused (twin/placard sitting, 2026-12-05):
 * the homes stay on show, applications are accepted but LOCKED (the owner learns that someone
 * applied, never who) until renewal, instant booking never runs, a locked applicant can't be
 * rejected blind, and an opted-in applicant still waiting after a week gets ONE "similar homes" email.
 */
class PausedApplicationsTest extends TestCase
{
    private const OWNER = 10;
    private const OTHER_OWNER = 20;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pa_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'pa_sqlite']);
        DB::purge('pa_sqlite');
        config(['settings' => ['owner_lapse_grace_days' => 5, 'send_email_status' => ACTIVE, 'app_name' => 'Centresidence']]);
        config(['mail.status' => 1, 'mail.mailers.smtp.username' => 'test']);
        Mail::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        OwnerStandingService::forget();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->tinyInteger('role')->default(1); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('name'); $t->string('pricing_model'); $t->tinyInteger('type')->default(2); $t->integer('max_unit')->default(0); $t->decimal('monthly_price', 10, 2)->default(0); $t->tinyInteger('status')->default(1); $t->tinyInteger('is_trail')->default(0); $t->tinyInteger('is_default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->tinyInteger('status')->default(1); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('standing', 10)->default('active'); $t->boolean('instant_book_screening')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->boolean('instant_book')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_details', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('city_id')->nullable(); $t->string('state_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable(); $t->decimal('general_rent', 14, 2)->default(0); $t->timestamp('listing_hidden_until')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_unit_images', function ($t) { $t->id(); $t->unsignedBigInteger('unit_id'); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('origin_type')->nullable(); $t->unsignedBigInteger('origin_id')->nullable(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable(); $t->tinyInteger('status')->default(1); $t->decimal('general_rent', 12, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('house_hunt_applications', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable();
            $t->string('job')->nullable(); $t->integer('age')->nullable(); $t->integer('family_member')->nullable();
            $t->string('permanent_address')->nullable(); $t->string('permanent_country_id')->nullable(); $t->string('permanent_state_id')->nullable(); $t->string('permanent_city_id')->nullable(); $t->string('permanent_zip_code')->nullable();
            $t->date('preferred_move_in')->nullable(); $t->unsignedTinyInteger('status')->default(HOUSE_HUNT_APPLICATION_PENDING);
            $t->string('source', 20)->nullable(); $t->boolean('similar_homes_opt_in')->default(false); $t->timestamp('similar_homes_sent_at')->nullable();
            $t->unsignedBigInteger('screening_lookup_id')->nullable(); $t->timestamp('screened_at')->nullable(); $t->unsignedBigInteger('agreement_id')->nullable(); $t->unsignedBigInteger('move_in_invoice_id')->nullable();
            $t->timestamp('hold_expires_at')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('vacancy_notify_requests', function ($t) { $t->id(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('scope_type', 20)->default('general'); $t->unsignedBigInteger('scope_owner_user_id')->nullable(); $t->unsignedBigInteger('scope_property_id')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->timestamps(); });
        foreach (['tenant_screening_lookups', 'agreements', 'invoices'] as $tbl) {
            Schema::create($tbl, function ($t) { $t->id(); $t->softDeletes(); $t->timestamps(); });
        }

        DB::table('packages')->insert(['id' => 1, 'name' => 'Free', 'pricing_model' => 'free', 'max_unit' => 30, 'is_default' => 1]);
        DB::table('users')->insert([
            ['id' => 1, 'first_name' => 'Admin', 'email' => 'admin@example.test', 'contact_number' => null, 'role' => USER_ROLE_ADMIN],
            ['id' => self::OWNER, 'first_name' => 'Ann', 'email' => 'ann@example.test', 'contact_number' => '0712345678', 'role' => USER_ROLE_OWNER],
            ['id' => self::OTHER_OWNER, 'first_name' => 'Ben', 'email' => 'ben@example.test', 'contact_number' => '0722345678', 'role' => USER_ROLE_OWNER],
        ]);
        DB::table('owners')->insert([['user_id' => self::OWNER], ['user_id' => self::OTHER_OWNER]]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => self::OWNER, 'name' => 'Riverside', 'instant_book' => 1],
            ['id' => 2, 'owner_user_id' => self::OTHER_OWNER, 'name' => 'Hillview', 'instant_book' => 0],
            ['id' => 3, 'owner_user_id' => self::OTHER_OWNER, 'name' => 'Coastline', 'instant_book' => 0],
        ]);
        DB::table('property_details')->insert([
            ['property_id' => 1, 'city_id' => 'Nairobi', 'state_id' => 'Nairobi'],
            ['property_id' => 2, 'city_id' => 'nairobi', 'state_id' => 'Nairobi'],
            ['property_id' => 3, 'city_id' => 'Mombasa', 'state_id' => 'Mombasa'],
        ]);
        // 40 units at Riverside → over the Free cap, so a lapse pauses. Unit 1 = "B4".
        DB::table('property_units')->insert(['id' => 1, 'property_id' => 1, 'unit_name' => 'B4', 'general_rent' => 20000]);
        DB::table('property_units')->insert(array_fill(0, 39, ['property_id' => 1, 'unit_name' => 'X', 'general_rent' => 20000]));
        DB::table('property_units')->insert([
            ['id' => 100, 'property_id' => 2, 'unit_name' => 'H1', 'general_rent' => 18000],
            ['id' => 101, 'property_id' => 3, 'unit_name' => 'C1', 'general_rent' => 15000],
        ]);
    }

    protected function tearDown(): void
    {
        OwnerStandingService::forget();
        Mockery::close();
        parent::tearDown();
    }

    private function plan(string $endDate): void
    {
        DB::table('owner_packages')->insert(['user_id' => self::OWNER, 'package_id' => 1, 'name' => 'Growth', 'pricing_model' => 'subscription', 'status' => ACTIVE, 'end_date' => $endDate, 'updated_at' => now()]);
        OwnerStandingService::forget();
    }

    private function pause(int $endedDaysAgo = 10): void { $this->plan(now()->subDays($endedDaysAgo)->toDateTimeString()); } // paused since ended + 5 days
    private function activate(): void { DB::table('owner_packages')->delete(); $this->plan(now()->addDays(20)->toDateTimeString()); }

    private function application(array $attrs = []): HouseHuntApplication
    {
        $at = $attrs['created_at'] ?? now();
        return HouseHuntApplication::create(array_merge([
            'property_unit_id' => 1, 'first_name' => 'Amina', 'last_name' => 'Kariuki', 'email' => 'amina@example.test',
            'contact_number' => '254700000111', 'status' => HOUSE_HUNT_APPLICATION_PENDING, 'created_at' => $at, 'updated_at' => $at,
        ], $attrs));
    }

    private function submit(array $data): \Illuminate\Http\JsonResponse
    {
        $req = HouseApplicationRequest::create('/house-hunt/application-submit', 'POST', array_merge([
            'property_unit_id' => 1, 'first_name' => 'Amina', 'last_name' => 'Kariuki',
            'email' => 'amina@example.test', 'contact_number' => '254700000111',
        ], $data));
        $req->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $req->validateResolved();
        return app(HouseHuntController::class)->applicationStore($req);
    }

    // ── Applying to a paused owner ────────────────────────────────────────────────────────────

    public function test_a_paused_owner_still_receives_applications_without_instant_booking(): void
    {
        $this->pause();
        $ib = Mockery::mock(InstantBookService::class);
        $ib->shouldNotReceive('attempt');
        $this->app->instance(InstantBookService::class, $ib);

        $res = $this->submit(['source' => 'storefront', 'similar_homes_opt_in' => '1']);
        $body = $res->getData(true);

        $this->assertTrue((bool) $body['status']);
        $this->assertStringContainsString('join', $body['data']['join_url']); // guest → free-account offer
        $app = HouseHuntApplication::first();
        $this->assertSame('storefront', $app->source);
        $this->assertTrue($app->similar_homes_opt_in);
        $this->assertSame(HOUSE_HUNT_APPLICATION_PENDING, (int) $app->status);
    }

    public function test_the_paused_owners_alerts_never_reveal_who_applied(): void
    {
        $this->pause();
        $this->app->instance(InstantBookService::class, Mockery::mock(InstantBookService::class)->shouldNotReceive('attempt')->getMock());
        $this->submit([]);

        $n = DB::table('notifications')->where('user_id', self::OWNER)->first();
        $this->assertNotNull($n);
        $this->assertStringContainsString('B4', $n->title);
        foreach (['Amina', 'Kariuki', '254700000111', 'amina@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $n->title . ' ' . $n->body);
        }
        Mail::assertSent(LifecycleMail::class, function (LifecycleMail $m) {
            $dump = json_encode($m->m);
            return $m->hasTo('ann@example.test') && str_contains($dump, 'B4')
                && ! str_contains($dump, 'Amina') && ! str_contains($dump, '254700000111') && ! str_contains($dump, 'amina@example.test');
        });
    }

    public function test_an_active_owner_still_gets_instant_booking_and_the_full_alert(): void
    {
        $this->activate();
        $ib = Mockery::mock(InstantBookService::class);
        $ib->shouldReceive('attempt')->once()->andReturn(['booked' => false, 'reason' => null]);
        $this->app->instance(InstantBookService::class, $ib);

        $this->submit(['source' => 'house_hunt']);

        $this->assertSame('house_hunt', HouseHuntApplication::first()->source);
        $this->assertStringContainsString('Amina', DB::table('notifications')->where('user_id', self::OWNER)->value('body'));
    }

    public function test_only_known_sources_are_accepted(): void
    {
        $this->expectException(ValidationException::class);
        $this->submit(['source' => 'gate-qr-plate-7']);
    }

    public function test_instant_booking_refuses_a_paused_owner_even_with_credits(): void
    {
        $standing = Mockery::mock(OwnerStandingService::class);
        $standing->shouldReceive('isPaused')->with(self::OWNER)->andReturn(true);
        $this->app->instance(OwnerStandingService::class, $standing);
        $pipeline = Mockery::mock(TenantApplicationService::class);
        $pipeline->shouldNotReceive('approve');
        $this->app->instance(TenantApplicationService::class, $pipeline);

        $r = app(InstantBookService::class)->attempt($this->application());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('paused', $r['reason']);
    }

    // ── The lock ──────────────────────────────────────────────────────────────────────────────

    public function test_only_pending_applications_from_after_the_pause_are_locked(): void
    {
        $this->pause(10); // ended ~10 days ago → paused since ~5 days ago
        $svc = app(OwnerStandingService::class);
        $before   = $this->application(['created_at' => now()->subDays(8)]);   // during grace: already visible
        $after    = $this->application(['created_at' => now()->subDay(), 'email' => 'b@x.test']);
        $inFlight = $this->application(['created_at' => now()->subDay(), 'email' => 'c@x.test', 'status' => HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE]);

        $this->assertFalse($svc->isApplicationLocked($before, self::OWNER));
        $this->assertTrue($svc->isApplicationLocked($after, self::OWNER));
        $this->assertFalse($svc->isApplicationLocked($inFlight, self::OWNER));

        $this->activate(); // renewal unlocks everything at once
        $this->assertFalse(app(OwnerStandingService::class)->isApplicationLocked($after, self::OWNER));
    }

    public function test_grace_locks_nothing(): void
    {
        $this->pause(2); // still in grace
        $this->assertNull(app(OwnerStandingService::class)->applicationsLockedSince(self::OWNER));
        $this->assertFalse(app(OwnerStandingService::class)->isApplicationLocked($this->application(), self::OWNER));
    }

    public function test_the_applications_page_never_receives_a_locked_applicant(): void
    {
        $this->pause();
        $visible = $this->application(['created_at' => now()->subDays(8), 'first_name' => 'Visible']);
        $this->application(['created_at' => now()->subDay(), 'first_name' => 'Hidden', 'email' => 'h@x.test']);
        $this->app->instance(\App\Services\Agreement\AgreementService::class, Mockery::mock(\App\Services\Agreement\AgreementService::class)->shouldReceive('templatesFor')->andReturn(collect())->getMock());
        $this->actingAs(User::find(self::OWNER));

        $data = app(TenantApplicationController::class)->index()->getData();

        $this->assertSame([$visible->id], $data['applications']->pluck('id')->all());
        $this->assertCount(1, $data['lockedSummary']);
        $this->assertSame('B4', $data['lockedSummary'][0]['unit']);
        $this->assertSame('Riverside', $data['lockedSummary'][0]['property']);
        $this->assertStringNotContainsString('Hidden', json_encode($data['lockedSummary']));
        // The blurred cards are drawn from this alone, so nothing personal can be added to it.
        $this->assertSame(['unit', 'property', 'applied_at'], array_keys($data['lockedSummary'][0]));
    }

    public function test_a_locked_applicant_cannot_be_rejected_blind_but_can_after_renewal(): void
    {
        $this->pause();
        $app = $this->application(['created_at' => now()->subDay()]);
        $pipeline = Mockery::mock(TenantApplicationService::class);
        $this->app->instance(TenantApplicationService::class, $pipeline);
        $this->actingAs(User::find(self::OWNER));

        $pipeline->shouldNotReceive('drop');
        $res = app(TenantApplicationController::class)->destroy(Request::create('/x', 'DELETE'), $app->id);
        $this->assertFalse((bool) $res->getData(true)['status']);

        $this->activate();
        $pipeline = Mockery::mock(TenantApplicationService::class);
        $pipeline->shouldReceive('drop')->once()->with(self::OWNER, $app->id);
        $this->app->instance(TenantApplicationService::class, $pipeline);
        $res = app(TenantApplicationController::class)->destroy(Request::create('/x', 'DELETE'), $app->id);
        $this->assertTrue((bool) $res->getData(true)['status']);
    }

    // ── The nudge ─────────────────────────────────────────────────────────────────────────────

    public function test_the_paused_card_leads_with_waiting_applications(): void
    {
        $this->pause();
        $this->application(['created_at' => now()->subDay()]);
        $this->application(['created_at' => now()->subDay(), 'email' => 'b@x.test']);
        DB::table('vacancy_notify_requests')->insert(['email' => 'n@x.test', 'scope_type' => 'property', 'scope_owner_user_id' => self::OWNER, 'scope_property_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $d = app(OwnerStandingService::class)->capturedDemand(self::OWNER, app(OwnerStandingService::class)->applicationsLockedSince(self::OWNER));
        $this->assertSame(2, $d['applications']);
        $this->assertSame(1, $d['total']);

        $this->actingAs(User::find(self::OWNER));
        OwnerStandingService::forget();
        $html = view('owner.partials.standing-card')->render();
        $this->assertStringContainsString('2 people applied for homes while you were paused', $html);
        $this->assertStringContainsString('And 1 more person asked to hear when a home opens up.', $html);
        $this->assertStringContainsString('Your homes stay on show', $html);
        $this->assertStringNotContainsString('Amina', $html);
    }

    // ── "Still waiting? Here are similar homes" ───────────────────────────────────────────────

    public function test_one_similar_homes_email_goes_to_an_opted_in_applicant_waiting_a_week(): void
    {
        $this->pause(20); // paused since ~15 days ago
        $due      = $this->application(['created_at' => now()->subDays(8), 'similar_homes_opt_in' => true]);
        $noOptIn  = $this->application(['created_at' => now()->subDays(8), 'email' => 'quiet@x.test']);
        $tooSoon  = $this->application(['created_at' => now()->subDays(3), 'email' => 'soon@x.test', 'similar_homes_opt_in' => true]);

        Artisan::call('applications:similar-homes');
        Artisan::call('applications:similar-homes'); // never twice

        Mail::assertSent(LifecycleMail::class, 1);
        Mail::assertSent(LifecycleMail::class, function (LifecycleMail $m) {
            $dump = json_encode($m->m);
            return $m->hasTo('amina@example.test')
                && str_contains($dump, 'H1')            // other owner, same city (case-insensitive)
                && ! str_contains($dump, 'C1')          // other city
                && ! str_contains($dump, 'paused')      // never the owner's billing
                && str_contains($dump, 'join');         // guest → free-account offer
        });
        $this->assertNotNull($due->fresh()->similar_homes_sent_at);
        $this->assertNull($noOptIn->fresh()->similar_homes_sent_at);
        $this->assertNull($tooSoon->fresh()->similar_homes_sent_at);
    }

    public function test_no_similar_homes_email_when_the_owner_can_see_the_application(): void
    {
        $this->activate();
        $this->application(['created_at' => now()->subDays(8), 'similar_homes_opt_in' => true]);
        Artisan::call('applications:similar-homes');
        Mail::assertNothingSent();
    }

    public function test_an_applicant_with_an_account_gets_no_signup_offer(): void
    {
        $this->pause(20);
        DB::table('users')->insert(['id' => 50, 'first_name' => 'Amina', 'email' => 'amina@example.test', 'role' => USER_ROLE_TENANT]);
        $this->application(['created_at' => now()->subDays(8), 'similar_homes_opt_in' => true]);
        Artisan::call('applications:similar-homes');
        Mail::assertSent(LifecycleMail::class, fn (LifecycleMail $m) => ! str_contains(json_encode($m->m), 'join'));
    }

    // ── "Taken? Hide" — keeping the page honest ───────────────────────────────────────────────

    private function hide(int $unitId, $until): void
    {
        DB::table('property_units')->where('id', $unitId)->update(['listing_hidden_until' => $until]);
    }

    public function test_a_hidden_unit_is_off_every_listing_until_the_hide_expires(): void
    {
        $this->hide(1, now()->addDays(5));
        $this->hide(2, now()->subDay()); // an expired hide relists by itself
        $ps = app(\App\Services\PropertyService::class);

        $ids = $ps->getVacantUnitsForProperty(1)->pluck('id')->all();
        $this->assertNotContains(1, $ids);
        $this->assertContains(2, $ids);
        $this->assertNotContains(1, $ps->getVacantUnitsGroupedForOwner(self::OWNER)->flatten()->pluck('id')->all());
        $this->assertNotContains(1, \App\Models\PropertyUnit::listable()->pluck('id')->all());
        $this->assertTrue(\App\Models\PropertyUnit::find(1)->isListingHidden());
        $this->assertFalse(\App\Models\PropertyUnit::find(2)->isListingHidden());
    }

    public function test_nobody_can_apply_for_a_hidden_unit(): void
    {
        $this->activate();
        $this->hide(1, now()->addDays(5));
        $this->app->instance(InstantBookService::class, Mockery::mock(InstantBookService::class)->shouldNotReceive('attempt')->getMock());

        $body = $this->submit([])->getData(true);
        $this->assertFalse((bool) $body['status']);
        $this->assertStringContainsString('no longer available', $body['message']);
        $this->assertSame(0, HouseHuntApplication::count());
    }

    public function test_similar_homes_never_suggests_a_hidden_unit(): void
    {
        $this->hide(100, now()->addDays(5)); // H1, the only same-city match
        $this->assertSame([], (new \App\Console\Commands\ApplicationsSimilarHomes())->similarHomes(\App\Models\Property::find(1)));
    }

    public function test_the_owner_hides_and_shows_their_own_unit(): void
    {
        $this->actingAs(User::find(self::OWNER));
        $ctl = app(\App\Http\Controllers\Owner\VacancyShareController::class);

        $ctl->unitListing(Request::create('/x', 'POST', ['action' => 'hide']), 1);
        $until = \App\Models\PropertyUnit::find(1)->listing_hidden_until;
        $this->assertTrue($until->between(now()->addDays(\App\Models\PropertyUnit::LISTING_HIDE_DAYS)->subMinute(), now()->addDays(\App\Models\PropertyUnit::LISTING_HIDE_DAYS)->addMinute()));

        $ctl->unitListing(Request::create('/x', 'POST', ['action' => 'show']), 1);
        $this->assertNull(\App\Models\PropertyUnit::find(1)->listing_hidden_until);
    }

    public function test_an_owner_cannot_hide_someone_elses_unit(): void
    {
        $this->actingAs(User::find(self::OWNER));
        try {
            app(\App\Http\Controllers\Owner\VacancyShareController::class)->unitListing(Request::create('/x', 'POST', ['action' => 'hide']), 100);
            $this->fail('Expected a 404');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertNull(\App\Models\PropertyUnit::find(100)->listing_hidden_until);
    }

    public function test_hiding_a_unit_stays_open_while_paused(): void
    {
        $this->assertTrue(\App\Http\Middleware\EnforceOwnerStanding::allowed('owner.vacancy.unit-listing'));
    }

    public function test_instant_booking_is_never_advertised_while_paused(): void
    {
        $this->activate();
        $this->assertTrue(InstantBookService::advertised(1));
        $this->assertFalse(InstantBookService::advertised(2)); // switch off

        DB::table('owner_packages')->delete();
        $this->pause();
        $this->assertFalse(InstantBookService::advertised(1));
    }
}
