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
}
