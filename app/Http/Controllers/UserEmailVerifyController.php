<?php

namespace App\Http\Controllers;

use App\Models\EmailTemplate;
use App\Services\SmsMail\MailService;
use App\Services\UserEmailVerifyService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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

    /** Dashboard for the accounts that open by confirming an email; anyone else signs in as usual. */
    private function home(User $user): ?string
    {
        return [USER_ROLE_OWNER => 'owner.dashboard', USER_ROLE_AFFILIATE => 'affiliate.dashboard'][(int) $user->role] ?? null;
    }

    public function emailVerify($token)
    {
        $user = $this->userEmailVerifyService->getUserByToken($token);

        if (!is_null($user)) {
            if ($user->status == USER_STATUS_ACTIVE) {
                return redirect()->route('login');
            }
        } else {
            return redirect()->route('login')->with('error', __(SOMETHING_WENT_WRONG));
        }
        // Mask the email a little so the token URL alone doesn't fully reveal it, while still
        // telling the signer-up where to look.
        $email = $user->email;
        $maskedEmail = $email;
        if (str_contains($email, '@')) {
            [$name, $domain] = explode('@', $email, 2);
            $maskedEmail = (mb_strlen($name) <= 2 ? mb_substr($name, 0, 1) : mb_substr($name, 0, 2)) . '***@' . $domain;
        }

        return view('auth.verify', compact('token', 'maskedEmail'));
    }

    public function emailVerifyResend($token)
    {
        $user = $this->userEmailVerifyService->getUserByToken($token);

        if (getOption('email_verification_status', 0) == 1) {
            if ($user) {
                $subject = __('Resent Account Verification') . ' ' . getOption('app_name');
                $message = __('Please verify your account');
                $emails = [$user->email];
                $ownerUserId = $user->role == USER_ROLE_OWNER ? $user->id : $user->owner_user_id;

                $mailService = new MailService;
                $template = EmailTemplate::where('owner_user_id', $ownerUserId)->where('category', EMAIL_TEMPLATE_EMAIL_VERIFY)->where('status', ACTIVE)->first();
                if ($template) {
                    $customizedFieldsArray = [
                        '{{user_name}}' => $user->name,
                        '{{verify_link}}' => route('user.email.verified', $user->verify_token),
                        '{{otp}}' => $user->otp,
                        '{{app_name}}' => getOption('app_name'),
                    ];
                    $content = getEmailTemplate($template->body, $customizedFieldsArray);
                    $mailService->sendCustomizeMail($emails, $template->subject, $content);
                } else {
                    $mailService->sendUserEmailVerificationMail($emails, $subject, $message, $user, $ownerUserId);
                }

                return redirect()->route('login')->with('success', __(SENT_SUCCESSFULLY));
            }
        } else {
            return redirect()->route('login')->with('error', __(SOMETHING_WENT_WRONG));
        }
    }
}
