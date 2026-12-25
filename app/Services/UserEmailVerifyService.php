<?php

namespace App\Services;

use App\Models\EmailTemplate;
use App\Models\User;
use App\Services\SmsMail\MailService;
use Illuminate\Support\Str;

/**
 * Email confirmation for owners and affiliates. It never blocks signing in: a new account is open at once,
 * and until the email is confirmed the only thing held back is taking money out (needsConfirming()).
 *
 * "Unconfirmed" = email_verified_at is empty. USER_STATUS_UNVERIFIED is the older, blocking way of saying it:
 * nothing creates it any more, and accounts still in it open on their next sign-in (open()).
 * Admin setting: Email Verify Status. Off = nobody is asked, and new accounts count as confirmed.
 */
class UserEmailVerifyService
{
    /** Are people asked to confirm? Only when we can actually email them the link. */
    public static function isOn(): bool
    {
        return getOption('send_email_status', 0) == ACTIVE && getOption('email_verification_status', 0) == ACTIVE;
    }

    /** How a new owner or affiliate account starts: open, and unconfirmed while confirmation is on. */
    public static function newAccount(): array
    {
        return ['status' => USER_STATUS_ACTIVE, 'email_verified_at' => self::isOn() ? null : now()];
    }

    /** Is money held back until this person confirms their email? */
    public function needsConfirming(?User $user): bool
    {
        return $user && self::isOn() && ! $user->email_verified_at
            && in_array((int) $user->role, [USER_ROLE_OWNER, USER_ROLE_AFFILIATE], true);
    }

    /** What a withdrawal is refused with until then. */
    public function withdrawalMessage(User $user): string
    {
        return __('Confirm your email before you withdraw. We sent a link to :email; you can send it again from your dashboard.', ['email' => $user->email]);
    }

    /** Signed up under the old rules and was never let in. */
    public function neverOpened(?User $user): bool
    {
        return $user && (int) $user->status === USER_STATUS_UNVERIFIED;
    }

    /** Let such an account in. Knowing the password doesn't prove the inbox, so the email stays unconfirmed. */
    public function open(User $user): void
    {
        User::whereKey($user->id)->where('status', USER_STATUS_UNVERIFIED)->update(self::newAccount());
        $user->refresh();
    }

    /** The account this click confirmed, or null when the link is unknown or was already used. */
    public function emailVerified($token): ?User
    {
        $user = $this->getUserByToken($token);

        return $user && $this->confirm($user) ? $user : null;
    }

    /**
     * Confirm an unconfirmed account; true only for the call that did it. A suspended or closed account is left
     * alone, so an old link can't reopen it, and a used link can't sign anyone in again.
     */
    public function confirm(User $user): bool
    {
        $confirmed = User::whereKey($user->id)
            ->where(fn ($q) => $q->where('status', USER_STATUS_UNVERIFIED)
                ->orWhere(fn ($q) => $q->where('status', USER_STATUS_ACTIVE)->whereNull('email_verified_at')))
            ->update(['status' => USER_STATUS_ACTIVE, 'email_verified_at' => now()]) === 1;
        if ($confirmed) {
            $user->refresh();
            // A website-signed-up landlord: send the tenant logins held until now + the welcome SMS.
            app(TenantLoginHold::class)->emailConfirmed($user);
        }

        return $confirmed;
    }

    /** The link that confirms this account. It only ever goes out by email: whoever has it can confirm. */
    public function link(User $user): string
    {
        if (! $user->verify_token) {
            $user->forceFill(['verify_token' => self::newToken()])->save();
        }

        return route('user.email.verified', $user->verify_token);
    }

    public static function newToken(): string
    {
        return str_replace('-', '', Str::uuid()->toString());
    }

    /** Email the link to the address on the account now. Does nothing for anyone who needn't confirm. */
    public function send(?User $user): void
    {
        if (! $this->needsConfirming($user)) {
            return;
        }

        $link     = $this->link($user);
        $template = EmailTemplate::where('owner_user_id', $user->id)->where('category', EMAIL_TEMPLATE_EMAIL_VERIFY)->where('status', ACTIVE)->first();
        if ($template) {
            MailService::sendCustomizeMail([$user->email], $template->subject, getEmailTemplate($template->body, [
                '{{user_name}}'   => $user->name,
                '{{verify_link}}' => $link,
                '{{otp}}'         => $user->otp,
                '{{app_name}}'    => getOption('app_name'),
            ]));
            return;
        }

        MailService::sendUserEmailVerificationMail([$user->email],
            __('Confirm your email for :app', ['app' => getOption('app_name') ?: 'Centresidence']),
            __('Your account is open. Please confirm this is your email address, so your receipts and password resets reach you. You\'ll need it confirmed before you can withdraw money.'),
            $user, $user->id);
    }

    public function getUserByToken($token): ?User
    {
        return $token ? User::where('verify_token', $token)->first() : null;
    }
}
