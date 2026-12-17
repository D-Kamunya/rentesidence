<?php

namespace Tests\Feature\Payment;

use App\Models\SystemIncident;
use App\Services\Payment\MpesaStkService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Payment-channel health on System Health (user request 2026-12-17): a blocked, unreachable,
 * erroring or credential-refusing provider opens ONE incident per channel + operation; repeats fold
 * into it and escalate; the next success resolves it. Business refusals are not channel failures.
 */
class PaymentChannelHealthTest extends TestCase
{
    private const FIREWALL_PAGE = '<html><body><iframe src="/_Incapsula_Resource?CWUDNSAI=23"></iframe></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.ch_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'ch_sqlite', 'cache.default' => 'array', 'mpesa.environment' => 'sandbox',
            'mpesa.mpesa_consumer_key' => 'ck', 'mpesa.mpesa_consumer_secret' => 'cs']);
        DB::purge('ch_sqlite');
        \Illuminate\Support\Facades\Schema::create('settings', fn ($t) => [$t->id(), $t->string('option_key')->nullable(), $t->text('option_value')->nullable(), $t->timestamps()]);
        (require base_path('database/migrations/2026_09_21_000002_create_system_incidents_table.php'))->up();
        Cache::flush();
    }

    private function query(): void
    {
        try {
            app(MpesaStkService::class)->stkquery('ws_CO_A');
        } catch (\Throwable $e) {
        }
    }

    private function incidents()
    {
        return SystemIncident::where('type', SystemIncident::TYPE_PAYMENT_CHANNEL)->get();
    }

    public function test_a_firewall_block_opens_one_incident_that_counts_repeats_and_escalates(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/stkpushquery/*' => Http::response(self::FIREWALL_PAGE, 200)]);

        for ($i = 0; $i < 10; $i++) {
            $this->query();
        }

        $this->assertCount(1, $this->incidents());
        $inc = $this->incidents()->first();
        $this->assertSame('M-Pesa status checks failing', $inc->title);
        $this->assertStringContainsString('firewall', $inc->message);
        $this->assertSame(10, (int) $inc->occurrences);
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $inc->severity); // status checks escalate at 10
    }

    public function test_payment_prompts_failing_escalate_sooner(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/stkpush/*' => Http::response(['errorMessage' => 'Service unavailable'], 503)]);
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm']);

        for ($i = 0; $i < 3; $i++) {
            try {
                app(MpesaStkService::class)->MpesaRequest('https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest', []);
            } catch (\Throwable $e) {
            }
        }

        $inc = $this->incidents()->first();
        $this->assertSame('M-Pesa payment prompts failing', $inc->title);
        $this->assertSame(SystemIncident::SEVERITY_CRITICAL, $inc->severity); // tenants can't pay: critical at 3
    }

    public function test_the_next_success_resolves_it_automatically(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/stkpushquery/*' => Http::sequence()
            ->push(self::FIREWALL_PAGE, 200)->push(['ResultCode' => '0'])]);

        $this->query();
        $this->assertSame(SystemIncident::STATUS_OPEN, $this->incidents()->first()->status);

        $this->query();
        $inc = $this->incidents()->first();
        $this->assertSame(SystemIncident::STATUS_RESOLVED, $inc->status);
        $this->assertStringContainsString('Recovered automatically', $inc->message);
    }

    public function test_an_unreachable_provider_is_reported_and_the_error_still_surfaces(): void
    {
        Http::fake(['*/oauth/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out')]);

        $thrown = false;
        try {
            app(MpesaStkService::class)->stkquery('ws_CO_A');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
        $this->assertSame('M-Pesa sign-in failing', $this->incidents()->first()->title);
        $this->assertStringContainsString('cannot be reached', $this->incidents()->first()->message);
    }

    public function test_refused_credentials_are_reported_as_sign_in_failing(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['errorMessage' => 'Invalid credentials'], 400), '*/stkpushquery/*' => Http::response(['ResultCode' => '0'])]);

        $this->query();

        $this->assertSame('M-Pesa sign-in failing', $this->incidents()->first()->title);
        $this->assertStringContainsString('credentials', $this->incidents()->first()->message);
    }

    public function test_a_business_refusal_or_still_processing_is_not_a_channel_failure(): void
    {
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/stkpushquery/*' => Http::sequence()
            ->push(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], 500)
            ->push(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid CheckoutRequestID'], 400)]);

        $this->query();
        $this->query();

        $this->assertCount(0, $this->incidents());
    }
}
