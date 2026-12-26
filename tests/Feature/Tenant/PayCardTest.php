<?php

namespace Tests\Feature\Tenant;

use App\Centresidence\Services\PaymentModeService;
use App\Http\Controllers\Owner\OnboardingCardController;
use App\Jobs\SendSmsJob;
use App\Mail\PayLinkMail;
use App\Models\PayCardCode;
use App\Models\Property;
use App\Models\User;
use App\Services\PayCard\PayCardService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * The inside PROPERTY pay card (pay-card sitting, built 2026-12-07).
 *
 * One landlord (10) with Riverside Court (property 1: tenants Tia, Tom, and a CLOSED old tenancy)
 * and Hilltop (property 2: tenant Hil). A second landlord (20) owns property 3.
 * Tia owes October (overdue) + December; Tom owes one December invoice.
 *
 * Guards under test: the card never reveals who lives here; links go only to the matched tenant's
 * own phone/email; re-sends are capped; with several unpaid months the tenant picks; every jump
 * between invoices stays inside ONE tenant; the owner prints only their own property's card.
 */
class PayCardTest extends TestCase
{
    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pc_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'pc_sqlite', 'mail.status' => 1]);
        DB::purge('pc_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        // Render the page bodies under a bare layout (the real site chrome isn't under test).
        View::getFinder()->prependLocation(__DIR__ . '/pay-card-views');

        $mk = function (string $table, array $cols, bool $soft = true) {
            Schema::create($table, function ($t) use ($cols, $soft) {
                $t->id();
                foreach ($cols as $c) {
                    $t->string($c)->nullable();
                }
                if ($soft) {
                    $t->softDeletes();
                }
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'last_name', 'email', 'contact_number', 'role', 'owner_user_id', 'status']);
        $mk('settings', ['option_key', 'option_value'], false);
        $mk('languages', ['name', 'code', 'default']); // CommonMiddleware picks the locale
        $mk('properties', ['owner_user_id', 'name']);
        $mk('property_units', ['property_id', 'unit_name']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status', 'pay_token']);
        $mk('invoices', ['owner_user_id', 'tenant_id', 'property_id', 'property_unit_id', 'status', 'amount', 'month',
            'due_date', 'invoice_no', 'name', 'payment_token', 'payment_token_expires_at']);
        $mk('invoice_items', ['invoice_id', 'invoice_type_id', 'amount'], false);
        $mk('invoice_types', ['name']);
        $mk('orders', ['invoice_id', 'payment_status', 'payment_id']);
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('sms_credits')->default(0); $t->unsignedInteger('sms_granted_credits')->default(0);
            $t->unsignedInteger('sms_purchased_credits')->default(0); $t->unsignedInteger('agreement_credits')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_08_000001_create_pay_card_codes_table.php'))->up();

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => (string) ACTIVE]);
        // getOption() reads config('settings'), loaded at boot.
        config(['settings.ADVANTA_STATUS' => '1', 'settings.send_email_status' => (string) ACTIVE]);
        DB::table('users')->insert([
            ['id' => 10, 'first_name' => 'Lan', 'last_name' => 'Lord', 'role' => USER_ROLE_OWNER, 'status' => USER_STATUS_ACTIVE, 'email' => 'lan@example.com', 'contact_number' => null, 'owner_user_id' => null],
            ['id' => 20, 'first_name' => 'Oth', 'last_name' => 'Er', 'role' => USER_ROLE_OWNER, 'status' => USER_STATUS_ACTIVE, 'email' => 'oth@example.com', 'contact_number' => null, 'owner_user_id' => null],
            ['id' => 31, 'first_name' => 'Tia', 'last_name' => 'Wan', 'role' => USER_ROLE_TENANT, 'status' => USER_STATUS_ACTIVE, 'email' => 'tia@example.com', 'contact_number' => '0712 345 678', 'owner_user_id' => 10],
            ['id' => 32, 'first_name' => 'Tom', 'last_name' => 'Two', 'role' => USER_ROLE_TENANT, 'status' => USER_STATUS_ACTIVE, 'email' => 'tom@example.com', 'contact_number' => '+254722000111', 'owner_user_id' => 10],
            ['id' => 33, 'first_name' => 'Hil', 'last_name' => 'Top', 'role' => USER_ROLE_TENANT, 'status' => USER_STATUS_ACTIVE, 'email' => 'hil@example.com', 'contact_number' => '0733000222', 'owner_user_id' => 10],
            ['id' => 34, 'first_name' => 'Old', 'last_name' => 'Gone', 'role' => USER_ROLE_TENANT, 'status' => USER_STATUS_ACTIVE, 'email' => 'old@example.com', 'contact_number' => '0744000333', 'owner_user_id' => 10],
        ]);
        DB::table('owners')->insert([['user_id' => 10, 'sms_credits' => 5], ['user_id' => 20, 'sms_credits' => 5]]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'name' => 'Riverside Court'],
            ['id' => 2, 'owner_user_id' => 10, 'name' => 'Hilltop'],
            ['id' => 3, 'owner_user_id' => 20, 'name' => 'Elsewhere'],
        ]);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A1'], ['id' => 2, 'property_id' => 1, 'unit_name' => 'A2'],
            ['id' => 3, 'property_id' => 2, 'unit_name' => 'B1'], ['id' => 4, 'property_id' => 3, 'unit_name' => 'C1'],
        ]);
        DB::table('tenants')->insert([
            ['id' => 1, 'user_id' => 31, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => TENANT_STATUS_ACTIVE, 'pay_token' => 'tok-tia'],
            ['id' => 2, 'user_id' => 32, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 2, 'status' => TENANT_STATUS_ACTIVE, 'pay_token' => 'tok-tom'],
            ['id' => 3, 'user_id' => 33, 'owner_user_id' => 10, 'property_id' => 2, 'unit_id' => 3, 'status' => TENANT_STATUS_ACTIVE, 'pay_token' => 'tok-hil'],
            ['id' => 4, 'user_id' => 34, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => TENANT_STATUS_CLOSE, 'pay_token' => 'tok-old'],
        ]);
        $inv = fn (int $id, int $tenant, int $prop, int $unit, string $month, string $due, int $status = INVOICE_STATUS_PENDING, ?string $token = null) => [
            'id' => $id, 'owner_user_id' => 10, 'tenant_id' => $tenant, 'property_id' => $prop, 'property_unit_id' => $unit,
            'status' => $status, 'amount' => 12000, 'month' => $month, 'due_date' => $due, 'invoice_no' => 'INV' . $id, 'name' => $month,
            'payment_token' => $token, 'payment_token_expires_at' => $token ? now()->addDays(10) : null,
            'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3),
        ];
        DB::table('invoices')->insert([
            $inv(101, 1, 1, 1, 'October', now()->subMonths(2)->toDateString()),
            $inv(102, 1, 1, 1, 'December', now()->addDays(5)->toDateString(), INVOICE_STATUS_PENDING, 'inv-102'),
            $inv(103, 1, 1, 1, 'September', now()->subMonths(3)->toDateString(), INVOICE_STATUS_PAID, 'inv-103'),
            $inv(201, 2, 1, 2, 'December', now()->addDays(5)->toDateString()),
            $inv(301, 3, 2, 3, 'December', now()->addDays(5)->toDateString()),
        ]);

        $this->code = app(PayCardService::class)->printCodeFor(Property::find(1))->code;

        Queue::fake();
        Mail::fake();
    }

    private function smsTexts(): array
    {
        return Queue::pushed(SendSmsJob::class)->map(function ($job) {
            $r = new \ReflectionObject($job);
            $get = fn ($p) => tap($r->getProperty($p))->setAccessible(true)->getValue($job);

            return ['to' => $get('numbers')[0], 'text' => $get('message'), 'owner' => $get('ownerUserId')];
        })->all();
    }

    // ── The card ────────────────────────────────────────────────────────────────────────────

    public function test_the_card_shows_the_property_and_both_doors_but_nobody_who_lives_there(): void
    {
        $this->get('/r/' . $this->code)
            ->assertOk()
            ->assertSee('Riverside Court')
            ->assertSee('Send my payment link')
            ->assertSee('by SMS and email')
            ->assertSee('New here?')
            ->assertSee('id="pcSendForm"', false)          // one-tap sending state (spinner + lock)
            ->assertSee('data-sending="Sending your link…"', false)
            ->assertDontSee('Tia')
            ->assertDontSee('12,000');

        $this->assertSame(1, (int) PayCardCode::where('code', $this->code)->value('scans'));
    }

    public function test_a_registered_phone_gets_its_own_link_by_sms_on_the_owners_credits_and_by_email(): void
    {
        $this->post('/r/' . $this->code, ['phone' => '0712345678'])
            ->assertRedirect('/r/' . $this->code)
            ->assertSessionHas('pay_card_sent', true);

        $link = route('scan.pay', 'tok-tia');
        $sms = $this->smsTexts();
        $this->assertCount(1, $sms);
        $this->assertSame('0712 345 678', $sms[0]['to']);      // the number on file, not the typed one
        $this->assertSame(10, $sms[0]['owner']);              // owner's credits
        $this->assertStringContainsString($link, $sms[0]['text']);
        Mail::assertQueued(PayLinkMail::class, fn ($m) => $m->hasTo('tia@example.com') && $m->payUrl === $link);
        Mail::assertQueued(PayLinkMail::class, 1);
    }

    public function test_an_unknown_number_gets_the_identical_reply_and_nothing_is_sent(): void
    {
        $known = $this->post('/r/' . $this->code, ['phone' => '+254 712 345 678']);
        Queue::fake();
        Mail::fake();
        $this->flushSession(); // a different phone
        $unknown = $this->post('/r/' . $this->code, ['phone' => '0700000999']);

        $this->assertSame($known->headers->get('Location'), $unknown->headers->get('Location'));
        $unknown->assertSessionHas('pay_card_sent', true);
        Queue::assertNotPushed(SendSmsJob::class);
        Mail::assertNothingQueued();

        $this->flushSession();
        $this->followingRedirects()->post('/r/' . $this->code, ['phone' => 'not a phone'])
            ->assertSee('If this number is registered here, your payment link is on its way.')
            ->assertSee('Check your SMS or email.');
    }

    public function test_a_tenant_of_another_property_or_a_closed_tenancy_never_gets_a_link_here(): void
    {
        $this->post('/r/' . $this->code, ['phone' => '0733000222']); // Hil lives at Hilltop
        $this->flushSession(); // a different phone, so the device wait isn't what stops it
        $this->post('/r/' . $this->code, ['phone' => '0744000333'])->assertSessionHas('pay_card_sent', true); // Old's tenancy here is closed

        Queue::assertNotPushed(SendSmsJob::class);
        Mail::assertNothingQueued();

        // Positive control: Hil on Hilltop's own card.
        $hilltop = app(PayCardService::class)->printCodeFor(Property::find(2))->code;
        $this->post('/r/' . $hilltop, ['phone' => '0733000222']);
        $this->assertStringContainsString(route('scan.pay', 'tok-hil'), $this->smsTexts()[0]['text']);
    }

    public function test_resends_are_capped_per_tenant_so_nobody_can_drain_the_owners_credits(): void
    {
        // Each request from a fresh device (new session): only the per-tenant cap applies, silently,
        // and the reply stays identical so the cap can't be used to learn who lives here.
        $send = function () {
            $this->flushSession();

            return $this->post('/r/' . $this->code, ['phone' => '0712345678']);
        };

        $send();
        $send()->assertSessionHas('pay_card_sent', true);     // within 10 minutes: dropped, same reply
        $this->assertCount(1, $this->smsTexts());

        $this->travel(11)->minutes(); $send();
        $this->travel(11)->minutes(); $send();
        $this->travel(11)->minutes(); $send();                // 4th in a day: dropped
        $this->assertCount(3, $this->smsTexts());

        // Another tenant is not held back by Tia's cap.
        $this->flushSession();
        $this->post('/r/' . $this->code, ['phone' => '0722000111']);
        $this->assertCount(4, $this->smsTexts());
    }

    public function test_the_asking_phone_is_told_about_the_limits_whatever_number_it_typed(): void
    {
        $this->post('/r/' . $this->code, ['phone' => '0700000999'])->assertSessionHas('pay_card_sent', true); // unknown number

        $this->post('/r/' . $this->code, ['phone' => '0712345678'])->assertSessionHas('pay_card_wait', 10);
        Queue::assertNotPushed(SendSmsJob::class);           // the wait is enforced, not just shown
        $this->followingRedirects()->post('/r/' . $this->code, ['phone' => '0712345678'])
            ->assertSee('You can ask again in 10 minutes.');

        $this->travel(11)->minutes();
        $this->post('/r/' . $this->code, ['phone' => '0700000999'])->assertSessionHas('pay_card_sent', true);
        $this->travel(11)->minutes();
        $this->post('/r/' . $this->code, ['phone' => '0700000999'])->assertSessionHas('pay_card_sent', true);
        $this->travel(11)->minutes();
        $this->post('/r/' . $this->code, ['phone' => '0712345678'])->assertSessionHas('pay_card_daily', true);
        Queue::assertNotPushed(SendSmsJob::class);
        $this->followingRedirects()->get('/r/' . $this->code)->assertSee('One link every 10 minutes, up to 3 a day.');

        // Next day the phone can ask again.
        $this->travel(1)->days();
        $this->post('/r/' . $this->code, ['phone' => '0712345678'])->assertSessionHas('pay_card_sent', true);
        $this->assertCount(1, $this->smsTexts());
    }

    public function test_an_owner_without_sms_credits_reaches_tenants_by_email_only_and_the_page_says_so(): void
    {
        DB::table('owners')->where('user_id', 10)->update(['sms_credits' => 0]);

        $this->get('/r/' . $this->code)->assertSee('by email')->assertDontSee('by SMS');
        $this->post('/r/' . $this->code, ['phone' => '0712345678']);

        Queue::assertNotPushed(SendSmsJob::class);
        Mail::assertQueued(PayLinkMail::class, 1);
        $this->followingRedirects()->get('/r/' . $this->code)->assertDontSee('Check your SMS');
    }

    public function test_with_no_channel_at_all_the_phone_form_is_replaced_by_sign_in(): void
    {
        DB::table('owners')->where('user_id', 10)->update(['sms_credits' => 0]);
        config(['settings.send_email_status' => '0']);

        $this->get('/r/' . $this->code)->assertOk()->assertDontSee('Send my payment link')->assertSee('Sign in to pay');
    }

    public function test_an_owner_who_left_or_a_switched_off_code_shows_a_neutral_inactive_page(): void
    {
        DB::table('users')->where('id', 10)->update(['status' => USER_STATUS_DELETED]);
        $this->get('/r/' . $this->code)->assertStatus(410)->assertDontSee('Riverside Court');
        $this->post('/r/' . $this->code, ['phone' => '0712345678'])->assertStatus(410);
        Queue::assertNotPushed(SendSmsJob::class);

        DB::table('users')->where('id', 10)->update(['status' => USER_STATUS_ACTIVE]);
        $this->get('/r/' . $this->code)->assertOk();

        $this->artisan('paycard:point', ['code' => $this->code, '--off' => true])->assertSuccessful();
        $this->get('/r/' . $this->code)->assertStatus(410);
        $this->get('/r/NOPE999')->assertStatus(410);
    }

    public function test_a_collected_plate_can_be_re_pointed_to_another_property(): void
    {
        $this->artisan('paycard:point', ['--new' => true, '--property' => 1, '--form' => 'plate', '--paid-by' => 'centresidence'])->assertSuccessful();
        $plate = PayCardCode::where('form', 'plate')->firstOrFail();
        $this->assertSame('centresidence', $plate->paid_by);
        $this->get('/r/' . $plate->code)->assertSee('Riverside Court');

        $this->artisan('paycard:point', ['code' => $plate->code, '--property' => 2])->assertSuccessful();
        $this->get('/r/' . $plate->code)->assertSee('Hilltop')->assertDontSee('Riverside Court');
    }

    // ── Straight in: signed in, or a remembered phone ───────────────────────────────────────

    public function test_a_signed_in_tenant_goes_straight_to_their_own_page_but_only_at_their_own_property(): void
    {
        $this->actingAs(User::find(31))->get('/r/' . $this->code)->assertRedirect(route('scan.pay', 'tok-tia'));
        $this->actingAs(User::find(33))->get('/r/' . $this->code)->assertOk()->assertSee('Send my payment link');
    }

    public function test_a_phone_that_opened_its_link_is_remembered_only_at_its_own_property_and_can_be_forgotten(): void
    {
        $this->get(route('scan.pay', 'tok-tom'))->assertCookie(PayCardService::REMEMBER_COOKIE, '2');

        $this->withCookie(PayCardService::REMEMBER_COOKIE, '2')->get('/r/' . $this->code)
            ->assertRedirect(route('scan.pay', 'tok-tom'));

        $hilltop = app(PayCardService::class)->printCodeFor(Property::find(2))->code;
        $this->withCookie(PayCardService::REMEMBER_COOKIE, '2')->get('/r/' . $hilltop)->assertOk(); // Tom doesn't live there
        $this->withCookie(PayCardService::REMEMBER_COOKIE, '4')->get('/r/' . $this->code)->assertOk(); // closed tenancy

        $this->get(route('pay-card.forget'))->assertCookieExpired(PayCardService::REMEMBER_COOKIE);
    }

    // ── Which month ─────────────────────────────────────────────────────────────────────────

    public function test_one_unpaid_invoice_goes_straight_to_it_and_several_make_the_tenant_pick(): void
    {
        $r = $this->get(route('scan.pay', 'tok-tom'));
        $token = DB::table('invoices')->where('id', 201)->value('payment_token');
        $this->assertNotEmpty($token);
        $r->assertRedirect(route('instant.invoice.pay', $token));

        $this->get(route('scan.pay', 'tok-tia'))
            ->assertOk()
            ->assertSee('Which month are you paying?')
            ->assertSeeInOrder(['Pay October · KES 12,000', 'Pay December · KES 12,000'])
            ->assertDontSee('September');             // paid
    }

    public function test_picking_only_reaches_the_tenants_own_unpaid_invoices(): void
    {
        $this->get(route('scan.pay.pick', ['token' => 'tok-tia', 'invoice' => 201]))->assertNotFound(); // Tom's
        $this->get(route('scan.pay.pick', ['token' => 'tok-tia', 'invoice' => 103]))->assertNotFound(); // paid
        $this->get(route('scan.pay.pick', ['token' => 'tok-old', 'invoice' => 101]))->assertStatus(410); // closed tenancy

        $this->get(route('scan.pay.pick', ['token' => 'tok-tia', 'invoice' => 101]))
            ->assertRedirect(route('instant.invoice.pay', DB::table('invoices')->where('id', 101)->value('payment_token')));
    }

    public function test_the_pay_page_names_the_month_and_shows_what_else_is_owed(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));

        $this->get(route('instant.invoice.pay', 'inv-102'))
            ->assertOk()
            ->assertSeeInOrder(['<title>', 'Pay invoice -', '</title>'], false)
            ->assertSee('Pay December · KES 12,000')
            ->assertSee('Secure checkout')                    // branded header: CS icon + company line + tagline
            ->assertSee('assets/images/cs-icon.png', false)
            ->assertSee('Centresidence Real Estate Technologies')
            ->assertSee('Real Estate. Simplified. Connected.')
            ->assertSee('You also owe')
            ->assertSee('October')
            ->assertSee(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 101]), false)
            ->assertDontSee('switch/201')              // never another tenant's invoice
            ->assertDontSee('Forget this phone')
            // One-PIN bundle under the "also owe" box: this invoice + October, posting to the link's own bundle endpoint.
            ->assertSee(route('instant.payment.bundle', 'inv-102'), false)
            ->assertSee('Choose what to pay together (2 invoices)');

        // After paying December: "still unpaid" October, and the receipt names the month.
        DB::table('invoices')->where('id', 102)->update(['status' => INVOICE_STATUS_PAID]);
        DB::table('orders')->insert(['invoice_id' => 102, 'payment_status' => INVOICE_STATUS_PAID, 'payment_id' => 'MPX1', 'created_at' => now()]);
        $this->get(route('instant.invoice.pay', 'inv-102'))
            ->assertSee('December is fully paid.')
            ->assertSee('Payment receipt')                    // a paid link is a receipt, not a checkout
            ->assertDontSee('Secure checkout')
            ->assertSee('Still unpaid')
            ->assertSee('October');
    }

    public function test_invoice_types_tell_same_month_invoices_apart_and_a_switch_is_confirmed(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        DB::table('invoice_types')->insert([['id' => 1, 'name' => 'Rent'], ['id' => 2, 'name' => 'Water']]);
        DB::table('invoice_items')->insert([
            ['invoice_id' => 101, 'invoice_type_id' => 1, 'amount' => 12000],
            ['invoice_id' => 102, 'invoice_type_id' => 2, 'amount' => 12000],
        ]);

        // The pay button and the "also owe" row both name the type.
        $this->get(route('instant.invoice.pay', 'inv-102'))
            ->assertSee('Pay December water · KES 12,000')
            ->assertSeeInOrder(['You also owe', 'October', 'Rent', 'Pay this instead'])
            ->assertDontSee('Now paying:');

        // Switching says where you landed.
        $this->followingRedirects()->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 101]))
            ->assertSee('Now paying:')
            ->assertSee('Pay October rent · KES 12,000')
            ->assertSeeInOrder(['You also owe', 'December', 'Water']);

        // The month picker too.
        $this->get(route('scan.pay', 'tok-tia'))->assertSeeInOrder(['Pay October rent · KES 12,000', 'Pay December water · KES 12,000']);
    }

    public function test_a_credit_invoice_is_never_listed_as_owed_and_never_takes_a_payment(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        DB::table('invoices')->insert(['id' => 104, 'owner_user_id' => 10, 'tenant_id' => 1, 'property_id' => 1, 'property_unit_id' => 1,
            'status' => INVOICE_STATUS_PENDING, 'amount' => -1, 'month' => 'December', 'due_date' => now()->addDays(6)->toDateString(),
            'invoice_no' => 'INV104', 'name' => 'Credit', 'payment_token' => 'inv-104', 'payment_token_expires_at' => now()->addDays(10),
            'created_at' => now(), 'updated_at' => now()]);

        $this->get(route('instant.invoice.pay', 'inv-102'))->assertSee('You also owe')->assertDontSee('INV104');
        $this->get(route('scan.pay', 'tok-tia'))->assertDontSee('INV104');
        $this->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 104]))->assertNotFound();
        $this->get(route('scan.pay.pick', ['token' => 'tok-tia', 'invoice' => 104]))->assertNotFound();

        // Its own page: no pay button, a plain note instead; the checkout refuses before any M-Pesa push.
        $this->get(route('instant.invoice.pay', 'inv-104'))
            ->assertSee('There is nothing to pay on this invoice')
            ->assertDontSee('id="instantPayBtn"', false);
        $this->postJson(route('instant.payment.checkout', 'inv-104'), ['mpesa_number' => '0712345678'])
            ->assertStatus(422)->assertJson(['success' => false]);
    }

    public function test_switching_months_stays_inside_the_same_tenant(): void
    {
        $this->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 201]))->assertNotFound(); // Tom's
        $this->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 103]))->assertNotFound(); // paid

        DB::table('invoices')->where('id', 102)->update(['payment_token_expires_at' => now()->subDay()]);
        $this->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 101]))->assertNotFound(); // dead link
        DB::table('invoices')->where('id', 102)->update(['payment_token_expires_at' => now()->addDay()]);

        $this->get(route('instant.invoice.switch', ['token' => 'inv-102', 'invoice' => 101]))
            ->assertRedirect(route('instant.invoice.pay', DB::table('invoices')->where('id', 101)->value('payment_token')));
    }

    // ── Proof of payment never expires ───────────────────────────────────────────────────────

    public function test_an_expired_paid_link_still_confirms_the_payment_but_shows_nothing_personal(): void
    {
        DB::table('invoices')->where('id', 103)->update(['payment_token_expires_at' => now()->subYears(2)]);
        DB::table('orders')->insert(['invoice_id' => 103, 'payment_status' => INVOICE_STATUS_PAID, 'payment_id' => 'MPX9', 'created_at' => '2026-09-03 10:15:00']);

        $this->get(route('instant.invoice.pay', 'inv-103'))
            ->assertOk()
            ->assertSee('Payment confirmation')
            ->assertSee('Real Estate. Simplified. Connected.')
            ->assertSeeInOrder(['<title>', 'Payment confirmed -', '</title>'], false) // the tab says what this is
            ->assertSee('Riverside Court')
            ->assertSee('#INV103')
            ->assertSee('September')
            ->assertSee('KES 12,000.00')
            ->assertSee('03 Sep 2026 10:15')
            ->assertSee(route('instant.invoice.receipt', 'inv-103'), false)
            ->assertDontSee('Tia')                      // tenant
            ->assertDontSee('Wan')
            ->assertDontSee('Lan Lord')                 // landlord
            ->assertDontSee('A1')                       // unit
            ->assertDontSee('instant-invoice-pay-form') // nothing can be paid
            ->assertDontSee('0712');                     // phone
    }

    /** What the receipt PDF is given (a PDF's text is compressed, so read the template data instead). */
    private function receiptDataFor(string $token): array
    {
        if (! Schema::hasTable('currencies')) { // the receipt formats money via currencyPrice()
            Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
            DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KES ', 'currency_placement' => 'before', 'current_currency' => 'on']);
        }
        $captured = null;
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()
            ->withArgs(function ($view, $data) use (&$captured) { $captured = $data['r']; return $view === 'mail.pdf.rent-receipt'; })
            ->andReturn(tap(\Mockery::mock(\Barryvdh\DomPDF\PDF::class), fn ($m) => $m->shouldReceive('download')->andReturn(response('pdf'))));
        $this->get(route('instant.invoice.receipt', $token))->assertOk();

        return $captured;
    }

    public function test_a_live_paid_link_downloads_the_full_receipt(): void
    {
        $r = $this->receiptDataFor('inv-103');
        $this->assertSame('Tia Wan', $r['tenantName']);
        $this->assertSame('Lan Lord', $r['landlordName']);
        $this->assertStringContainsString('A1', $r['propertyLine']);
        $this->assertFalse($r['sharedCopy']);
    }

    public function test_a_lapsed_link_downloads_a_receipt_without_personal_details(): void
    {
        DB::table('invoices')->where('id', 103)->update(['payment_token_expires_at' => now()->subDay()]);
        $r = $this->receiptDataFor('inv-103');
        $this->assertNull($r['tenantName']);
        $this->assertNull($r['landlordName']);
        $this->assertSame('Riverside Court', $r['propertyLine']); // property kept, unit dropped
        $this->assertSame('INV103', $r['receiptNo']);
        $this->assertTrue($r['sharedCopy']);
        // No order row: the date paid is the invoice's own, never the download time.
        $this->assertSame(now()->subDays(3)->toDateString(), \Carbon\Carbon::parse($r['issuedAt'])->toDateString());
    }

    public function test_after_move_out_a_live_link_also_downloads_the_anonymous_receipt(): void
    {
        DB::table('invoices')->insert(['id' => 401, 'owner_user_id' => 10, 'tenant_id' => 4, 'property_id' => 1, 'property_unit_id' => 1, 'status' => INVOICE_STATUS_PAID,
            'amount' => 9000, 'month' => 'June', 'due_date' => now()->subMonths(6)->toDateString(), 'invoice_no' => 'INV401', 'name' => 'June',
            'payment_token' => 'inv-401', 'payment_token_expires_at' => now()->addDays(3), 'created_at' => now()->subMonths(6), 'updated_at' => now()->subMonths(6)]);
        $r = $this->receiptDataFor('inv-401');
        $this->assertNull($r['tenantName']);
        $this->assertNull($r['landlordName']);
        $this->assertTrue($r['sharedCopy']);
    }

    public function test_an_expired_unpaid_link_stays_dead(): void
    {
        DB::table('invoices')->where('id', 102)->update(['payment_token_expires_at' => now()->subDay()]);
        $this->get(route('instant.invoice.pay', 'inv-102'))->assertNotFound();
    }

    public function test_after_move_out_paid_invoices_still_confirm_and_unpaid_ones_take_no_payment(): void
    {
        DB::table('invoices')->insert([
            ['id' => 401, 'owner_user_id' => 10, 'tenant_id' => 4, 'property_id' => 1, 'property_unit_id' => 1, 'status' => INVOICE_STATUS_PAID,
             'amount' => 9000, 'month' => 'June', 'due_date' => now()->subMonths(6)->toDateString(), 'invoice_no' => 'INV401', 'name' => 'June',
             'payment_token' => 'inv-401', 'payment_token_expires_at' => now()->addDays(3), 'created_at' => now()->subMonths(6), 'updated_at' => now()->subMonths(6)],
            ['id' => 402, 'owner_user_id' => 10, 'tenant_id' => 4, 'property_id' => 1, 'property_unit_id' => 1, 'status' => INVOICE_STATUS_PENDING,
             'amount' => 9000, 'month' => 'July', 'due_date' => now()->subMonths(5)->toDateString(), 'invoice_no' => 'INV402', 'name' => 'July',
             'payment_token' => 'inv-402', 'payment_token_expires_at' => now()->addDays(3), 'created_at' => now()->subMonths(5), 'updated_at' => now()->subMonths(5)],
        ]);

        $this->get(route('instant.invoice.pay', 'inv-401'))->assertOk()->assertSee('Payment confirmation')->assertDontSee('Old Gone');
        $this->get(route('instant.invoice.pay', 'inv-402'))->assertStatus(410);
    }

    // ── Owner side ──────────────────────────────────────────────────────────────────────────

    public function test_the_owner_prints_one_stable_card_for_their_own_property_only(): void
    {
        $this->actingAs(User::find(10));
        $ctl = app(OnboardingCardController::class);
        $view = $ctl->show(1, app(PayCardService::class));
        $this->assertSame(route('pay-card.show', $this->code), $view->getData()['url']);
        $this->assertStringContainsString('Riverside Court', $view->render());
        $this->assertSame($view->getData()['url'], $ctl->show(1, app(PayCardService::class))->getData()['url']); // same code on reprint
        $this->assertSame(1, PayCardCode::where('property_id', 1)->count());

        $this->actingAs(User::find(20));
        $this->expectException(ModelNotFoundException::class);
        $ctl->show(1, app(PayCardService::class));
    }

    /** Queue 2026-12-09 #6: unpaid + past due reads "Overdue" on the pay page (status 2 is never written). */
    public function test_the_pay_page_says_overdue_for_an_unpaid_invoice_past_its_due_date(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        DB::table('invoices')->where('id', 101)->update(['payment_token' => 'inv-101', 'payment_token_expires_at' => now()->addDays(10)]);

        $this->get(route('instant.invoice.pay', 'inv-101'))   // October: due two months ago, status still 0
            ->assertOk()
            ->assertSee('bg-danger', false)
            ->assertSeeInOrder(['Status', 'Overdue']);

        $this->get(route('instant.invoice.pay', 'inv-102'))   // December: not due yet
            ->assertOk()
            ->assertSee('bg-warning', false)
            ->assertSeeInOrder(['Status', 'Pending'])
            ->assertSeeInOrder(['You also owe', 'October', 'Overdue']); // same rule on the "also owe" tag
    }

    // ── How the total is worked out (move-in pay page polish, 2026-12-26) ─────────────────────────

    /** A move-in invoice as createMoveInInvoice saves it: 9,500 rent pro-rated for 6 of 31 days + 9,500 deposit. */
    private function moveInInvoice(float $tenantRent = 9500): void
    {
        Schema::table('invoice_items', fn ($t) => $t->string('description')->nullable());
        Schema::table('tenants', fn ($t) => $t->string('general_rent')->nullable());
        Schema::table('property_units', fn ($t) => $t->string('general_rent')->nullable());
        DB::table('tenants')->where('id', 1)->update(['general_rent' => $tenantRent]);
        DB::table('property_units')->where('id', 1)->update(['general_rent' => $tenantRent]);
        DB::table('invoice_types')->insert([['id' => 1, 'name' => 'Rent'], ['id' => 3, 'name' => 'Deposit']]);
        DB::table('invoices')->insert(['id' => 105, 'owner_user_id' => 10, 'tenant_id' => 1, 'property_id' => 1, 'property_unit_id' => 1,
            'status' => INVOICE_STATUS_PENDING, 'amount' => 11338.71, 'month' => 'December', 'due_date' => now()->addDays(3)->toDateString(),
            'invoice_no' => 'INV105', 'name' => 'OWN', 'payment_token' => 'inv-105', 'payment_token_expires_at' => now()->addDays(10),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('invoice_items')->insert([
            ['invoice_id' => 105, 'invoice_type_id' => 1, 'amount' => 1838.71, 'description' => 'Rent — pro-rated (6/31 days)'],
            ['invoice_id' => 105, 'invoice_type_id' => 3, 'amount' => 9500, 'description' => 'Security Deposit'],
        ]);
    }

    public function test_the_tenant_sees_how_a_move_in_total_was_worked_out(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        $this->moveInInvoice();

        $this->get(route('instant.invoice.pay', 'inv-105'))
            ->assertOk()
            ->assertSeeInOrder(['How this is worked out', 'Rent', '6 of 31 days · 9,500 a month ÷ 31 × 6', 'KES 1,838.71',
                'Security deposit', 'KES 9,500.00', 'KES 11,338.71', 'By M-Pesa: KES 11,339']);
    }

    public function test_a_rent_changed_since_shows_the_days_but_never_a_sum_that_does_not_add_up(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        $this->moveInInvoice(10000); // the tenancy's rent moved after the invoice was raised

        $this->get(route('instant.invoice.pay', 'inv-105'))
            ->assertSee('6 of 31 days')
            ->assertDontSee('a month ÷');
    }

    public function test_a_plain_one_line_invoice_shows_no_breakdown(): void
    {
        $this->mock(PaymentModeService::class, fn ($m) => $m->shouldReceive('currentMode')->andReturn('transaction'));
        DB::table('invoice_types')->insert(['id' => 1, 'name' => 'Rent']);
        DB::table('invoice_items')->insert(['invoice_id' => 102, 'invoice_type_id' => 1, 'amount' => 12000]);

        $this->get(route('instant.invoice.pay', 'inv-102'))->assertOk()->assertDontSee('How this is worked out');
        $this->assertFalse(PayCardService::breakdown(\App\Models\Invoice::find(102))['show']);
    }

    public function test_the_in_app_pay_page_shows_the_breakdown_and_no_longer_shows_the_invoice_prefix_as_a_name(): void
    {
        $src = file_get_contents(resource_path('views/tenant/invoices/pay.blade.php'));
        $this->assertStringContainsString("@include('partials.invoice-breakdown'", $src);
        $this->assertStringNotContainsString('{{ $invoice->name }}', $src);
        $this->assertStringContainsString("@include('partials.invoice-type-pills'", $src);
    }

    public function test_the_pay_to_secure_email_carries_the_same_breakdown(): void
    {
        $this->moveInInvoice();
        config(['mail.mailers.smtp.username' => 'x']);
        $svc = app(\App\Services\TenantApplicationService::class);
        $m = new \ReflectionMethod($svc, 'notifyApplicantToPay');
        $m->setAccessible(true);
        $app = new \App\Models\HouseHuntApplication(['hold_expires_at' => now()->addDays(3)]);
        $m->invoke($svc, $app, \App\Models\User::find(31), \App\Models\PropertyUnit::find(1),
            ['invoice' => \App\Models\Invoice::find(105), 'rent' => 1838.71, 'deposit' => 9500.0]);

        Mail::assertSent(\App\Mail\LifecycleMail::class, function ($mail) {
            $panel = collect($mail->m['blocks'])->firstWhere('type', 'panel');
            $rows = collect($panel['rows'] ?? [])->map(fn ($r) => $r['k'] . ' = ' . $r['v'])->implode(' | ');

            return str_contains($rows, 'Rent (6 of 31 days · 9,500 a month ÷ 31 × 6) = ')
                && str_contains($rows, 'Security deposit = ')
                && str_contains($rows, 'Total = ')
                && str_contains($rows, 'By M-Pesa (whole shillings) = KES 11,339');
        });
    }

    public function test_a_link_to_a_deleted_or_lapsed_invoice_says_so_instead_of_a_bare_error(): void
    {
        $this->get(route('instant.invoice.pay', 'no-such-token'))
            ->assertNotFound()
            ->assertSee('This payment link has ended')
            ->assertSee(route('login'), false);

        DB::table('invoices')->where('id', 102)->update(['payment_token_expires_at' => now()->subDay()]);
        $this->get(route('instant.invoice.pay', 'inv-102'))
            ->assertNotFound()
            ->assertSee('This payment link has ended')
            ->assertDontSee('Tia'); // says nothing about whose link it was
    }

    public function test_an_unpaid_link_of_an_ended_tenancy_says_the_tenancy_ended(): void
    {
        DB::table('invoices')->insert(['id' => 401, 'owner_user_id' => 10, 'tenant_id' => 4, 'property_id' => 1, 'property_unit_id' => 1,
            'status' => INVOICE_STATUS_PENDING, 'amount' => 12000, 'month' => 'December', 'due_date' => now()->addDays(5)->toDateString(),
            'invoice_no' => 'INV401', 'name' => 'December', 'payment_token' => 'inv-401', 'payment_token_expires_at' => now()->addDays(10),
            'created_at' => now(), 'updated_at' => now()]);

        $this->get(route('instant.invoice.pay', 'inv-401'))
            ->assertStatus(410)
            ->assertSee('This tenancy has ended')
            ->assertDontSee('Old Gone');
    }
}
