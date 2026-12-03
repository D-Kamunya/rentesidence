<?php

namespace App\Services\Tax;

use App\Mail\Concerns\SendsCsMail;
use App\Models\MriReport;
use App\Models\Owner;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Kenya Monthly Rental Income (MRI) — the report a residential landlord files on iTax each month.
 *
 * WHAT COUNTS (deliberately strict, so the figure is defensible):
 *  - RENT only — invoice lines of the owner's "Rent" type. Deposits are the tenant's money (never
 *    income); late fees and other charges are not rent.
 *  - RECEIVED in the month — by invoices.paid_at (when the money arrived), not when it was billed.
 *  - RESIDENTIAL units only — a unit's own use, else its property's (mixed → residential unless the
 *    unit says commercial). Commercial rent is outside MRI.
 *
 * The owner files it themselves; we prepare, remind and keep the history. We never file on their
 * behalf. Rate + due day are CONFIG (options), not code — KRA changes them.
 */
class MriReportService
{
    use SendsCsMail;

    public const USAGE_RESIDENTIAL = 'residential';
    public const USAGE_COMMERCIAL  = 'commercial';
    public const USAGE_MIXED       = 'mixed';

    /**
     * The MRI rate for a month. KRA changes it (Finance Acts), so it's ADMIN CONFIG with one step of
     * history: `mri_tax_rate` applies from `mri_tax_rate_from`; earlier months use
     * `mri_tax_rate_previous`. A month is taxed at the rate in force for THAT month.
     */
    public function rate(?Carbon $period = null): float
    {
        $current = (float) getOption('mri_tax_rate', 7.5);
        $from = getOption('mri_tax_rate_from');
        if ($period && $from) {
            try {
                if ($period->copy()->startOfMonth()->lt(Carbon::parse($from)->startOfMonth())) {
                    return (float) getOption('mri_tax_rate_previous', $current);
                }
            } catch (\Throwable $e) {
                // bad date in config → current rate
            }
        }
        return $current;
    }

    /** Affordable Housing Levy on gross rent, % (0 = not applied). Admin config. */
    public function levyRate(): float
    {
        return max(0.0, (float) getOption('mri_housing_levy_rate', 0));
    }

    public function dueDay(): int
    {
        return max(1, min(28, (int) getOption('mri_due_day', 20)));
    }

    /** The month's due date: the due day of the FOLLOWING month. */
    public function dueDate(Carbon $period): Carbon
    {
        return $period->copy()->startOfMonth()->addMonthNoOverflow()->day($this->dueDay());
    }

    /**
     * A unit's effective use. Residential/commercial properties decide for all their units; only a
     * property used for BOTH (mixed) looks at the unit's own choice (default residential).
     */
    public static function effectiveUsage(?string $unitUsage, ?string $propertyUsage): string
    {
        if ($propertyUsage === self::USAGE_MIXED) {
            return $unitUsage === self::USAGE_COMMERCIAL ? self::USAGE_COMMERCIAL : self::USAGE_RESIDENTIAL;
        }
        return $propertyUsage === self::USAGE_COMMERCIAL ? self::USAGE_COMMERCIAL : self::USAGE_RESIDENTIAL;
    }

    /**
     * The figures for one month, computed live.
     *
     * @return array{period:Carbon, gross:float, tax:float, rate:float, due:Carbon, payments:int, units:int, commercial_excluded:float, lines:Collection}
     */
    public function compute(int $ownerId, Carbon $period, ?int $propertyId = null): array
    {
        $start = $period->copy()->startOfMonth();
        $end   = $start->copy()->endOfMonth();

        $rows = DB::table('invoices')
            ->join('invoice_items', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('invoice_types', 'invoice_types.id', '=', 'invoice_items.invoice_type_id')
            ->leftJoin('property_units', 'property_units.id', '=', 'invoices.property_unit_id')
            ->leftJoin('properties', 'properties.id', '=', 'invoices.property_id')
            ->leftJoin('tenants', 'tenants.id', '=', 'invoices.tenant_id')
            ->leftJoin('users', 'users.id', '=', 'tenants.user_id')
            ->where('invoices.owner_user_id', $ownerId)
            ->where('invoices.status', INVOICE_STATUS_PAID)
            ->whereNull('invoices.deleted_at')
            ->whereBetween('invoices.paid_at', [$start, $end])
            ->whereRaw('LOWER(invoice_types.name) = ?', ['rent'])
            // A single-property VIEW (performance). The return itself always covers ALL properties.
            ->when($propertyId, fn ($q) => $q->where('invoices.property_id', $propertyId))
            ->groupBy('invoices.id', 'invoices.invoice_no', 'invoices.paid_at', 'invoices.month', 'invoices.property_unit_id', 'invoices.property_id',
                'property_units.unit_name', 'property_units.usage', 'properties.name', 'properties.usage', 'users.first_name', 'users.last_name')
            ->orderBy('invoices.paid_at')
            ->get([
                'invoices.id', 'invoices.invoice_no', 'invoices.paid_at', 'invoices.month', 'invoices.property_unit_id', 'invoices.property_id',
                'property_units.unit_name', 'property_units.usage as unit_usage', 'properties.name as property_name',
                'properties.usage as property_usage', 'users.first_name', 'users.last_name',
                DB::raw('SUM(invoice_items.amount) as rent'),
            ]);

        $lines = collect();
        $commercial = 0.0;
        foreach ($rows as $r) {
            $rent = round((float) $r->rent, 2);
            if (self::effectiveUsage($r->unit_usage, $r->property_usage) === self::USAGE_COMMERCIAL) {
                $commercial += $rent;
                continue;
            }
            $lines->push([
                'property_id' => (int) ($r->property_id ?? 0),
                'invoice'  => $r->invoice_no ?: ('#' . $r->id),
                'paid_at'  => Carbon::parse($r->paid_at),
                'billed'   => (string) $r->month,
                'property' => (string) $r->property_name,
                'unit'     => (string) ($r->unit_name ?: ('#' . $r->property_unit_id)),
                'unit_id'  => (int) $r->property_unit_id,
                'tenant'   => trim($r->first_name . ' ' . $r->last_name),
                'rent'     => $rent,
            ]);
        }

        $gross = round((float) $lines->sum('rent'), 2);
        $rate  = $this->rate($start);
        $levyRate = $this->levyRate();
        $tax  = round($gross * $rate / 100, 2);
        $levy = round($gross * $levyRate / 100, 2);

        return [
            'period' => $start, 'gross' => $gross, 'rate' => $rate, 'tax' => $tax,
            'levy_rate' => $levyRate, 'levy' => $levy, 'total' => round($tax + $levy, 2),
            'due' => $this->dueDate($start), 'payments' => $lines->count(), 'units' => $lines->pluck('unit_id')->unique()->count(),
            'commercial_excluded' => round($commercial, 2), 'lines' => $lines,
            // Subtotals per property — one return covers them all; this shows where it came from.
            'by_property' => $lines->groupBy('property_id')->map(fn ($g) => [
                'property' => $g->first()['property'], 'gross' => round((float) $g->sum('rent'), 2), 'payments' => $g->count(),
            ])->sortByDesc('gross')->values(),
        ];
    }

    /**
     * Save (or refresh) the month's report. A FILED report is frozen — what the owner filed stays the
     * record, even if a late payment is recorded afterwards.
     */
    public function prepare(int $ownerId, Carbon $period): MriReport
    {
        $start = $period->copy()->startOfMonth();
        // whereDate: compare the DATE, never a stored datetime string.
        $report = MriReport::where('owner_user_id', $ownerId)->whereDate('period', $start->toDateString())->first()
            ?? new MriReport(['owner_user_id' => $ownerId, 'period' => $start->toDateString()]);
        if ($report->exists && $report->filed_at) {
            return $report;
        }
        $c = $this->compute($ownerId, $start);
        $report->fill([
            'gross_rent' => $c['gross'], 'tax_rate' => $c['rate'], 'tax_due' => $c['tax'],
            'levy_rate' => $c['levy_rate'], 'levy_due' => $c['levy'],
            'payments_count' => $c['payments'], 'units_count' => $c['units'],
            'due_date' => $c['due']->toDateString(), 'prepared_at' => now(),
        ])->save();
        return $report;
    }

    public function markFiled(int $ownerId, int $reportId, ?string $reference): MriReport
    {
        $report = MriReport::where('owner_user_id', $ownerId)->findOrFail($reportId);
        $report->filed_at = now();
        $report->filed_reference = $reference !== null ? mb_substr(trim($reference), 0, 100) : null;
        $report->save();
        return $report;
    }

    public function unmarkFiled(int $ownerId, int $reportId): MriReport
    {
        $report = MriReport::where('owner_user_id', $ownerId)->findOrFail($reportId);
        $report->filed_at = null;
        $report->filed_reference = null;
        $report->save();
        return $report;
    }

    /** Does the owner have any residential unit (the only ones MRI covers)? */
    public function hasResidential(int $ownerId): bool
    {
        return DB::table('property_units')
            ->join('properties', 'properties.id', '=', 'property_units.property_id')
            ->where('properties.owner_user_id', $ownerId)
            ->whereNull('property_units.deleted_at')->whereNull('properties.deleted_at')
            ->get(['property_units.usage as u', 'properties.usage as p'])
            ->contains(fn ($r) => self::effectiveUsage($r->u, $r->p) === self::USAGE_RESIDENTIAL);
    }

    public function settings(int $ownerId): array
    {
        $o = Owner::where('user_id', $ownerId)->first(['mri_auto', 'mri_accountant_email']);
        return ['auto' => $o ? (bool) $o->mri_auto : true, 'accountant_email' => $o?->mri_accountant_email];
    }

    public function saveSettings(int $ownerId, bool $auto, ?string $accountantEmail): void
    {
        $o = Owner::firstOrCreate(['user_id' => $ownerId]);
        $o->mri_auto = $auto;
        $o->mri_accountant_email = $accountantEmail ?: null;
        $o->save();
    }

    /* ─────────────────────────── Monthly automation ─────────────────────────── */

    /** Owners whose monthly report should be prepared + sent: auto on, and residential units. */
    public function autoOwners(): Collection
    {
        $off = Schema::hasColumn('owners', 'mri_auto')
            ? Owner::where('mri_auto', false)->pluck('user_id')->all() : [];
        return DB::table('properties')->whereNull('deleted_at')
            ->whereNotIn('owner_user_id', $off ?: [0])
            ->distinct()->pluck('owner_user_id')
            ->filter(fn ($id) => $id && $this->hasResidential((int) $id))
            ->values();
    }

    /** 1st of the month: prepare last month's report and tell the owner (+ accountant copy). */
    public function prepareAndNotify(int $ownerId, Carbon $period): ?MriReport
    {
        $report = $this->prepare($ownerId, $period);
        if ($report->notified_at || (float) $report->gross_rent <= 0) {
            return $report; // already sent, or nothing received — no message for a zero month
        }
        $this->notifyPrepared($ownerId, $report);
        $report->notified_at = now();
        $report->save();
        return $report;
    }

    /** A few days before the due date: remind owners who haven't marked it filed. */
    public function remindUnfiled(Carbon $today): int
    {
        $n = 0;
        $reports = MriReport::whereNull('filed_at')->whereNull('reminded_at')->where('gross_rent', '>', 0)
            ->whereDate('due_date', '>=', $today->toDateString())
            ->whereDate('due_date', '<=', $today->copy()->addDays((int) getOption('mri_reminder_days', 4))->toDateString())
            ->get();
        foreach ($reports as $r) {
            if (! $this->settings((int) $r->owner_user_id)['auto']) {
                continue;
            }
            $this->notify((int) $r->owner_user_id, $r,
                __('Rental income tax due :date', ['date' => $r->due_date->format('j M')]),
                __('Your :month MRI return is due on :date: rent received :gross, to pay :tax. Mark it filed once done.', [
                    'month' => $r->period->format('F'), 'date' => $r->due_date->format('j M Y'),
                    'gross' => $this->money($r->gross_rent), 'tax' => $this->money((float) $r->tax_due + (float) $r->levy_due),
                ]), false);
            // The deadline nudge also goes by SMS — 1 credit from the OWNER's own SMS balance, skipped
            // free when they have none or no phone (same rule as application alerts). At most one a month.
            app(\App\Services\TenantApplicationService::class)->smsOwner((int) $r->owner_user_id,
                __(':app: your :month rental income tax return is due :date — :amount to pay. File on iTax, then mark it filed.', [
                    'app' => getOption('app_name') ?: 'Centresidence', 'month' => $r->period->format('F'),
                    'date' => $r->due_date->format('j M'), 'amount' => $this->money((float) $r->tax_due + (float) $r->levy_due),
                ]));
            $r->reminded_at = now();
            $r->save();
            $n++;
        }
        return $n;
    }

    private function notifyPrepared(int $ownerId, MriReport $r): void
    {
        // One return covers every property; with several, say where the rent came from.
        $breakdown = '';
        try {
            $bp = $this->compute($ownerId, $r->period)['by_property'];
            if ($bp->count() > 1) {
                $breakdown = ' ' . __('By property:') . ' ' . $bp->map(fn ($p) => $p['property'] . ' ' . $this->money($p['gross']))->implode(' · ') . '.';
            }
        } catch (\Throwable $e) {
        }
        $this->notify($ownerId, $r,
            __(':month rental income report is ready', ['month' => $r->period->format('F')]),
            __('Rent received in :month: :gross. Rental income tax at :rate%: :tax:levy, due by :date. File it on iTax, then mark it filed.', [
                'month' => $r->period->format('F Y'), 'gross' => $this->money($r->gross_rent),
                'rate' => rtrim(rtrim(number_format((float) $r->tax_rate, 2), '0'), '.'),
                'tax' => $this->money($r->tax_due), 'date' => $r->due_date->format('j M Y'),
                'levy' => (float) $r->levy_due > 0 ? ' ' . __('plus housing levy :levy', ['levy' => $this->money($r->levy_due)]) : '',
            ]) . $breakdown, true);
    }

    /** Bell + email to the owner; on the "prepared" notice also a PDF copy to their accountant. */
    private function notify(int $ownerId, MriReport $r, string $title, string $body, bool $copyAccountant): void
    {
        try {
            $owner = User::find($ownerId);
            if (! $owner) {
                return;
            }
            $url = route('owner.tax.mri.index', ['month' => $r->period->format('Y-m')]);
            $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $ownerId);
            addNotification($title, $body, $url, null, $ownerId, $sender);
            $this->sendCs([$owner->email], $title, [
                'eyebrow' => __('Rental income tax'),
                'title'   => $title,
                'blocks'  => [
                    ['type' => 'text', 'html' => e($body)],
                    ['type' => 'button', 'label' => __('Open the report'), 'url' => $url],
                ],
                'footnote' => __('Prepared from rent received on residential units. You file it yourself on iTax — we never file on your behalf.'),
            ]);

            $accountant = $this->settings($ownerId)['accountant_email'];
            if ($copyAccountant && $accountant) {
                $pdf = $this->pdfPath($ownerId, $r->period);
                $this->sendCs([$accountant], __(':name — :month rental income report', ['name' => trim($owner->first_name . ' ' . $owner->last_name), 'month' => $r->period->format('F Y')]), [
                    'eyebrow' => __('Rental income tax'),
                    'title'   => __(':month rental income report', ['month' => $r->period->format('F Y')]),
                    'blocks'  => [['type' => 'text', 'html' => e(__(':name asked us to send you their monthly rental income report. :body', [
                        'name' => trim($owner->first_name . ' ' . $owner->last_name), 'body' => $body,
                    ]))]],
                ], $pdf ? [['path' => $pdf, 'as' => 'MRI-' . $r->period->format('Y-m') . '.pdf', 'mime' => 'application/pdf']] : []);
            }
        } catch (\Throwable $e) {
            Log::warning('MRI notify failed', ['owner' => $ownerId, 'report' => $r->id, 'error' => $e->getMessage()]);
        }
    }

    /* ───────────────────────────── Exports ───────────────────────────── */

    /** CSV (opens in Excel) of the month's rent received. */
    public function csv(int $ownerId, Carbon $period): string
    {
        $c = $this->compute($ownerId, $period);
        $out = fopen('php://temp', 'r+');
        fputcsv($out, [__('Rental income (MRI) report'), $c['period']->format('F Y')]);
        fputcsv($out, [__('Date received'), __('Property'), __('Unit'), __('Tenant'), __('Invoice'), __('Rent received')]);
        foreach ($c['lines'] as $l) {
            fputcsv($out, [$l['paid_at']->format('Y-m-d'), $l['property'], $l['unit'], $l['tenant'], $l['invoice'], number_format($l['rent'], 2, '.', '')]);
        }
        fputcsv($out, []);
        if ($c['by_property']->count() > 1) {
            foreach ($c['by_property'] as $p) {
                fputcsv($out, [__('Subtotal') . ' — ' . $p['property'], '', '', '', '', number_format($p['gross'], 2, '.', '')]);
            }
        }
        fputcsv($out, [__('Total rent received'), '', '', '', '', number_format($c['gross'], 2, '.', '')]);
        fputcsv($out, [__('Tax rate'), '', '', '', '', $c['rate'] . '%']);
        fputcsv($out, [__('Tax due'), '', '', '', '', number_format($c['tax'], 2, '.', '')]);
        if ($c['levy'] > 0) {
            fputcsv($out, [__('Housing levy') . ' (' . $c['levy_rate'] . '%)', '', '', '', '', number_format($c['levy'], 2, '.', '')]);
            fputcsv($out, [__('Total to pay'), '', '', '', '', number_format($c['total'], 2, '.', '')]);
        }
        fputcsv($out, [__('Due by'), '', '', '', '', $c['due']->format('Y-m-d')]);
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    public function pdfHtml(int $ownerId, Carbon $period): string
    {
        $c = $this->compute($ownerId, $period);
        $owner = User::find($ownerId);
        return view('owner.tax.mri-pdf', ['c' => $c, 'owner' => $owner, 'money' => fn ($v) => $this->money($v)])->render();
    }

    /** Writes the PDF to a temp file (for email attachments); null if PDF rendering isn't available. */
    public function pdfPath(int $ownerId, Carbon $period): ?string
    {
        try {
            $path = storage_path('app/tmp/mri-' . $ownerId . '-' . $period->format('Y-m') . '.pdf');
            @mkdir(dirname($path), 0775, true);
            \Barryvdh\DomPDF\Facade\Pdf::loadHTML($this->pdfHtml($ownerId, $period))->setPaper('a4')->save($path);
            return $path;
        } catch (\Throwable $e) {
            Log::warning('MRI PDF failed', ['owner' => $ownerId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    public function money($v): string
    {
        try {
            // currencyPrice() returns a bare 0 for zero — always show the currency + decimals.
            if ((float) $v == 0.0) {
                $sym = trim((string) getCurrencySymbol()) ?: 'KES';
                return getCurrencyPlacement() === 'after' ? '0.00 ' . $sym : $sym . ' 0.00';
            }
            return (string) currencyPrice((float) $v);
        } catch (\Throwable $e) {
            return 'KES ' . number_format((float) $v, 2);
        }
    }
}
