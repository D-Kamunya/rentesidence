@php
    use Illuminate\Support\Str;
    // Must match the INVOICE_STATUS_* constants: 0 pending, 1 paid, 2 OVERDUE
    // (not "Cancelled" — labelling an overdue invoice as cancelled discourages
    // the tenant who came here to pay it).
    $statusMap = [
        0 => ['label' => 'Pending', 'class' => 'warning'],
        1 => ['label' => 'Paid', 'class' => 'success'],
        2 => ['label' => 'Overdue', 'class' => 'danger'],
    ];

    // Unpaid and past its due date reads "Overdue" (nothing writes status 2; same rule as the
    // month picker and the "You also owe" tags: invoiceIsOverdue()).
    $status = invoiceIsOverdue($invoice)
        ? $statusMap[2]
        : ($statusMap[$invoice->status] ?? ['label' => 'Unknown', 'class' => 'secondary']);

    // What the invoice is FOR — this page isn't rent-only (repairs, utilities, etc. are paid here
    // too), so show the actual invoice type(s) instead of assuming "Rent".
    $typeLabel = $invoice->invoiceItems
        ->map(fn ($i) => optional($i->invoiceType)->name)
        ->filter()
        ->unique()
        ->implode(', ');

    $mpesaNumber = old('mpesa_number');

    if (!$mpesaNumber) {
        if (
            $invoice->status == 1 &&
            $invoice->paidOrder &&
            Str::startsWith($invoice->paidOrder->payment_id, 'ws_CO')
        ) {
            // Paid: the field is read-only display only — show the payer's number MASKED,
            // since this bearer link can be forwarded/leaked to someone other than the payer.
            $mpesaNumber = maskPhone(mpesaPhoneFromReference($invoice->paidOrder->payment_id));
        } else {
            // Unpaid: prefill the registered number so the tenant (or their parent) can
            // pay or edit it — the whole point of the pay-with-a-different-number flow.
            $mpesaNumber = $invoice->tenant->user->contact_number ?? '';
        }
    }
@endphp

@extends('layouts.app')

@push('title')
    {{ __('Pay invoice') }} -
@endpush

@section('content')
<style>
    :root {
        --cs-blue: #185FA5;
        --cs-blue-hover: #0F4A84;
        --cs-checkout-bg: #f4f6f9;
    }

    /* Standalone, viewport-centred checkout. This is a guest page with NO dashboard
       sidebar, so it must NOT inherit .main-content's 240px sidebar margin (which was
       shoving the card off-centre to the right on desktop). */
    .cs-checkout-wrap {
        min-height: 100vh;
        display: flex;
        align-items: flex-start;
        justify-content: center;
        background: var(--cs-checkout-bg);
        padding: 48px 16px;
    }

    /* Header: CS-blue gradient with the authentic M-Pesa green accent border */
    .custom-card-header {
        background: linear-gradient(135deg, var(--cs-blue) 0%, var(--cs-blue-hover) 100%);
        border-bottom: 4px solid #3ab54a; /* M-Pesa Green Border */
    }

    /* Amount in CS-blue (not Bootstrap's generic primary) */
    .cs-amount { color: var(--cs-blue) !important; }

    /* Authentic M-Pesa Green Button */
    .btn-mpesa {
        background-color: #3ab54a;
        border-color: #3ab54a;
        color: white;
        transition: all 0.3s ease;
    }

    .btn-mpesa:hover {
        background-color: #2e8f3b;
        border-color: #2e8f3b;
        color: white;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(58, 181, 74, 0.3);
    }

    .btn-mpesa:disabled {
        background-color: #a5d6a7;
        border-color: #a5d6a7;
    }

    /* Secondary "Print" action — clean CS ghost button that matches the premium feel of the page
       (same shape as the download button, outlined instead of filled). */
    .btn-cs-ghost {
        background: #fff;
        border: 1.5px solid #e5e7eb;
        color: #185FA5;
        transition: border-color .15s ease, background .15s ease, color .15s ease;
    }
    /* The secondary "pay together" button: a calmer size than the main pay button. */
    .cs-bundle-btn { font-size: 15px; padding: 11px 14px; line-height: 1.3; }
    .btn-cs-ghost:hover {
        border-color: #185FA5;
        background: #f0f4fa;
        color: #0F4A84;
    }

    /* "You also owe" / "Still unpaid" — the tenant's other unpaid months. */
    .cs-also-owe { border: 1px solid #F3D9A4; background: #FFF8EB; border-radius: 12px; padding: 12px 14px; }
    .cs-also-owe__title { font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #92590A; margin: 0 0 6px; }
    .cs-also-owe__row { padding: 10px 0; font-size: 14px; color: #374151; }
    .cs-also-owe__row + .cs-also-owe__row { border-top: 1px solid #F3E3C3; }
    .cs-also-owe__top { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; }
    .cs-also-owe__what { min-width: 0; }
    .cs-also-owe__amt { flex: none; font-weight: 700; color: #1B1E22; white-space: nowrap; }
    .cs-also-owe__meta { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 8px; font-size: 12.5px; color: #6B7280; margin-top: 3px; }
    .cs-also-owe__no { white-space: nowrap; }
    .cs-also-owe__act { text-align: right; margin-top: 6px; }
    .cs-also-owe__act a { display: inline-block; font-weight: 700; font-size: 13.5px; color: #185FA5; text-decoration: none; border: 1.5px solid #C9DAEE; background: #fff; border-radius: 999px; padding: 5px 14px; white-space: nowrap; }
    .cs-also-owe__act a:hover { border-color: #185FA5; color: #0F4A84; }
    .cs-type-pill { display: inline-block; font-size: 11.5px; font-weight: 700; border-radius: 999px; padding: 2px 9px; margin: 0 2px; vertical-align: 1px; white-space: nowrap; }
    .cs-switched { background: #E1F5EE; border: 1px solid #B5E3D0; color: #0F5B47; border-radius: 12px; padding: 10px 14px; font-size: 14px; }
    .cs-also-owe__more { font-size: 12.5px; color: #92590A; margin: 8px 0 0; }
    .cs-also-owe__tag { display: inline-block; font-size: 11px; font-weight: 700; color: #B42318; background: #FEE4E2; border-radius: 999px; padding: 1px 8px; }

    /* Prominent "it's paid" cue — the Download button took the spot the big Paid button used to own. */
    .cs-paid-check {
        width: 58px; height: 58px; border-radius: 50%;
        background: #E1F5EE; color: #0F6E56;
        display: flex; align-items: center; justify-content: center;
    }

    /* Printing the paid page as a receipt: drop the form/buttons/overlay and the page chrome,
       keep the invoice summary + header so what prints reads as a clean receipt. */
    @media print {
        body, .cs-checkout-wrap { background:#fff !important; padding:0 !important; }
        .custom-card-header { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
        form, .cs-print-hide, .msw-overlay { display:none !important; }
        .card { box-shadow:none !important; border:1px solid #ddd !important; }
    }
</style>

<div class="cs-checkout-wrap">
    <div class="w-100" style="max-width: 460px;">
                <div class="card shadow-lg border-0 radius-20 overflow-hidden">
                    
                    {{--  Card Header --}}
                    <div class="card-header custom-card-header text-center py-4">
                        @include('partials.checkout-brand', $invoice->status == 1
                            ? ['title' => __('Payment receipt')]
                            : ['title' => __('Secure checkout'), 'secure' => true])
                    </div>

                    <div class="card-body p-4">
                        @if ($invoice->status == 1)
                            {{-- Keep the clear "it's paid" feeling the big green pay button used to carry. --}}
                            <div class="text-center mb-4 cs-print-hide">
                                <div class="cs-paid-check mx-auto mb-2">
                                    <svg width="30" height="30" viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <h5 class="fw-bold mb-0" style="color:#0F6E56;">{{ __('Payment received') }}</h5>
                                <p class="text-muted small mb-0">{{ __(':month is fully paid.', ['month' => $invoice->month]) }}</p>
                            </div>
                        @endif

                        {{-- Invoice summary --}}
                        <div class="border rounded-3 p-3 mb-4 bg-light shadow-sm">
                            <div class="row mb-2">
                                <div class="col-6 text-muted">Invoice No</div>
                                <div class="col-6 text-end fw-bold">#{{ $invoice->invoice_no }}</div>
                            </div>

                            @if ($typeLabel)
                            <div class="row mb-2">
                                <div class="col-6 text-muted">Type</div>
                                <div class="col-6 text-end">@include('partials.invoice-type-pills', ['invoice' => $invoice])</div>
                            </div>
                            @endif

                            <div class="row mb-2">
                                <div class="col-6 text-muted">Billing Month</div>
                                <div class="col-6 text-end fw-semibold">{{ $invoice->month }}</div>
                            </div>

                            <div class="row mb-2">
                                <div class="col-6 text-muted">Issue Date</div>
                                <div class="col-6 text-end fw-semibold">
                                {{ $invoice->created_at->format('d M Y') }}
                                </div>
                            </div>

                            <div class="row mb-2">
                                <div class="col-6 text-muted">Status</div>
                                <div class="col-6 text-end">
                                    <span class="badge rounded-pill bg-{{ $status['class'] }}">
                                        {{ __($status['label']) }}
                                    </span>
                                </div>
                            </div>

                            @if ($invoice->status != 1)
                                    <div class="row mb-2">
                                        <div class="col-6 text-muted">Due Date</div>
                                        <div class="col-6 text-end fw-semibold">
                                            {{ \Carbon\Carbon::parse($invoice->due_date)->format('d M Y') }}
                                        </div>
                                    </div>
                                @endif

                                @if ($invoice->status == 1 && $invoice->paidOrder)
                                    @if (Str::startsWith($invoice->paidOrder->payment_id, 'ws_CO'))
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted">Paid By</div>
                                            <div class="col-6 text-end fw-semibold">
                                                {{ maskPhone(mpesaPhoneFromReference($invoice->paidOrder->payment_id)) }}
                                            </div>
                                        </div>
                                    @endif

                                    <div class="row mb-2">
                                        <div class="col-6 text-muted">Paid On</div>
                                        <div class="col-6 text-end fw-semibold">
                                            {{ $invoice->paidOrder->created_at->format('d M Y H:i') }}
                                        </div>
                                    </div>
                                @endif

                            @include('partials.invoice-breakdown', ['invoice' => $invoice, 'wrapClass' => 'border-top pt-2 mt-2'])

                            <div class="row mb-2 border-top pt-2 mt-2">
                                <div class="col-6 text-muted">Amount</div>
                                <div class="col-6 text-end fw-bold cs-amount fs-5">
                                    KES {{ number_format($invoice->amount, 2) }}
                                </div>
                            </div>
                            @if ($invoice->status != 1 && mpesaWholeShillings($invoice->amount) != round((float) $invoice->amount, 2))
                                <p class="small text-muted text-end mb-2">{{ __('By M-Pesa: KES :amount (M-Pesa charges whole shillings, so the cents are rounded up).', ['amount' => number_format(mpesaWholeShillings($invoice->amount))]) }}</p>
                            @endif

                            <hr class="opacity-50">

                            <div class="row mb-1 small">
                                <div class="col-5 text-muted">Property</div>
                                <div class="col-7 text-end text-truncate">{{ optional($invoice->property)->name }}</div>
                            </div>

                            <div class="row mb-1 small">
                                <div class="col-5 text-muted">Unit</div>
                                <div class="col-7 text-end fw-semibold text-truncate">{{ optional($invoice->propertyUnit)->unit_name }}</div>
                            </div>
                            
                            <div class="row mb-2">
                                <div class="col-6 text-muted">Tenant</div>
                                <div class="col-6 text-end fw-semibold">
                                    {{ optional(optional($invoice->tenant)->user)->name }}
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-6 text-muted">Owner</div>
                                <div class="col-6 text-end fw-semibold">
                                    {{ optional($invoice->landlord)->name }}
                                </div>
                            </div>
                        </div>

                        {{-- Just switched from another month: say so, since two invoices can share a month. --}}
                        @if (session('pay_switched'))
                            <div class="cs-switched mb-3 cs-print-hide" role="status">
                                {{ __('Now paying:') }} <b>{{ $invoice->month }}</b> @include('partials.invoice-type-pills', ['invoice' => $invoice]) · #{{ $invoice->invoice_no }}
                            </div>
                        @endif

                        {{-- The tenant's other unpaid months (same tenant only), right above the pay button.
                             While unpaid: "you also owe", so nobody pays one month thinking it was another.
                             After paying: "still unpaid". The oldest three, then a count. --}}
                        @php
                            $bundleRows = ($invoice->status != 1 && (float) $invoice->amount > 0 && isset($otherUnpaid) && $otherUnpaid->isNotEmpty())
                                ? collect([$invoice])->merge($otherUnpaid)->sortBy(fn ($i) => [$i->due_date, $i->id])->values()
                                : collect();
                        @endphp
                        @if (isset($otherUnpaid) && $otherUnpaid->isNotEmpty())
                            <div class="cs-also-owe mb-4 cs-print-hide">
                                <p class="cs-also-owe__title">
                                    {{ $invoice->status == 1 ? __('Still unpaid') : __('You also owe') }}
                                </p>
                                @foreach ($otherUnpaid->take(3) as $other)
                                    @php $otherOverdue = invoiceIsOverdue($other); @endphp
                                    <div class="cs-also-owe__row">
                                        <div class="cs-also-owe__top">
                                            <span class="cs-also-owe__what"><b>{{ $other->month }}</b> @include('partials.invoice-type-pills', ['invoice' => $other])</span>
                                            <span class="cs-also-owe__amt">KES {{ number_format($other->amount, 2) }}</span>
                                        </div>
                                        <div class="cs-also-owe__meta">
                                            <span>{{ __('due :date', ['date' => \Carbon\Carbon::parse($other->due_date)->format('j M Y')]) }}</span>
                                            <span class="cs-also-owe__no">#{{ $other->invoice_no }}</span>
                                            @if ($otherOverdue)<span class="cs-also-owe__tag">{{ __('Overdue') }}</span>@endif
                                        </div>
                                        <div class="cs-also-owe__act">
                                            <a href="{{ route('instant.invoice.switch', ['token' => $invoice->payment_token, 'invoice' => $other->id]) }}">
                                                {{ $invoice->status == 1 ? __('Pay') : __('Pay this instead') }} →
                                            </a>
                                        </div>
                                    </div>
                                @endforeach
                                @if ($otherUnpaid->count() > 3)
                                    <p class="cs-also-owe__more">{{ __('+ :n more unpaid. Sign in to see them all.', ['n' => $otherUnpaid->count() - 3]) }}</p>
                                @endif
                            </div>
                        @endif

                        {{-- Payment form --}}
                        <form id="instant-invoice-pay-form"
                            action="{{ route('instant.payment.checkout', $invoice->payment_token) }}"
                            method="POST">
                            @csrf

                            <div class="mb-3">
                                <label class="form-label fw-bold">M-Pesa Phone Number</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="fas fa-phone-alt text-muted"></i></span>
                                    <input type="tel"
                                        class="form-control form-control-lg"
                                        name="mpesa_number"
                                        id="mpesa_number"
                                        placeholder="07XXXXXXXX"
                                        required value="{{ $mpesaNumber }}"
                                        {{ $invoice->status == 1 ? 'readonly' : '' }}>
                                </div>
                                <small class="text-muted">Enter the number to receive the M-Pesa prompt.</small>
                            </div>

                            <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">

                            {{-- Where the money goes: picked by the system from the invoice's property. A
                                 choice only appears for an owner whose older settings overlap. --}}
                            @if ($invoice->status != 1 && isset($mpesaAccounts) && $mpesaAccounts->count() === 1)
                                <div class="mb-3">
                                    <label class="form-label fw-bold">{{ __('Paying to') }}</label>
                                    <div class="form-control form-control-lg bg-light">{{ $mpesaAccounts->first()->payingToLabel() }}</div>
                                </div>
                            @elseif ($invoice->status != 1 && isset($mpesaAccounts) && $mpesaAccounts->count() > 1)
                                <div class="mb-3">
                                    <label class="form-label fw-bold" for="mpesa_account_id">{{ __('Paying to') }}</label>
                                    <select name="mpesa_account_id" id="mpesa_account_id" class="form-select form-select-lg" required>
                                        <option value="">{{ __('Choose the account') }}</option>
                                        @foreach ($mpesaAccounts as $acc)
                                            <option value="{{ $acc->id }}">{{ $acc->payingToLabel() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif

                            {{-- One-PIN bundle (2026-12-10): this invoice + the tenant's other unpaid ones, all ticked. --}}
                            @if ($bundleRows->count() > 1)
                                <div class="mb-3">
                                    @include('tenant.invoices.partials.pay-bundle', ['rows' => $bundleRows,
                                        'url' => route('instant.payment.bundle', $invoice->payment_token),
                                        'phoneInput' => '#mpesa_number', 'accountInput' => ($mpesaAccounts ?? collect())->count() > 1 ? '#mpesa_account_id' : null,
                                        'button' => 'instantBundleBtn', 'folded' => true])
                                </div>
                            @endif

                            <div class="d-grid mt-4">
                                @if ($invoice->status == 1)
                                    {{-- Paid: one-tap PDF download (easiest for everyone, works for a guest who paid
                                         via the link without logging in) + Print as a fallback. --}}
                                    <a href="{{ route('instant.invoice.receipt', ['token' => $invoice->payment_token]) }}"
                                       class="btn btn-mpesa btn-lg shadow-sm fw-bold py-3">
                                        <i class="fas fa-download me-2"></i> {{ __('Download receipt (PDF)') }}
                                    </a>
                                    <button type="button" class="btn btn-cs-ghost btn-lg mt-2 shadow-sm fw-bold py-3 cs-print-hide" onclick="window.print()">
                                        <i class="fas fa-print me-2"></i> {{ __('Print') }}
                                    </button>
                                    <p class="text-center text-muted small mt-3 mb-0 cs-print-hide">{{ __('This page is your receipt.') }}</p>
                                @elseif ((float) $invoice->amount <= 0)
                                    {{-- A total of zero or less is a credit, not a debt: nothing to pay here. --}}
                                    <div class="alert alert-secondary mb-0 text-center small">
                                        {{ __('There is nothing to pay on this invoice (KES :amount). If that looks wrong, ask your landlord.', ['amount' => number_format($invoice->amount, 2)]) }}
                                    </div>
                                @else
                                    <button type="button"
                                            id="instantPayBtn"
                                            class="btn btn-mpesa btn-lg shadow-sm fw-bold py-3">
                                        {{ \App\Services\PayCard\PayCardService::payLabel($invoice) }}
                                    </button>
                                    @if ($bundleRows->count() > 1)
                                        <button type="button" id="instantBundleBtn" class="btn btn-cs-ghost mt-2 shadow-sm fw-bold cs-bundle-btn"
                                                data-label="{{ __('Pay :count invoices together · KES :total') }}"
                                                data-label-one="{{ __('Pay 1 invoice · KES :total') }}"
                                                data-none="{{ __('Choose invoices to pay together') }}"
                                                data-unit-none="{{ __('Nothing selected yet') }}"
                                                data-unit-one="{{ __('1 invoice') }}" data-unit="{{ __(':count invoices') }}"></button>
                                    @endif
                                @endif
                            </div>
                            @if (!empty($remembered))
                                <p class="text-center small mt-3 mb-0 cs-print-hide">
                                    <a href="{{ route('pay-card.forget') }}" class="text-muted">{{ __('Not you? Forget this phone') }}</a>
                                </p>
                            @endif
                            @guest
                                <div class="text-center mt-4">
                                    <p class="mb-0 small text-muted">Want to see your full history?</p>
                                    <a href="{{ route('login') }}" class="fw-bold text-decoration-none small">Login to Your Tenant Portal</a>
                                </div>
                            @endguest
                        </form>
                    </div>
                </div>
                <p class="text-center mt-4 text-muted small">© {{ date('Y') }} Centresidence. All Rights Reserved.</p>
            </div>
</div>

{{-- The shared "check your phone" STK overlay (defines window.mpesaWait). This page extends the
     minimal layouts.app, which doesn't pull in common.layouts.script where this is included
     globally — so without this the preloader silently no-op'd (showMpesaPreloader guards on
     window.mpesaWait), leaving the tenant with no progress feedback after tapping Pay. --}}
@include('common.partials.mpesa-stk-waiting')
@endsection

@push('script')
    <script src="{{ asset('assets/js/custom/tenant-instant-invoice-pay.js') }}?v={{ @filemtime(public_path('assets/js/custom/tenant-instant-invoice-pay.js')) }}"></script>
    <script src="{{ asset('assets/js/custom/pay-bundle.js') }}?v={{ @filemtime(public_path('assets/js/custom/pay-bundle.js')) }}"></script>
@endpush