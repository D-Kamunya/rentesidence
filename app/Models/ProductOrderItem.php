<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductOrderItem extends Model
{
    use HasFactory;

    protected $fillable = ['product_order_id', 'product_id', 'quantity', 'unit_price', 'commission_rate', 'affiliate_rate'];

    /** Includes deleted products: an order keeps the product it was placed for. */
    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    /** What the buyer was charged per unit (lines from before 2026-12-26 fall back to the product's price). */
    public function chargedUnitPrice(): float
    {
        return $this->unit_price !== null ? (float) $this->unit_price : (float) optional($this->product)->price;
    }

    public function productOrder()
    {
        return $this->belongsTo(ProductOrder::class, 'product_order_id');
    } 
}
