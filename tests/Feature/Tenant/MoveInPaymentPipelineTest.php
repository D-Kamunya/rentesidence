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
    use Concerns\MoveInHarness;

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

    /** The account is the person's (2026-12-28): dropping the application removes the tenancy, never the account made at approval. */
    public function test_dropping_an_approval_keeps_the_applicants_account(): void
    {
        $app = $this->awaitingSignature();
        $userId = (int) Tenant::find($app->fresh()->tenant_id)->user_id;
        $app->forceFill(['created_user_id' => $userId])->save(); // the account the approval made: before, it went with the drop

        $this->svc()->drop($this->owner->id, $app->id);

        $u = \App\Models\User::withTrashed()->find($userId);
        $this->assertNotNull($u);
        $this->assertFalse($u->trashed());
        $this->assertSame(0, Tenant::withTrashed()->count());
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

    /**
     * Pass 2 (2026-12-26): the drop only waited 10 minutes, but a prompt whose callback was lost is still
     * confirmed for up to a day (payments:reconcile); dropping meanwhile hard-deleted the invoice the money
     * was for. The drop now follows the same rule as cash, edit and delete (InvoicePaymentGuard).
     */
    public function test_drop_waits_for_a_prompt_still_being_confirmed_hours_later(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        $invId = $app->fresh()->move_in_invoice_id;
        DB::table('orders')->insert(['invoice_id' => $invId, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => 'ws_CO_LATE',
            'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)]);

        try {
            $this->svc()->drop($this->owner->id, $app->id);
            $this->fail('The drop went ahead while the tenant\'s payment was still being confirmed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('still being confirmed', $e->getMessage());
        }
        $this->assertNotNull(Invoice::withTrashed()->find($invId));
    }

    public function test_drop_goes_ahead_once_the_prompt_is_past_the_confirmation_window(): void
    {
        $app = $this->awaitingSignature();
        $this->svc()->afterSignature($app->id, 'signed');
        $invId = $app->fresh()->move_in_invoice_id;
        $old = now()->subHours((int) config('payments.reconcile.give_up_hours', 24) + 2);
        DB::table('orders')->insert(['invoice_id' => $invId, 'payment_status' => ORDER_PAYMENT_STATUS_PENDING, 'payment_id' => 'ws_CO_OLD',
            'created_at' => $old, 'updated_at' => $old]);

        $this->svc()->drop($this->owner->id, $app->id);

        $this->assertNull(Invoice::withTrashed()->find($invId));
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
