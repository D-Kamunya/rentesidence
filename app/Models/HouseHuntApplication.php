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
        'preferred_move_in',
        'status',
        'source',
        'similar_homes_opt_in',
        'similar_homes_sent_at',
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

    public function moveInInvoice()
    {
        return $this->belongsTo(Invoice::class, 'move_in_invoice_id');
    }

    /** Approved + agreement out, waiting on the tenant's signature. */
    public function isAwaitingSignature(): bool
    {
        return (int) $this->status === HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE;
    }

    /** Move-in invoice raised, waiting on payment — payment is what secures the unit. */
    public function isAwaitingPayment(): bool
    {
        return (int) $this->status === HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT;
    }

    /** Approved but not yet a live tenancy (a DRAFT tenant exists). */
    public function isInPipeline(): bool
    {
        return $this->isAwaitingSignature() || $this->isAwaitingPayment();
    }

    /** The unit is held for this applicant (no new applications) while the hold is live. */
    public function holdIsLive(): bool
    {
        return $this->isInPipeline() && $this->hold_expires_at && $this->hold_expires_at->isFuture();
    }

    /** Applications currently holding their unit — "Reserved" on the storefront/House Hunt. */
    public function scopeHoldingUnit($query)
    {
        return $query->whereIn('status', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
            ->where('hold_expires_at', '>', now());
    }

    protected $casts = [
        'status' => 'integer',
        'age' => 'integer',
        'family_member' => 'integer',
        'require_payment' => 'boolean',
        'screened_at' => 'datetime',
        'approved_at' => 'datetime',
        'account_confirmed_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'preferred_move_in' => 'date',
        'similar_homes_opt_in' => 'boolean',
        'similar_homes_sent_at' => 'datetime',
    ];
}
