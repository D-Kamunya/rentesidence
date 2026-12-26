<?php

namespace Tests\Feature\Payment;

use App\Services\Payment\MpesaB2CService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * How a B2C send is judged (money sweep round 2, 2026-12-26). Only "M-Pesa answered and refused" and "it never
 * left this server" may let a payout be tried again; anything that may have reached M-Pesa is UNKNOWN, so the
 * payout stays in progress. Our own reference is sent as the OriginatorConversationID on the v3 endpoint.
 */
class B2CSendOutcomeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.b2c_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'b2c_sqlite']);
        DB::purge('b2c_sqlite');
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        config(['mpesa.environment' => 'sandbox', 'mpesa.initiator_password' => 'pw', 'mpesa.b2c_shortcode' => '600000',
            'mpesa.b2c_result_url' => 'https://x.test/api/v1/b2c/result', 'mpesa.b2c_timeout_url' => 'https://x.test/api/v1/b2c/timeout']);
        Cache::flush();
        if (! is_file(storage_path('app/mpesa/sandbox.cer'))) {
            $this->markTestSkipped('needs the sandbox certificate');
        }
    }

    private function send(): array
    {
        return (new MpesaB2CService)->send('0712345678', 100, 'r', 'o', 'OUR-REF-1');
    }

    private int $asked = 0;

    private function fakeAnswer($answer): void
    {
        Http::fake(function (Request $r) use ($answer) {
            if (str_contains($r->url(), '/oauth/')) {
                return Http::response(['access_token' => 't', 'expires_in' => 3599]);
            }
            $this->asked++;
            return is_callable($answer) ? $answer($r) : $answer;
        });
    }

    public function test_accepted_sends_our_reference_on_v3_and_keeps_it(): void
    {
        $this->fakeAnswer(fn (Request $r) => Http::response(['ConversationID' => 'AG_1', 'OriginatorConversationID' => $r['OriginatorConversationID'], 'ResponseCode' => '0', 'ResponseDescription' => 'Accept']));
        $res = $this->send();

        $this->assertSame([MpesaB2CService::ACCEPTED, true, 'OUR-REF-1'], [$res['outcome'], $res['success'], $res['reference']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/mpesa/b2c/v3/paymentrequest') && $r['OriginatorConversationID'] === 'OUR-REF-1');
    }

    /** @dataProvider refusals */
    public function test_a_clear_refusal_is_rejected($answer): void
    {
        $this->fakeAnswer($answer());
        $this->assertSame(MpesaB2CService::REJECTED, $this->send()['outcome']);
    }

    public function refusals(): array
    {
        return [
            'bad request' => [fn () => Http::response(['requestId' => 'x', 'errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid Amount'], 400)],
            'non-zero code' => [fn () => Http::response(['ResponseCode' => '1', 'ResponseDescription' => 'Rejected'], 200)],
        ];
    }

    /** One scenario per run: Http::fake stacks, so a second fake in the same test is never reached. @dataProvider maybeReached */
    public function test_anything_that_may_have_reached_mpesa_is_unknown($answer): void
    {
        $this->fakeAnswer($answer);
        $res = $this->send();
        $this->assertSame([MpesaB2CService::UNKNOWN, false, 'OUR-REF-1'], [$res['outcome'], $res['success'], $res['reference']]);
        $this->assertSame(1, $this->asked, 'the payment request did go out');
    }

    public function maybeReached(): array
    {
        return [
            'read timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds')],
            'server error' => [fn () => Http::response('upstream error', 503)],
            'garbled 200'  => [fn () => Http::response('<html>gateway</html>', 200)],
        ];
    }

    /** @dataProvider neverLeft */
    public function test_a_request_that_could_not_connect_is_not_sent(string $error): void
    {
        $this->fakeAnswer(fn () => throw new ConnectionException($error));
        $this->assertSame(MpesaB2CService::NOT_SENT, $this->send()['outcome']);
    }

    public function neverLeft(): array
    {
        return ['no connection' => ['cURL error 7: Failed to connect to api.safaricom.co.ke'], 'no host' => ['cURL error 6: Could not resolve host']];
    }

    public function test_no_access_token_means_nothing_was_sent(): void
    {
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/oauth/')) {
                throw new ConnectionException('cURL error 28: timed out');
            }
            return Http::response(['ResponseCode' => '0']);
        });
        $this->assertSame(MpesaB2CService::NOT_SENT, $this->send()['outcome']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'paymentrequest'));
    }
}
