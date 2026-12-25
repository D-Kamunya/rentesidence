<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Owner extends Model
{
    use HasFactory, SoftDeletes;
    protected $fillable = ['user_id', 'activation_nudge_count', 'activation_nudged_at'];

    protected $casts = [
        'standing_cycle'             => 'datetime',
        'lapse_grace_notified_at'    => 'datetime',
        'lapse_midgrace_notified_at' => 'datetime',
        'lapse_paused_notified_at'   => 'datetime',
        'marketplace_suspended_at'   => 'datetime',
        'public_verified_at'         => 'datetime',
    ];

    /**
     * An owner made by a person (admin, affiliate, invite) was vetted by that person, so their homes
     * may go public at once. Only a website self-sign-up (signup_source 'self') waits for the check;
     * that path sets public_verified_at itself (see OwnerPublicCheck).
     */
    protected static function booted(): void
    {
        static::creating(function (Owner $owner) {
            if ($owner->signup_source !== 'self' && $owner->public_verified_at === null
                && app(\App\Services\OwnerPublicCheck::class)->hasColumns()) {
                $owner->public_verified_at = now();
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function affiliate()
    {
        // withTrashed: an owner stays attributed to an ARCHIVED affiliate for history.
        return $this->belongsTo(Affiliate::class)->withTrashed();
    }

    public function package()
    {
        return $this->hasOne(OwnerPackage::class, 'user_id');
    }

    public function activePackage()
    {
        return $this->package()->where('status', 'active')->first();
    }

    /**
     * Get all commissions earned by affiliates from this owner.
     */
    public function commissions()
    {
        return $this->hasMany(AffiliateCommission::class, 'owner_id');
    }
    
    public function products()
    {
        return $this->hasMany(Product::class, 'owner_user_id', 'id');
    }

}
