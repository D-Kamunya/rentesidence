<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Admin → Settings → Rental Income Tax. KRA changes MRI rates through Finance Acts, so the rates
 * live here (not in code). One step of history: the current rate applies from a date; months before
 * it use the previous rate — so past months are never re-taxed at a new rate.
 */
class TaxSettingsController extends Controller
{
    public function index()
    {
        return view('admin.setting.tax-settings', [
            'pageTitle'    => __('Rental Income Tax'),
            'rate'         => getOption('mri_tax_rate', 7.5),
            'rateFrom'     => getOption('mri_tax_rate_from'),
            'ratePrevious' => getOption('mri_tax_rate_previous'),
            'levyRate'     => getOption('mri_housing_levy_rate', 0),
            'dueDay'       => getOption('mri_due_day', 20),
            'reminderDays' => getOption('mri_reminder_days', 4),
            'subTaxSettingActiveClass' => 'active',
        ]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'mri_tax_rate'          => 'required|numeric|min:0|max:100',
            'mri_tax_rate_from'     => 'nullable|date',
            'mri_tax_rate_previous' => 'nullable|required_with:mri_tax_rate_from|numeric|min:0|max:100',
            'mri_housing_levy_rate' => 'required|numeric|min:0|max:100',
            'mri_due_day'           => 'required|integer|min:1|max:28',
            'mri_reminder_days'     => 'required|integer|min:1|max:15',
        ]);
        foreach (['mri_tax_rate', 'mri_tax_rate_from', 'mri_tax_rate_previous', 'mri_housing_levy_rate', 'mri_due_day', 'mri_reminder_days'] as $k) {
            setOption($k, $request->input($k) ?? '');
        }
        return back()->with('success', __('Rental income tax settings saved.'));
    }
}
