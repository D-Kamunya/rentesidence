<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use HasFactory, SoftDeletes;

    // ── Scopes ────────────────────────────────────────────────

    public function scopePending($query)
    {
        return $query->whereStatus(INVOICE_STATUS_PENDING);
    }

    public function scopePaid($query)
    {
        return $query->whereStatus(INVOICE_STATUS_PAID);
    }

    public function scopeOverDue($query)
    {
        // Same rule as invoiceIsOverdue(): unpaid, past due, and actually owed (a credit never is).
        return $query->where('invoices.status', INVOICE_STATUS_PENDING)
                ->whereDate('invoices.due_date', '<', now())
                ->where('invoices.amount', '>', 0);
    }

    public function getItemTypesLabelAttribute()
    {
        if (!$this->relationLoaded('invoiceItems')) {
            $this->load('invoiceItems.invoiceType');
        }
        
        if ($this->invoiceItems->isEmpty()) {
            return null;
        }
        
        return $this->invoiceItems
            ->pluck('invoiceType.name')
            ->filter()
            ->unique()
            ->implode(', ');
    }

    // ── Relationships ─────────────────────────────────────────

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function propertyUnit(): BelongsTo
    {
        return $this->belongsTo(PropertyUnit::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', 'id');
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /**
     * Alias of {@see propertyUnit()}. Historically pointed at a non-existent Unit model on a
     * non-existent `unit_id` column, so any access crashed; repointed to the real PropertyUnit
     * (keyed on `property_unit_id`) so `$invoice->unit` resolves the same as `->propertyUnit`.
     */
    public function unit()
    {
        return $this->belongsTo(PropertyUnit::class, 'property_unit_id');
    }

    /**
     * All invoice types attached to this invoice through its items.
     * Used for checking e.g. whether a rent type exists on this invoice.
     */
    public function invoiceTypes(): HasManyThrough
    {
        return $this->hasManyThrough(
            InvoiceType::class,
            InvoiceItem::class,
            'invoice_id',       // FK on invoice_items
            'id',               // FK on invoice_types
            'id',               // local key on invoices
            'invoice_type_id'   // local key on invoice_items
        );
    }

    /**
     * The rent portion of this invoice — the total of items whose invoice type is
     * "Rent" (the system's per-owner rent type is named exactly "Rent"). Used to
     * scope Centresidence deduct-at-source (facility + infrastructure repayment) to
     * rent only, so late fees, deposits and other charges pass through to the owner
     * untouched.
     */
    public function rentPortion(): float
    {
        return (float) $this->invoiceItems()
            ->whereHas('invoiceType', fn ($q) => $q->whereRaw('LOWER(name) = ?', ['rent']))
            ->sum('amount');
    }

    /**
     * The order associated with this invoice (any payment status).
     */
    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }

    /**
     * Only the successfully paid order for this invoice.
     */
    public function paidOrder(): HasOne
    {
        return $this->hasOne(Order::class)
            ->where('payment_status', INVOICE_STATUS_PAID)
            ->latest();
    }

    // ── Helpers ───────────────────────────────────────────────

    /**
     * Check whether this invoice has a Rent item (case-insensitive).
     */
    public function hasRentItem(): bool
    {
        return $this->invoiceItems()
            ->whereHas('invoiceType', fn($q) => $q->whereRaw('LOWER(name) = ?', ['rent']))
            ->exists();
    }

    // ── Boot ──────────────────────────────────────────────────

    /** Cached per DB connection — the paid_at column check must not cost a schema query on every save. */
    private static array $paidAtColumn = [];

    public static function hasPaidAtColumn(): bool
    {
        try {
            $conn = (new static())->getConnectionName() ?: config('database.default');
            return self::$paidAtColumn[$conn] ??= \Illuminate\Support\Facades\Schema::connection($conn)->hasColumn('invoices', 'paid_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function boot()
    {
        parent::boot();
        self::created(function ($model) {
            $model->invoice_no = $model->name . '-' . sprintf("%'.08d", $model->id);
            $model->save();
        });

        // When the money was received (rental income tax counts rent by the month it was RECEIVED).
        self::saving(function ($model) {
            if ($model->isDirty('status') && (int) $model->status === INVOICE_STATUS_PAID && empty($model->paid_at)
                && self::hasPaidAtColumn()) {
                $model->paid_at = now();
            }
        });

        // ONE place that sees every route an invoice becomes PAID (STK webhook, polling fallback,
        // owner mark-paid, caretaker cash, API). After commit, so a rolled-back payment never acts.
        //  • records any deposit line as HELD (idempotent per line — the webhook/polling paths already
        //    call it; this closes the gap for cash/owner-confirmed payments);
        //  • a paid MOVE-IN invoice activates its booking (auto-booking: payment secures the unit).
        self::updated(function ($model) {
            if (! $model->wasChanged('status') || (int) $model->status !== INVOICE_STATUS_PAID) {
                return;
            }
            $id = (int) $model->id;
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($id) {
                $invoice = self::find($id);
                if (! $invoice) {
                    return;
                }
                app(\App\Services\DepositService::class)->recordFromPaidInvoice($invoice);
                app(\App\Services\TenantApplicationService::class)->onInvoicePaid($id);
            });
        });
    }
}