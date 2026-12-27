<?php

namespace Tests\Feature\Import;

use App\Jobs\ProcessTenantImport;
use App\Models\TenantImport;
use App\Services\Import\TenantImportService;
use App\Services\InvoiceRecurringService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The bulk import's WRITE path (queue 2026-12-09 #3: re-verified after the unit-terms fix and the
 * owner access-leak sweep). The job runs on a queue worker with NO logged-in user, so nothing on
 * this path may lean on auth(); every write must land on the importing owner's own records.
 */
class TenantImportWriteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.impw_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'impw_sqlite']);
        DB::purge('impw_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        $mk = function (string $table, array $cols) {
            Schema::create($table, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    $t->text($c)->nullable();
                }
                $t->softDeletes();
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'last_name', 'email', 'contact_number', 'password', 'must_change_password', 'role', 'status', 'owner_user_id']);
        $mk('owners', ['user_id', 'invoice_prefix', 'print_name', 'status']);
        $mk('properties', ['owner_user_id', 'name', 'property_type', 'number_of_unit', 'status', 'unit_type', 'thumbnail_image_id']);
        $mk('property_details', ['property_id', 'lease_amount']);
        $mk('property_units', ['property_id', 'unit_name', 'bedroom', 'bath', 'kitchen', 'general_rent', 'security_deposit', 'rent_type',
            'monthly_due_day', 'yearly_due_day', 'lease_start_date', 'lease_end_date', 'security_deposit_type', 'late_fee', 'late_fee_type', 'incident_receipt']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'rent_type', 'due_date', 'lease_start_date', 'lease_end_date',
            'general_rent', 'security_deposit', 'status', 'pay_token']);
        $mk('tenant_details', ['tenant_id']);
        $mk('invoice_types', ['owner_user_id', 'name', 'is_default', 'tax', 'status']);
        $mk('invoices', ['name', 'invoice_no', 'tenant_id', 'owner_user_id', 'property_id', 'property_unit_id', 'month', 'billing_period',
            'due_date', 'amount', 'tax_amount', 'status', 'payment_token', 'payment_token_expires_at', 'paid_at', 'order_id']);
        $mk('invoice_items', ['invoice_id', 'invoice_type_id', 'amount', 'tax_amount', 'description']);
        $mk('invoice_recurring_settings', ['owner_user_id', 'property_id', 'property_unit_id', 'invoice_prefix', 'start_date', 'recurring_type',
            'cycle_day', 'due_day_after', 'amount', 'status', 'name', 'tax_amount']);
        $mk('invoice_recurring_setting_items', ['invoice_recurring_setting_id', 'invoice_type_id', 'amount', 'tax_amount', 'description']);
        $mk('tenant_imports', ['owner_user_id', 'status', 'original_filename', 'stored_path', 'total_rows', 'valid_rows', 'error_rows',
            'processed_rows', 'created_count', 'updated_count', 'skipped_count', 'invites_queued', 'invites_sent', 'invites_failed',
            'options', 'summary', 'error_report', 'failure_reason', 'started_at', 'finished_at']);

        DB::table('users')->insert(['id' => 10, 'first_name' => 'Ann', 'role' => USER_ROLE_OWNER]);
        DB::table('users')->insert(['id' => 20, 'first_name' => 'Ben', 'role' => USER_ROLE_OWNER]);
        // Owner B's tenant: must never be touched by A's import.
        DB::table('users')->insert(['id' => 21, 'first_name' => 'Bea', 'contact_number' => '254711000909', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 20]);
        DB::table('owners')->insert([['user_id' => 10, 'invoice_prefix' => 'ANN'], ['user_id' => 20, 'invoice_prefix' => 'BEN']]);
        // Owner B also has a property with the same NAME as A's file: A's import must create A's own.
        DB::table('properties')->insert(['id' => 2, 'owner_user_id' => 20, 'name' => 'Import Court', 'number_of_unit' => 1]);
        DB::table('property_units')->insert(['id' => 2, 'property_id' => 2, 'unit_name' => 'IT1', 'general_rent' => 99000]);

        Storage::fake('local');
        config(['app.STORAGE_DRIVER' => 'local']);
        Bus::fake(); // no invite jobs leave the test
    }

    private function csv(): string
    {
        return "Property,Unit,Bedrooms,Bathrooms,Monthly Rent,Rent Type,Rent Due Day,Deposit,First Name,Last Name,Phone,Email,Lease Start,Lease End,Opening Balance\n"
            . "Import Court,IT1,2,1,18000,monthly,5,18000,Imani,One,0711000101,,2026-11-01,2027-10-31,4500\n"
            . "Import Court,IT2,1,1,12000,monthly,10,12000,Baraka,Two,0711000102,baraka@example.test,2026-12-01,,0\n"
            . "Import Court,IT3,1,1,abc,monthly,40,,Bad,Row,12345,,,,\n";
    }

    private function runImport(string $csv, string $channel = 'none'): TenantImport
    {
        Storage::disk('local')->put('imports/a.csv', $csv);
        $import = TenantImport::create(['owner_user_id' => 10, 'status' => TenantImport::STATUS_PREVIEWED, 'stored_path' => 'imports/a.csv',
            'error_rows' => 1, 'options' => ['invite_channel' => $channel], 'error_report' => []]);
        // Exactly as the queue worker runs it: no logged-in user.
        $this->assertNull(auth()->id());
        (new ProcessTenantImport($import->id))->handle(app(TenantImportService::class), app(InvoiceRecurringService::class));

        return $import->fresh();
    }

    public function test_the_job_writes_property_units_tenants_rent_and_opening_balance_for_the_importing_owner_only(): void
    {
        $import = $this->runImport($this->csv());
        $this->assertSame(TenantImport::STATUS_COMPLETED_WITH_ERRORS, $import->status, (string) $import->failure_reason);
        $this->assertSame(2, (int) $import->created_count, json_encode($import->error_report) . ' skipped=' . $import->skipped_count);
        $this->assertSame(0, (int) $import->skipped_count);

        // A's own property (B's same-named one untouched), with both units and the count in step.
        $prop = DB::table('properties')->where('owner_user_id', 10)->where('name', 'Import Court')->first();
        $this->assertNotNull($prop);
        $this->assertSame('2', (string) $prop->number_of_unit);
        $this->assertSame(['IT1', 'IT2'], DB::table('property_units')->where('property_id', $prop->id)->orderBy('id')->pluck('unit_name')->all());
        $this->assertSame('99000', (string) DB::table('property_units')->where('id', 2)->value('general_rent'));

        // New tenant logins belong to A; B's tenant is untouched.
        $imani = DB::table('users')->where('owner_user_id', 10)->where('first_name', 'Imani')->first();
        $this->assertSame('254711000101', $imani->contact_number);
        $this->assertSame('Bea', DB::table('users')->where('id', 21)->value('first_name'));
        $tenant = DB::table('tenants')->where('user_id', $imani->id)->first();
        $this->assertSame('10', (string) $tenant->owner_user_id);
        $this->assertSame((string) TENANT_STATUS_ACTIVE, (string) $tenant->status);
        $this->assertSame(1, DB::table('tenant_details')->where('tenant_id', $tenant->id)->count());

        // Auto rent is set up for each tenancy.
        $this->assertSame(2, DB::table('invoice_recurring_settings')->where('owner_user_id', 10)->count());

        // Opening balance: one unpaid invoice, numbered with A's prefix like every other invoice.
        $inv = DB::table('invoices')->where('tenant_id', $tenant->id)->first();
        $this->assertSame('4500', (string) (int) $inv->amount);
        $this->assertSame((string) INVOICE_STATUS_PENDING, (string) $inv->status);
        $this->assertSame('ANN-' . sprintf('%08d', $inv->id), $inv->invoice_no);
        $this->assertNotEmpty($inv->payment_token);
        $this->assertSame('Opening Balance', DB::table('invoice_types')->where('id',
            DB::table('invoice_items')->where('invoice_id', $inv->id)->value('invoice_type_id'))->value('name'));
        $this->assertSame(0, DB::table('invoices')->where('tenant_id', DB::table('tenants')->where('user_id',
            DB::table('users')->where('first_name', 'Baraka')->value('id'))->value('id'))->count()); // 0 balance → no invoice

        // The bad row never wrote anything.
        $this->assertSame(0, DB::table('users')->where('first_name', 'Bad')->count());
    }

    public function test_re_importing_the_same_file_updates_instead_of_duplicating(): void
    {
        $this->runImport($this->csv());
        DB::table('tenant_imports')->delete();
        $again = $this->runImport(str_replace('18000,monthly,5', '19500,monthly,5', $this->csv()));

        $this->assertSame(0, (int) $again->created_count);
        $this->assertSame(2, (int) $again->updated_count);
        $this->assertSame(1, DB::table('properties')->where('owner_user_id', 10)->count());
        $this->assertSame(2, DB::table('tenants')->where('owner_user_id', 10)->count());
        $this->assertSame('19500', (string) (int) DB::table('property_units')->where('unit_name', 'IT1')
            ->whereIn('property_id', DB::table('properties')->where('owner_user_id', 10)->pluck('id'))->value('general_rent'));
    }

    public function test_a_row_whose_phone_is_another_owners_tenant_is_skipped_with_a_reason_however_it_is_spelled(): void
    {
        // One phone line, one account: A can't mint a second login on B's tenant's line (stored differently).
        DB::table('users')->where('id', 21)->update(['contact_number' => '+254 711 000 101']);

        $import = $this->runImport($this->csv());

        $this->assertSame(1, (int) $import->created_count);                                  // Baraka only
        $this->assertSame(1, (int) $import->skipped_count);
        $this->assertStringContainsString('An account already exists with this phone number.', json_encode($import->error_report));
        $this->assertSame(0, DB::table('users')->where('first_name', 'Imani')->count());
        $propA = DB::table('properties')->where('owner_user_id', 10)->value('id');                  // the row rolled back whole
        $this->assertSame(['IT2'], DB::table('property_units')->where('property_id', $propA)->pluck('unit_name')->all());
        $this->assertSame(['Bea', '+254 711 000 101', '20'], array_map('strval', array_values((array) DB::table('users')->where('id', 21)->first(['first_name', 'contact_number', 'owner_user_id']))));
    }

    public function test_the_owners_own_tenant_added_by_hand_in_another_spelling_is_updated_not_skipped(): void
    {
        DB::table('users')->insert(['id' => 40, 'first_name' => 'Imani', 'last_name' => 'Hand', 'contact_number' => '0711 000 101', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10]);

        $import = $this->runImport($this->csv());

        $this->assertSame(0, (int) $import->skipped_count, json_encode($import->error_report));
        $this->assertSame(1, DB::table('users')->where('first_name', 'Imani')->count());          // the same login, no second one
        $this->assertSame(1, DB::table('tenants')->where('user_id', 40)->where('owner_user_id', 10)->count());
    }

    /**
     * Claim with consent (2026-12-28): a tenant who joined with their OWN account keeps their name and email.
     * An import that swapped the email would let the owner use "forgot password" on it (account takeover).
     */
    public function test_an_import_never_rewrites_a_consent_tenants_name_or_email(): void
    {
        Schema::create('account_claims', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20);
            $t->unsignedBigInteger('house_hunt_application_id')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable();
            $t->json('payload')->nullable(); $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending');
            $t->timestamp('sent_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });
        DB::table('users')->insert(['id' => 41, 'first_name' => 'Hana', 'last_name' => 'Own', 'email' => 'hana@example.test',
            'contact_number' => '0711000102', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10]);
        DB::table('account_claims')->insert(['user_id' => 41, 'owner_user_id' => 10, 'kind' => 'owner_add', 'token_hash' => str_repeat('a', 64),
            'status' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);

        $import = $this->runImport($this->csv()); // row 2 has Hana's line, "Baraka Two" and baraka@example.test

        $this->assertSame(0, (int) $import->skipped_count, json_encode($import->error_report));
        $hana = DB::table('users')->where('id', 41)->first();
        $this->assertSame(['Hana', 'Own', 'hana@example.test', '0711000102'], [$hana->first_name, $hana->last_name, $hana->email, $hana->contact_number]);
        $this->assertSame(1, DB::table('tenants')->where('user_id', 41)->where('owner_user_id', 10)->count()); // the tenancy still lands
    }

    /** The account is constant, the tenancy comes and goes (2026-12-28): an import onto my past tenant's account keeps their details. */
    public function test_an_import_onto_a_returning_tenants_account_keeps_their_name_and_email(): void
    {
        Schema::create('account_claims', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20);
            $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending'); $t->timestamps();
        });
        DB::table('users')->insert(['id' => 42, 'first_name' => 'Hana', 'last_name' => 'Own', 'email' => 'hana@example.test',
            'contact_number' => '0711000102', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10]);
        // She rented from someone before (moved out): the account already has a life beyond this owner's import.
        DB::table('tenants')->insert(['user_id' => 42, 'owner_user_id' => 99, 'status' => TENANT_STATUS_CLOSE]);

        $import = $this->runImport($this->csv()); // row 2 has Hana's line, "Baraka Two" and baraka@example.test

        $this->assertSame(0, (int) $import->skipped_count, json_encode($import->error_report));
        $hana = DB::table('users')->where('id', 42)->first();
        $this->assertSame(['Hana', 'Own', 'hana@example.test', '0711000102'], [$hana->first_name, $hana->last_name, $hana->email, $hana->contact_number]);
        $this->assertSame(1, DB::table('tenants')->where('user_id', 42)->where('owner_user_id', 10)->count()); // the tenancy still lands
    }

    /** Soft hold (2026-12-28): importing someone into a unit held for a pending request withdraws that request. */
    public function test_importing_into_a_held_unit_withdraws_the_request_waiting_on_it(): void
    {
        Schema::create('account_claims', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id'); $t->string('kind', 20);
            $t->unsignedBigInteger('house_hunt_application_id')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable();
            $t->json('payload')->nullable(); $t->string('token_hash', 64)->unique(); $t->string('status', 12)->default('pending');
            $t->timestamp('sent_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });
        Schema::create('file_managers', function ($t) {
            $t->id(); $t->string('origin_type')->nullable(); $t->unsignedBigInteger('origin_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        DB::table('properties')->insert(['id' => 5, 'owner_user_id' => 10, 'name' => 'Import Court', 'number_of_unit' => 1]);
        DB::table('property_units')->insert(['id' => 50, 'property_id' => 5, 'unit_name' => 'IT1', 'general_rent' => 18000]);
        DB::table('account_claims')->insert(['id' => 1, 'user_id' => 77, 'owner_user_id' => 10, 'kind' => 'owner_add', 'unit_id' => 50,
            'token_hash' => str_repeat('b', 64), 'status' => 'pending', 'expires_at' => now()->addDays(3), 'created_at' => now(), 'updated_at' => now()]);
        // Another owner's request on their own unit is never touched.
        DB::table('account_claims')->insert(['id' => 2, 'user_id' => 78, 'owner_user_id' => 20, 'kind' => 'owner_add', 'unit_id' => 2,
            'token_hash' => str_repeat('c', 64), 'status' => 'pending', 'expires_at' => now()->addDays(3), 'created_at' => now(), 'updated_at' => now()]);

        $this->runImport($this->csv()); // row 1 puts Imani in Import Court / IT1

        $this->assertSame(50, (int) DB::table('tenants')->where('owner_user_id', 10)->whereNotNull('unit_id')->orderBy('id')->value('unit_id'));
        $this->assertSame('cancelled', DB::table('account_claims')->where('id', 1)->value('status'));
        $this->assertSame('pending', DB::table('account_claims')->where('id', 2)->value('status'));
    }

    public function test_invites_go_only_to_new_reachable_logins(): void
    {
        $this->runImport($this->csv(), 'email');
        // Only Baraka has an email; Imani (phone only) isn't queued for an email invite.
        Bus::assertDispatched(\App\Jobs\SendTenantImportInvite::class, 1);
    }
}
