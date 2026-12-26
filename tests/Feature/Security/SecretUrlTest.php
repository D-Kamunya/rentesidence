<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\SecurityHeaders;
use App\Support\SecretUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

/**
 * A page whose address is a key (pay link, password reset, …) never loads the Meta Pixel, and hands
 * no referrer to the next page. Found 2026-12-26: the pixel was sending those addresses to Meta.
 */
class SecretUrlTest extends TestCase
{
    /** Build a request on the live host and let the real router resolve its route. */
    private function on(string $path): Request
    {
        $request = Request::create('https://centresidence.com' . $path);
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        return $request;
    }

    private function pixel(string $path): string
    {
        $this->on($path);

        return view('common.partials.meta-pixel')->render();
    }

    private function referrerPolicy(string $path): string
    {
        $request = $this->on($path);

        return (new SecurityHeaders())->handle($request, fn () => new Response('ok'))->headers->get('Referrer-Policy');
    }

    /** @return array<string, array{0: string}> */
    public function secretPages(): array
    {
        return [
            'tenant pay link'      => ['/pay/invoice/abcdef123456'],
            'pay link receipt'     => ['/pay/invoice/abcdef123456/receipt'],
            'scan-to-pay QR'       => ['/rent/pay/abcdef123456'],
            'password reset'       => ['/password/reset/abcdef123456'],
            'email confirm'        => ['/user/email/verify/abcdef123456'],
            'agreement check'      => ['/agreement/verify/AB12CD'],
            'signed link (query)'  => ['/blog?signature=abc'],
        ];
    }

    /** @dataProvider secretPages */
    public function test_a_page_whose_address_is_a_key_never_loads_the_pixel_or_hands_on_a_referrer(string $path): void
    {
        $this->assertTrue(SecretUrl::is($this->on($path)), $path);
        $this->assertStringNotContainsString('fbq(', $this->pixel($path));
        $this->assertSame('no-referrer', $this->referrerPolicy($path));
    }

    public function test_public_pages_keep_the_pixel_and_the_normal_referrer_policy(): void
    {
        foreach (['/', '/blog', '/terms-conditions', '/invite/AB12'] as $path) {
            $this->assertFalse(SecretUrl::is($this->on($path)), $path);
            $this->assertStringContainsString('fbq(', $this->pixel($path), $path);
            $this->assertSame('strict-origin-when-cross-origin', $this->referrerPolicy($path), $path);
        }
    }
}
