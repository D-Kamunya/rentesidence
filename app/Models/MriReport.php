<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One owner's Monthly Rental Income (MRI) report for one month — see App\Services\Tax\MriReportService. */
class MriReport extends Model
{
    protected $fillable = [
        'owner_user_id', 'period', 'gross_rent', 'tax_rate', 'tax_due', 'levy_rate', 'levy_due', 'payments_count', 'units_count',
        'due_date', 'prepared_at', 'notified_at', 'reminded_at', 'filed_at', 'filed_reference',
    ];

    protected $casts = [
        'period'      => 'date',
        'due_date'    => 'date',
        'gross_rent'  => 'decimal:2',
        'tax_rate'    => 'decimal:2',
        'tax_due'     => 'decimal:2',
        'levy_rate'   => 'decimal:2',
        'levy_due'    => 'decimal:2',
        'prepared_at' => 'datetime',
        'notified_at' => 'datetime',
        'reminded_at' => 'datetime',
        'filed_at'    => 'datetime',
    ];
}
