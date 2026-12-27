<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\UserEmailVerifyService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $guarded = [];

    /**
     * A changed email is a new inbox nobody has proved yet: links sent to the old address stop working, and an
     * owner or affiliate confirms the new one (while confirmation is on). Here, so every edit form is covered.
     */
    protected static function booted(): void
    {
        // One phone line, one account, whichever path saves it (forms, imports, approvals, lead
        // conversion). Only when the number is being set or changed: untouched old duplicates still save.
        static::saving(function (User $user) {
            if (! $user->isDirty('contact_number') || blank($user->contact_number)) {
                return;
            }
            $original = $user->exists ? $user->getOriginal('contact_number') : null;
            if (\App\Support\PhoneNumber::clashes((string) $user->contact_number, $user->exists ? (int) $user->id : null, $original === null ? '' : (string) $original)) {
                throw new \App\Exceptions\PhoneTakenException(__('An account already exists with this phone number.'));
            }
        });

        static::updating(function (User $user) {
            if (! $user->isDirty('email') || strcasecmp((string) $user->getOriginal('email'), (string) $user->email) === 0
                || ! in_array((int) $user->role, [USER_ROLE_OWNER, USER_ROLE_AFFILIATE], true)) {
                return;
            }
            $user->verify_token = UserEmailVerifyService::newToken();
            if (UserEmailVerifyService::isOn()) {
                $user->email_verified_at = null;
            }
        });
    }

    public function owner()
    {
        return $this->hasOne(Owner::class, 'user_id');
    }

    public function tenant(): HasOne
    {
        // The NEWEST tenancy (money sweep round 5 pass 2, 2026-12-27). A returning tenant the owner re-adds
        // (relink, TenantService::resolveTenantIdentity, which also picks latest('id')) gets a NEW tenancy row
        // and the old CLOSED one stays. A plain hasOne returned the oldest row: the returning tenant looked
        // moved out (owner-bound pages hidden, the portal refused their rent) and every tenant-scoped query
        // used the old tenancy, so their new invoices never showed. One tenancy = unchanged.
        return $this->hasOne(Tenant::class, 'user_id', 'id')->latestOfMany();
    }

    /**
     * Is this a tenant with NO active tenancy — i.e. the standalone "Tenant Helper" state?
     * owner_user_id persists after a tenancy is closed, so the CLOSED status is the signal (not the
     * owner id). When ownerless, the tenant app hides every owner-bound surface (rent, tickets,
     * notices, marketplace, maintenance, documents, agreement…) and shows only the tenant's own,
     * portable things (rental score, invoice history, profile). Data is preserved, just not linked
     * back to the former owner. Self-registered "Tenant Helper" users are created with this SAME
     * shape (a CLOSE tenancy row, owner_user_id null) so they flow through the identical ownerless
     * machinery — no separate predicate. Distinguish "never had a landlord" from "tenancy ended"
     * via owner_user_id (see isHelperTenant()).
     */
    /**
     * May this tenant sign in? (LoginController.) Their newest tenancy must have a home, OR they are standalone
     * (a CLOSE row: a self-registered Tenant Helper has no property at all, a moved-out tenant keeps theirs), OR
     * it is the draft a landlord made when they ACCEPTED to join (claim with consent): their own account, which
     * they could use before, stays usable while the landlord finishes adding them. An owner-made draft with no
     * unit yet still waits, as before. Until 2026-12-28 only "has a property" passed, so a Helper who signed out
     * could never sign back in.
     */
    public function canSignInAsTenant(): bool
    {
        $t = $this->tenant;
        if (! $t) {
            return false;
        }
        if (! is_null($t->property_id) || (int) $t->status === TENANT_STATUS_CLOSE) {
            return true;
        }

        return (int) $t->status === TENANT_STATUS_DRAFT && $t->owner_user_id
            && app(\App\Services\AccountClaimService::class)->isConsentLinked((int) $this->id, (int) $t->owner_user_id);
    }

    public function isOwnerlessTenant(): bool
    {
        $tenant = $this->tenant;
        return $tenant && ((int) $tenant->status === TENANT_STATUS_CLOSE || $this->isAwaitingLandlord());
    }

    /**
     * The tenant accepted a landlord's request (claim-with-consent) and the landlord has not yet
     * put them in a unit: the newest tenancy is a DRAFT with no property. Until then there is no
     * home to show, so they get the standalone view (owner-bound sections stay shut) plus a
     * "your new landlord is finishing your tenancy" note — never a crash on a missing unit.
     */
    public function isAwaitingLandlord(): bool
    {
        $tenant = $this->tenant;
        return $tenant && (int) $tenant->status === TENANT_STATUS_DRAFT && is_null($tenant->property_id);
    }

    /**
     * A self-registered Tenant Helper: ownerless AND never had a landlord (vs a moved-out tenant,
     * who is ownerless but retains owner_user_id). Drives "welcome" vs "tenancy ended" messaging.
     */
    public function isHelperTenant(): bool
    {
        return $this->isOwnerlessTenant() && ! $this->isAwaitingLandlord() && is_null($this->owner_user_id);
    }

    public function maintainer(): HasOne
    {
        return $this->hasOne(Maintainer::class, 'user_id', 'id');
    }

    /**
     * The owner's permanent Vacancy Storefront share token (lazily minted on first use, like
     * Tenant::ensurePayToken). The URL /vacancies/o/{token} is stable forever — post the QR once
     * and it always renders the owner's LIVE vacancy state. Degrades gracefully if the column
     * hasn't been migrated yet (returns null; the caller shows an "apply the migration" notice).
     */
    public function ensureStorefrontToken(): ?string
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('users', 'storefront_token')) {
            return null;
        }

        if (empty($this->storefront_token)) {
            // Loop-guarded against the (astronomically unlikely) unique collision.
            do {
                $candidate = \Illuminate\Support\Str::random(40);
            } while (self::where('storefront_token', $candidate)->exists());

            $this->storefront_token = $candidate;
            $this->save();
        }

        return $this->storefront_token;
    }


    public function affiliate()
    {
        return $this->hasOne(Affiliate::class, 'user_id', 'id');
    }
 
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public function getNameAttribute(): string
    {
        return $this->first_name . ' ' . $this->last_name;
    }

    public function getImageAttribute(): string
    {
        if ($this->fileAttach) {
            return $this->fileAttach->FileUrl;
        }
        return asset('assets/images/no-image.jpg');
    }

    public function fileAttach()
    {
        return $this->morphOne(FileManager::class, 'origin');
    }

    public function ownerWallet()
    {
        return $this->hasOne(\App\Models\OwnerWallet::class, 'user_id');
    }
}
