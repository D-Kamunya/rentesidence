<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A printed property pay card / plate code. See the create_pay_card_codes migration. */
class PayCardCode extends Model
{
    public const FORM_PRINT = 'print';
    public const FORM_LAMINATED = 'laminated';
    public const FORM_PLATE = 'plate';

    public const PAID_BY_OWNER = 'owner';
    public const PAID_BY_CENTRESIDENCE = 'centresidence';

    protected $fillable = ['code', 'property_id', 'form', 'paid_by', 'note'];

    protected $casts = ['last_scanned_at' => 'datetime'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
