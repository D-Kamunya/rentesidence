<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PropertyUnit extends Model
{
    use HasFactory, SoftDeletes;

    // public function propertyUnits(): HasMany
    // {
    //     return $this->hasMany(PropertyUnit::class);
    // }

    /**
     * Get the tenant that owns the PropertyUnit
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function activeTenant(): HasOne
    {
        return $this->hasOne(Tenant::class, 'unit_id', 'id')->where('status', TENANT_STATUS_ACTIVE);
    }

    /** An approved applicant holding this unit while they sign — renders it "Reserved". */
    public function holdingApplication(): HasOne
    {
        return $this->hasOne(HouseHuntApplication::class, 'property_unit_id', 'id')->holdingUnit();
    }

    /** How long "Taken? Hide" keeps a vacant unit off every listing before it relists by itself. */
    public const LISTING_HIDE_DAYS = 30;

    protected $casts = ['listing_hidden_until' => 'datetime'];

    /**
     * Units that may appear on public listings: not hidden by the owner (or the hide has expired).
     * Column-qualified so it also works on join queries.
     */
    public function scopeListable($query, bool $publicOnly = true)
    {
        return $query->where(fn ($q) => self::whereListable($q, $publicOnly));
    }

    /**
     * The same rule for plain query builders (DB::table joins). Listable = may be shown to the public:
     * not marked taken by the owner, AND the owner has passed the check a website sign-up waits for
     * (OwnerPublicCheck). $publicOnly = false is only for the owner looking at their own homes.
     */
    public static function whereListable($q, bool $publicOnly = true)
    {
        $q->where(fn ($w) => $w->whereNull('property_units.listing_hidden_until')
            ->orWhere('property_units.listing_hidden_until', '<=', now()));

        return $publicOnly ? app(\App\Services\OwnerPublicCheck::class)->whereUnitsPublic($q) : $q;
    }

    public function isListingHidden(): bool
    {
        return $this->listing_hidden_until !== null && $this->listing_hidden_until->isFuture();
    }

    public function images()
    {
        return $this->hasMany(PropertyUnitImage::class, 'unit_id');
    }

    public function getFirstImageUrlAttribute()
    {
        $firstImage = $this->images()->oldest()->first(); // get the first uploaded image
        return $firstImage
            ? asset('storage/' . $firstImage->folder_name . '/' . $firstImage->file_name)
            : asset('assets/images/unit.png'); // on-brand unit placeholder when there's no image
    }    

    public function property()
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    protected static function booted()
    {
        // ONE deposit system: when the owner has a deposit policy, every unit save takes it — the
        // unit form, the property wizard, CSV import and the API all pass through here.
        static::saving(function ($unit) {
            app(\App\Services\DepositPolicyService::class)->enforceOnUnit($unit);
        });

        static::deleting(function ($unit) {
            // Force delete images when unit is deleted (soft or hard)
            foreach ($unit->images as $image) {
                $path = 'public/' . $image->folder_name . '/' . $image->file_name;
                if (\Storage::exists($path)) {
                    \Storage::delete($path);
                }
                $image->forceDelete(); // Force delete DB record
            }
        });
    }
}
