<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Pages whose address is itself a key: a tenant's pay link or scan-to-pay QR (opens the invoice,
 * triggers M-Pesa prompts, downloads the receipt), a password-reset or email-confirm link, a demo
 * invite, a free-plan activation, an owner's vacancy link, an agreement verification code.
 *
 * Anything that reads the address must stay off these pages: third-party scripts (the Meta Pixel
 * sends the full address AND the previous page's address to Meta), and the referrer the browser
 * hands the next page. Found 2026-12-26: the pixel was sending pay-link and password-reset tokens.
 * Public share codes (p/{code}, r/{code}, invite/{code}) are meant to travel and are not listed.
 */
final class SecretUrl
{
    /** A route parameter with one of these names makes the address a key. */
    private const PARAMS = ['token'];

    /** Paths whose address is a key but whose parameter has another name. */
    private const PATHS = ['agreement/verify', 'agreement/verify/*'];

    /** Signed or token links carried in the query string. */
    private const QUERY = ['token', 'signature'];

    public static function is(?Request $request = null): bool
    {
        $request ??= request();

        $route = $request->route();
        if (is_object($route) && array_intersect($route->parameterNames(), self::PARAMS)) {
            return true;
        }
        if ($request->is(...self::PATHS)) {
            return true;
        }
        foreach (self::QUERY as $key) {
            if ($request->query->has($key)) {
                return true;
            }
        }

        return false;
    }
}
