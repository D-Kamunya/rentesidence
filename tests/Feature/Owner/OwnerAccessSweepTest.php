<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\ExpenseService;
use App\Services\GatewayService;
use App\Services\InformationService;
use App\Services\InvoiceService;
use App\Services\InvoiceTypeService;
use App\Services\KycVerificationService;
use App\Services\Listing\ListingService;
use App\Services\MaintainerService;
use App\Services\MaintenanceIssueService;
use App\Services\MaintenanceRequestService;
use App\Services\NoticeBoardService;
use App\Services\PropertyService;
use App\Services\TenantService;
use App\Services\TicketTopicService;
use App\Support\OwnerScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Owner access-leak sweep (2026-12-06): every owner action that takes an id must refuse a SECOND
 * owner's record. Owner A = user 10 (property 1, unit 1); owner B = user 20 (property 2, unit 2).
 * Each test acts as A and aims at B's record; B's data must be untouched / unreadable.
 */
class OwnerAccessSweepTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.sweep_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'sweep_sqlite']);
        DB::purge('sweep_sqlite');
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
        $mk('users', ['first_name', 'last_name', 'email', 'contact_number', 'password', 'role', 'owner_user_id', 'status']);
        $mk('properties', ['owner_user_id', 'name', 'maintainer_id', 'number_of_unit', 'unit_type', 'thumbnail_image_id', 'usage', 'status']);
        $mk('property_details', ['property_id', 'lease_amount', 'lease_start_date', 'lease_end_date', 'country_id', 'state_id', 'city_id', 'zip_code', 'address', 'map_link']);
        $mk('property_units', ['property_id', 'unit_name', 'general_rent', 'security_deposit', 'rent_type', 'bedroom', 'bath', 'kitchen',
            'square_feet', 'amenities', 'condition', 'parking', 'description', 'security_deposit_type', 'late_fee_type', 'late_fee', 'incident_receipt',
            'monthly_due_day', 'yearly_due_day', 'lease_start_date', 'lease_end_date', 'lease_payment_due_date', 'usage']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status', 'general_rent', 'security_deposit', 'late_fee',
            'lease_start_date', 'lease_end_date', 'security_deposit_type', 'late_fee_type', 'incident_receipt', 'due_date', 'rent_type']);
        $mk('file_managers', ['origin_type', 'origin_id', 'folder_name', 'file_name']);
        $mk('invoices', ['owner_user_id', 'tenant_id', 'property_id', 'property_unit_id', 'status', 'month', 'due_date', 'amount', 'name',
            'payment_token', 'payment_token_expires_at', 'tax_amount', 'order_id', 'invoice_no']);
        $mk('invoice_types', ['owner_user_id', 'name', 'tax', 'status']);
        $mk('orders', ['invoice_id', 'gateway_id', 'payment_status', 'payment_id']);   // edit/delete look for a payment in flight
        $mk('invoice_items', ['invoice_id', 'invoice_type_id', 'amount', 'tax_amount', 'description']);
        $mk('gateways', ['owner_user_id', 'title', 'slug', 'key', 'secret', 'status', 'mode', 'url', 'image']);
        $mk('maintainers', ['owner_user_id', 'user_id']);
        $mk('notice_boards', ['owner_user_id', 'title', 'details', 'property_id', 'unit_id', 'start_date', 'end_date', 'property_all', 'unit_all']);
        $mk('information', ['owner_user_id', 'property_id', 'name', 'distance', 'contact_number', 'additional_information']);
        $mk('maintenance_issues', ['owner_user_id', 'name', 'status']);
        $mk('maintenance_requests', ['owner_user_id', 'property_id', 'unit_id', 'issue_id', 'details', 'status', 'amount', 'attach_id', 'invoice_id']);
        $mk('listings', ['owner_user_id', 'name']);
        $mk('listing_contacts', ['owner_user_id', 'listing_id', 'name', 'email', 'phone', 'details', 'status']);
        $mk('kyc_configs', ['owner_user_id', 'name', 'is_both', 'status']);
        $mk('kyc_verifications', ['owner_user_id', 'tenant_id', 'kyc_config_id', 'status', 'front_id', 'back_id']);
        $mk('expense_types', ['owner_user_id', 'name', 'status']);
        $mk('expenses', ['owner_user_id', 'property_id', 'property_unit_id', 'expense_type_id', 'name', 'total_amount', 'description', 'responsibilities']);
        $mk('property_unit_images', ['unit_id', 'folder_name', 'file_name']);
        $mk('tax_settings', ['owner_user_id', 'type', 'status']);
        $mk('notice_user', ['notice_id', 'user_id']);
        $mk('notifications', ['title', 'body', 'url', 'image', 'user_id', 'sender_id', 'view_status']);
        $mk('invoice_recurring_settings', ['owner_user_id', 'property_unit_id', 'amount']);
        $mk('invoice_recurring_setting_items', ['invoice_recurring_setting_id', 'invoice_type_id', 'amount']);
        $mk('ticket_topics', ['owner_user_id', 'name', 'status']);

        DB::table('users')->insert([
            ['id' => 10, 'first_name' => 'Ann', 'email' => 'a@x.test', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null],
            ['id' => 20, 'first_name' => 'Ben', 'email' => 'b@x.test', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null],
            ['id' => 21, 'first_name' => 'Bea', 'email' => 'bt@x.test', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 20],
            ['id' => 11, 'first_name' => 'Mo', 'email' => 'm@x.test', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10],
            ['id' => 12, 'first_name' => 'Tia', 'email' => 't@x.test', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10],
        ]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'name' => 'Ann Court', 'number_of_unit' => 1],
            ['id' => 2, 'owner_user_id' => 20, 'name' => 'Ben Towers', 'number_of_unit' => 1],
        ]);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A1', 'general_rent' => 10000],
            ['id' => 2, 'property_id' => 2, 'unit_name' => 'B1', 'general_rent' => 20000],
        ]);
        DB::table('tenants')->insert([
            ['id' => 1, 'user_id' => 21, 'owner_user_id' => 20, 'property_id' => 2, 'unit_id' => 2, 'status' => TENANT_STATUS_ACTIVE],
            ['id' => 2, 'user_id' => 12, 'owner_user_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'status' => TENANT_STATUS_DRAFT],
        ]);
        DB::table('maintainers')->insert(['id' => 1, 'owner_user_id' => 10, 'user_id' => 11]);

        $this->actingAs(User::find(10));
    }

    private function failed($response): bool
    {
        return ! ($response->getData(true)['status'] ?? false);
    }

    // ── Units / rent / property pages ───────────────────────────────────

    public function test_unit_edit_cannot_pull_another_owners_unit_into_my_property(): void
    {
        $res = app(PropertyService::class)->unitEdit(new Request(['property_id' => 1, 'unit_id' => 2, 'unit_name' => 'Stolen', 'general_rent' => 1,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 1]));

        $this->assertTrue($this->failed($res));
        $this->assertSame(['property_id' => '2', 'unit_name' => 'B1', 'general_rent' => '20000'],
            (array) DB::table('property_units')->where('id', 2)->first(['property_id', 'unit_name', 'general_rent']));
    }

    public function test_unit_store_cannot_rewrite_another_owners_unit(): void
    {
        $res = app(PropertyService::class)->unitStore(new Request(['property_id' => 1, 'unit_type' => PROPERTY_UNIT_TYPE_MULTIPLE,
            'multiple' => ['id' => [2], 'unit_name' => ['Stolen']]]));

        $this->assertTrue($this->failed($res));
        $this->assertSame('2', DB::table('property_units')->where('id', 2)->value('property_id'));
        $this->assertSame('B1', DB::table('property_units')->where('id', 2)->value('unit_name'));
    }

    public function test_rent_charges_cannot_touch_another_owners_unit(): void
    {
        $res = app(PropertyService::class)->rentChargeStore(new Request(['property_id' => 1,
            'propertyUnit' => ['id' => [2], 'general_rent' => [1], 'rent_type' => [PROPERTY_UNIT_RENT_TYPE_MONTHLY], 'monthly_due_day' => [1]]]));

        $this->assertTrue($this->failed($res));
        $this->assertSame('20000', DB::table('property_units')->where('id', 2)->value('general_rent'));
    }

    public function test_unit_list_never_returns_another_owners_tenants(): void
    {
        $this->assertCount(0, app(PropertyService::class)->getUnitsByPropertyId(2)->getData(true)['data']);
        $this->assertCount(1, app(PropertyService::class)->getUnitsByPropertyId(1)->getData(true)['data']);
    }

    public function test_property_details_page_is_owner_only_but_public_variant_still_works(): void
    {
        $this->assertSame('Ann Court', app(PropertyService::class)->getDetailsById(1)->name);
        $this->assertSame('Ben Towers', app(PropertyService::class)->getPublicDetailsById(2)->name);

        $this->expectException(ModelNotFoundException::class);
        app(PropertyService::class)->getDetailsById(2);
    }

    public function test_tenant_cannot_be_seated_in_another_owners_unit(): void
    {
        $res = app(TenantService::class)->step2(new Request(['id' => 2, 'property_id' => 2, 'unit_id' => 2, 'general_rent' => 5]));

        $this->assertTrue($this->failed($res));
        $this->assertSame(['property_id' => '1', 'unit_id' => '1'], (array) DB::table('tenants')->where('id', 2)->first(['property_id', 'unit_id']));
    }

    // ── Money: invoices, invoice types ──────────────────────────────────

    public function test_invoice_edit_cannot_hijack_another_owners_invoice(): void
    {
        DB::table('tenants')->where('id', 2)->update(['status' => TENANT_STATUS_ACTIVE]);
        DB::table('invoice_types')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Water', 'tax' => 0]);
        DB::table('invoices')->insert(['id' => 50, 'owner_user_id' => 20, 'tenant_id' => 1, 'property_id' => 2, 'property_unit_id' => 2,
            'status' => INVOICE_STATUS_PENDING, 'amount' => 20000, 'month' => 'December']);

        $res = app(InvoiceService::class)->store(new Request(['id' => 50, 'property_id' => 1, 'property_unit_id' => 1, 'month' => 'December',
            'due_date' => '2026-12-31', 'invoiceItem' => ['id' => [null], 'invoice_type_id' => [1], 'amount' => [1]]]));

        $this->assertTrue($this->failed($res));
        $this->assertSame(['owner_user_id' => '20', 'tenant_id' => '1', 'amount' => '20000'],
            (array) DB::table('invoices')->where('id', 50)->first(['owner_user_id', 'tenant_id', 'amount']));
    }

    public function test_invoice_type_edit_cannot_take_over_another_owners_type(): void
    {
        DB::table('invoice_types')->insert(['id' => 9, 'owner_user_id' => 20, 'name' => 'Service', 'tax' => 0]);

        $res = app(InvoiceTypeService::class)->store(new Request(['id' => 9, 'name' => 'Mine now', 'tax' => 50]));

        $this->assertTrue($this->failed($res));
        $this->assertSame(['owner_user_id' => '20', 'tax' => '0'], (array) DB::table('invoice_types')->where('id', 9)->first(['owner_user_id', 'tax']));
    }

    public function test_ticket_topic_edit_cannot_take_over_another_owners_topic(): void
    {
        DB::table('ticket_topics')->insert(['id' => 9, 'owner_user_id' => 20, 'name' => 'Plumbing']);

        app(TicketTopicService::class)->store(new Request(['id' => 9, 'name' => 'Mine now']));

        $this->assertSame('20', DB::table('ticket_topics')->where('id', 9)->value('owner_user_id'));
    }

    // ── Credentials / staff access ──────────────────────────────────────

    public function test_gateway_info_never_returns_another_owners_credentials(): void
    {
        DB::table('gateways')->insert(['id' => 7, 'owner_user_id' => 20, 'slug' => 'cash', 'key' => 'B-KEY', 'secret' => 'B-SECRET']);

        $this->expectException(ModelNotFoundException::class);
        app(GatewayService::class)->getCurrenciesByGatewayId(7);
    }

    public function test_maintainer_cannot_be_given_another_owners_property(): void
    {
        $res = app(MaintainerService::class)->store(new Request(['id' => 1, 'first_name' => 'Mo', 'email' => 'm@x.test', 'property_id' => [1, 2]]));

        $this->assertFalse($this->failed($res));
        $this->assertSame('11', DB::table('properties')->where('id', 1)->value('maintainer_id'));
        $this->assertNull(DB::table('properties')->where('id', 2)->value('maintainer_id'));
    }

    public function test_owner_currency_routes_are_gone(): void
    {
        foreach (['index', 'store', 'update', 'destroy'] as $r) {
            $this->assertFalse(Route::has("owner.setting.currency.$r"));
        }
    }

    // ── Reads of another owner's records (PII / documents) ──────────────

    public function test_detail_lookups_refuse_another_owners_records(): void
    {
        DB::table('information')->insert(['id' => 5, 'owner_user_id' => 20, 'property_id' => 2, 'name' => 'B place']);
        DB::table('maintenance_issues')->insert(['id' => 5, 'owner_user_id' => 20, 'name' => 'Leak']);
        DB::table('maintenance_requests')->insert(['id' => 5, 'owner_user_id' => 20, 'property_id' => 2, 'unit_id' => 2, 'issue_id' => 5]);
        DB::table('notice_boards')->insert(['id' => 5, 'owner_user_id' => 20, 'title' => 'B notice']);
        DB::table('listings')->insert(['id' => 5, 'owner_user_id' => 20, 'name' => 'B listing']);
        DB::table('listing_contacts')->insert(['id' => 5, 'owner_user_id' => 20, 'listing_id' => 5, 'name' => 'Enquirer', 'phone' => '0700']);
        DB::table('kyc_configs')->insert(['id' => 5, 'owner_user_id' => 20, 'name' => 'ID']);
        DB::table('kyc_verifications')->insert(['id' => 5, 'owner_user_id' => 20, 'tenant_id' => 1, 'kyc_config_id' => 5]);

        $lookups = [
            'information' => fn () => app(InformationService::class)->getInfo(5),
            'maintenance issue' => fn () => app(MaintenanceIssueService::class)->getInfo(5),
            'maintenance request' => fn () => app(MaintenanceRequestService::class)->getInfo(5),
            'notice' => fn () => app(NoticeBoardService::class)->getInfo(5),
            'listing contact' => fn () => app(ListingService::class)->getContactInfo(5),
            'kyc document' => fn () => app(KycVerificationService::class)->getInfo(5),
            'kyc config' => fn () => app(KycVerificationService::class)->getConfigInfo(5),
        ];
        foreach ($lookups as $what => $call) {
            try {
                $call();
                $this->fail("$what of another owner was readable");
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── Writes that pointed at another owner's property ─────────────────

    public function test_notice_maintenance_and_expense_cannot_target_another_owners_property(): void
    {
        DB::table('maintenance_issues')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Leak']);
        DB::table('expense_types')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Repairs']);

        $this->assertTrue($this->failed(app(NoticeBoardService::class)->store(new Request(['title' => 'x', 'details' => 'x', 'property_id' => 2]))));
        $this->assertTrue($this->failed(app(MaintenanceRequestService::class)->store(new Request(['property_id' => 2, 'unit_id' => 2, 'issue_id' => 1, 'details' => 'x']))));
        $this->assertTrue($this->failed(app(ExpenseService::class)->store(new Request(['name' => 'x', 'property_id' => 2, 'expense_type_id' => 1, 'total_amount' => 1]))));
        // A unit of mine under the wrong (foreign) property is refused too.
        $this->assertTrue($this->failed(app(ExpenseService::class)->store(new Request(['name' => 'x', 'property_id' => 1, 'property_unit_id' => 2, 'expense_type_id' => 1, 'total_amount' => 1]))));

        $this->assertSame(0, DB::table('notice_boards')->count());
        $this->assertSame(0, DB::table('maintenance_requests')->count());
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_owner_scope_helper(): void
    {
        $this->assertSame(10, OwnerScope::ownerId());
        $this->assertTrue(OwnerScope::ownsProperty(1));
        $this->assertFalse(OwnerScope::ownsProperty(2));
        $this->assertFalse(OwnerScope::ownsProperty('1 OR 1=1'));
        OwnerScope::assertPlacement(1, 1);
        OwnerScope::assertPlacement('All', 'All');
        OwnerScope::assertPlacement(null, null);

        $this->expectException(ModelNotFoundException::class);
        OwnerScope::assertPlacement(1, 2);
    }


    /**
     * Positive control: the SAME calls on owner A's own records do write — so the refusals above
     * are the ownership guard at work, not the call failing for some other reason.
     */
    public function test_the_same_writes_on_my_own_records_go_through(): void
    {
        DB::table('tenants')->where('id', 2)->update(['status' => TENANT_STATUS_ACTIVE]);
        DB::table('invoice_types')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Water', 'tax' => 0]);
        DB::table('maintenance_issues')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Leak']);
        DB::table('expense_types')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Repairs']);
        DB::table('invoices')->insert(['id' => 60, 'owner_user_id' => 10, 'tenant_id' => 2, 'property_id' => 1, 'property_unit_id' => 1,
            'status' => INVOICE_STATUS_PENDING, 'amount' => 1, 'month' => 'December']);
        \Illuminate\Support\Facades\Queue::fake(); // invoice notifications/SMS are queued, never sent
        $svc = app(PropertyService::class);

        $svc->unitEdit(new Request(['property_id' => 1, 'unit_id' => 1, 'unit_name' => 'A1-edit', 'general_rent' => 11000, 'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 1]));
        $this->assertSame('A1-edit', DB::table('property_units')->where('id', 1)->value('unit_name'));

        $svc->rentChargeStore(new Request(['property_id' => 1, 'propertyUnit' => ['id' => [1], 'general_rent' => [12000], 'rent_type' => [PROPERTY_UNIT_RENT_TYPE_MONTHLY], 'monthly_due_day' => [1]]]));
        $this->assertSame('12000', DB::table('property_units')->where('id', 1)->value('general_rent'));

        $svc->unitStore(new Request(['property_id' => 1, 'unit_type' => PROPERTY_UNIT_TYPE_MULTIPLE, 'multiple' => ['id' => [1], 'unit_name' => ['A1-store']]]));
        $this->assertSame('A1-store', DB::table('property_units')->where('id', 1)->value('unit_name'));

        $this->assertFalse($this->failed(app(TenantService::class)->step2(new Request(['id' => 2, 'property_id' => 1, 'unit_id' => 1, 'general_rent' => 12000]))));

        $res = app(InvoiceService::class)->store(new Request(['id' => 60, 'property_id' => 1, 'property_unit_id' => 1, 'month' => 'December',
            'due_date' => '2026-12-31', 'invoiceItem' => ['id' => [null], 'invoice_type_id' => [1], 'amount' => [700]]]));
        $this->assertFalse($this->failed($res), json_encode($res->getData(true)));
        $this->assertSame('700', (string) (int) DB::table('invoices')->where('id', 60)->value('amount'));

        $this->assertFalse($this->failed(app(NoticeBoardService::class)->store(new Request(['title' => 'x', 'details' => 'x', 'property_id' => 1]))));
        $this->assertFalse($this->failed(app(MaintenanceRequestService::class)->store(new Request(['property_id' => 1, 'unit_id' => 1, 'issue_id' => 1, 'details' => 'x']))));
        $this->assertFalse($this->failed(app(ExpenseService::class)->store(new Request(['name' => 'x', 'property_id' => 1, 'property_unit_id' => 1, 'expense_type_id' => 1, 'total_amount' => 1]))));
    }
}
