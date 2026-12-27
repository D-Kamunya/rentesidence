<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Services\UserEmailVerifyService;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = RouteServiceProvider::HOME;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }

    /**
     * After logout, drop the user on the login screen (not the marketing home page) so they can
     * sign straight back in. Overrides AuthenticatesUsers::logout()'s default redirect('/').
     */
    protected function loggedOut(\Illuminate\Http\Request $request)
    {
        return redirect()->route('login');
    }

    public function login(LoginRequest $request)
    {
        // The one box takes an email or a phone number. A phone is matched however it's spelled
        // (0712…, +254712…, with spaces), and must belong to exactly one live account.
        $login = trim((string) $request->input('email'));
        if (! filter_var($login, FILTER_VALIDATE_EMAIL) && \App\Support\PhoneNumber::looksLikePhone($login)) {
            $ids = \App\Support\PhoneNumber::userIds($login);
            if (count($ids) > 1) {
                return redirect("login")->with('error', __('That phone number is on more than one account. Please sign in with your email.'));
            }
            $remember = request('remember');
            if (count($ids) !== 1 || ! Auth::attempt(['id' => $ids[0], 'password' => $request->input('password')], $remember)) {
                return redirect("login")->with('error', __('Email or password is incorrect'));
            }

            return $this->afterSignIn(Auth::user());
        }

        $field = 'email';
        $request->merge([$field => $login]);

        $credentials = $request->only($field, 'password');

        $remember = request('remember');
        if (!Auth::attempt($credentials, $remember)) {
            return redirect("login")->with('error',  __('Email or password is incorrect'));
        }

        return $this->afterSignIn(Auth::user());
    }

    /**
     * The checks and landing after a successful sign-in, for the account that actually signed in (it used
     * to be looked up again BY EMAIL, so a phone sign-in found nobody and ended in "something went wrong").
     */
    private function afterSignIn(?User $user)
    {
        if (app(UserEmailVerifyService::class)->neverOpened($user)) {
            app(UserEmailVerifyService::class)->open($user); // confirming the email no longer comes before signing in
        }
        if (isset($user) && ($user->status == USER_STATUS_INACTIVE)) {
            Auth::logout();
            return redirect("login")->with('error', __('Your account is inactive. Please contact with admin'));
        } elseif (isset($user) && ($user->status == USER_STATUS_DELETED)) {
            Auth::logout();
            return redirect("login")->with('error', __('Your account has been deleted.'));
        } elseif (isset($user) && ($user->status == USER_STATUS_ACTIVE)) {
            // Stamp the sign-in (used to target credential re-sends at tenants who never logged in).
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            if (isset($user) && $user->role == USER_ROLE_OWNER) {
                return $this->landing($user, 'owner.dashboard');
            } elseif (isset($user) && ($user->role == USER_ROLE_TENANT)) {
                $user->ensureStandaloneTenancy(); // the account is theirs even with no live tenancy row
                if ($user->canSignInAsTenant()) {
                    // Signed in from a listing's "Sign in to apply": back to that listing, form open. Only a listing
                    // page of ours (HouseHuntController::APPLY_RETURN_PATH), never any other URL.
                    $intended = (string) session()->pull('url.intended');
                    $path     = (string) parse_url($intended, PHP_URL_PATH);
                    if ($intended !== '' && str_starts_with($intended, url('/') . '/')
                        && preg_match(\App\Http\Controllers\Listing\HouseHuntController::APPLY_RETURN_PATH, $path)
                        && preg_match('#^' . preg_quote(url($path), '#') . '(\?apply=\d+)?$#', $intended)) {
                        return redirect()->to($intended);
                    }
                    return redirect()->route('tenant.dashboard');
                } else {
                    Auth::logout();
                    return redirect("login")->with('error', __('Your account is inactive. Please contact with admin'));
                }
            } elseif (isset($user) && ($user->role == USER_ROLE_MAINTAINER)) {
                return redirect()->route('maintainer.dashboard');
            } elseif (isset($user) && ($user->role == USER_ROLE_ADMIN)) {
                return redirect()->route('admin.dashboard');
            } elseif (isset($user) && ($user->role == USER_ROLE_AFFILIATE)) {
                return $this->landing($user, 'affiliate.dashboard');
            } elseif (isset($user) && ($user->role == USER_ROLE_FINANCE_PARTNER)) {
                return redirect()->route('finance-partner.dashboard');
            } else {
                Auth::logout();
                return redirect("login")->with('error', __(SOMETHING_WENT_WRONG));
            }
        } else {
            Auth::logout();
            return redirect("login")->with('error', __(SOMETHING_WENT_WRONG));
        }
    }

    /**
     * Where a sign-in lands: the dashboard, unless they were on their way to one of OUR email links: the
     * next-step link, or a support thread of their own. Deliberately an allow-list, not redirect()->intended():
     * any other page they were bounced from keeps today's behaviour.
     */
    private function landing(User $user, string $dashboard)
    {
        $intended = (string) session()->pull('url.intended');

        $ownThread = preg_match('#^' . preg_quote(url('/support'), '#') . '/(\d+)$#', $intended, $m)
            && \App\Models\SupportTicket::whereKey($m[1])->where('requester_user_id', $user->id)->exists();

        return $ownThread || $intended === route('next-step')
            ? redirect()->to($intended)
            : redirect()->route($dashboard);
    }
}
