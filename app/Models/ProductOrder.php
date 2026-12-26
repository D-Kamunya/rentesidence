<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str; 

class ProductOrder extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'order_id', 
        'payment_id',
        'transaction_id',
        'mpesa_transaction_code',
        'user_id',
        'payer_phone',
        'amount',
        'tax_amount',
        'tax_percentage',
        'system_currency',
        'gateway_id',
        'gateway_currency',
        'conversion_rate',
        'subtotal',
        'total',
        'transaction_amount',
        'payment_status',
        'bank_id',
        'bank_name',
        'bank_account_number',
        'deposit_by',
        'deposit_slip_id',
    ];

    protected static function boot()
    {
        parent::boot();

        // Automatically generate order_id before creating the model
        static::creating(function ($model) {
            $model->order_id = 'ORDERID' . strtoupper(Str::random(8));
        });
    }

    // product_orders.order_status
    /**
     * Is a delivered/completed order still inside its buyer return window? Measured from the
     * release (delivery) time, falling back to delivered_at then updated_at. Days are configurable
     * (getOption('marketplace_return_window_days', 2)). Only relevant once completed — before that
     * a paid order is always refund-requestable.
     */
    public function withinReturnWindow(): bool
    {
        $days = (int) getOption('marketplace_return_window_days', 2);
        // The window runs from DELIVERY (falling back to release time, then updated_at).
        $ref  = $this->delivered_at ?: $this->settlement_released_at ?: $this->updated_at;

        return $ref && \Illuminate\Support\Carbon::parse($ref)->addDays(max(0, $days))->gte(now());
    }

    /**
     * Is a payment prompt for this order still out (pending, sent to M-Pesa, younger than the reconciler's
     * give-up window)? Cancelling then would let the money land on a cancelled order, so cancel waits:
     * the callback or the reconciler resolves it within minutes. Same window as rent (InvoicePaymentGuard).
     */
    public function paymentInFlight(): bool
    {
        return (int) $this->payment_status === ORDER_PAYMENT_STATUS_PENDING
            && ! empty($this->payment_id)
            && $this->created_at
            && $this->created_at->gte(now()->subHours(max(1, (int) config('payments.reconcile.give_up_hours', 24))));
    }

    /**
     * Is a refund under way or done (asked for, being sent, failed and awaiting the admin's retry, or sent)?
     * While it is, nothing may pay the seller: a FAILED refund is an approved one that will be retried.
     */
    public function refundInPlay(): bool
    {
        return in_array($this->refund_status, [REFUND_STATUS_REQUESTED, REFUND_STATUS_PROCESSING, REFUND_STATUS_FAILED, REFUND_STATUS_REFUNDED], true);
    }

    /**
     * Can the buyer tap "Confirm receipt" now (which pays the seller)? Delivered, paid, money held, no refund
     * in play. One rule for the button and the server check; queries use scopeAwaitingBuyerConfirmation.
     */
    public function canBuyerConfirm(): bool
    {
        return (int) $this->fulfilment_status >= FULFILMENT_DELIVERED
            && (int) $this->payment_status === ORDER_PAYMENT_STATUS_PAID
            && $this->settlement_status === SETTLEMENT_STATUS_HELD
            && ! $this->refundInPlay();
    }

    public static function paymentInFlightMessage(): string
    {
        return __('A payment for this order is still being confirmed. Please wait a few minutes and try again.');
    }

    /**
     * Delivered orders waiting for the buyer's "Confirm receipt": paid, money held, no refund asked, sent or
     * failed. One rule for the button's neighbours: the tenant's menu badge and the confirm-receipt popup.
     */
    public function scopeAwaitingBuyerConfirmation($query)
    {
        return $query->where('payment_status', PRODUCT_ORDER_STATUS_PAID)
            ->where('settlement_status', SETTLEMENT_STATUS_HELD)
            ->where('fulfilment_status', '>=', FULFILMENT_DELIVERED)
            ->whereNull('refund_status');
    }

    public function scopeOrderPending($query)
    {
        return $query->where('order_status', ORDER_STATUS_PENDING);
    }

    public function scopeOrderCompleted($query)
    {
        return $query->where('order_status', ORDER_STATUS_COMPLETED);
    }

    public function scopeOrderCancelled($query)
    {
        return $query->where('order_status', ORDER_STATUS_CANCELLED);
    }
    public function scopeRefundPending($query)
    {
        return $query->where('payment_status', PRODUCT_ORDER_STATUS_REFUND_PENDING);
    }

    // product_orders.payment_status
    public function scopePaymentPending($query)
    {
        return $query->where('payment_status', PRODUCT_ORDER_STATUS_PENDING);
    }

    public function scopePaymentPaid($query)
    {
        return $query->where('payment_status', PRODUCT_ORDER_STATUS_PAID);
    }

    public function scopePaymentCancelled($query)
    {
        return $query->where('payment_status', PRODUCT_ORDER_STATUS_CANCELLED);
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }

    public function gateway(): HasOne
    {
        return $this->hasOne(Gateway::class, 'id', 'gateway_id');
    }

    public function orderItems()
    {
        return $this->hasMany(ProductOrderItem::class, 'product_order_id');
    }
}
