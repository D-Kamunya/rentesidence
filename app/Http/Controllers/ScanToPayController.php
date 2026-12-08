<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Tenant;
use App\Services\PayCard\PayCardService;

/**
 * The tenant's personal pay link (/rent/pay/{token}, a STABLE per-tenant token): the per-tenant scan
 * card, and the link the property pay card re-sends. It routes to the existing instant-pay checkout —
 * no new money path.
 *
 * Which month (pay-card sitting, decision 3, 2026-12-07): ONE unpaid invoice → straight to it. TWO OR
 * MORE → the tenant picks; nothing is preselected, so nobody pays October believing it was December.
 */
class ScanToPayController extends Controller
{
    public function resolve(string $token)
    {
        $tenant = $this->tenant($token);
        if (! $tenant) {
            return $this->inactive();
        }

        // This phone opened the tenant's own link: remember it so the property card goes straight in.
        $remember = cookie(PayCardService::REMEMBER_COOKIE, (string) $tenant->id, PayCardService::REMEMBER_MINUTES);

        $unpaid = PayCardService::unpaidFor((int) $tenant->id);

        if ($unpaid->isEmpty()) {
            return response()->view('scan-pay.notice', [
                'pageTitle' => __('All paid up'),
                'heading'   => __('You’re all paid up 🎉'),
                'message'   => __('There’s nothing due right now. Scan again when your next invoice is issued.'),
            ])->withCookie($remember);
        }

        if ($unpaid->count() === 1) {
            return redirect()->route('instant.invoice.pay', ['token' => PayCardService::liveToken($unpaid->first())])
                ->withCookie($remember);
        }

        $tenant->loadMissing(['user', 'property', 'unit']);

        return response()->view('scan-pay.choose', [
            'pageTitle' => __('Choose what to pay'),
            'tenant'    => $tenant,
            'token'     => $token,
            'invoices'  => $unpaid->load('invoiceItems.invoiceType'),
        ])->withCookie($remember);
    }

    /** The month the tenant picked. Only ever one of THIS tenant's own unpaid invoices. */
    public function pick(string $token, $invoiceId)
    {
        $tenant = $this->tenant($token);
        if (! $tenant) {
            return $this->inactive();
        }

        $invoice = Invoice::where('tenant_id', $tenant->id)
            ->whereIn('status', [INVOICE_STATUS_PENDING, INVOICE_STATUS_OVER_DUE])
            ->findOrFail($invoiceId);
        abort_if((float) $invoice->amount <= 0, 404); // a credit, not something to pay

        return redirect()->route('instant.invoice.pay', ['token' => PayCardService::liveToken($invoice)]);
    }

    private function tenant(string $token): ?Tenant
    {
        $tenant = Tenant::with('user')->where('pay_token', $token)->first();

        return ($tenant && (int) $tenant->status !== TENANT_STATUS_CLOSE) ? $tenant : null;
    }

    private function inactive()
    {
        return response()->view('scan-pay.notice', [
            'pageTitle' => __('Payment code inactive'),
            'heading'   => __('This payment code isn’t active'),
            'message'   => __('The tenancy may have ended. Please check with your landlord.'),
        ], 410);
    }
}
