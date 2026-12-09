{{-- The invoice number prefix on invoice forms (queue 2026-12-09 #5). It is the owner's ONE setting
     (Settings → Invoice Type) and the server never reads it from the form, so it shows as a LABEL:
     plain text, not focusable, no text cursor. The hidden input keeps the old field name for the
     edit modal's JS, which fills [data-prefix-text] with the invoice's own (fixed) prefix.
     Params: $name (field name: "name" or "invoice_prefix"), optional $labelClass. --}}
@php $plValue = ownerInvoicePrefix((int) auth()->id()); @endphp
@once
<style>
    .cs-prefix-label { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; }
    .cs-prefix-label__value {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 7px;
        background: #F3F4F6; border: 1px solid #E5E7EB; color: #374151; font-weight: 700; font-size: 13px;
        letter-spacing: .04em; user-select: none; cursor: default;
    }
    .cs-prefix-label__value svg { color: #9CA3AF; flex: none; }
    .cs-prefix-label__value small { font-weight: 500; color: #9CA3AF; letter-spacing: 0; }
    .cs-prefix-label__hint { font-size: 12px; color: #6B7280; }
    .cs-prefix-label__hint a { color: #185FA5; font-weight: 600; text-decoration: none; }
    .cs-prefix-label__hint a:hover { color: #0F4A84; text-decoration: underline; }
</style>
@endonce
<span class="{{ $labelClass ?? 'ow-label' }} d-block">{{ __('Invoice prefix') }}</span>
<div class="cs-prefix-label">
    <span class="cs-prefix-label__value" title="{{ __('Set for all your invoices in Settings → Invoice Type') }}">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg>
        <span data-prefix-text>{{ $plValue }}</span><small>-00000123</small>
    </span>
    <span class="cs-prefix-label__hint">{{ __('Same on all your invoices.') }}
        <a href="{{ route('owner.setting.invoice-type.index') }}#invoicePrefix" tabindex="0">{{ __('Change in Settings') }}</a></span>
</div>
<input type="hidden" name="{{ $name }}" value="{{ $plValue }}">
