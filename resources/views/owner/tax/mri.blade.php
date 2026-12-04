@extends('owner.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20 mri-wrap">

                <div class="mri-head">
                    <h1 class="mri-title">{{ __('Rental Income Tax') }}</h1>
                    <p class="mri-sub">{{ __('Your monthly rental income (MRI) report, prepared from the residential rent you received. You file it on iTax.') }}</p>
                </div>

                @if (app(\App\Services\OwnerStandingService::class)->isPaused((int) auth()->id()))
                    <div class="cs-paused-note" role="status">
                        <strong>{{ __('Your account is paused.') }}</strong>
                        {{ __('We\'ve stopped preparing new monthly reports and reminders until you renew or switch plan. Every month stays here to view and download — tax is still due on rent you received while paused, so keep filing.') }}
                    </div>
                @endif

                {{-- Pick ANY month (incl. older than the 12 listed below) and, with several
                     properties, a single-property view. --}}
                <form method="GET" class="mri-filter">
                    <label for="mriMonth">{{ __('Month') }}</label>
                    <input type="month" id="mriMonth" name="month" class="mri-input mri-input--month" value="{{ $selected->format('Y-m') }}"
                           max="{{ now()->format('Y-m') }}" onchange="this.form.submit()">
                    @if ($properties->count() > 1)
                        <label>{{ __('Showing') }}</label>
                        <select name="property" class="mri-input" onchange="this.form.submit()">
                            <option value="">{{ __('All properties (what you file)') }}</option>
                            @foreach ($properties as $p)
                                <option value="{{ $p->id }}" @selected($propertyId === $p->id)>{{ $p->name }}</option>
                            @endforeach
                        </select>
                    @elseif ($propertyId)
                        <input type="hidden" name="property" value="{{ $propertyId }}">
                    @endif
                </form>
                @if ($propertyId)
                    <div class="mri-note">
                        <i class="ri-information-line"></i>
                        <span>{{ __('You\'re viewing one property. Your return covers all your properties together, so filing is done from "All properties".') }}</span>
                    </div>
                @endif

                @if (! $hasResidential)
                    <div class="mri-note">
                        <i class="ri-information-line"></i>
                        <span>{{ __('None of your units are residential, so monthly rental income tax doesn\'t apply. You can set each property as residential or commercial on the property form.') }}</span>
                    </div>
                @endif

                {{-- ── Selected month ───────────────────────────────────────── --}}
                @php
                    $sr = $selectedReport;
                    $filed = $sr && $sr->filed_at && ! $propertyId;
                    $gross = $filed ? (float) $sr->gross_rent : $detail['gross'];
                    $tax   = $filed ? (float) $sr->tax_due : $detail['tax'];
                    $rate  = $filed ? (float) $sr->tax_rate : $detail['rate'];
                    $levy  = $filed ? (float) $sr->levy_due : $detail['levy'];
                    $levyRate = $filed ? (float) $sr->levy_rate : $detail['levy_rate'];
                    $rateTxt = rtrim(rtrim(number_format($rate, 2), '0'), '.');
                @endphp
                <section class="mri-card">
                    <div class="mri-card-top">
                        <div>
                            <div class="mri-month">{{ $selected->format('F Y') }}</div>
                            @if ($isCurrent)
                                <span class="mri-chip mri-chip--wait">{{ __('Month in progress') }}</span>
                            @elseif ($filed)
                                <span class="mri-chip mri-chip--ok"><i class="ri-checkbox-circle-fill"></i> {{ __('Filed') }}{{ $sr->filed_reference ? ' · ' . $sr->filed_reference : '' }}</span>
                            @elseif ($gross > 0)
                                <span class="mri-chip mri-chip--due">{{ __('Not filed · due :date', ['date' => $detail['due']->format('j M Y')]) }}</span>
                            @else
                                <span class="mri-chip">{{ __('No rent received') }}</span>
                            @endif
                        </div>
                        <div class="mri-actions">
                            <a href="{{ route('owner.tax.mri.download', ['month' => $selected->format('Y-m')]) }}" class="mri-btn mri-btn-ghost" title="{{ __('Download :month', ['month' => $selected->format('F Y')]) }}"><i class="ri-file-excel-2-line"></i> {{ __('Excel') }}</a>
                            <a href="{{ route('owner.tax.mri.download', ['month' => $selected->format('Y-m'), 'format' => 'pdf']) }}" class="mri-btn mri-btn-ghost" title="{{ __('Download :month', ['month' => $selected->format('F Y')]) }}"><i class="ri-file-pdf-2-line"></i> {{ __('PDF') }}</a>
                        </div>
                    </div>

                    <div class="mri-figs">
                        <div class="mri-fig">
                            <span>{{ __('Rent received') }}</span>
                            <strong>{{ $money($gross) }}</strong>
                        </div>
                        <div class="mri-fig mri-fig--tax">
                            <span>{{ __('Tax at :rate%', ['rate' => $rateTxt]) }}</span>
                            <strong>{{ $money($tax) }}</strong>
                        </div>
                        @if ($levy > 0)
                            <div class="mri-fig mri-fig--tax">
                                <span>{{ __('Housing levy at :rate%', ['rate' => rtrim(rtrim(number_format($levyRate, 2), '0'), '.')]) }}</span>
                                <strong>{{ $money($levy) }}</strong>
                            </div>
                        @endif
                        <div class="mri-fig">
                            <span>{{ __('Due by') }}</span>
                            <strong>{{ $detail['due']->format('j M Y') }}</strong>
                        </div>
                    </div>

                    @if ($propertyId)
                        {{-- property view: no filing actions --}}
                    @elseif ($filed)
                        <p class="mri-foot">{{ __('These are the figures you marked as filed on :date.', ['date' => $sr->filed_at->format('j M Y')]) }}
                            <button type="button" class="mri-link" onclick="mriUnfile()">{{ __('Undo') }}</button></p>
                    @elseif (! $isCurrent && $gross > 0)
                        <div class="mri-file">
                            <input type="text" id="mriRef" class="mri-input" maxlength="100" placeholder="{{ __('KRA payment reference (optional)') }}">
                            <button type="button" class="mri-btn mri-btn-primary" onclick="mriFile()"><i class="ri-check-line"></i> {{ __('Mark as filed') }}</button>
                        </div>
                    @endif

                    @if (! $propertyId && $detail['by_property']->count() > 1)
                        <div class="mri-bp">
                            @foreach ($detail['by_property'] as $bp)
                                <div class="mri-bp-row"><span>{{ $bp['property'] }}</span><span>{{ trans_choice(':count payment|:count payments', $bp['payments'], ['count' => $bp['payments']]) }}</span><strong>{{ $money($bp['gross']) }}</strong></div>
                            @endforeach
                        </div>
                    @endif

                    @if ($detail['commercial_excluded'] > 0)
                        <p class="mri-foot">{{ __(':amount from commercial units isn\'t included — this tax covers residential rent only.', ['amount' => $money($detail['commercial_excluded'])]) }}</p>
                    @endif

                    @if ($detail['lines']->isNotEmpty())
                        <details class="mri-details">
                            <summary>{{ trans_choice('Show the :count payment|Show the :count payments', $detail['payments'], ['count' => $detail['payments']]) }}</summary>
                            <div class="mri-table-wrap">
                                <table class="mri-table">
                                    <thead><tr><th>{{ __('Received') }}</th><th>{{ __('Property · Unit') }}</th><th>{{ __('Tenant') }}</th><th>{{ __('Invoice') }}</th><th class="r">{{ __('Rent') }}</th></tr></thead>
                                    <tbody>
                                        @foreach ($detail['lines'] as $l)
                                            <tr>
                                                <td>{{ $l['paid_at']->format('j M') }}</td>
                                                <td>{{ $l['property'] }} · {{ $l['unit'] }}</td>
                                                <td>{{ $l['tenant'] ?: '—' }}</td>
                                                <td>{{ $l['invoice'] }}</td>
                                                <td class="r">{{ $money($l['rent']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endif
                </section>

                {{-- ── Months ───────────────────────────────────────────────── --}}
                <section class="mri-card">
                    <h2 class="mri-h2">{{ __('Last 12 months') }}</h2>
                    <p class="mri-hint">{{ __('Tap a month to open it above and download its report. For older months, use the month picker at the top.') }}</p>
                    <div class="mri-table-wrap">
                        <table class="mri-table mri-months">
                            <thead><tr><th>{{ __('Month') }}</th><th class="r">{{ __('Rent received') }}</th><th class="r">{{ __('To pay') }}</th><th>{{ __('Filing') }}</th></tr></thead>
                            <tbody>
                                @foreach ($months as $m)
                                    <tr class="{{ $m['key'] === $selected->format('Y-m') ? 'is-sel' : '' }}" onclick="window.location='{{ route('owner.tax.mri.index', array_filter(['month' => $m['key'], 'property' => $propertyId ?: null])) }}'">
                                        <td class="mri-mcell">{{ $m['label'] }} <i class="ri-arrow-right-s-line"></i></td>
                                        <td class="r">{{ $money($m['gross']) }}</td>
                                        <td class="r">{{ $money($m['tax']) }}</td>
                                        <td>
                                            @if ($m['in_progress'])
                                                <span class="mri-chip mri-chip--wait">{{ __('In progress') }}</span>
                                            @elseif ($m['report'] && $m['report']->filed_at)
                                                <span class="mri-chip mri-chip--ok">{{ __('Filed') }}</span>
                                            @elseif ($m['gross'] > 0)
                                                <span class="mri-chip mri-chip--due">{{ $m['due']->isPast() ? __('Overdue') : __('Due :date', ['date' => $m['due']->format('j M')]) }}</span>
                                                @unless ($propertyId)
                                                    <button type="button" class="mri-row-btn" onclick="event.stopPropagation(); mriFileMonth('{{ $m['key'] }}', '{{ $m['label'] }}')">{{ __('Mark filed') }}</button>
                                                @endunless
                                            @else
                                                <span class="mri-chip">{{ __('Nothing to file') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>

                {{-- ── Settings ─────────────────────────────────────────────── --}}
                <section class="mri-card">
                    <h2 class="mri-h2">{{ __('Monthly report') }}</h2>
                    <form id="mriSettings" onsubmit="return false" class="mri-settings">
                        <label class="mri-switch">
                            <input type="checkbox" name="auto" value="1" @checked($settings['auto'])>
                            <span><strong>{{ __('Send me the report every month') }}</strong>
                                <small>{{ __('On the 1st we send last month\'s figures (in-app and email). A few days before the 20th, if it isn\'t marked filed, we remind you — also by SMS if you have SMS credits (1 credit).') }}</small></span>
                        </label>
                        <label class="mri-field">
                            <span>{{ __('Also send it to my accountant (optional)') }}</span>
                            <input type="email" name="accountant_email" class="mri-input" value="{{ $settings['accountant_email'] }}" placeholder="accountant@example.com">
                        </label>
                        <button type="button" class="mri-btn mri-btn-ghost" data-paused-lock onclick="mriSaveSettings()">{{ __('Save') }}</button>
                    </form>
                </section>

                <p class="mri-small">{{ __('Prepared from rent paid through Centresidence (including payments you marked as received). Rent received any other way isn\'t included — add it when you file. Deposits are never counted as income. You file the return yourself on iTax; we never file on your behalf.') }}</p>
            </div>
        </div>
    </div>
</div>

<script>
    var MRI_CSRF = @json(csrf_token());
    function mriPost(url, body) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': MRI_CSRF, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body || {})
        }).then(function (r) { return r.json(); });
    }
    function mriDone(res) {
        if (!res.status) { toastr.error(res.message); return; }
        toastr.success(res.message);
        setTimeout(function () { window.location.reload(); }, 500);
    }
    function mriFile() {
        var ref = (document.getElementById('mriRef') || {}).value || '';
        mriPost(@json(route('owner.tax.mri.filed', ['month' => $selected->format('Y-m')])), { reference: ref }).then(mriDone)
            .catch(function () { toastr.error(@json(__('Something went wrong.'))); });
    }
    // Quick "Mark filed" from the months table — same action as the month card, for any past month.
    var MRI_FILED_URL = @json(route('owner.tax.mri.filed', ['month' => '__M__']));
    function mriFileMonth(month, label) {
        csConfirm({
            title: @json(__('Mark as filed?')) ,
            message: label + ' — ' + @json(__('only if you have filed this month\'s return on iTax. You can undo it.')),
            confirmText: @json(__('Mark as filed'))
        }).then(function (ok) {
            if (!ok) return;
            mriPost(MRI_FILED_URL.replace('__M__', month), {}).then(mriDone)
                .catch(function () { toastr.error(@json(__('Something went wrong.'))); });
        });
    }
    function mriUnfile() {
        mriPost(@json(route('owner.tax.mri.unfiled', ['month' => $selected->format('Y-m')]))).then(mriDone)
            .catch(function () { toastr.error(@json(__('Something went wrong.'))); });
    }
    function mriSaveSettings() {
        var f = document.getElementById('mriSettings');
        mriPost(@json(route('owner.tax.mri.settings')), {
            auto: f.querySelector('input[name=auto]').checked ? 1 : 0,
            accountant_email: f.querySelector('input[name=accountant_email]').value
        }).then(function (res) { res.status ? toastr.success(res.message) : toastr.error(res.message); })
          .catch(function () { toastr.error(@json(__('Something went wrong.'))); });
    }
</script>
@endsection

@push('style')
<style>
.mri-wrap { max-width: 980px; }
.mri-head { margin-bottom: 16px; }
.mri-title { font-size: 22px; font-weight: 700; color: #0B1E3A; margin: 0 0 4px; }
.mri-sub { color: #6b7280; font-size: 13.5px; margin: 0; }
.mri-note { display: flex; gap: 8px; padding: 10px 12px; border-radius: 10px; background: #FFF8EB; border: 0.5px solid #F5D9A8; color: #8A5A12; font-size: 12.5px; margin-bottom: 14px; }
.mri-card { border: 0.5px solid #e5e7eb; border-radius: 14px; padding: 18px; margin-bottom: 16px; }
.mri-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.mri-month { font-size: 18px; font-weight: 800; color: #111827; margin-bottom: 4px; }
.mri-h2 { font-size: 15px; font-weight: 700; color: #111827; margin: 0 0 10px; }
.mri-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 11.5px; font-weight: 600; padding: 2px 9px; border-radius: 99px; background: #F3F4F6; color: #4B5563; }
.mri-chip--ok { background: #E1F5EE; color: #0F6E56; }
.mri-chip--due { background: #FEF3E2; color: #B45309; }
.mri-chip--wait { background: #E6F1FB; color: #185FA5; }
.mri-actions { display: flex; gap: 6px; }
.mri-btn { display: inline-flex; align-items: center; gap: 6px; border-radius: 9px; font-size: 13px; font-weight: 600; padding: 8px 14px; cursor: pointer; border: 0.5px solid transparent; text-decoration: none; }
.mri-btn-primary { background: #185FA5; color: #fff; }
.mri-btn-primary:hover { background: #134D87; color: #fff; }
.mri-btn-ghost { background: #fff; color: #374151; border-color: #d1d5db; }
.mri-btn-ghost:hover { background: #f9fafb; color: #111827; }
.mri-figs { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin: 16px 0 4px; }
.mri-fig { padding: 12px 14px; border-radius: 10px; background: #F9FAFB; display: flex; flex-direction: column; gap: 3px; }
.mri-fig span { font-size: 12px; color: #6b7280; }
.mri-fig strong { font-size: 19px; color: #111827; }
.mri-fig--tax { background: #F4F9FE; }
.mri-fig--tax strong { color: #0B3A66; }
.mri-file { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
.mri-input { border: 0.5px solid #d1d5db; border-radius: 9px; padding: 8px 10px; font-size: 13px; min-width: 240px; }
.mri-foot { font-size: 12px; color: #6b7280; margin: 10px 0 0; }
.mri-link { background: none; border: none; padding: 0; color: #185FA5; text-decoration: underline; cursor: pointer; font-size: 12px; }
.mri-details { margin-top: 12px; }
.mri-details summary { cursor: pointer; font-size: 12.5px; font-weight: 600; color: #185FA5; }
.mri-table-wrap { overflow: auto; border-radius: 9px; border: 0.5px solid #e5e7eb; margin-top: 8px; }
.mri-table { width: 100%; font-size: 12.5px; border-collapse: collapse; }
.mri-table th { background: #f9fafb; text-align: left; font-weight: 600; color: #6b7280; padding: 8px 10px; border-bottom: 0.5px solid #e5e7eb; }
.mri-table td { padding: 8px 10px; border-bottom: 0.5px solid #f3f4f6; color: #374151; }
.mri-table .r { text-align: right; }
.mri-months tbody tr { cursor: pointer; }
.mri-months tbody tr:hover td { background: #F9FAFB; }
.mri-months tr.is-sel td { background: #F4F9FE; font-weight: 600; }
.mri-settings { display: flex; flex-direction: column; gap: 12px; align-items: flex-start; }
.mri-switch { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
.mri-switch input { margin-top: 3px; accent-color: #185FA5; }
.mri-switch span { display: flex; flex-direction: column; font-size: 13px; color: #111827; }
.mri-switch small { font-size: 12px; color: #6b7280; }
.mri-field { display: flex; flex-direction: column; gap: 4px; font-size: 12.5px; color: #374151; }
.mri-filter { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; font-size: 12.5px; color: #6b7280; flex-wrap: wrap; }
.mri-input--month { min-width: 0; width: 170px; }
.mri-hint { font-size: 12px; color: #9ca3af; margin: -4px 0 8px; }
.mri-mcell { color: #185FA5; font-weight: 600; }
.mri-mcell i { color: #9ca3af; vertical-align: middle; }
.mri-bp { margin-top: 12px; border-top: 0.5px solid #f3f4f6; padding-top: 8px; }
.mri-bp-row { display: grid; grid-template-columns: 1fr auto 140px; gap: 10px; font-size: 12.5px; color: #374151; padding: 4px 0; }
.mri-bp-row span:nth-child(2) { color: #9ca3af; }
.mri-bp-row strong { text-align: right; }
.mri-row-btn { margin-left: 6px; font-size: 11.5px; font-weight: 600; color: #185FA5; background: #fff; border: 0.5px solid #B5D4F4; border-radius: 8px; padding: 2px 8px; cursor: pointer; }
.mri-row-btn:hover { background: #F4F9FE; }
.mri-small { font-size: 11.5px; color: #9ca3af; margin: 4px 0 0; line-height: 1.5; }
@media (max-width: 640px) { .mri-figs { grid-template-columns: 1fr; } }
</style>
@endpush
