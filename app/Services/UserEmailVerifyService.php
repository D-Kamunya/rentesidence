<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

class UserEmailVerifyService
{
    /** The account this click confirmed, or null when the link is unknown or was already used. */
    public function emailVerified($token): ?User
    {
        $user = $this->getUserByToken($token);

        return $user && $this->confirm($user) ? $user : null;
    }

    /**
     * Confirm an UNCONFIRMED account; true only for the call that did it. Any other status is left alone, so an
     * old link can't reopen a suspended account, and a used link can't sign anyone in again.
     */
    public function confirm(User $user): bool
    {
        $confirmed = User::whereKey($user->id)->where('status', USER_STATUS_UNVERIFIED)
            ->update(['status' => USER_STATUS_ACTIVE, 'email_verified_at' => now()]) === 1;
        if ($confirmed) {
            $user->refresh();
        }

        return $confirmed;
    }

    /** Is this account locked until its email is confirmed? (With confirmation switched off, signing in activates it.) */
    public function isWaiting(?User $user): bool
    {
        return $user && (int) $user->status === USER_STATUS_UNVERIFIED && getOption('email_verification_status', 0) == ACTIVE;
    }

    /** The link that confirms this account. */
    public function link(User $user): string
    {
        if (! $user->verify_token) {
            $user->forceFill(['verify_token' => str_replace('-', '', Str::uuid()->toString())])->save();
        }

        return route('user.email.verified', $user->verify_token);
    }

    public function getUserByToken($token): ?User
    {
        return $token ? User::where('verify_token', $token)->first() : null;
    }
}
