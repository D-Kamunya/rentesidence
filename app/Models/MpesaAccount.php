<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MpesaAccount extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'account_type',
        'label',
        'applies_to_all',
        'gateway_id',
        'owner_user_id',
        'paybill',
        'till_number',
        'status',
        'account_name',
        'passkey',
    ];

    protected $casts = [
        'applies_to_all' => 'boolean',
    ];

    /** The properties this account is scoped to (only meaningful when applies_to_all is false). */
    public function properties()
    {
        return $this->belongsToMany(Property::class, 'mpesa_account_property')
            ->withPivot('owner_user_id')
            ->withTimestamps();
    }

    /** "Till 5203988" / "Paybill 400200 · Acc 1234" — the destination, exactly as the owner typed it. */
    public function destination(): string
    {
        if (strtoupper((string) $this->account_type) === 'PAYBILL') {
            return trim(__('Paybill') . ' ' . $this->paybill
                . ($this->account_name ? ' · ' . __('Acc') . ' ' . $this->account_name : ''));
        }
        return trim(__('Till') . ' ' . $this->till_number);
    }

    /** What the tenant sees on "Paying to": the destination plus the owner's label, if any. */
    public function payingToLabel(): string
    {
        $label = trim((string) $this->label);
        return $this->destination() . ($label !== '' ? ' (' . $label . ')' : '');
    }
}
