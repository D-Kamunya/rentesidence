<?php

namespace App\Services;

use App\Jobs\SendTenantCredentialsJob;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Until a website-signed-up landlord confirms their email (or an admin checks them), the system sends
 * login details to their first few tenants only (unconfirmed_owner_login_sends, default 5). Without this,
 * a made-up account could make us email and text strangers from our own domain. The rest are HELD, not
 * lost: the owner sees how many wait, and they go out by themselves the moment the owner confirms their
 * email or is checked (user, 2026-12-25: legitimate people must never be stuck because of the guard).
 *
 * Only while email confirmation is switched on (otherwise there'd be nothing quick the owner could do).
 * The free welcome SMS waits for the confirmation in the same way (grantFreeWelcomeSms is idempotent).
 */
class TenantLoginHold
{
    private ?bool $hasColumns = null;

    private function hasColumns(): bool
    {
        return $this->hasColumns ??= Schema::hasColumn('users', 'credentials_held_at')
            && Schema::hasTable('owners') && Schema::hasColumn('owners', 'signup_source');
    }

    /** Does the guard apply to this landlord right now? */
    public function applies(int $ownerUserId): bool
    {
        if (! $this->hasColumns() || $ownerUserId <= 0 || ! UserEmailVerifyService::isOn()) {
            return false;
        }
        $owner = Owner::where('user_id', $ownerUserId)->first(['signup_source', 'public_verified_at']);
        if (! $owner || $owner->signup_source !== 'self' || $owner->public_verified_at !== null) {
            return false;
        }

        return User::whereKey($ownerUserId)->whereNull('email_verified_at')->exists();
    }

    public function limit(): int
    {
        return max(0, (int) getOption('unconfirmed_owner_login_sends', 5));
    }

    /**
     * Should this tenant's login be held? The landlord's first N tenants (by when they were added) still
     * get theirs, so trying the system out works as normal.
     */
    public function shouldHold(int $ownerUserId, int $tenantUserId): bool
    {
        if (! $this->applies($ownerUserId)) {
            return false;
        }
        $position = User::where('owner_user_id', $ownerUserId)->where('role', USER_ROLE_TENANT)
            ->where('id', '<=', $tenantUserId)->count();

        return $position > $this->limit();
    }

    public function hold(int $tenantUserId): void
    {
        User::whereKey($tenantUserId)->update(['credentials_held_at' => now()]);
    }

    public function heldCount(int $ownerUserId): int
    {
        if (! $this->hasColumns()) {
            return 0;
        }

        return User::where('owner_user_id', $ownerUserId)->where('role', USER_ROLE_TENANT)
            ->whereNotNull('credentials_held_at')->count();
    }

    /** Is THIS tenant's login held? Scoped to the landlord, so another owner's tenant always reads "no". */
    public function isHeld(int $tenantUserId, int $ownerUserId): bool
    {
        if (! $this->hasColumns()) {
            return false;
        }

        return User::whereKey($tenantUserId)->where('owner_user_id', $ownerUserId)->where('role', USER_ROLE_TENANT)
            ->whereNotNull('credentials_held_at')->exists();
    }

    /**
     * Send every held login for this landlord now: a fresh password each (the held one was never sent),
     * same message as Resend login. A tenant who meanwhile got in some other way is just un-flagged.
     */
    public function release(int $ownerUserId): int
    {
        if (! $this->hasColumns()) {
            return 0;
        }
        $sent = 0;
        $held = User::where('owner_user_id', $ownerUserId)->where('role', USER_ROLE_TENANT)
            ->whereNotNull('credentials_held_at')->get();
        foreach ($held as $user) {
            // Claim the row first so two releases at once can't both send.
            if (User::whereKey($user->id)->whereNotNull('credentials_held_at')->update(['credentials_held_at' => null]) !== 1) {
                continue;
            }
            if ((int) $user->must_change_password !== 1 || (empty($user->email) && empty($user->contact_number))) {
                continue;
            }
            $plain = Str::random(10);
            User::whereKey($user->id)->update(['password' => Hash::make($plain)]);
            SendTenantCredentialsJob::dispatch($user->id, $plain, 'both');
            $sent++;
        }

        return $sent;
    }

    /** The landlord just confirmed their email: send what was held, and give the welcome SMS now. */
    public function emailConfirmed(User $user): void
    {
        if ((int) $user->role !== USER_ROLE_OWNER || ! $this->hasColumns()) {
            return;
        }
        try {
            $this->release((int) $user->id);
            if (Owner::where('user_id', $user->id)->where('signup_source', 'self')->exists()) {
                grantFreeWelcomeSms($user->id);
            }
        } catch (\Throwable $e) {
            Log::warning('TenantLoginHold::emailConfirmed failed: ' . $e->getMessage());
        }
    }
}
