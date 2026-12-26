<?php

namespace Tests\Feature\Tenant;

use App\Http\Controllers\Tenant\InvoiceController as TenantInvoiceController;
use App\Models\User;
use App\Services\MaintenanceRequestService;
use App\Services\TicketService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Access sweep, tenant + maintainer side (2026-12-06). Under ONE landlord (owner 10):
 * tenant Tia (user 31) rents unit 1 in property 1, tenant Tom (user 32) rents unit 2 in property 2;
 * maintainer Mo (user 41) is assigned property 1 only. Each must stay inside their own slice —
 * the landlord scope alone used to let them read/act on each other's records.
 */
class TenantMaintainerAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tm_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'tm_sqlite']);
        DB::purge('tm_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        $mk = function (string $table, array $cols) {
            Schema::create($table, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    $t->string($c)->nullable();
                }
                $t->softDeletes();
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'last_name', 'email', 'role', 'owner_user_id', 'status']);
        $mk('properties', ['owner_user_id', 'name', 'maintainer_id']);
        $mk('property_units', ['property_id', 'unit_name']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status']);
        $mk('maintainers', ['owner_user_id', 'user_id']);
        $mk('tickets', ['owner_user_id', 'user_id', 'property_id', 'unit_id', 'topic_id', 'title', 'details', 'status']);
        $mk('maintenance_requests', ['owner_user_id', 'property_id', 'unit_id', 'issue_id', 'details', 'status', 'amount', 'attach_id', 'invoice_id']);
        $mk('invoices', ['owner_user_id', 'tenant_id', 'property_id', 'property_unit_id', 'status', 'amount', 'order_id', 'name', 'invoice_no']);

        DB::table('users')->insert([
            ['id' => 10, 'first_name' => 'Lan', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null],
            ['id' => 31, 'first_name' => 'Tia', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10],
            ['id' => 32, 'first_name' => 'Tom', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10],
            ['id' => 41, 'first_name' => 'Mo', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10],
        ]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'name' => 'P1', 'maintainer_id' => 41],
            ['id' => 2, 'owner_user_id' => 10, 'name' => 'P2', 'maintainer_id' => null],
        ]);
        DB::table('property_units')->insert([['id' => 1, 'property_id' => 1, 'unit_name' => 'U1'], ['id' => 2, 'property_id' => 2, 'unit_name' => 'U2']]);
        DB::table('tenants')->insert([
            ['id' => 1, 'user_id' => 31, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => TENANT_STATUS_ACTIVE],
            ['id' => 2, 'user_id' => 32, 'owner_user_id' => 10, 'property_id' => 2, 'unit_id' => 2, 'status' => TENANT_STATUS_ACTIVE],
        ]);
        DB::table('maintainers')->insert(['id' => 1, 'owner_user_id' => 10, 'user_id' => 41]);
        DB::table('tickets')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'user_id' => 31, 'property_id' => 1, 'unit_id' => 1, 'title' => 'Tia leak', 'status' => 1],
            ['id' => 2, 'owner_user_id' => 10, 'user_id' => 32, 'property_id' => 2, 'unit_id' => 2, 'title' => 'Tom leak', 'status' => 1],
        ]);
        DB::table('maintenance_requests')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => MAINTENANCE_REQUEST_STATUS_PENDING],
            ['id' => 2, 'owner_user_id' => 10, 'property_id' => 2, 'unit_id' => 2, 'status' => MAINTENANCE_REQUEST_STATUS_PENDING],
        ]);
        DB::table('invoices')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'tenant_id' => 1, 'property_id' => 1, 'property_unit_id' => 1, 'status' => INVOICE_STATUS_PENDING, 'amount' => 100],
            ['id' => 2, 'owner_user_id' => 10, 'tenant_id' => 2, 'property_id' => 2, 'property_unit_id' => 2, 'status' => INVOICE_STATUS_PENDING, 'amount' => 200],
        ]);
    }

    private function as(int $userId): void
    {
        $this->actingAs(User::find($userId));
    }

    private function failed($response): bool
    {
        return ! ($response->getData(true)['status'] ?? false);
    }

    /** Runs the tenant invoice print page; reports whether it got past the invoice lookup. */
    private function invoiceLookupPassed(int $invoiceId): bool
    {
        try {
            app(TenantInvoiceController::class)->details($invoiceId);
        } catch (ModelNotFoundException $e) {
            if ($e->getModel() === \App\Models\Invoice::class) {
                return false;
            }
        } catch (\Throwable $e) {
            // Later steps (owner/tenant detail joins, view) aren't under test here.
        }

        return true;
    }

    public function test_tenant_cannot_print_another_tenants_invoice_but_can_print_their_own(): void
    {
        $this->as(31);
        $this->assertFalse($this->invoiceLookupPassed(2), "Tom's invoice opened for Tia");
        $this->assertTrue($this->invoiceLookupPassed(1));
    }

    public function test_tenant_cannot_close_or_delete_another_tenants_ticket(): void
    {
        $this->as(31);
        $tickets = app(TicketService::class);

        $this->assertTrue($this->failed($tickets->statusChange(new Request(['id' => 2, 'status' => 2]))));
        $tickets->delete(2);
        $this->assertSame('1', DB::table('tickets')->where('id', 2)->value('status'));
        $this->assertNull(DB::table('tickets')->where('id', 2)->value('deleted_at'));

        // Positive control: their own ticket.
        $this->assertFalse($this->failed($tickets->statusChange(new Request(['id' => 1, 'status' => 2]))));
        $this->assertSame('2', DB::table('tickets')->where('id', 1)->value('status'));
    }

    public function test_maintainer_only_acts_on_tickets_of_assigned_properties(): void
    {
        $this->as(41);
        $tickets = app(TicketService::class);

        $this->assertTrue($this->failed($tickets->statusChange(new Request(['id' => 2, 'status' => 2]))));
        $this->assertSame('1', DB::table('tickets')->where('id', 2)->value('status'));
        $this->assertFalse($this->failed($tickets->statusChange(new Request(['id' => 1, 'status' => 2]))));
    }

    public function test_maintenance_requests_stay_inside_the_tenant_and_maintainer_slice(): void
    {
        $svc = app(MaintenanceRequestService::class);

        $this->as(31);
        $this->assertSame(1, (int) $svc->getById(1)->id);
        try {
            $svc->getById(2);
            $this->fail("Tom's maintenance request opened for Tia");
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->as(41);
        $this->assertTrue($this->failed($svc->statusChange(new Request(['id' => 2, 'status' => MAINTENANCE_REQUEST_STATUS_COMPLETE]))));
        $this->assertSame((string) MAINTENANCE_REQUEST_STATUS_PENDING, DB::table('maintenance_requests')->where('id', 2)->value('status'));
        $this->assertFalse($this->failed($svc->statusChange(new Request(['id' => 1, 'status' => MAINTENANCE_REQUEST_STATUS_COMPLETE]))));
        $this->assertSame((string) MAINTENANCE_REQUEST_STATUS_COMPLETE, DB::table('maintenance_requests')->where('id', 1)->value('status'));
    }

    /**
     * Tickets are the TENANT's own, not the unit's (user decision 2026-12-27). Pam (user 33) rented
     * unit 1 before Tia and left ticket 3 there. Tia must not see, search, open, reply to, re-status or
     * delete it; the landlord and the caretaker still reach it. Maintenance requests stay unit history.
     */
    private function previousTenantLeftATicket(): void
    {
        Schema::create('ticket_topics', function ($t) { $t->id(); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('ticket_replies', function ($t) { $t->id(); $t->string('ticket_id')->nullable(); $t->string('user_id')->nullable(); $t->text('reply')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('origin_id')->nullable(); $t->string('origin_type')->nullable(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('ticket_topics')->insert(['id' => 1, 'name' => 'Plumbing']);
        DB::table('tickets')->update(['topic_id' => 1]);
        DB::table('users')->insert(['id' => 33, 'first_name' => 'Pam', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10]);
        DB::table('tenants')->insert(['id' => 3, 'user_id' => 33, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => TENANT_STATUS_CLOSE]);
        DB::table('tickets')->insert(['id' => 3, 'owner_user_id' => 10, 'user_id' => 33, 'property_id' => 1, 'unit_id' => 1, 'topic_id' => 1, 'title' => 'Pam private', 'status' => 1]);
        // A maintenance request from Pam's time — unit history, stays visible to whoever lives there now.
        DB::table('maintenance_requests')->insert(['id' => 3, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => MAINTENANCE_REQUEST_STATUS_COMPLETE]);
    }

    public function test_a_new_tenant_does_not_get_the_previous_tenants_tickets_on_the_same_unit(): void
    {
        $this->previousTenantLeftATicket();
        $this->as(31);
        $svc = app(TicketService::class);

        $this->assertSame([1], $svc->getAllByUnitId(1)->pluck('id')->map(fn ($i) => (int) $i)->all(), 'list');
        $this->assertSame([1], $svc->searchByUnitId(new Request(['search' => '']), 1)->pluck('id')->map(fn ($i) => (int) $i)->all(), 'search');

        try {
            $svc->getById(3);
            $this->fail("Pam's ticket opened for Tia");
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, (int) $svc->getById(1)->id); // positive control: her own opens

        $this->assertTrue($this->failed($svc->reply(new Request(['ticket_id' => 3, 'reply' => 'hi']))), 'reply');
        $this->assertSame(0, DB::table('ticket_replies')->count());
        $this->assertTrue($this->failed($svc->statusChange(new Request(['id' => 3, 'status' => 2]))), 'status');
        $svc->delete(3);
        $this->assertSame('1', DB::table('tickets')->where('id', 3)->value('status'));
        $this->assertNull(DB::table('tickets')->where('id', 3)->value('deleted_at'));
        $this->assertFalse($this->failed($svc->statusChange(new Request(['id' => 1, 'status' => 2])))); // own: still works

        // Maintenance requests stay unit history — Pam's old request still opens for Tia.
        $this->assertSame(3, (int) app(MaintenanceRequestService::class)->getById(3)->id);
    }

    public function test_the_landlord_and_caretaker_still_reach_a_previous_tenants_ticket(): void
    {
        $this->previousTenantLeftATicket();
        $svc = app(TicketService::class);

        $this->as(10);
        $this->assertSame(3, (int) $svc->getById(3)->id);
        $this->as(41);
        $this->assertSame(3, (int) $svc->getById(3)->id);
        $this->assertFalse($this->failed($svc->statusChange(new Request(['id' => 3, 'status' => 2]))));
        $this->assertSame('2', DB::table('tickets')->where('id', 3)->value('status'));
    }

    public function test_the_landlord_still_reaches_every_ticket_and_request(): void
    {
        $this->as(10);
        $this->assertFalse($this->failed(app(TicketService::class)->statusChange(new Request(['id' => 2, 'status' => 2]))));
        $this->assertFalse($this->failed(app(MaintenanceRequestService::class)->statusChange(new Request(['id' => 2, 'status' => MAINTENANCE_REQUEST_STATUS_COMPLETE]))));
    }
}
