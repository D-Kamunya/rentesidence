<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class HouseHuntApplication extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'property_unit_id',
        'user_id',
        'first_name',
        'last_name',
        'email',
        'job',
        'age',
        'contact_number',
        'family_member',
        'permanent_address',
        'permanent_country_id',
        'permanent_state_id',
        'permanent_city_id',
        'permanent_zip_code',
        'status',
    ];

    public function propertyUnit()
    {
        return $this->belongsTo(PropertyUnit::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function screeningLookup()
    {
        return $this->belongsTo(TenantScreeningLookup::class, 'screening_lookup_id');
    }

    public function agreement()
    {
        return $this->belongsTo(Agreement::class, 'agreement_id');
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** Approved + agreement out, waiting on the tenant's signature. */
    public function isAwaitingSignature(): bool
    {
        return (int) $this->status === HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE;
    }

    /** The unit is held for this applicant (no new applications) while the hold is live. */
    public function holdIsLive(): bool
    {
        return $this->isAwaitingSignature() && $this->hold_expires_at && $this->hold_expires_at->isFuture();
    }

    /** Applications currently holding their unit — "Reserved" on the storefront/House Hunt. */
    public function scopeHoldingUnit($query)
    {
        return $query->where('status', HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE)
            ->where('hold_expires_at', '>', now());
    }

    protected $casts = [
        'status' => 'integer',
        'age' => 'integer',
        'family_member' => 'integer',
        'screened_at' => 'datetime',
        'approved_at' => 'datetime',
        'hold_expires_at' => 'datetime',
    ];
}
