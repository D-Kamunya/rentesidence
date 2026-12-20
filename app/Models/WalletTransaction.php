<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model
{
    protected $fillable = [
        'owner_wallet_id',
        'product_order_id',
        'invoice_order_id',
        'transaction_source',
        'gross_amount',
        'commission_rate',
        'commission_amount',
        'net_amount',
        'type',
        'description',
    ];

    protected $casts = [
        'gross_amount'      => 'float',
        'commission_rate'   => 'float',
        'commission_amount' => 'float',
        'net_amount'        => 'float',
    ];

    // ── Relationships ──────────────────────────────────────────

    public function wallet()
    {
        return $this->belongsTo(OwnerWallet::class, 'owner_wallet_id');
    }

    public function productOrder()
    {
        return $this->belongsTo(ProductOrder::class, 'product_order_id');
    }

    public function invoiceOrder()
    {
        return $this->belongsTo(Order::class, 'invoice_order_id');
    }

    // ── Scopes ─────────────────────────────────────────────────

    /**
     * What the owner earned: sales, rent and token credits, less refunded sales (booked negative).
     * Leaves out the credit that puts a rejected or failed withdrawal back in the wallet: that is the
     * owner's own money returning, not income. Every income row carries a gross amount; a return has none.
     */
    public function scopeIncome($query)
    {
        return $query->whereIn('type', ['credit', 'refund'])->whereNotNull('gross_amount');
    }

    public function scopeMarketplace($query)
    {
        return $query->where('transaction_source', 'marketplace');
    }

    public function scopeRent($query)
    {
        return $query->where('transaction_source', 'rent');
    }
}