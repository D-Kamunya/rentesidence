<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\MriReport;
use App\Services\Tax\MriReportService;
use App\Traits\ResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Owner → Report → Rental Income Tax: the monthly MRI report (Kenya). The owner files on iTax. */
class MriReportController extends Controller
{
    use ResponseTrait;

    public function __construct(private MriReportService $mri)
    {
    }

    public function index(Request $request)
    {
        $ownerId = (int) auth()->id();
        $current = now()->startOfMonth();

        $selected = $current->copy()->subMonthNoOverflow(); // last full month by default
        if (preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month'))) {
            $m = Carbon::createFromFormat('Y-m', $request->query('month'))->startOfMonth();
            if ($m->lte($current)) {
                $selected = $m;
            }
        }

        // Optional single-property VIEW (how one building is doing). Filing is always for ALL
        // properties together — one return per landlord — so a property view never files.
        $properties = \App\Models\Property::where('owner_user_id', $ownerId)->orderBy('name')->get(['id', 'name', 'usage'])
            ->filter(fn ($p) => ($p->usage ?? 'residential') !== 'commercial')->values();
        $propertyId = (int) $request->query('property');
        if ($propertyId && ! $properties->contains('id', $propertyId)) {
            $propertyId = 0;
        }

        $stored = MriReport::where('owner_user_id', $ownerId)
            ->whereDate('period', '>=', $current->copy()->subMonths(11)->toDateString())
            ->get()->keyBy(fn ($r) => $r->period->format('Y-m'));

        // The last 12 months, newest first. Figures are live except for FILED months (frozen).
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $p = $current->copy()->subMonthsNoOverflow($i);
            $key = $p->format('Y-m');
            $r = $stored->get($key);
            // Filed months show the frozen filed figures — except in a single-property view.
            $frozen = $r && $r->filed_at && ! $propertyId;
            $c = $frozen ? null : $this->mri->compute($ownerId, $p, $propertyId ?: null);
            $months[] = [
                'key' => $key, 'label' => $p->format('F Y'), 'in_progress' => $i === 0,
                'gross' => $frozen ? (float) $r->gross_rent : $c['gross'],
                // What's payable: MRI + housing levy (when the levy is switched on).
                'tax'   => $frozen ? (float) $r->tax_due + (float) $r->levy_due : $c['total'],
                'due'   => $this->mri->dueDate($p), 'report' => $r,
            ];
        }

        $detail = $this->mri->compute($ownerId, $selected, $propertyId ?: null);
        // Any month can be opened (older than the 12 listed) — look its saved report up directly.
        $selectedReport = $stored->get($selected->format('Y-m'))
            ?? MriReport::where('owner_user_id', $ownerId)->whereDate('period', $selected->toDateString())->first();

        return view('owner.tax.mri', [
            'pageTitle'      => __('Rental Income Tax'),
            'hasResidential' => $this->mri->hasResidential($ownerId),
            'settings'       => $this->mri->settings($ownerId),
            'months'         => $months,
            'properties'     => $properties,
            'propertyId'     => $propertyId,
            'selected'       => $selected,
            'isCurrent'      => $selected->equalTo($current),
            'detail'         => $detail,
            'selectedReport' => $selectedReport,
            'money'          => fn ($v) => $this->mri->money($v),
            'subNavMriMMActiveClass' => 'mm-active',
            'subNavMriActiveClass'   => 'active',
        ]);
    }

    public function download(Request $request, string $month)
    {
        $ownerId = (int) auth()->id();
        $period = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $name = 'rental-income-' . $month;

        if ($request->query('format') === 'pdf') {
            $path = $this->mri->pdfPath($ownerId, $period);
            if ($path) {
                return response()->download($path, $name . '.pdf')->deleteFileAfterSend(true);
            }
        }
        return response($this->mri->csv($ownerId, $period), 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '.csv"',
        ]);
    }

    public function saveSettings(Request $request)
    {
        $request->validate(['accountant_email' => 'nullable|email|max:191']);
        $this->mri->saveSettings((int) auth()->id(), $request->boolean('auto'), $request->input('accountant_email'));
        return $this->success([], __('Saved.'));
    }

    /** Mark a past month filed — prepares (and so freezes) that month's report first if needed. */
    public function markFiled(Request $request, string $month)
    {
        $request->validate(['reference' => 'nullable|string|max:100']);
        $period = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        if ($period->gte(now()->startOfMonth())) {
            return $this->error([], __('You can mark a month filed once it has ended.'));
        }
        $report = $this->mri->prepare((int) auth()->id(), $period);
        $this->mri->markFiled((int) auth()->id(), $report->id, $request->input('reference'));
        return $this->success([], __('Marked as filed.'));
    }

    public function unmarkFiled(string $month)
    {
        $period = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $report = MriReport::where('owner_user_id', (int) auth()->id())->whereDate('period', $period->toDateString())->firstOrFail();
        $this->mri->unmarkFiled((int) auth()->id(), $report->id);
        return $this->success([], __('Filed mark removed.'));
    }
}
