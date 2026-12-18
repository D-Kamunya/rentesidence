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

    public function subscription()
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_id');
    }
}
