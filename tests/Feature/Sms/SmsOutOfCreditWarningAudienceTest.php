<?php

namespace Tests\Feature\Sms;

use App\Models\User;
use App\Services\Sms\SmsCreditsService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The "SMS credit is 0" toast is the OWNER's. When an applicant's own request triggers the send (an
 * instant booking), it must never land in the applicant's session — it showed on their login
 * screen. The owner hears about it through the bell + email instead, at most once a day.
 */
class SmsOutOfCreditWarningAudienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.smsw_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'smsw_sqlite', 'cache.default' => 'array']);
        DB::purge('smsw_sqlite');
        Bus::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->default(1); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->integer('sms_credits')->default(0); $t->integer('sms_granted_credits')->default(0); $t->softDeletes(); $t->timestamps(); });
        DB::table('users')->insert([
            ['id' => 10, 'email' => 'owner@x.test', 'role' => USER_ROLE_OWNER, 'owner_user_id' => null],
            ['id' => 20, 'email' => 'applicant@x.test', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 10],
            ['id' => 30, 'email' => 'caretaker@x.test', 'role' => USER_ROLE_MAINTAINER, 'owner_user_id' => 10],
        ]);
        DB::table('owners')->insert(['user_id' => 10, 'sms_credits' => 0]);

        // The warning is skipped in the console (queues/scheduler); behave like a web request here.
        $p = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $p->setAccessible(true);
        $p->setValue($this->app, false);
    }

    public function test_the_owner_sees_the_toast_on_their_own_page(): void
    {
        $this->actingAs(User::find(10));
        SmsCreditsService::warnIfExhausted(10, true);
        $this->assertStringContainsString('SMS credit balance is 0', (string) session('warning'));
    }

    public function test_their_caretaker_sees_it_too(): void
    {
        $this->actingAs(User::find(30));
        SmsCreditsService::warnIfExhausted(10, true);
        $this->assertNotEmpty(session('warning'));
    }

    public function test_an_applicant_never_sees_the_owners_credit_state_and_the_owner_is_told_once(): void
    {
        $this->actingAs(User::find(20));
        SmsCreditsService::warnIfExhausted(10, true);
        SmsCreditsService::warnIfExhausted(10, true); // second skipped text the same day

        $this->assertEmpty(session('warning'));
        Bus::assertDispatchedTimes(\App\Jobs\SendSmsCreditsEmailJob::class, 1);
    }

    public function test_a_guest_request_never_gets_the_toast(): void
    {
        SmsCreditsService::warnIfExhausted(10, true);
        $this->assertEmpty(session('warning'));
    }
}
