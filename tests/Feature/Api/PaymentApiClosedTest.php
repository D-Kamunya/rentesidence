<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The inherited mobile-app checkout/verify API was closed 2026-12-26: no app used it, it skipped
 * transaction-mode routing (the platform's cut) and every web double-payment guard, and verify crashed
 * for every gateway. Every payment now goes through the web checkout. The gateway callbacks stay.
 */
class PaymentApiClosedTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public function closedRoutes(): array
    {
        return [
            'rent checkout'          => ['POST', 'api/payment'],
            'rent verify (get)'      => ['GET', 'api/payment-verify'],
            'rent verify (post)'     => ['POST', 'api/payment-verify'],
            'plan checkout'          => ['POST', 'api/payment-subscription'],
            'plan verify (get)'      => ['GET', 'api/payment-subscription/verify'],
            'plan verify (post)'     => ['POST', 'api/payment-subscription/verify'],
        ];
    }

    /** @dataProvider closedRoutes */
    public function test_the_mobile_payment_api_is_gone(string $method, string $uri): void
    {
        $this->call($method, '/' . $uri, ['id' => 1, 'payment_id' => 'x'])->assertNotFound();
    }

    public function test_the_gateway_callbacks_are_still_routed(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri()->all();

        foreach (['api/payment/confirm', 'api/v1/b2c/result', 'api/v1/b2c/timeout'] as $uri) {
            $this->assertContains($uri, $uris, "{$uri} must stay: M-Pesa posts to it");
        }
    }
}
