<?php

namespace App\Services;

use App\Models\Owner;
use App\Models\SystemIncident;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * "Checked before going public" (user, 2026-12-25). An owner who signs up on the website can use the
 * whole system at once, privately. Their homes appear in PUBLIC places (House Hunt, their storefront and
 * QR pages, applications, vacancy alerts, instant booking) only after an admin has checked them, because a
 * made-up landlord listing made-up homes under our name is the real risk of open sign-up.
 *
 * Owners an admin, affiliate or invite created were vetted by a person, so they count as checked from the
 * start (Owner::booted). Everyone on the system before this existed was marked checked by the migration.
 *
 * So that nobody legitimate waits because an admin forgot: the sign-up bell links to the queue, the admin
 * menu carries the count, a System Health warning opens once someone waits past owner_public_check_warn_hours
 * (default 4) and goes critical, which texts the admin, past owner_public_check_alert_hours (default 24). It
 * resolves itself when the queue is empty. Switching the check off releases everyone waiting.
 */
class OwnerPublicCheck
{
    public const INCIDENT_KEY = 'owner_public_check';

    private ?bool $hasColumns = null;

    /** Schema guard (the migration may not have run yet): without the columns, everyone is public, as before. */
    public function hasColumns(): bool
    {
        return $this->hasColumns ??= Schema::hasTable('owners') && Schema::hasColumn('owners', 'public_verified_at');
    }

    public function enabled(): bool
    {
        return (int) getOption('owner_public_check', 1) === 1;
    }

    /** Owner user ids whose homes stay private, as a subquery (null when the columns don't exist). */
    public function hiddenOwnerUserIds()
    {
        if (! $this->hasColumns()) {
            return null;
        }

        return DB::table('owners')->select('user_id')->whereNull('public_verified_at');
    }

    /** Keep a property_units query to units whose owner may appear publicly. */
    public function whereUnitsPublic($q)
    {
        $hidden = $this->hiddenOwnerUserIds();
        if ($hidden === null) {
            return $q;
        }

        return $q->whereNotIn('property_units.property_id', DB::table('properties')->select('id')->whereIn('owner_user_id', $hidden));
    }

    public function isPublic(int $ownerUserId): bool
    {
        if (! $this->hasColumns() || $ownerUserId <= 0) {
            return true;
        }

        return ! DB::table('owners')->where('user_id', $ownerUserId)->whereNull('public_verified_at')->exists();
    }

    /** Called by the website sign-up: mark the owner self-signed, waiting for the check if it's on. */
    public function startSelfSignup(Owner $owner): void
    {
        if (! $this->hasColumns()) {
            return;
        }
        $owner->signup_source = 'self';
        $owner->public_verified_at = $this->enabled() ? null : now();
    }

    /** Waiting owners, oldest first, with their user. */
    public function pending()
    {
        if (! $this->hasColumns()) {
            return collect();
        }

        return Owner::with('user')->whereNull('public_verified_at')
            ->whereHas('user', fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('created_at')->get();
    }

    public function pendingCount(): int
    {
        if (! $this->hasColumns()) {
            return 0;
        }

        return Owner::whereNull('public_verified_at')->whereHas('user', fn ($q) => $q->whereNull('deleted_at'))->count();
    }

    /**
     * The admin checked this owner: their homes go public now. Tells the owner, sends any tenant logins
     * that were held, and clears the System Health warning if nobody else waits. True only for the call
     * that did it (a second click changes nothing).
     */
    public function verify(int $ownerUserId, int $adminUserId): bool
    {
        if (! $this->hasColumns()) {
            return false;
        }

        $done = Owner::where('user_id', $ownerUserId)->whereNull('public_verified_at')
            ->update(['public_verified_at' => now(), 'public_verified_by' => $adminUserId]) === 1;

        if ($done) {
            $this->tellOwner($ownerUserId, $adminUserId);
            try {
                app(TenantLoginHold::class)->release($ownerUserId);
            } catch (\Throwable $e) {
                Log::warning('OwnerPublicCheck: releasing held logins failed: ' . $e->getMessage());
            }
            $this->checkQueue();
        }

        return $done;
    }

    /** Admin switch. Turning it off releases everyone waiting, so nobody is left hidden by a switch that's off. */
    public function setEnabled(bool $on, int $adminUserId): int
    {
        setOption('owner_public_check', $on ? '1' : '0');
        $released = 0;
        if (! $on) {
            foreach ($this->pending() as $owner) {
                $released += $this->verify((int) $owner->user_id, $adminUserId) ? 1 : 0;
            }
        }
        $this->checkQueue();

        return $released;
    }

    /**
     * Hourly (owners:public-check): raise or clear the System Health item. Warning once the oldest has
     * waited past the warn hours; critical (texts the admin) past the alert hours; resolved when nobody
     * waits past the warn hours.
     */
    public function checkQueue(): ?SystemIncident
    {
        if (! $this->hasColumns() || ! Schema::hasTable('system_incidents')) {
            return null;
        }

        $warnHours  = max(1, (int) getOption('owner_public_check_warn_hours', 4));
        $alertHours = max($warnHours, (int) getOption('owner_public_check_alert_hours', 24));
        $waiting    = $this->pending()->filter(fn ($o) => $o->created_at && $o->created_at->lte(now()->subHours($warnHours)));

        if ($waiting->isEmpty()) {
            SystemIncident::where('dedup_key', self::INCIDENT_KEY)
                ->where('status', '!=', SystemIncident::STATUS_RESOLVED)
                ->update(['status' => SystemIncident::STATUS_RESOLVED, 'resolved_at' => now()]);

            return null;
        }

        $oldest   = $waiting->first();
        $hours    = (int) floor($oldest->created_at->diffInMinutes(now()) / 60);
        $critical = $oldest->created_at->lte(now()->subHours($alertHours));

        return app(SystemIncidentService::class)->report(
            SystemIncident::TYPE_OWNER_CHECK,
            $critical ? SystemIncident::SEVERITY_CRITICAL : SystemIncident::SEVERITY_WARNING,
            trans_choice(':count new landlord waiting for a check|:count new landlords waiting for a check', $waiting->count(), ['count' => $waiting->count()]),
            __('The oldest signed up :hours hours ago. Their homes stay off House Hunt and their storefront until someone checks them: Owners → Awaiting check. This clears itself when nobody is waiting.', ['hours' => $hours]),
            ['waiting' => $waiting->count(), 'oldest_hours' => $hours],
            self::INCIDENT_KEY
        );
    }

    private function tellOwner(int $ownerUserId, int $adminUserId): void
    {
        try {
            $user = User::find($ownerUserId);
            if (! $user) {
                return;
            }
            $title = __('Your homes are now public');
            $body  = __('Thanks for waiting. Your vacant homes now show on House Hunt and on your storefront, and people can apply for them.');
            $url   = \Illuminate\Support\Facades\Route::has('owner.vacancy.share') ? route('owner.vacancy.share') : url('/owner');
            addNotification($title, $body, $url, null, $ownerUserId, $adminUserId);

            if (getOption('send_email_status', 0) == ACTIVE && $user->email) {
                \App\Services\SmsMail\MailService::sendMail([$user->email], $title, $body . ' ' . $url, $ownerUserId);
            }
        } catch (\Throwable $e) {
            Log::warning('OwnerPublicCheck: telling the owner failed: ' . $e->getMessage());
        }
    }
}
