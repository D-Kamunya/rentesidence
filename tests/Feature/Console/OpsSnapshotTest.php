<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ops:snapshot is pasted into chats, so its one hard rule is: counts and dates only. Every personal
 * field we plant (names, emails, phones, message text, error text, incident titles) must stay out.
 */
class OpsSnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->timestamp('credentials_held_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('signup_source', 20)->nullable(); $t->timestamp('public_verified_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mail_histories', function ($t) { $t->id(); $t->text('email')->nullable(); $t->text('subject')->nullable(); $t->text('message')->nullable(); $t->text('error')->nullable(); $t->integer('status')->nullable(); $t->timestamps(); });
        Schema::create('sms_histories', function ($t) { $t->id(); $t->string('phone_number')->nullable(); $t->text('message')->nullable(); $t->text('error')->nullable(); $t->integer('status')->nullable(); $t->timestamps(); });
        Schema::create('system_incidents', function ($t) { $t->id(); $t->string('type'); $t->string('severity'); $t->string('status'); $t->string('title'); $t->text('message')->nullable(); $t->timestamps(); });
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->decimal('amount', 12, 2); $t->string('phone')->nullable(); $t->integer('status'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::table('tenants', function ($t) { $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable(); $t->decimal('general_rent', 14, 2)->nullable(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->string('unit_name')->nullable(); $t->decimal('general_rent', 14, 2)->default(0); $t->unsignedTinyInteger('rent_type')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_recurring_settings', function ($t) { $t->id(); $t->unsignedBigInteger('property_unit_id')->nullable(); $t->unsignedTinyInteger('status')->nullable(); $t->timestamps(); });
        // No invoices, jobs, failed_jobs, affiliates or withdrawal_requests table: those sections must say n/a, not crash.

        DB::table('users')->insert(['id' => 5, 'first_name' => 'Zawadi', 'email' => 'zawadi.secret@example.test', 'contact_number' => '0799555111', 'role' => USER_ROLE_OWNER, 'created_at' => now()]);
        DB::table('owners')->insert(['user_id' => 5, 'signup_source' => 'self', 'public_verified_at' => null, 'setup_followup_at' => now(), 'created_at' => now()->subHours(5)]);
        DB::table('mail_histories')->insert([
            ['email' => 'zawadi.secret@example.test', 'subject' => 'Private subject line', 'message' => 'Private body', 'error' => null, 'status' => MAIL_STATUS_DELIVERED, 'created_at' => now()],
            ['email' => 'zawadi.secret@example.test', 'subject' => 'Private subject line', 'message' => 'Private body', 'error' => 'SMTP refused zawadi.secret@example.test', 'status' => MAIL_STATUS_FAILED, 'created_at' => now()],
        ]);
        DB::table('sms_histories')->insert(['phone_number' => '254799555111', 'message' => 'Your rent code 4471', 'status' => SMS_STATUS_DELIVERED, 'created_at' => now()]);
        DB::table('system_incidents')->insert(['type' => 'owner_check', 'severity' => 'warning', 'status' => 'open', 'title' => 'Zawadi waits', 'message' => 'Zawadi detail', 'created_at' => now()]);
        DB::table('affiliate_withdrawals')->insert(['amount' => 1500, 'phone' => '0799555111', 'status' => AFFILIATE_WITHDRAWAL_PENDING, 'created_at' => now()]);
        config(['settings' => ['owner_public_check' => 1]]);
        // Rent billing: one billed, two on units with no rent type (two owners), one custom lease.
        DB::table('property_units')->insert([['id' => 1, 'unit_name' => 'Zawadi Flat', 'general_rent' => 9000, 'rent_type' => 1], ['id' => 2, 'unit_name' => 'B', 'general_rent' => 9000, 'rent_type' => null], ['id' => 3, 'unit_name' => 'C', 'general_rent' => 9000, 'rent_type' => null], ['id' => 4, 'unit_name' => 'D', 'general_rent' => 9000, 'rent_type' => 3]]);
        DB::table('tenants')->insert([['owner_user_id' => 5, 'unit_id' => 1, 'status' => 1], ['owner_user_id' => 5, 'unit_id' => 2, 'status' => 1], ['owner_user_id' => 6, 'unit_id' => 3, 'status' => 1], ['owner_user_id' => 5, 'unit_id' => 4, 'status' => 1]]);
        DB::table('invoice_recurring_settings')->insert(['property_unit_id' => 1, 'status' => 1]);
    }

    public function test_it_counts_active_tenants_with_no_rent_schedule_by_reason(): void
    {
        Artisan::call('ops:snapshot');
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/unit has no rent type\s+2 tenant\(s\), 2 owner\(s\)/', $out);
        $this->assertMatchesRegularExpression('/custom lease \(by design\)\s+1 tenant\(s\), 1 owner\(s\)/', $out);

        DB::table('property_units')->whereIn('id', [2, 3])->update(['rent_type' => 1]);
        DB::table('invoice_recurring_settings')->insert([['property_unit_id' => 2, 'status' => 1], ['property_unit_id' => 3, 'status' => 1], ['property_unit_id' => 4, 'status' => 1]]);
        Artisan::call('ops:snapshot');
        $this->assertStringContainsString('none: every active tenant has a schedule', Artisan::output());
    }

    public function test_it_reports_the_counts_and_leaks_no_personal_data(): void
    {
        $this->assertSame(0, Artisan::call('ops:snapshot', ['--days' => 3]));
        $out = Artisan::output();

        // The facts are there…
        $this->assertMatchesRegularExpression('/waiting\s+1\b/', $out);
        $this->assertMatchesRegularExpression('/oldest waiting \(h\)\s+5\b/', $out);
        $this->assertStringContainsString(now()->toDateString() . '   1/1/0            1/0/0', $out);
        $this->assertMatchesRegularExpression('/owner_check\s+warning\s+open\s+1/', $out);
        $this->assertStringContainsString('1,500.00', $out);
        $this->assertMatchesRegularExpression('/owner set-up\s+' . preg_quote(now()->format('m-d')) . ': 1/', $out);
        $this->assertMatchesRegularExpression('/jobs waiting\s+n\/a/', $out);            // missing table → n/a, no crash

        // …and nothing personal is.
        foreach (['Zawadi', 'zawadi', 'Flat', 'secret@', '0799555111', '254799555111', 'Private', 'rent code', '4471', 'SMTP refused'] as $leak) {
            $this->assertStringNotContainsString($leak, $out, "snapshot leaked: {$leak}");
        }
    }

    public function test_a_missing_message_table_says_na_instead_of_failing(): void
    {
        Schema::drop('sms_histories');

        $this->assertSame(0, Artisan::call('ops:snapshot', ['--days' => 2]));
        $out = Artisan::output();
        $this->assertStringContainsString('sms: n/a', $out);
        $this->assertStringContainsString(now()->toDateString() . '   1/1/0', $out);       // email still reported
    }

    public function test_it_writes_nothing(): void
    {
        $before = collect(['users', 'owners', 'mail_histories', 'sms_histories', 'system_incidents', 'affiliate_withdrawals', 'settings'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->toJson()]);

        Artisan::call('ops:snapshot');

        foreach ($before as $t => $json) {
            $this->assertSame($json, DB::table($t)->get()->toJson(), "ops:snapshot changed {$t}");
        }
    }
}
