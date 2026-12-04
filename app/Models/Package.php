<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Package extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    /** An active, paid subscription tier — the only kind of plan sold at checkout or offered as "Renew". */
    public static function isPurchasable(?self $package): bool
    {
        return $package
            && (int) $package->status === ACTIVE
            && (int) ($package->is_trail ?? 0) !== ACTIVE
            && in_array($package->pricing_model ?? 'subscription', ['subscription', '', null], true)
            && ((float) $package->monthly_price > 0 || (float) $package->yearly_price > 0);
    }
}
