<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use HasFactory;

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function invoiceType(): BelongsTo
    {
        return $this->belongsTo(InvoiceType::class);
    }

    /**
     * What a line says when the owner leaves the note blank: neutral for every invoice type (the Type
     * column already names the charge), so the invoice never looks like something is missing.
     * "Billed for December 2026".
     */
    public static function defaultDescription(?Invoice $invoice): string
    {
        $period = '';
        if ($invoice?->billing_period) {
            $period = \Carbon\Carbon::parse($invoice->billing_period)->translatedFormat('F Y');
        } elseif ($invoice?->month) {
            $period = trim(__($invoice->month) . ' ' . ($invoice->created_at ?? now())->format('Y'));
        }

        return $period !== '' ? __('Billed for :period', ['period' => $period]) : __('Billed charge');
    }

    /** The owner's note, or the neutral default when it was left blank. */
    public static function descriptionOr(?string $note, ?Invoice $invoice): string
    {
        $note = trim((string) $note);

        return $note !== '' ? $note : self::defaultDescription($invoice);
    }
}
