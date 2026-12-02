<?php

namespace Tests\Feature\Tenant;

use App\Models\HouseHuntApplication;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantDeposit;
use App\Models\User;
use App\Services\TenantApplicationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Auto-booking G1 — PAYMENT, not the signature, secures the unit.
 *
 * Locks: signing raises ONE move-in invoice (deposit + first rent, lease-start period); paying it by
 * any route activates the tenancy and records the deposit as HELD; the recurring run never re-bills
 * that period; a unit that went to someone else can't be paid for (and a payment that lands anyway
 * never hands over a taken unit); a paid booking can't be dropped; an unpaid one drops cleanly.
 */
class MoveInPaymentPipelineTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.movein_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'movein_sqlite']);
        DB::purge('movein_sqlite');
        Queue::fake();
        \Illuminate\Database\Eloquent\Model::unguard();
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00'));
        config(['settings' => ['send_email_status' => 0, 'application_payment_days' => 3, 'application_hold_days' => 7]]);

        $this->schema();

        $this->owner = User::create(['first_name' => 'Owner', 'email' => 'owner@example.test', 'role' => USER_ROLE_OWNER, 'status' => 1]);
        User::create(['first_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN, 'status' => 1]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => $this->owner->id, 'name' => 'Block A']);
        DB::table('property_units')->insert([
            'id' => 7, 'property_id' => 1, 'unit_name' => 'A1', 'general_rent' => 30000,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function schema(): void
    {
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable();
            $t->string('email')->nullable(); $t->string('contact_number')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedTinyInteger('role')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('properties', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('property_units', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable();
            $t->decimal('general_rent', 14, 2)->default(0); $t->unsignedTinyInteger('rent_type')->nullable();
            $t->integer('monthly_due_day')->nullable(); $t->integer('yearly_due_day')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenants', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable();
            $t->unsignedTinyInteger('status')->nullable(); $t->date('lease_start_date')->nullable();
            $t->decimal('general_rent', 14, 2)->nullable(); $t->decimal('security_deposit', 14, 2)->nullable();
            $t->unsignedTinyInteger('security_deposit_type')->nullable(); $t->string('pay_token')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenant_details', function ($t) {
            $t->id(); $t->unsignedBigInteger('tenant_id'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('house_hunt_applications', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable();
            $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('created_user_id')->nullable();
            $t->unsignedBigInteger('agreement_id')->nullable(); $t->timestamp('approved_at')->nullable();
            $t->timestamp('hold_expires_at')->nullable(); $t->boolean('require_payment')->default(false);
            $t->string('first_month_mode', 10)->nullable(); $t->unsignedBigInteger('move_in_invoice_id')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoices', function ($t) {
            $t->id(); $t->string('name')->nullable(); $t->string('invoice_no')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('invoice_recurring_setting_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->string('month')->nullable(); $t->date('billing_period')->nullable(); $t->dateTime('due_date')->nullable();
            $t->string('payment_token')->nullable(); $t->timestamp('payment_token_expires_at')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->unsignedTinyInteger('status')->default(0);
            $t->unsignedBigInteger('order_id')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_items', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('description')->nullable(); $t->timestamps();
        });
        Schema::create('invoice_types', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->decimal('tax', 8, 2)->default(0); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_recurring_settings', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('property_unit_id')->nullable(); $t->string('invoice_prefix')->nullable();
            $t->date('start_date')->nullable(); $t->unsignedTinyInteger('recurring_type')->nullable();
            $t->integer('cycle_day')->nullable(); $t->integer('due_day_after')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_recurring_setting_items', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_recurring_setting_id'); $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('description')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenant_deposits', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedBigInteger('invoice_item_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('status')->nullable();
            $t->timestamp('held_at')->nullable(); $t->timestamp('released_at')->nullable(); $t->timestamps();
        });
        Schema::create('orders', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedTinyInteger('payment_status')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('agreements', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('tenant_user_id')->nullable();
            $t->string('status')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('notifications', function ($t) {
            $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable();
            $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable();
            $t->unsignedTinyInteger('status')->default(0); $t->timestamps();
        });
    }

    /** An approved application whose DRAFT tenancy is awaiting the signature (run F state). */
    private function awaitingSignature(bool $requirePayment = true, string $firstMonth = 'prorate', string $leaseStart = '2026-12-16', float $deposit = 100): HouseHuntApplication
    {
        $user = User::create(['first_name' => 'Amina', 'last_name' => 'K', 'email' => 'amina@example.test',
            'contact_number' => '254700000111', 'owner_user_id' => $this->owner->id, 'role' => USER_ROLE_TENANT, 'status' => 1]);
        $tenant = Tenant::create([
            'user_id' => $user->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7,
            'status' => TENANT_STATUS_DRAFT, 'general_rent' => 30000, 'lease_start_date' => $leaseStart,
            'security_deposit' => $deposit, 'security_deposit_type' => TYPE_PERCENTAGE, // 100% = one month's rent
        ]);

        return HouseHuntApplication::create([
            'property_unit_id' => 7, 'user_id' => $user->id, 'first_name' => 'Amina', 'last_name' => 'K',
            'email' => 'amina@example.test', 'contact_number' => '254700000111',
            'status' => HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, 'tenant_id' => $tenant->id,
            'approved_at' => now(), 'hold_expires_at' => now()->addDays(7),
            'require_payment' => $requirePayment, 'first_month_mode' => $firstMonth,
        ]);
    }

    private function svc(): TenantApplicationService
    {
        return app(TenantApplicationService::class);
    }

    public function test_signing_raises_one_move_in_invoice_and_does_not_activate(): void
    {
        $app = $this->awaitingSignature();

        $r = $this->svc()->afterSignature($app->id, 'signed');
        $this->assertSame('payment', $r['stage']);

        $app->refresh();
        $this->assertTrue($app->isAwaitingPayment());
        $this->assertSame(TENANT_STATUS_DRAFT, (int) Tenant::find($app->tenant_id)->status); // signature alone ≠ moved in
        $this->assertTrue($app->holdIsLive());
        $this->assertSame('2026-12-05', $app->hold_expires_at->toDateString()); // payment window = 3 days

        $inv = Invoice::find($app->move_in_invoice_id);
        // Lease 16 Dec, 31-day month → 16 days pro-rated: 30000/31*16 = 15483.87; + one month's deposit.
        $this->assertSame(15483.87 + 30000.0, round((float) $inv->amount, 2));
        $this->assertSame(2, DB::table('invoice_items')->where('invoice_id', $inv->id)->count());
        $this->assertSame('2026-12-01', substr((string) DB::table('invoices')->where('id', $inv->id)->value('billing_period'), 0, 10));

        // Idempotent — a re-fired sign hook never raises a second invoice.
        $this->svc()->afterSignature($app->id, 'signed');
        $this->assertSame(1, Invoice::where('tenant_id', $app->tenant_id)->count());
    }

    public function test_full_first_month_option_charges_the_whole_month(): void
    {
        $app = $this->awaitingSignature(true, 'full');
        $this->svc()->afterSignature($app->id, 'signed');

        $this->assertSame(60000.0, round((float) Invoice::find($app->fresh()->move_in_invoice_id)->amount, 2));
    }

    public function test_paying_the_move_in_invoice_activates_holds_the_deposit_and_is_never_rebilled(): void
    {
        $app = $this->awaitingSignature(true, 'full', '2027-01-01');
        $this->svc()->afterSignature($app->id, 'signed');
        $app->refresh();

        $inv = Invoice::find($app->move_in_invoice_id);
        $this->assertSame('2027-01-01', substr((string) DB::table('invoices')->where('id', $inv->id)->value('billing_period'), 0, 10));

        // ANY route that marks it paid (here: a plain status update, like the owner's mark-paid).
        $inv->status = INVOICE_STATUS_PAID;
        $inv->save();

        $app->refresh();
        $this->assertSame(HOUSE_HUNT_APPLICATION_ACCEPTED, (int) $app->status);
        $this->assertNotNull($app->paid_at);
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::find($app->tenant_id)->status);
        $this->assertSame(30000.0, (float) TenantDeposit::where('tenant_id', $app->tenant_id)->sum('amount'));

        // December run: lease starts in January → nothing. January run: the move-in invoice holds
        // January's slot → still exactly one invoice.
        Artisan::call('generate:invoice');
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00'));
        Artisan::call('generate:invoice');
        $this->assertSame(1, Invoice::where('tenant_id', $app->tenant_id)->count());
    }

    public function test_without_required_payment_signing_activates_as_before(): void
    {
        $app = $this->awaitingSignature(false);
        $r = $this->svc()->afterSignature($app->id, 'signed');

        $this->assertSame('active', $r['stage']);
        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::find($app->tenant_id)->status);
        $this->assertNull($app->fresh()->move_in_invoice_id);
    }

    public function test_a_unit_taken_after_the_hold_lapsed_cannot_be_paid_for_or_handed_over(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        $app->refresh();
        $inv = Invoice::find($app->move_in_invoice_id);

        $this->assertNull($this->svc()->moveInPaymentBlocker($inv)); // live booking → payable

        // Hold lapses; another tenant moves in.
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00'));
        $other = User::create(['first_name' => 'Other', 'role' => USER_ROLE_TENANT, 'owner_user_id' => $this->owner->id]);
        Tenant::create(['user_id' => $other->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7, 'status' => TENANT_STATUS_ACTIVE]);

        $this->assertNotNull($this->svc()->moveInPaymentBlocker($inv)); // refused before any STK

        // A payment that lands anyway (race) is recorded but never activates a taken unit.
        $inv->status = INVOICE_STATUS_PAID;
        $inv->save();
        $app->refresh();
        $this->assertTrue($app->isAwaitingPayment());
        $this->assertNotNull($app->paid_at);
        $this->assertSame(TENANT_STATUS_DRAFT, (int) Tenant::find($app->tenant_id)->status);
        $this->assertTrue(DB::table('notifications')->where('title', 'Move-in payment received — action needed')->exists());

        // …and that paid booking can't be dropped (it's the tenant's money).
        $this->expectExceptionMessage('already paid the move-in invoice');
        $this->svc()->drop($this->owner->id, $app->id);
    }

    public function test_an_unpaid_booking_drops_cleanly_with_its_invoice(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        $invId = $app->fresh()->move_in_invoice_id;

        $this->svc()->drop($this->owner->id, $app->id);

        $this->assertNull(Invoice::withTrashed()->find($invId));
        $this->assertSame(0, DB::table('invoice_items')->where('invoice_id', $invId)->count());
        $this->assertSame(0, Tenant::withTrashed()->count());
        $this->assertNull(HouseHuntApplication::withTrashed()->find($app->id));
    }

    public function test_drop_waits_out_a_payment_in_progress(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        DB::table('orders')->insert(['invoice_id' => $app->fresh()->move_in_invoice_id, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'created_at' => now(), 'updated_at' => now()]);

        // Assert the GUARD's message — a QueryException is also a RuntimeException, so type alone isn't enough.
        $this->expectExceptionMessage('payment in progress');
        $this->svc()->drop($this->owner->id, $app->id);
    }

    public function test_owner_can_move_them_in_before_payment_and_the_invoice_stays_open(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        $invId = $app->fresh()->move_in_invoice_id;

        $this->svc()->activate($app->id, 'owner');

        $this->assertSame(TENANT_STATUS_ACTIVE, (int) Tenant::find($app->tenant_id)->status);
        $this->assertSame(INVOICE_STATUS_PENDING, (int) Invoice::find($invId)->status);
        // Now an ordinary invoice — paying it is no longer blocked.
        $this->assertNull($this->svc()->moveInPaymentBlocker(Invoice::find($invId)));
    }
}
