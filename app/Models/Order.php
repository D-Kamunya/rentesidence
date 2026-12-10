<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['payment_id', 'transaction_id', 'user_id', 'invoice_id', 'bundle_id', 'amount', 'tax_amount', 'tax_percentage', 'system_currency', 'gateway_id', 'gateway_currency', 'conversion_rate', 'subtotal', 'total', 'transaction_amount', 'payment_status', 'bank_id', 'bank_name', 'bank_account_number', 'deposit_by', 'deposit_slip_id','mpesa_transaction_code'];
    
    public function invoice()
    {
        return $this->hasOne(Invoice::class, 'order_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The one-PIN bundle this month was paid in, if any. */
    public function bundle()
    {
        return $this->belongsTo(PaymentBundle::class, 'bundle_id');
    }

    public function gateway()
    {
        return $this->belongsTo(Gateway::class, 'gateway_id');
    }

    /**
     * Where this rent payment's money ACTUALLY went, fixed by the gateway the order was placed on:
     * the platform's rent gateway (transaction mode) or the invoice owner's own gateway.
     *
     * Settlement must decide from this, never from a request flag (client-controlled: a forged
     * is_rent_transaction=1 on an owner-till payment credited the owner's wallet with money the
     * platform never received) nor from the owner's CURRENT plan (it can change while an STK is in
     * flight). Money-routing sweep, 2026-12-10.
     */
    public function isPlatformRoutedRent(): bool
    {
        $gateway = Gateway::withTrashed()->find($this->gateway_id);
        $invoice = Invoice::withTrashed()->find($this->invoice_id);

        return $gateway !== null && $invoice !== null
            && (int) $gateway->owner_user_id !== (int) $invoice->owner_user_id;
    }

    /** The caretaker (maintainer) who confirmed this cash payment, if any — audit attribution. */
    public function confirmedBy()
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }
}
