<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * tenant:purge — by email (the old path) and by --tenant-id, including tenancy records whose login is
 * already gone (orphans an old unit-wizard bug left on live: tenants 72, 73, 97).
 */
class PurgeTenantAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pt_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'pt_sqlite']);
        DB::purge('pt_sqlite');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->integer('status')->default(TENANT_STATUS_ACTIVE); $t->timestamps(); });
        Schema::create('tenant_details', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_id'); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_id'); $t->integer('status')->default(INVOICE_STATUS_PENDING); $t->timestamps(); });
        Schema::create('invoice_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->timestamps(); });
        Schema::create('orders', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->integer('payment_status')->default(ORDER_PAYMENT_STATUS_PENDING); $t->timestamps(); });
        Schema::create('agreements', function ($t) { $t->id(); $t->unsignedBigInteger('tenant_user_id')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->timestamps(); });
        Schema::create('house_hunt_applications', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('created_user_id')->nullable(); $t->string('email')->nullable(); $t->unsignedBigInteger('tenant_id')->nullable(); $t->timestamps(); });

        DB::table('users')->insert([
            ['id' => 10, 'first_name' => 'Owner', 'email' => 'owner.k@gmail.com', 'role' => USER_ROLE_OWNER],
            ['id' => 20, 'first_name' => 'Real', 'email' => 'real.tenant@gmail.com', 'role' => USER_ROLE_TENANT],
        ]);
        // The orphan: user #500 no longer exists.
        DB::table('tenants')->insert([
            ['id' => 72, 'user_id' => 500, 'owner_user_id' => 10, 'unit_id' => 118],
            ['id' => 80, 'user_id' => 20, 'owner_user_id' => 10, 'unit_id' => 5],   // someone else, must survive
            ['id' => 90, 'user_id' => 10, 'owner_user_id' => 10, 'unit_id' => 6],   // a tenancy pointing at an OWNER login
        ]);
        DB::table('tenant_details')->insert([['tenant_id' => 72], ['tenant_id' => 80]]);
        DB::table('invoices')->insert([['id' => 1, 'tenant_id' => 72], ['id' => 2, 'tenant_id' => 80]]);
        DB::table('invoice_items')->insert([['invoice_id' => 1], ['invoice_id' => 2]]);
        DB::table('orders')->insert([['id' => 1, 'user_id' => 500, 'invoice_id' => 1], ['id' => 2, 'user_id' => 20, 'invoice_id' => 2]]);
        DB::table('notifications')->insert([['user_id' => 500], ['user_id' => 20]]);
        // Applications with NO / a blank email — the orphan has no email either, and must never match them.
        DB::table('house_hunt_applications')->insert([['email' => null], ['email' => ''], ['email' => 'real.tenant@gmail.com']]);
    }

    private function counts(): array
    {
        return collect(['users', 'tenants', 'tenant_details', 'invoices', 'invoice_items', 'orders', 'notifications', 'house_hunt_applications'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_an_orphan_tenancy_is_purged_by_id_and_nothing_else_is_touched(): void
    {
        $this->artisan('tenant:purge', ['--tenant-id' => 72, '--force' => true])
            ->expectsOutputToContain('its login (user #500) no longer exists')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('tenants')->where('id', 72)->count());
        $this->assertSame(0, DB::table('tenant_details')->where('tenant_id', 72)->count());
        $this->assertSame(0, DB::table('invoices')->where('id', 1)->count());
        $this->assertSame(0, DB::table('invoice_items')->where('invoice_id', 1)->count());
        $this->assertSame(0, DB::table('orders')->where('id', 1)->count());
        $this->assertSame(0, DB::table('notifications')->where('user_id', 500)->count());

        // Everyone else's rows, and the email-less application, are all still there.
        $this->assertSame(['users' => 2, 'tenants' => 2, 'tenant_details' => 1, 'invoices' => 1, 'invoice_items' => 1, 'orders' => 1, 'notifications' => 1, 'house_hunt_applications' => 3], $this->counts());
    }

    public function test_an_orphan_with_a_paid_invoice_is_refused_and_nothing_goes(): void
    {
        DB::table('invoices')->where('id', 1)->update(['status' => INVOICE_STATUS_PAID]);
        $before = $this->counts();

        $this->artisan('tenant:purge', ['--tenant-id' => 72, '--force' => true])
            ->expectsOutputToContain('real money records')
            ->assertExitCode(1);

        $this->assertSame($before, $this->counts());
    }

    public function test_a_dry_run_and_an_unanswered_prompt_delete_nothing_and_the_prompt_points_to_force(): void
    {
        $before = $this->counts();

        $this->artisan('tenant:purge', ['--tenant-id' => 72, '--dry-run' => true])->expectsOutputToContain('Dry run')->assertExitCode(0);
        $this->artisan('tenant:purge', ['--tenant-id' => 72])
            ->expectsConfirmation('Permanently delete tenancy #72 and everything above? This cannot be undone.', 'no')
            ->expectsOutputToContain('run the same command with --force')
            ->assertExitCode(0);

        $this->assertSame($before, $this->counts());
    }

    public function test_by_id_a_tenancy_whose_login_is_not_a_tenant_is_refused(): void
    {
        $before = $this->counts();

        $this->artisan('tenant:purge', ['--tenant-id' => 90, '--force' => true])
            ->expectsOutputToContain('is not a tenant account')
            ->assertExitCode(1);

        $this->assertSame($before, $this->counts());
    }

    public function test_by_id_a_tenancy_with_a_live_login_purges_the_account_like_the_email_path(): void
    {
        $this->artisan('tenant:purge', ['--tenant-id' => 80, '--force' => true])->assertExitCode(0);

        $this->assertNull(DB::table('users')->find(20));
        $this->assertSame(0, DB::table('tenants')->where('user_id', 20)->count());
        $this->assertSame(0, DB::table('house_hunt_applications')->where('email', 'real.tenant@gmail.com')->count());
        $this->assertSame(1, DB::table('house_hunt_applications')->whereNull('email')->count());
        $this->assertSame(1, DB::table('house_hunt_applications')->where('email', '')->count());
        $this->assertNotNull(DB::table('users')->find(10));
        $this->assertSame(1, DB::table('tenants')->where('id', 72)->count());
    }

    public function test_email_path_still_works_and_a_missing_email_points_to_tenant_id(): void
    {
        $this->artisan('tenant:purge', ['email' => 'nobody@gmail.com'])
            ->expectsOutputToContain('--tenant-id')
            ->assertExitCode(1);

        $this->artisan('tenant:purge', ['email' => 'real.tenant@gmail.com', '--force' => true])->assertExitCode(0);
        $this->assertNull(DB::table('users')->find(20));
    }

    public function test_the_rental_record_stays_when_another_account_has_the_same_line_spelled_differently(): void
    {
        Schema::create('tenant_credit_profiles', function ($t) { $t->id(); $t->string('identity_key'); $t->timestamps(); });
        DB::table('users')->where('id', 20)->update(['contact_number' => '0712 000 444']);
        DB::table('users')->insert(['id' => 30, 'first_name' => 'Other', 'email' => 'other.t@gmail.com', 'contact_number' => '+254712000444', 'role' => USER_ROLE_TENANT]);
        DB::table('tenant_credit_profiles')->insert(['identity_key' => '254712000444']);

        $this->artisan('tenant:purge', ['email' => 'real.tenant@gmail.com', '--force' => true])->assertExitCode(0);

        $this->assertNull(DB::table('users')->find(20));
        $this->assertSame(1, DB::table('tenant_credit_profiles')->count());          // still someone else's record

        DB::table('users')->where('id', 30)->update(['contact_number' => '0799000999']);
        DB::table('users')->insert(['id' => 31, 'email' => 'solo.t@gmail.com', 'contact_number' => '0712 000 444', 'role' => USER_ROLE_TENANT]);
        $this->artisan('tenant:purge', ['email' => 'solo.t@gmail.com', '--force' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('tenant_credit_profiles')->count());          // nobody else on the line → goes
    }

    public function test_it_needs_exactly_one_of_email_or_tenant_id(): void
    {
        $this->artisan('tenant:purge')->expectsOutputToContain('either an email or --tenant-id')->assertExitCode(1);
        $this->artisan('tenant:purge', ['email' => 'real.tenant@gmail.com', '--tenant-id' => 80])->expectsOutputToContain('either an email or --tenant-id')->assertExitCode(1);
        $this->artisan('tenant:purge', ['--tenant-id' => 9999])->expectsOutputToContain('No tenancy record #9999')->assertExitCode(1);
        $this->assertNotNull(DB::table('users')->find(20));
    }
}
