<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Mail\EmailGuard;
use App\Services\UserEmailVerifyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

class UserEmailVerifyController extends Controller
{
    public $userEmailVerifyService;

    public function __construct()
    {
        $this->userEmailVerifyService = new UserEmailVerifyService;
    }

    /**
     * The link in the confirmation email. The click that confirms the account also signs the person in: they've
     * just proved the inbox is theirs, and sending them to a login form lost people. It only works once; after
     * that the same link leads to the login page.
     */
    public function emailVerified(Request $request, $token)
    {
        $user = $this->userEmailVerifyService->emailVerified($token);

        if (! $user) {
            $known = $this->userEmailVerifyService->getUserByToken($token);
            if (! $known || (int) $known->status !== USER_STATUS_ACTIVE) {
                return redirect()->route('login')->with('error', __('This confirmation link doesn\'t work. Sign in and we\'ll help you get a new one.'));
            }

            return Auth::id() === $known->id && $this->home($known)
                ? redirect()->route($this->home($known))
                : redirect()->route('login')->with('success', __('Your email is already confirmed. Sign in to continue.'));
        }

        // Someone else is signed in on this browser: confirm the account, but don't switch them.
        if (! $this->home($user) || (Auth::check() && Auth::id() !== $user->id)) {
            return redirect()->route('login')->with('success', __('Your email is confirmed. Sign in to continue.'));
        }

        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return redirect()->route($this->home($user))->with('success', __('Your email is confirmed. Welcome in!'));
    }

    /** Where the link takes the people who are asked to confirm; anyone else signs in as usual. */
    private function home(User $user): ?string
    {
        return [USER_ROLE_OWNER => 'owner.dashboard', USER_ROLE_AFFILIATE => 'affiliate.dashboard'][(int) $user->role] ?? null;
    }

    /** The old "check your email" page. Signing in no longer waits for the email, so it leads there. */
    public function emailVerify()
    {
        return redirect()->route('login')->with('success', __('Your account is open. Sign in to continue.'));
    }

    /** "Send the link again" for the signed-in person. Never shows them the link: that would prove nothing. */
    public function resend()
    {
        $user = Auth::user();
        if (! $this->userEmailVerifyService->needsConfirming($user)) {
            return back()->with('success', __('Your email is already confirmed.'));
        }
        if (EmailGuard::shouldSuppress($user->email)) {
            return back()->with('error', __('We can\'t deliver to :email. Change it in your profile and we\'ll send the link to the new address.', ['email' => $user->email]));
        }
        if (! RateLimiter::attempt('confirm-email:' . $user->id, 3, fn () => true, 600)) {
            return back()->with('error', __('We\'ve just sent it a few times. Check your spam folder, then try again in 10 minutes.'));
        }

        $this->userEmailVerifyService->send($user);

        return back()->with('success', __('Sent to :email. If it isn\'t there in a few minutes, check your spam folder.', ['email' => $user->email]));
    }
}
