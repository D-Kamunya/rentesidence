<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use App\Services\KycVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Money sweep round 5, pass 1 (2026-12-27): reach. Every write must refuse a caller who isn't the record's
 * own owner / tenant / staff, and every role-only tool must refuse the other roles. These are the gaps the
 * route-by-route read found on routes that only asked for a login. (Plan checkout: PlanChangeTest;
 * caretaker dispatch: Marketplace\CaretakerDispatchReachTest.)
 */
class ReachRound5Test extends RentPaymentTestCase
{
    private const OTHER_OWNER = 11;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => self::OTHER_OWNER, 'first_name' => 'Otto', 'email' => 'o@x.test', 'role' => USER_ROLE_OWNER]);
    }

    private function advanta(): void
    {
        config(['settings.ADVANTA_API_KEY' => 'k', 'settings.ADVANTA_PARTNER_ID' => 'p', 'settings.ADVANTA_SHORT_CODE' => 'CENTRES']);
        Http::fake(['quicksms.advantasms.com/*' => Http::response(['responses' => [['response-code' => 200, 'response-description' => 'Success']]])]);
    }

    /** The test-SMS button sends any words to any number from OUR sender id, paid from our SMS account. */
    public function test_only_the_admin_can_send_a_test_sms(): void
    {
        $this->advanta();
        $form = ['provider' => 'advanta', 'phone_number' => '0799000111', 'message' => 'Your account is locked, call 0799...'];

        foreach ([31 => 'tenant', self::OWNER => 'owner'] as $userId => $who) {
            $this->actingAs(User::find($userId))->post(route('sms-mail.sms.test.send'), $form)->assertForbidden();
        }
        Http::assertNothingSent();   // old code: the tenant's and the owner's texts both went out

        // Positive control: the admin settings page still sends its test message.
        $this->actingAs(User::find(self::PLATFORM))->post(route('sms-mail.sms.test.send'), $form)->assertOk();
        Http::assertSentCount(1);
    }

    /** The bulk-SMS page is an owner tool, like bulk email (MailController already refused other roles). */
    public function test_only_an_owner_uses_the_bulk_sms_tool(): void
    {
        $this->actingAs(User::find(31))->post(route('sms-mail.sms.send'), ['message' => 'hi', 'target_audience' => 3, 'custom_user_id' => [31]])->assertForbidden();
        $this->actingAs(User::find(31))->get(route('sms-mail.sms'))->assertForbidden();

        // Positive control: the owner gets past the role check (no SMS provider is set up here, so it answers why).
        $res = $this->actingAs(User::find(self::OWNER))->post(route('sms-mail.sms.send'), ['message' => 'hi', 'target_audience' => 3, 'custom_user_id' => [31]]);
        $this->assertNotSame(403, $res->status());
    }

    /** A document re-submit keeps its own type: the posted type id was never checked on that path. */
    public function test_a_kyc_resubmit_cannot_relabel_the_document_with_another_owners_type(): void
    {
        Schema::create('kyc_configs', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id'), $t->string('name')->nullable(), $t->integer('is_both')->default(0), $t->integer('status')->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('kyc_verifications', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->unsignedBigInteger('tenant_id')->nullable(), $t->unsignedBigInteger('kyc_config_id')->nullable(), $t->integer('status')->default(0), $t->unsignedBigInteger('front_id')->nullable(), $t->unsignedBigInteger('back_id')->nullable(), $t->string('reason')->nullable(), $t->softDeletes(), $t->timestamps()]);
        Schema::create('file_managers', fn ($t) => [$t->id(), $t->string('origin_type')->nullable(), $t->unsignedBigInteger('origin_id')->nullable(), $t->string('folder_name')->nullable(), $t->string('file_name')->nullable(), $t->softDeletes(), $t->timestamps()]);
        DB::table('kyc_configs')->insert([['id' => 1, 'owner_user_id' => self::OWNER, 'name' => 'National ID'], ['id' => 2, 'owner_user_id' => self::OTHER_OWNER, 'name' => 'Otto\'s form']]);
        DB::table('kyc_verifications')->insert(['id' => 5, 'owner_user_id' => self::OWNER, 'tenant_id' => 1, 'kyc_config_id' => 1]);
        $this->actingAs(User::find(31));

        $res = app(KycVerificationService::class)->store(Request::create('/', 'POST', ['id' => 5, 'kyc_config_id' => 2]));
        $this->assertTrue($res->getData(true)['status'], 'the re-submit itself goes through');
        $this->assertSame(1, (int) DB::table('kyc_verifications')->where('id', 5)->value('kyc_config_id'), 'old code: relabelled with owner 11\'s type');

        // Positive control: a NEW document naming another owner's type is refused (that path was already guarded).
        $res = app(KycVerificationService::class)->store(Request::create('/', 'POST', ['kyc_config_id' => 2]));
        $this->assertFalse($res->getData(true)['status']);
        $this->assertSame(1, DB::table('kyc_verifications')->count());
    }
}
