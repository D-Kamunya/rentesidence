<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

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
        $field = 'email';
        if (filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
            $field = 'email';
        } elseif (is_numeric($request->input('email'))) {
            $field = 'contact_number';
        }

        $request->merge([$field => $request->input('email')]);

        $credentials = $request->only($field, 'password');

        $remember = request('remember');
        if (!Auth::attempt($credentials, $remember)) {
            return redirect("login")->with('error',  __('Email or password is incorrect'));
        }

        $user = User::where('email', $request->email)->first();
        if (isset($user) && ($user->status == USER_STATUS_UNVERIFIED && $user->role != USER_ROLE_ADMIN)) {
            if (getOption('email_verification_status', 0) == 1) {
                if (is_null($user->verify_token)) {
                    $user->verify_token = str_replace('-', '', Str::uuid()->toString());
                    $user->save();
                }
                $token = $user->verify_token;
                Auth::logout();
                return redirect()->route('user.email.verify', $token)->with('error', __('Verify Your Account'));
            } else {
                $user->status = USER_STATUS_ACTIVE;
                $user->email_verified_at = Carbon::now()->format("Y-m-d H:i:s");
                $user->save();
            }
        } elseif (isset($user) && ($user->status == USER_STATUS_INACTIVE)) {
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
                if (!is_null($user->tenant->property_id) && !is_null($user->tenant->property_id)) {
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
