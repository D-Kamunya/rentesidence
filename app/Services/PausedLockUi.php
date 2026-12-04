<?php

namespace App\Services;

use App\Http\Middleware\EnforceOwnerStanding;
use Illuminate\Support\Facades\Route;

/**
 * The paused account's BUTTONS, so an owner never fills in a form only to be refused on submit.
 *
 * EnforceOwnerStanding is the real guard (server side). This mirrors it in the browser for a paused
 * owner (owner/partials/paused-lock): every form that posts to a route the middleware would refuse is
 * greyed out and its submit shows the paused message instead. The list is computed from the routes
 * themselves, so a feature added later locks automatically — same allow-list philosophy.
 *
 * Opening a create page or modal isn't a write, so those entry points are listed here by name.
 * Anything else can opt in with a `data-paused-lock` attribute.
 */
class PausedLockUi
{
    /** GET pages whose only purpose is to create something new. */
    public const ENTRY_ROUTES = [
        'owner.property.add', 'owner.tenant.create', 'owner.tenant.import.index', 'owner.tenant.transfer',
        'owner.listing.create', 'owner.products.create',
        'owner.financing.apply', 'owner.financing.self-finance',
    ];

    /** Modals that only create something new. */
    public const ENTRY_MODALS = ['#addUnitModal', '#sendAgreementModal'];

    private static ?array $patterns = null; // routes don't change within a process

    /** @return array{forms: string[], entries: string[], modals: string[]} JS regex sources, matched against a URL path. */
    public static function config(): array
    {
        if (self::$patterns === null) {
            $forms = $entries = [];
            foreach (Route::getRoutes() as $route) {
                $name = $route->getName();
                if (in_array($name, self::ENTRY_ROUTES, true)) {
                    $entries[] = self::pathRegex($route->uri());
                    continue;
                }
                $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);
                $middleware = array_filter((array) ($route->getAction('middleware') ?? []), 'is_string');
                if ($writes && in_array('owner.standing', $middleware, true) && ! EnforceOwnerStanding::allowed($name)) {
                    $forms[] = self::pathRegex($route->uri());
                }
            }
            self::$patterns = ['forms' => array_values(array_unique($forms)), 'entries' => $entries];
        }

        return self::$patterns + ['modals' => self::ENTRY_MODALS];
    }

    /** "owner/property/unit/{id}" → "(?:^|/)owner/property/unit/[^/]+/?$" (tolerates a sub-folder install). */
    public static function pathRegex(string $uri): string
    {
        $parts = preg_split('/(\{[^}]+\})/', trim($uri, '/'), -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{[^}]+\}$/', $part)) {
                $out .= str_ends_with($part, '?}') ? '[^/]*' : '[^/]+';
            } else {
                $out .= preg_replace('/[.*+?^${}()|[\]\\\\]/', '\\\\$0', $part);
            }
        }

        return '(?:^|/)' . $out . '/?$';
    }
}
