<?php

namespace Tests\Feature\Payment;

use App\Services\Payment\MpesaStkService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Daraja OAuth token caching (2026-12-17). Every STK push / status query used to fetch a fresh token
 * first, doubling our traffic; Safaricom's Incapsula firewall then blocked us with an HTML page.
 */
class MpesaTokenCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'mpesa.environment' => 'sandbox', 'mpesa.mpesa_consumer_key' => 'ck', 'mpesa.mpesa_consumer_secret' => 'cs']);
        Cache::flush();
    }

    private function oauthCalls(): int
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), '/oauth/'))->count();
    }

    public function test_one_token_serves_many_requests(): void
    {
        Http::fake([
            '*/oauth/*'        => Http::response(['access_token' => 'tok-1', 'expires_in' => '3599']),
            '*/stkpushquery/*' => Http::response(['ResultCode' => '0']),
        ]);

        $svc = app(MpesaStkService::class);
        $svc->stkquery('ws_CO_A');
        $svc->stkquery('ws_CO_B');
        app(MpesaStkService::class)->stkquery('ws_CO_C'); // a new instance shares the cache

        $this->assertSame(1, $this->oauthCalls());
        Http::assertSent(fn ($req) => str_contains($req->url(), 'stkpushquery') && $req->hasHeader('Authorization', 'Bearer tok-1'));
    }

    public function test_a_rejected_token_is_refreshed_and_the_request_retried_once(): void
    {
        Cache::put(MpesaStkService::accessTokenCacheKey('https://sandbox.safaricom.co.ke', 'ck'), 'stale', 600);
        Http::fake([
            '*/oauth/*'        => Http::response(['access_token' => 'tok-new', 'expires_in' => '3599']),
            '*/stkpushquery/*' => Http::sequence()
                ->push(['errorCode' => '404.001.03', 'errorMessage' => 'Invalid Access Token'], 401)
                ->push(['ResultCode' => '0']),
        ]);

        $answer = json_decode((string) app(MpesaStkService::class)->stkquery('ws_CO_A'));

        $this->assertSame('0', (string) $answer->ResultCode);
        $this->assertSame(1, $this->oauthCalls());
        $this->assertSame('tok-new', Cache::get(MpesaStkService::accessTokenCacheKey('https://sandbox.safaricom.co.ke', 'ck')));
    }

    public function test_a_failed_token_fetch_is_never_cached(): void
    {
        Http::fake([
            '*/oauth/*'        => Http::sequence()->push(['error' => 'down'], 500)->push(['access_token' => 'tok-2', 'expires_in' => '3599']),
            '*/stkpushquery/*' => Http::response(['ResultCode' => '0']),
        ]);

        $svc = app(MpesaStkService::class);
        $svc->stkquery('ws_CO_A');
        $svc->stkquery('ws_CO_B');

        $this->assertSame(2, $this->oauthCalls()); // the failure didn't stick
        $this->assertSame('tok-2', Cache::get(MpesaStkService::accessTokenCacheKey('https://sandbox.safaricom.co.ke', 'ck')));
    }

    public function test_sandbox_production_and_rotated_keys_never_share_a_token(): void
    {
        $a = MpesaStkService::accessTokenCacheKey('https://sandbox.safaricom.co.ke', 'ck');
        $this->assertNotSame($a, MpesaStkService::accessTokenCacheKey('https://api.safaricom.co.ke', 'ck'));
        $this->assertNotSame($a, MpesaStkService::accessTokenCacheKey('https://sandbox.safaricom.co.ke', 'ck-rotated'));
    }

    public function test_a_firewall_page_reads_as_blocked_not_as_an_answer(): void
    {
        Http::fake([
            '*/oauth/*'        => Http::response(['access_token' => 't']),
            '*/stkpushquery/*' => Http::response('<html><body><iframe src="/_Incapsula_Resource"></iframe></body></html>', 200),
        ]);

        $status = app(\App\Services\Payment\Status\MpesaStkStatusChecker::class)->check('ws_CO_A');

        $this->assertTrue($status->isBlocked());
        $this->assertTrue($status->isOpen()); // never paid, never failed: nothing is changed on it
    }
}
