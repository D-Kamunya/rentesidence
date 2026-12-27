<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A request to link an EXISTING tenant account to a landlord, which only its holder can accept
 * (AccountClaimService). See the create_account_claims_table migration for the kinds and states.
 */
class AccountClaim extends Model
{
    public const KIND_HOUSE_HUNT = 'house_hunt';
    public const KIND_OWNER_ADD  = 'owner_add';

    public const STATUS_PENDING   = 'pending';
    public const STATUS_ACCEPTED  = 'accepted';
    public const STATUS_DECLINED  = 'declined';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id', 'owner_user_id', 'kind', 'house_hunt_application_id', 'tenant_id', 'property_id', 'unit_id', 'payload',
        'token_hash', 'status', 'sent_at', 'expires_at', 'responded_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'payload'      => 'array',
        'sent_at'      => 'datetime',
        'expires_at'   => 'datetime',
        'responded_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function application()
    {
        return $this->belongsTo(HouseHuntApplication::class, 'house_hunt_application_id');
    }

    public function unit()
    {
        return $this->belongsTo(PropertyUnit::class, 'unit_id');
    }

    /** The landlord's typed name for the person (owner-add), for the landlord's own screens. */
    public function typedName(): string
    {
        $p = (array) $this->payload;

        return trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
    }

    /** Owner-add: the unit and terms the landlord chose while waiting (null until step 2 is saved). */
    public function placement(): ?array
    {
        $p = (array) $this->payload;

        return isset($p['placement']) && is_array($p['placement']) ? $p['placement'] : null;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** Pending and not yet expired: the link still works. */
    public function isLive(): bool
    {
        return $this->isPending() && (! $this->expires_at || $this->expires_at->isFuture());
    }

    public function scopePending($q)
    {
        return $q->where('status', self::STATUS_PENDING);
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
