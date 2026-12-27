<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Auth\ResetsPasswords;

class ResetPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset requests
    | and uses a simple trait to include this behavior. You're free to
    | explore this trait and override any methods you wish to tweak.
    |
    */

    use ResetsPasswords {
        resetPassword as private setNewPassword;
    }

    /**
     * The reset link reached their inbox, so it also confirms the email. Otherwise a person who never confirmed
     * is signed in by the reset once, then locked out the next time.
     */
    protected function resetPassword($user, $password)
    {
        $this->setNewPassword($user, $password);
        app(\App\Services\UserEmailVerifyService::class)->confirm($user);
        // The reset signs them in: record it, so the account counts as used (an owner may correct only an account
        // nobody ever used, AccountClaimService::isNeverUsedAccountOf).
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
    }

    /**
     * Where to redirect users after resetting their password.
     *
     * @var string
     */
    protected $redirectTo = RouteServiceProvider::HOME;
}
