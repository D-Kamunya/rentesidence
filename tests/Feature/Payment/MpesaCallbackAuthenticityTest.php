<?php

namespace Tests\Feature\Payment;

use App\Models\OwnerCreditTransaction;
use App\Services\Credit\CreditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The public M-Pesa STK callback (api/payment/confirm) settles money, so it must not trust its
 * caller (access-leak sweep, 2026-12-06). The CheckoutRequestID is NOT a secret — checkout hands
 * it to the payer's browser — so a payer could forge "ResultCode 0" for their own cancelled push.
 * A genuine callback carries the server-only token we put in its URL; an unsigned one only counts
 * when Safaricom itself (STK query) says it was paid.
 *
 * Exercised on the credit top-up branch (the lightest settlement path); the gate sits before
 * every branch (subscription, rent, product order, credits).
 */
class MpesaCallbackAuthenticityTest extends TestCase
{
    private const UID = 77;
    private const CID = 'ws_CO_06122026_TEST';
    private const SECRET = 'server-only-secret-123';

    private int $pendingId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.cb_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'cb_sqlite']);
        DB::purge('cb_sqlite');

        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key'); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('sms_credits')->default(0); $t->unsignedInteger('sms_granted_credits')->default(0);
            $t->unsignedInteger('sms_purchased_credits')->default(0); $t->unsignedInteger('agreement_credits')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_credit_transactions', function ($t) {
            $t->id(); $t->string('bucket', 32); $t->unsignedBigInteger('owner_user_id'); $t->string('type', 24);
            $t->unsignedInteger('quantity'); $t->decimal('amount_paid', 10, 2)->nullable();
            $t->unsignedInteger('balance_before'); $t->unsignedInteger('balance_after');
            $t->string('reference')->nullable(); $t->string('payment_id')->nullable(); $t->string('description')->nullable();
            $t->string('status', 12)->default('success'); $t->timestamps();
        });

        DB::table('settings')->insert(['option_key' => 'b2c_callback_secret', 'option_value' => self::SECRET]);
        DB::table('owners')->insert(['user_id' => self::UID]);
        $pending = CreditService::openPendingPurchase('agreement', self::UID, 3, 150, 'Agreement credits');
        $pending->update(['reference' => self::CID]); // checkout stores the push's CheckoutRequestID
        $this->pendingId = $pending->id;

        Event::fake(); // the Pusher "transaction processed" broadcast
    }

    /** Safaricom's STK query answer for our CheckoutRequestID. */
    private function safaricomSays(string $resultCode): void
    {
        Http::fake([
            '*/oauth/*' => Http::response(['access_token' => 't']),
            '*/stkpushquery/*' => Http::response(['ResultCode' => $resultCode, 'ResultDesc' => 'x']),
            '*' => Http::response([], 500),
        ]);
    }

    private function sendCallback(int $resultCode, ?string $token)
    {
        $query = 'type=credit:agreement&id=' . $this->pendingId . ($token !== null ? '&token=' . urlencode($token) : '');

        return $this->postJson('/api/payment/confirm?' . $query, ['Body' => ['stkCallback' => [
            'ResultCode' => $resultCode,
            'CheckoutRequestID' => self::CID,
            'CallbackMetadata' => ['Item' => [['Name' => 'MpesaReceiptNumber', 'Value' => 'TEST123']]],
        ]]]);
    }

    private function balance(): int
    {
        return CreditService::balance('agreement', self::UID);
    }

    public function test_a_forged_paid_callback_without_the_token_credits_nothing(): void
    {
        $this->safaricomSays('1032'); // the payer cancelled on their phone

        $this->sendCallback(0, null);

        $this->assertSame(0, $this->balance());
        $this->assertSame('pending', OwnerCreditTransaction::find($this->pendingId)->status);
    }

    public function test_a_forged_paid_callback_with_a_wrong_token_credits_nothing(): void
    {
        $this->safaricomSays('1032');

        $this->sendCallback(0, 'guessed');

        $this->assertSame(0, $this->balance());
    }

    public function test_a_forged_failure_callback_cannot_fail_someone_elses_pending_payment(): void
    {
        $this->safaricomSays('0');

        $this->sendCallback(1032, null);

        $this->assertSame('pending', OwnerCreditTransaction::find($this->pendingId)->status);
    }

    /** Positive control: the genuine, signed callback settles exactly as before. */
    public function test_the_genuine_signed_callback_credits(): void
    {
        $this->safaricomSays('1032'); // must not even be consulted

        $this->sendCallback(0, self::SECRET);

        $this->assertSame(3, $this->balance());
        $this->assertSame('success', OwnerCreditTransaction::find($this->pendingId)->status);
        Http::assertNothingSent();
    }

    /**
     * Round 2 pass 2 (2026-12-27): the answer to the STK send was lost, so no reference was stored. The signed
     * callback is the genuine answer for this purchase: it is adopted once and credits. Unsigned, it never is.
     */
    public function test_a_signed_callback_for_a_purchase_whose_send_answer_was_lost_credits_once(): void
    {
        OwnerCreditTransaction::whereKey($this->pendingId)->update(['reference' => null]);
        $this->safaricomSays('0');

        $this->sendCallback(0, null);   // unsigned: Safaricom says this CheckoutRequestID is paid, yet it names no purchase of ours
        $this->assertSame(0, $this->balance());
        $this->assertNull(OwnerCreditTransaction::find($this->pendingId)->reference);

        $this->sendCallback(0, self::SECRET);
        $this->sendCallback(0, self::SECRET);   // a repeat changes nothing

        $this->assertSame(3, $this->balance());
        $this->assertSame([self::CID, 'success'], [OwnerCreditTransaction::find($this->pendingId)->reference, OwnerCreditTransaction::find($this->pendingId)->status]);
    }

    /** Round 2 pass 2 (2026-12-27): a top-up whose send timed out may still be paid: it stays pending for its callback. */
    public function test_a_top_up_whose_send_timed_out_stays_pending_and_a_refused_one_fails(): void
    {
        Schema::create('users', fn ($t) => [$t->id(), $t->string('role')->nullable(), $t->string('contact_number')->nullable(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->softDeletes(), $t->timestamps()]);
        Schema::create('gateways', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->string('slug'), $t->tinyInteger('status')->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('gateway_currencies', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->unsignedBigInteger('gateway_id'), $t->string('currency'), $t->decimal('conversion_rate', 10, 2)->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('mpesa_accounts', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->unsignedBigInteger('gateway_id'), $t->string('account_type'), $t->string('paybill')->nullable(), $t->string('till_number')->nullable(), $t->string('account_name')->nullable(), $t->string('passkey')->nullable(), $t->tinyInteger('status')->default(1), $t->softDeletes(), $t->timestamps()]);
        DB::table('users')->insert([['id' => 1, 'role' => USER_ROLE_ADMIN], ['id' => self::UID, 'role' => USER_ROLE_OWNER]]);
        DB::table('gateways')->insert(['id' => 3, 'owner_user_id' => 1, 'slug' => 'mpesa']);
        DB::table('gateway_currencies')->insert(['owner_user_id' => 1, 'gateway_id' => 3, 'currency' => 'KES', 'conversion_rate' => 1]);
        DB::table('mpesa_accounts')->insert(['id' => 41, 'owner_user_id' => 1, 'gateway_id' => 3, 'account_type' => 'PAYBILL', 'paybill' => '111', 'account_name' => 'CS']);
        config(['settings.centresidence_mpesa_account_id' => 41, 'mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk', 'mpesa.environment' => 'sandbox']);
        $timeout = true;
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/processrequest' => function () use (&$timeout) {
            if ($timeout) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Invalid PhoneNumber'], 400);
        }]);
        $this->actingAs(\App\Models\User::find(self::UID));
        $buy = fn () => app(\App\Http\Controllers\Owner\CreditTopUpController::class)->checkout(\Illuminate\Http\Request::create('/', 'POST', ['quantity' => 2, 'phone' => '0712345678']), 'agreement');

        $this->assertStringContainsString('Check your phone', $buy()->getData(true)['error']);
        // Old code: marked failed, so a paid prompt could never be credited.
        $this->assertSame('pending', OwnerCreditTransaction::latest('id')->first()->status);

        $timeout = false;
        $buy();
        $this->assertSame('failed', OwnerCreditTransaction::latest('id')->first()->status);
    }

    /** A push started BEFORE this fix has an unsigned URL — still settles when Safaricom confirms it. */
    public function test_an_unsigned_callback_safaricom_confirms_still_credits(): void
    {
        $this->safaricomSays('0');

        $this->sendCallback(0, null);

        $this->assertSame(3, $this->balance());
    }

    /** The STK push we send carries the token in its callback URL. */
    public function test_the_stk_push_sends_a_signed_callback_url(): void
    {
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk']);
        Http::fake([
            '*/oauth/*' => Http::response(['access_token' => 't']),
            '*/processrequest' => Http::response(['ResponseCode' => '0', 'MerchantRequestID' => 'm', 'CheckoutRequestID' => 'c']),
        ]);

        $svc = (new \ReflectionClass(\App\Services\Payment\MpesaService::class))->newInstanceWithoutConstructor();
        $svc->url = 'https://sandbox.safaricom.co.ke';
        $svc->shortcode = '174379';
        $svc->passkey = 'pk';
        $svc->payment = ['type' => 'credit:agreement', 'id' => 5];
        $svc->amount = 150;
        $svc->gatewayCurrency = (object) ['conversion_rate' => 1];
        $svc->makePayment(['phone' => '0712345678', 'amount' => 150,
            'mpesaAccount' => (object) ['id' => 1, 'owner_user_id' => 1, 'account_type' => 'TILL', 'till_number' => '123456']]);

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/processrequest')) {
                return false;
            }
            parse_str((string) parse_url($request['CallBackURL'], PHP_URL_QUERY), $q);

            return ($q['token'] ?? null) === self::SECRET && $q['id'] === '5' && $q['type'] === 'credit:agreement'
                && $request['AccountReference'] === 'CREDITS';
        });
    }

    /** What the payer reads in the STK prompt for a till: short (Daraja max 12), neutral, never "management". */
    public function test_till_account_reference_is_a_short_neutral_label(): void
    {
        $svc = app(\App\Services\Payment\MpesaStkService::class);
        $cases = [
            'RentPayment' => 'RENT', 'ProductOrder' => 'MARKETPLACE', 'subscription' => 'SUBSCRIPTION',
            'creditsms' => 'CREDITS', 'Utility tokens' => 'TOKENS', 'Early settlement CF-1' => 'REPAYMENT',
            'Module down-payment CF-1' => 'DOWN PAYMENT', 'Module infrastructure bill' => 'BILL', 'something else' => 'PAYMENT',
        ];
        foreach ($cases as $purpose => $label) {
            $ref = $svc->stkAccountReference($purpose);
            $this->assertSame($label, $ref, $purpose);
            $this->assertLessThanOrEqual(12, strlen($ref));
            $this->assertStringNotContainsStringIgnoringCase('management', $ref);
        }
    }

    /**
     * Money sweep round 3 (2026-12-27): a failure notice arriving after the purchase was credited must not turn it
     * into "failed" (the old write was unconditional), and only a notice for THIS attempt closes it.
     */
    public function test_a_late_failure_notice_never_turns_a_credited_purchase_into_failed(): void
    {
        $this->sendCallback(0, self::SECRET);
        $this->sendCallback(1032, self::SECRET);

        $this->assertSame(3, $this->balance());
        $this->assertSame('success', OwnerCreditTransaction::find($this->pendingId)->status);
    }

    /**
     * Round 3: the buy page's "declined" flag is client-set on a URL. It used to mark the purchase failed, so a
     * payment that did go through then found no pending purchase and was never credited.
     */
    public function test_the_browsers_declined_flag_does_not_close_a_purchase_that_was_paid(): void
    {
        $this->actingAs((new \App\Models\User)->forceFill(['id' => self::UID]));
        app(\App\Http\Controllers\Owner\CreditTopUpController::class)->verify(
            \Illuminate\Http\Request::create('/owner/agreement/credits/verify', 'GET', ['id' => $this->pendingId, 'callback' => 'true', 'stk_success' => 'false']),
            'agreement'
        );
        $this->assertSame('pending', OwnerCreditTransaction::find($this->pendingId)->status);

        $this->sendCallback(0, self::SECRET);

        $this->assertSame(3, $this->balance());
    }
}
