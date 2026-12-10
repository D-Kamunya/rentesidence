<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One M-Pesa STK covering several of a tenant's unpaid invoices (one-PIN pay-ahead bundle). */
class PaymentBundle extends Model
{
    public const STATUS_PENDING   = 0;
    public const STATUS_PAID      = 1;
    public const STATUS_CANCELLED = 2;
    public const STATUS_REVIEW    = 3; // money arrived but didn't match: nothing settled, admin decides

    protected $guarded = ['id'];

    protected $casts = ['settled_at' => 'datetime'];

    public function orders()
    {
        return $this->hasMany(Order::class, 'bundle_id');
    }

    public function invoices()
    {
        return Invoice::whereIn('id', $this->orders()->pluck('invoice_id'));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
