<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ARCHIVE = soft delete (deleted_at). Archived affiliates drop out of every default query, keep
 * their full money history (commissions, payouts, withdrawals, owner attribution) and can be
 * restored. Before 2026-12-19 this model had no SoftDeletes, so "Archive" hard-deleted the row and
 * the FKs cascaded the commission ledger away. Permanent deletion is a separate, guarded action
 * (Admin\AffiliateController::purge) for records with no history at all.
 */
class Affiliate extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'referral_code',
        'country',
        'county',
        'town',
        'origin_tenant_user_id',
        'graduated_at',
        'activation_nudge_count',
        'activation_nudged_at',
        'recruited_by_affiliate_id',
        'recruited_at',
    ];

    protected $casts = [
        'graduated_at'         => 'datetime',
        'activation_nudged_at' => 'datetime',
        'recruited_at'         => 'datetime',
    ];

    /** The team lead who brought this affiliate on (one level — see AffiliateTeamService). */
    public function recruiter()
    {
        return $this->belongsTo(Affiliate::class, 'recruited_by_affiliate_id');
    }

    /** This affiliate's DIRECT recruits (never their recruits' recruits). */
    public function recruits(): HasMany
    {
        return $this->hasMany(Affiliate::class, 'recruited_by_affiliate_id');
    }
    protected $table = 'affiliates';

    public function owners(): HasMany
    {
        return $this->hasMany(Owner::class);
    }

    public function academyProgress()
    {
        return $this->hasMany(AffiliateAcademyProgress::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function leads()
    {
        return $this->hasMany(Lead::class, 'affiliate_id');
    }
    
    public function withdrawals()
    {
        return $this->hasMany(AffiliateWithdrawal::class, 'affiliate_id');
    }

    /** Products this affiliate works (Affiliate OS participation). */
    public function products(): HasMany
    {
        return $this->hasMany(AffiliateProduct::class, 'affiliate_id');
    }

    /** True if the affiliate is enrolled in the given product. */
    public function worksProduct(string $product): bool
    {
        return $this->products()->where('product', $product)->exists();
    }
}
