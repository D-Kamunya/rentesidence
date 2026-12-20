<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A closed account (users.status deactivated or deleted, e.g. "delete my account") is signed out on its next
 * request, however it got signed in. The login form refuses these accounts, but a password reset, a remembered
 * browser or a session already open didn't go through it. (Admin suspensions of owners and affiliates are a
 * separate flag with their own page: CheckOwnerActive, Affiliate.)
 */
class EnsureAccountOpen
{
    public function handle(Request $request, Closure $next)
    {
        $status = $request->user()?->status;

        if ($status !== null && in_array((int) $status, [USER_STATUS_INACTIVE, USER_STATUS_DELETED], true)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = (int) $status === USER_STATUS_DELETED
                ? __('This account has been closed. Contact us if you need it back.')
                : __('Your account is inactive. Please contact with admin');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 401)
                : redirect()->route('login')->with('error', $message);
        }

        return $next($request);
    }
}
