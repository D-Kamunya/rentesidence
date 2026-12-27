<?php

namespace Tests\Feature\Owner;

use App\Models\HouseHuntApplication;
use App\Models\User;
use App\Services\InstantBookService;
use App\Services\TenantApplicationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Instant book's decision layer. The pipeline it drives (approve → sign → pay → active) is locked by
 * MoveInPaymentPipelineTest; here we lock WHEN it books and that every unsafe case falls back to the
 * owner (never a lost applicant): property off, setup not ready, out of agreements, an existing
 * account behind the email, a phone already holding a unit, an adverse screening.
 */
class InstantBookTest extends TestCase
{
    private $pipeline;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.ib_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'ib_sqlite']);
        DB::purge('ib_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00'));

        Schema::create('users', function ($t) {
            $t->id(); $t->string('first_name')->nullable(); $t->string('email')->nullable();
            $t->string('contact_number')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedTinyInteger('role')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->boolean('instant_book_screening')->default(false);
            $t->string('instant_book_first_month', 10)->default('prorate'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('properties', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable();
            $t->boolean('instant_book')->default(false); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('property_units', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable();
            $t->decimal('general_rent', 14, 2)->default(0); $t->integer('monthly_due_day')->nullable();
            $t->unsignedTinyInteger('security_deposit_type')->default(0); $t->decimal('security_deposit', 14, 2)->default(0);
            $t->unsignedTinyInteger('late_fee_type')->default(0); $t->decimal('late_fee', 14, 2)->default(0);
            $t->decimal('incident_receipt', 14, 2)->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('house_hunt_applications', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable();
            $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->timestamp('hold_expires_at')->nullable(); $t->date('preferred_move_in')->nullable();
            $t->timestamp('account_confirmed_at')->nullable();
            $t->softDeletes(); $t->timestamps();
        });

        User::create(['id' => 10, 'first_name' => 'Owner', 'email' => 'owner@example.test', 'role' => USER_ROLE_OWNER]);
        DB::table('owners')->insert(['user_id' => 10]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Block A', 'instant_book' => 1]);
        DB::table('property_units')->insert([
            'id' => 7, 'property_id' => 1, 'unit_name' => 'A1', 'general_rent' => 30000, 'monthly_due_day' => 5,
            'security_deposit_type' => TYPE_PERCENTAGE, 'security_deposit' => 100,
        ]);

        $this->pipeline = Mockery::mock(TenantApplicationService::class);
        $this->app->instance(TenantApplicationService::class, $this->pipeline);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** InstantBookService with the environment-heavy checks stubbed (they're plain lookups). */
    private function svc(bool $ready = true, bool $agreements = true): InstantBookService
    {
        $m = Mockery::mock(InstantBookService::class)->makePartial();
        $m->shouldReceive('readiness')->andReturn(['ready' => $ready, 'checks' => [
            ['key' => 'payment', 'label' => 'A way to receive the move-in payment', 'ok' => $ready, 'required' => true],
        ]]);
        $m->shouldReceive('agreementsCanSend')->andReturn($agreements);
        // Per-property M-Pesa coverage (MpesaAccountUseForTest covers the real lookup).
        $m->shouldReceive('paymentRail')->andReturn(['ok' => true, 'platform' => false, 'account' => 'Till 5203988', 'hint' => '']);
        return $m;
    }

    private function apply(array $attrs = []): HouseHuntApplication
    {
        return HouseHuntApplication::create(array_merge([
            'property_unit_id' => 7, 'first_name' => 'Amina', 'last_name' => 'K', 'email' => 'amina@example.test',
            'contact_number' => '254700000111', 'status' => HOUSE_HUNT_APPLICATION_PENDING,
        ], $attrs));
    }

    public function test_books_with_mandatory_agreement_and_payment_and_unit_terms(): void
    {
        $app = $this->apply();
        $this->pipeline->shouldReceive('approve')->once()->withArgs(function ($ownerId, $appId, $terms, $agreement, $tpl, $payment, $firstMonth) use ($app) {
            return $ownerId === 10 && $appId === $app->id
                && $agreement === true && $payment === true && $firstMonth === 'prorate'
                && $terms['lease_start_date'] === '2026-12-02' && (float) $terms['general_rent'] === 30000.0
                && (int) $terms['security_deposit_type'] === TYPE_PERCENTAGE && (float) $terms['security_deposit'] === 100.0;
        })->andReturn([]);

        $this->assertSame(['booked' => true, 'reason' => null], $this->svc()->attempt($app));
    }

    public function test_the_applicants_move_in_date_becomes_the_lease_start(): void
    {
        $app = $this->apply(['preferred_move_in' => '2027-01-15']);
        $this->pipeline->shouldReceive('approve')->once()
            ->withArgs(fn ($o, $id, $terms) => $terms['lease_start_date'] === '2027-01-15')
            ->andReturn([]);
        $this->assertTrue($this->svc()->attempt($app)['booked']);
    }

    public function test_a_property_not_on_instant_book_is_left_alone_silently(): void
    {
        DB::table('properties')->update(['instant_book' => 0]);
        $this->pipeline->shouldNotReceive('approve');
        $this->assertSame(['booked' => false, 'reason' => null], $this->svc()->attempt($this->apply()));
    }

    public function test_unready_setup_falls_back_with_the_missing_step(): void
    {
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc(false)->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('A way to receive the move-in payment', $r['reason']);
    }

    public function test_out_of_agreements_falls_back(): void
    {
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc(true, false)->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('out of agreements', $r['reason']);
    }

    public function test_an_existing_account_behind_a_guest_email_falls_back(): void
    {
        User::create(['first_name' => 'Real', 'email' => 'amina@example.test', 'role' => USER_ROLE_TENANT]);
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('already has an account', $r['reason']);
    }

    /** Soft hold (2026-12-28): a unit the owner is holding for someone they added is never booked automatically. */
    public function test_a_unit_held_for_someone_the_owner_added_falls_back(): void
    {
        Schema::create('account_claims', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20);
            $t->unsignedBigInteger('house_hunt_application_id')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable();
            $t->json('payload')->nullable(); $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending');
            $t->timestamp('sent_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });
        DB::table('account_claims')->insert(['user_id' => 99, 'owner_user_id' => 10, 'kind' => 'owner_add', 'unit_id' => 7,
            'token_hash' => str_repeat('a', 64), 'status' => 'pending', 'expires_at' => now()->addDays(3), 'payload' => '{"first_name":"Tom"}']);

        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('waiting for a tenant you added', $r['reason']);

        // Once that request ends (expired here), booking works again.
        DB::table('account_claims')->update(['expires_at' => now()->subMinute()]);
        $this->pipeline->shouldReceive('approve')->once()->andReturn(['tenant' => null]);
        $this->assertTrue($this->svc()->attempt($this->apply(['email' => 'b@example.test', 'contact_number' => '254700000222']))['booked']);
    }

    /** Claim with consent (2026-12-28): a guest whose PHONE (any spelling) is on an account waits too. */
    public function test_an_existing_account_behind_a_guest_phone_falls_back(): void
    {
        User::create(['first_name' => 'Real', 'email' => 'real@example.test', 'contact_number' => '0700000111', 'role' => USER_ROLE_TENANT]);
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($this->apply()); // applies with 254700000111: the same line
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('confirm it’s them', $r['reason']);
    }

    /** Confirmed through the link on the account's own email + phone: books, even though the typed email differs. */
    public function test_an_applicant_who_confirmed_their_account_books(): void
    {
        $me = User::create(['first_name' => 'Me', 'email' => 'me@example.test', 'role' => USER_ROLE_TENANT]);
        $this->pipeline->shouldReceive('approve')->once()->andReturn([]);
        $r = $this->svc()->attempt($this->apply(['user_id' => $me->id, 'email' => 'typed@example.test', 'account_confirmed_at' => now()]));
        $this->assertTrue($r['booked']);
    }

    public function test_a_logged_in_applicant_using_another_email_falls_back(): void
    {
        $me = User::create(['first_name' => 'Me', 'email' => 'me@example.test', 'role' => USER_ROLE_TENANT]);
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($this->apply(['user_id' => $me->id, 'email' => 'someone-else@example.test']));
        $this->assertFalse($r['booked']);
    }

    public function test_one_live_hold_per_phone(): void
    {
        DB::table('property_units')->insert(['id' => 8, 'property_id' => 1, 'unit_name' => 'A2', 'general_rent' => 30000]);
        $this->apply(['property_unit_id' => 8, 'status' => HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT, 'hold_expires_at' => now()->addDay()]);

        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('already holding', $r['reason']);
    }

    public function test_an_adverse_screening_waits_for_the_owner_but_no_record_books(): void
    {
        DB::table('owners')->update(['instant_book_screening' => 1]);

        $bad = $this->apply();
        $this->pipeline->shouldReceive('screen')->once()->andReturn(['status' => 'ok', 'lookup' => (object) ['score_band' => 'high_risk'], 'cached' => false]);
        $this->pipeline->shouldNotReceive('approve');
        $r = $this->svc()->attempt($bad);
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('screening', $r['reason']);

        // A first-time renter (no record) is NOT a bad renter — books.
        $pipeline = Mockery::mock(TenantApplicationService::class);
        $this->app->instance(TenantApplicationService::class, $pipeline);
        $pipeline->shouldReceive('screen')->once()->andReturn(['status' => 'no_record', 'lookup' => (object) ['score_band' => null], 'cached' => false]);
        $pipeline->shouldReceive('approve')->once()->andReturn([]);
        $fresh = $this->apply(['email' => 'new@example.test', 'contact_number' => '254700000222']);
        $this->assertTrue($this->svc()->attempt($fresh)['booked']);
    }

    public function test_a_failing_approval_falls_back_instead_of_losing_the_applicant(): void
    {
        $this->pipeline->shouldReceive('approve')->once()->andThrow(new \RuntimeException('This unit is reserved for another approved applicant until 05 Dec 2026.'));
        $r = $this->svc()->attempt($this->apply());
        $this->assertFalse($r['booked']);
        $this->assertStringContainsString('reserved', $r['reason']);
    }
}
