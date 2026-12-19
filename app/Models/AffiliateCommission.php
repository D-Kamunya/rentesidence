<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\User;
use App\Models\SubscriptionOrder;

class AffiliateCommission extends Model
{
    use HasFactory;

    protected $fillable = [
        'affiliate_id', 'owner_id', 'product',
        'subscription_id', 'subscription_payment_id', 'subscription_amount',
        'type', 'source', 'order_id', 'external_ref',
        'parent_commission_id', 'recruit_affiliate_id',
        'commission_amount', 'commission_rate', 'currency', 'cadence',
        'period_month', 'period_year',
    ];

    /**
     * The affiliate's OWN sales lines — everything except team-override income. NULL-safe (a bare
     * `source != x` would silently drop rows with a NULL source).
     */
    public function scopeOwnSales($query, string $table = 'affiliate_commissions')
    {
        return $query->where(fn ($q) => $q->whereNull("{$table}.source")
            ->orWhere("{$table}.source", '!=', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE));
    }

    /** Team override rows: the recruit whose commission this override was earned on. */
    public function recruit()
    {
        return $this->belongsTo(Affiliate::class, 'recruit_affiliate_id');
    }

    // public function owner()
    // {
    //     return $this->belongsTo(User::class, 'owner_id');
    // }

    public function owner()
    {
        return $this->belongsTo(Owner::class, 'owner_id');  // 👈 Changed from User to Owner
    }

    /**
     * The subscription ORDER this commission was earned on. Keyed on subscription_payment_id (the
     * real paid order) — NOT subscription_id, which holds the package id (and whose FK points at
     * owner_packages), so reading an order by it showed some unrelated order's plan name.
     */
    public function subscription()
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_payment_id');
    }

    /**
     * The catalog plan (packages) the subscription commission was earned on. subscription_id is set
     * from subscription_orders.package_id, which is a packages id. (SubscriptionOrder::package()
     * reads that same id as an OwnerPackage, so it can't be used for the plan name.)
     */
    public function plan()
    {
        // withTrashed: a retired plan still names the commission it earned in the history.
        return $this->belongsTo(Package::class, 'subscription_id')->withTrashed();
    }
}
