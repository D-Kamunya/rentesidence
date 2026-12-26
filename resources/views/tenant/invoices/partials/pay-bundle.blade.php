{{-- One-PIN bundle panel (2026-12-10): a tenant's unpaid invoices (nothing pre-ticked: money surface), one M-Pesa prompt for
     the ticked total. Shared by the pay-link page and the tenant portal. The server re-checks every
     invoice (the tenant's own, unpaid, payable) and recomputes the total; this list is only a choice.
     $rows (Invoice collection), $url (POST endpoint), $phoneInput (CSS selector of the phone field),
     optional $accountInput (selector of a "Paying to" picker), $button (id of the pay button),
     optional $folded (true: the list sits in a fold under the page's own "You also owe" box). --}}
@once
<style>
    .cs-bundle { border: 1px solid #CFE3D8; background: #F3FAF6; border-radius: 12px; padding: 12px 14px; }
    .cs-bundle__title { font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #0F5B47; margin: 0 0 4px; }
    .cs-bundle__sub { font-size: 12.5px; color: #4B5563; margin: 0 0 6px; }
    .cs-bundle__row { display: flex; align-items: center; gap: 10px; padding: 8px 0; font-size: 14px; color: #374151; cursor: pointer; margin: 0; }
    .cs-bundle__row + .cs-bundle__row { border-top: 1px solid #DCEDE4; }
    .cs-bundle__row input { width: 18px; height: 18px; accent-color: #0F6E56; flex: none; margin: 0; }
    .cs-bundle__what { flex: 1; min-width: 0; }
    .cs-bundle__no { display: block; font-size: 12px; color: #6B7280; }
    .cs-bundle__amt { flex: none; font-weight: 700; color: #1B1E22; white-space: nowrap; }
    .cs-bundle__total { display: flex; justify-content: space-between; gap: 10px; border-top: 1.5px solid #B5E3D0; margin-top: 4px; padding-top: 9px; font-weight: 700; color: #0F5B47; }
    .cs-bundle__fold > summary { list-style: none; cursor: pointer; font-size: 13.5px; font-weight: 700; color: #0F5B47; padding: 2px 0 6px; }
    .cs-bundle__fold > summary::-webkit-details-marker { display: none; }
    .cs-bundle__fold > summary::after { content: ' ▾'; }
    .cs-bundle__fold[open] > summary::after { content: ' ▴'; }
    .cs-bundle__all { border: 0; background: none; padding: 2px 0 6px; font-size: 12.5px; font-weight: 700; color: #185FA5; text-decoration: underline; text-underline-offset: 2px; }
    .cs-bundle__tag { display: inline-block; font-size: 11px; font-weight: 700; color: #B42318; background: #FEE4E2; border-radius: 999px; padding: 1px 8px; }
</style>
@endonce
<div class="cs-bundle cs-print-hide" data-cs-bundle
     data-url="{{ $url }}" data-csrf="{{ csrf_token() }}"
     data-phone="{{ $phoneInput }}" data-account="{{ $accountInput ?? '' }}" data-button="#{{ $button }}">
    @if (! empty($folded))
        <p class="cs-bundle__title">{{ __('Or pay them together') }}</p>
        <p class="cs-bundle__sub">{{ __('One M-Pesa PIN for everything ticked, and a receipt for each.') }}</p>
        <details class="cs-bundle__fold"><summary>{{ __('Choose what to pay together (:count invoices)', ['count' => $rows->count()]) }}</summary>
    @else
        <p class="cs-bundle__title">{{ __('You owe :count invoices', ['count' => $rows->count()]) }}</p>
        <p class="cs-bundle__sub">{{ __('Tick what to pay now: one M-Pesa PIN for all of it, and a receipt for each.') }}</p>
    @endif
    <button type="button" class="cs-bundle__all" data-cs-bundle-select-all>{{ __('Select all (:amount)', ['amount' => 'KES ' . number_format(\App\Services\Payment\RentBundleService::charge($rows))]) }}</button>
    @foreach ($rows as $row)
        <label class="cs-bundle__row">
            <input type="checkbox" class="cs-bundle__pick" value="{{ $row->id }}" data-amount="{{ mpesaWholeShillings($row->amount) }}">
            <span class="cs-bundle__what"><b>{{ $row->month }}</b> @include('partials.invoice-type-pills', ['invoice' => $row])
                @if (invoiceIsOverdue($row))<span class="cs-bundle__tag">{{ __('Overdue') }}</span>@endif
                <span class="cs-bundle__no">#{{ $row->invoice_no }} · {{ __('due :date', ['date' => \Carbon\Carbon::parse($row->due_date)->format('j M Y')]) }}</span></span>
            <span class="cs-bundle__amt">KES {{ number_format($row->amount, 2) }}</span>
        </label>
    @endforeach
    @if (! empty($folded))</details>@endif
    <div class="cs-bundle__total"><span data-cs-bundle-count></span><span data-cs-bundle-total></span></div>
    @if ($rows->contains(fn ($r) => mpesaWholeShillings($r->amount) != round((float) $r->amount, 2)))
        <p class="small text-muted mb-0">{{ __('M-Pesa charges whole shillings, so amounts with cents are rounded up to the next shilling.') }}</p>
    @endif
</div>
