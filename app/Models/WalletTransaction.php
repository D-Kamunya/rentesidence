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

    /** Withdrawals and their returns. They are stored under 'marketplace' (the column's default), which they aren't. */
    public function scopeWithdrawals($query)
    {
        return $query->where(fn ($q) => $q->where('type', 'debit')
            ->orWhere(fn ($r) => $r->where('type', 'credit')->whereNull('gross_amount')));
    }

    /** What the row is about, for display: withdrawal | rent | token | marketplace. */
    public function sourceKey(): string
    {
        if ($this->type === 'debit' || ($this->type === 'credit' && $this->gross_amount === null)) {
            return 'withdrawal';
        }

        return in_array($this->transaction_source, ['rent', 'token'], true) ? $this->transaction_source : 'marketplace';
    }

    public function sourceLabel(): string
    {
        return ['withdrawal' => __('Withdrawal'), 'rent' => __('Rent'), 'token' => __('Utility tokens'), 'marketplace' => __('Marketplace')][$this->sourceKey()];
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