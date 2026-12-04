<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\TaxSetting;
use Illuminate\Http\Request;

/**
 * Owner settings that belong to THIS owner only.
 *
 * SECURITY (2026-12-04): this controller used to carry the install template's global settings
 * screens — general/colour/font/SMTP — whose update actions wrote ANY platform-wide `settings` key
 * (including the platform's own rent and marketplace M-Pesa account ids) and ANY `.env` value, for
 * any logged-in owner. Those routes, actions and views are gone; platform settings live in the admin
 * panel only. Never reintroduce a write here that isn't keyed to auth()->id().
 */
class SettingController extends Controller
{
    public function taxSetting()
    {
        $data['pageTitle'] = __("Tax Setting");
        $data['subTaxSettingActiveClass']  = 'active';
        $data['tax'] = taxSetting(auth()->id());
        return view('owner.setting.tax-setting')->with($data);
    }

    public function taxSettingUpdate(Request $request)
    {
        TaxSetting::updateOrCreate(['owner_user_id' => auth()->id()], [
            'owner_user_id' => auth()->id(),
            'type' => $request->type == TAX_TYPE_PERCENTAGE ? TAX_TYPE_PERCENTAGE : TAX_TYPE_FIXED,
        ]);

        return back()->with('success', __(UPDATED_SUCCESSFULLY));
    }

    /** The owner's invoice-number prefix — the ONE place it's set; every new invoice reads it. */
    public function invoicePrefixUpdate(Request $request)
    {
        $request->validate(['invoice_prefix' => ['nullable', 'string', 'max:12']]);

        $clean = ownerInvoicePrefixClean((string) $request->input('invoice_prefix', ''));
        // Blank = go back to the default made from the company name.
        Owner::where('user_id', auth()->id())->update(['invoice_prefix' => $clean !== '' ? $clean : null]);

        return back()->with('success', __('Invoice prefix saved. New invoices will be numbered :p-…', [
            'p' => ownerInvoicePrefix((int) auth()->id()),
        ]));
    }
}
