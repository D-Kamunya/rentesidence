@extends('owner.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20 bk-wrap">

                <div class="bk-head">
                    <div>
                        <h1 class="bk-title">{{ __('Bookings & Deposits') }}</h1>
                        <p class="bk-sub">{{ __('Your deposit rule, and how new tenants book your units.') }}</p>
                    </div>
                </div>

                {{-- ── Deposit policy ─────────────────────────────────────────── --}}
                <section class="bk-card" id="depositPolicy">
                    <div class="bk-card-head">
                        <span class="bk-ic"><i class="ri-shield-keyhole-line"></i></span>
                        <div>
                            <h2 class="bk-card-title">{{ __('Deposit rule') }}</h2>
                            <p class="bk-card-sub">{{ __('One deposit rule for all your units. New tenants pay it together with their first rent.') }}</p>
                        </div>
                    </div>

                    @if ($policy)
                        <div class="bk-current is-set">
                            <i class="ri-checkbox-circle-fill"></i>
                            <div>
                                <strong>{{ $policyLabel }}</strong>
                                <span>{{ __('Applies to all your units. Current tenants keep the deposit they agreed to.') }}</span>
                            </div>
                            <button type="button" class="bk-btn bk-btn-ghost bk-btn-sm" id="bkChangeBtn" data-paused-lock onclick="bkShowOptions()">{{ __('Change') }}</button>
                        </div>
                    @else
                        <div class="bk-current">
                            <i class="ri-information-line"></i>
                            <div>
                                <strong>{{ __('No deposit rule yet — each unit keeps its own deposit for now.') }}</strong>
                                @if (count($currentSummary))
                                    <details class="bk-details">
                                        <summary>{{ __('Show how your units are set today') }}</summary>
                                        <div class="bk-chips">
                                            @foreach (array_slice($currentSummary, 0, 8) as $g)
                                                <b class="bk-chip">{{ number_format($g['count']) }} × {{ $g['label'] }}</b>
                                            @endforeach
                                            @if (count($currentSummary) > 8)
                                                <span class="bk-chip-more">{{ __('+ :n other amounts', ['n' => count($currentSummary) - 8]) }}</span>
                                            @endif
                                        </div>
                                    </details>
                                @endif
                            </div>
                        </div>
                    @endif

                    @php $cur = $policy['policy'] ?? 'one_month'; $val = $policy['value'] ?? null; @endphp
                    <form id="policyForm" class="bk-options" onsubmit="return false" @if ($policy) hidden @endif
                          data-rent="{{ $exampleRent }}" data-sym="{{ $currencySymbol }}">
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="one_month" @checked($cur === 'one_month')>
                            <span class="bk-opt-body">
                                <strong>{{ __("One month's rent") }} <em class="bk-rec">{{ __('Most common') }}</em></strong>
                                <span class="bk-eg" data-eg="one_month"></span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="months" @checked($cur === 'months')>
                            <span class="bk-opt-body">
                                <strong class="bk-inline">
                                    <input type="number" class="bk-num" data-for="months" min="1" max="12" step="1" value="{{ $cur === 'months' ? (int) $val : 2 }}"> {{ __("months' rent") }}
                                </strong>
                                <span class="bk-eg" data-eg="months"></span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="percentage" @checked($cur === 'percentage')>
                            <span class="bk-opt-body">
                                <strong class="bk-inline">
                                    <input type="number" class="bk-num" data-for="percentage" min="1" max="1200" step="any" value="{{ $cur === 'percentage' ? $val + 0 : 50 }}"> {{ __('% of the rent') }}
                                </strong>
                                <span class="bk-eg" data-eg="percentage"></span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="fixed" @checked($cur === 'fixed')>
                            <span class="bk-opt-body">
                                <strong class="bk-inline">
                                    {{ __('A fixed amount:') }} {{ $currencySymbol }}
                                    <input type="number" class="bk-num bk-num-wide" data-for="fixed" min="1" step="any" value="{{ $cur === 'fixed' ? $val + 0 : '' }}" placeholder="10000">
                                </strong>
                                <span class="bk-eg" data-eg="fixed"></span>
                                <span class="bk-warn-note">{{ __('The same amount for every unit — best only if your rents are similar.') }}</span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="none" @checked($cur === 'none')>
                            <span class="bk-opt-body">
                                <strong>{{ __('No deposit') }}</strong>
                                <span class="bk-eg" data-eg="none"></span>
                            </span>
                        </label>

                        <div class="bk-actions">
                            <button type="button" class="bk-btn bk-btn-primary" id="previewBtn" onclick="bkPreview()">
                                {{ __('Save') }}
                            </button>
                            @if ($policy)
                                <button type="button" class="bk-btn bk-btn-ghost" onclick="bkHideOptions()">{{ __('Cancel') }}</button>
                            @endif
                        </div>
                    </form>

                    {{-- Confirm step (filled by bkPreview): summary + Confirm/Cancel FIRST, so the buttons
                         are always in view; the unit-by-unit detail sits below, collapsed. --}}
                    <div class="bk-preview" id="bkPreview" hidden>
                        <div class="bk-preview-title">{{ __('Confirm your deposit rule') }}</div>
                        <p class="bk-preview-sum" id="bkPrevSum"></p>
                        <div class="bk-warn" id="bkPrevMixed" hidden>
                            <i class="ri-error-warning-line"></i>
                            <span>{{ __('Your units have different rents, so a fixed amount will be a big deposit for some and a small one for others. "One month\'s rent" may suit you better.') }}</span>
                        </div>
                        <div class="bk-actions" id="bkPrevActions">
                            <button type="button" class="bk-btn bk-btn-primary" id="bkConfirmBtn" onclick="bkSave()">
                                <i class="ri-check-line"></i> {{ __('Confirm') }}
                            </button>
                            <button type="button" class="bk-btn bk-btn-ghost" onclick="document.getElementById('bkPreview').hidden = true">
                                {{ __('Cancel') }}
                            </button>
                        </div>
                        <p class="bk-foot">{{ __('Applies to all your units. Current tenants keep the deposit they agreed to.') }}</p>
                        <details class="bk-details" id="bkPrevDetails">
                            <summary>{{ __('Show unit by unit') }}</summary>
                            <div class="bk-table-wrap">
                                <table class="bk-table">
                                    <thead>
                                        <tr><th>{{ __('Unit') }}</th><th>{{ __('Rent') }}</th><th>{{ __('Deposit now') }}</th><th>{{ __('New deposit') }}</th></tr>
                                    </thead>
                                    <tbody id="bkPrevRows"></tbody>
                                </table>
                            </div>
                            <p class="bk-foot" id="bkPrevCap" hidden></p>
                        </details>
                    </div>
                </section>

                {{-- ── Instant booking ────────────────────────────────────────── --}}
                <section class="bk-card" id="instantBook">
                    <div class="bk-card-head">
                        <span class="bk-ic bk-ic-amber"><i class="ri-flashlight-line"></i></span>
                        <div>
                            <h2 class="bk-card-title">{{ __('Instant booking') }}</h2>
                            <p class="bk-card-sub">{{ __('Applicants can book without waiting for you. They are approved straight away, sign the agreement, then pay the deposit and first rent. The unit is theirs once they pay.') }}</p>
                        </div>
                    </div>

                    <div class="bk-flow">
                        <span>{{ __('Apply') }}</span><i class="ri-arrow-right-s-line"></i>
                        <span>{{ __('Approved instantly') }}</span><i class="ri-arrow-right-s-line"></i>
                        <span>{{ __('Sign (:d days)', ['d' => $holdDays]) }}</span><i class="ri-arrow-right-s-line"></i>
                        <span>{{ __('Pay (:d days)', ['d' => $payDays]) }}</span><i class="ri-arrow-right-s-line"></i>
                        <span class="is-end">{{ __('Moved in') }}</span>
                    </div>

                    <div class="bk-sec-head">
                        <h3 class="bk-sec-title">{{ __('Before you switch it on') }}</h3>
                        <p class="bk-sec-sub">{{ __('What instant booking needs to work.') }}</p>
                    </div>
                    <ul class="bk-checks">
                        @foreach ($readiness['checks'] as $c)
                            @php $waitingOnUs = ! $c['ok'] && ! empty($c['waiting']); @endphp
                            <li class="{{ $c['ok'] ? 'is-ok' : ($waitingOnUs ? 'is-waiting' : ($c['required'] ? 'is-missing' : 'is-optional')) }}">
                                <i class="{{ $c['ok'] ? 'ri-checkbox-circle-fill' : ($waitingOnUs ? 'ri-time-fill' : ($c['required'] ? 'ri-close-circle-fill' : 'ri-checkbox-blank-circle-line')) }}"></i>
                                <div>
                                    <strong>{{ $c['label'] }}
                                        <em>{{ $waitingOnUs ? __('In progress') : ($c['required'] ? __('Needed') : __('Optional')) }}</em></strong>
                                    <span>{{ $c['hint'] }}</span>
                                </div>
                                @if (! $c['ok'] && ($c['inline'] ?? null) === 'mpesa')
                                    <button type="button" class="bk-btn bk-btn-ghost bk-btn-sm" onclick="csMpesaToggle()">{{ $c['cta'] }}</button>
                                @elseif (! $c['ok'] && $c['url'])
                                    <a href="{{ $c['url'] }}" class="bk-btn bk-btn-ghost bk-btn-sm">{{ $c['cta'] }}</a>
                                @elseif (! $c['ok'] && $c['key'] === 'deposit')
                                    <a href="#depositPolicy" class="bk-btn bk-btn-ghost bk-btn-sm">{{ __('Choose') }}</a>
                                @endif
                            </li>
                            @if (! $c['ok'] && ($c['inline'] ?? null) === 'mpesa')
                                <li class="bk-inline-form">@include('owner.partials.inline-mpesa', ['moreUrl' => $c['url']])</li>
                            @endif
                        @endforeach
                    </ul>

                    {{-- Options: its own panel — heading, the two choices, and a footer with the Save button. --}}
                    <form id="ibOptions" class="bk-panel" onsubmit="return false">
                        <div class="bk-panel-head">
                            <h3 class="bk-sec-title">{{ __('Booking options') }}</h3>
                            <p class="bk-sec-sub">{{ __('How instant bookings are screened and what the first rent covers.') }}</p>
                        </div>
                        <div class="bk-panel-body">
                            <label class="bk-switch-row">
                            <input type="checkbox" name="screening" value="1" @checked($ibScreening)>
                            <span><strong>{{ __('Screen each instant booking') }}</strong>
                                <small>{{ __('Checks each applicant\'s rental record. A poor result waits for you instead of booking. Uses a screening only when a record is found.') }}</small></span>
                        </label>
                        {{-- Worked example: rent from the owner's own units, moving in on 20 June (30-day month → 11 days). --}}
                        @php
                            $fmRent   = (float) $exampleRent;
                            $fmPart   = round($fmRent / 30 * 11);
                            $fmMoney  = fn ($n) => $currencySymbol . ' ' . number_format($n);
                        @endphp
                        <div class="bk-fm">
                            <div class="bk-fm-title">{{ __('Rent for the month they move in') }}</div>
                            <label class="bk-fm-opt">
                                <input type="radio" name="first_month" value="prorate" @checked($ibFirstMonth === 'prorate')>
                                <span><strong>{{ __('Only the days they live there') }}</strong>
                                    <small>{{ __('Moving in on 20 June with rent of :rent → they pay :part for 20–30 June, then the full rent from July.', ['rent' => $fmMoney($fmRent), 'part' => $fmMoney($fmPart)]) }}</small></span>
                            </label>
                            <label class="bk-fm-opt">
                                <input type="radio" name="first_month" value="full" @checked($ibFirstMonth === 'full')>
                                <span><strong>{{ __('The full month') }}</strong>
                                    <small>{{ __('Moving in on 20 June → they pay the full :rent for June, whatever day they arrive.', ['rent' => $fmMoney($fmRent)]) }}</small></span>
                            </label>
                            <p class="bk-fm-note">{{ __('Counted from the move-in date the applicant picks when they apply (or the day they book, if they don\'t pick one). Moving in on the 1st? Both options are the same. The deposit is paid on top either way.') }}</p>
                        </div>
                        </div>
                        <div class="bk-panel-foot">
                            <span class="bk-dirty" id="ibDirty" hidden>{{ __('Unsaved changes') }}</span>
                            <button type="button" class="bk-btn bk-btn-primary" id="ibSaveBtn" data-paused-lock onclick="ibSaveOptions()">
                                <i class="ri-save-3-line"></i> {{ __('Save options') }}
                            </button>
                        </div>
                    </form>

                    <div class="bk-sec-head">
                        <h3 class="bk-sec-title">{{ __('Properties') }}</h3>
                        <p class="bk-sec-sub">{{ __('Switch instant booking on for each property you want.') }}</p>
                    </div>
                    @if (! $readiness['ready'])
                        <div class="bk-current" style="margin-bottom:10px">
                            <i class="ri-lock-line"></i>
                            <div><strong>{{ __('Finish the steps marked "Needed" to switch it on.') }}</strong></div>
                        </div>
                    @endif
                    <div class="bk-props">
                        @forelse ($properties as $p)
                            <label class="bk-prop">
                                <span class="bk-prop-name">{{ $p->name }} <small>{{ trans_choice(':count unit|:count units', $p->property_units_count, ['count' => $p->property_units_count]) }}</small></span>
                                <input type="checkbox" class="bk-toggle" data-paused-lock data-id="{{ $p->id }}" @checked($p->instant_book)
                                       @disabled(! $readiness['ready'] && ! $p->instant_book) onchange="ibToggle(this)">
                            </label>
                        @empty
                            <p class="bk-foot">{{ __('Add a property first.') }}</p>
                        @endforelse
                    </div>
                    <p class="bk-foot">{{ __('If anything needs your attention, the application waits for you under Tenant Applications.') }}</p>
                </section>

            </div>
        </div>
    </div>
</div>

<script>
    var BK_CSRF = @json(csrf_token());
    var BK_URLS = { preview: @json(route('owner.booking.deposit-policy.preview')), save: @json(route('owner.booking.deposit-policy.save')) };

    function bkSelected() {
        var p = (document.querySelector('#policyForm input[name=policy]:checked') || {}).value || '';
        var input = document.querySelector('#policyForm .bk-num[data-for="' + p + '"]');
        return { policy: p, value: input ? input.value : '' };
    }

    function bkPost(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': BK_CSRF, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json(); });
    }

    function bkEsc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    // ── Worked examples, from the owner's own most common rent ─────────────
    var BK_FORM = document.getElementById('policyForm');
    var BK_RENT = parseFloat(BK_FORM.dataset.rent) || 20000, BK_SYM = BK_FORM.dataset.sym || 'KES';
    function bkFmt(n) { return BK_SYM + ' ' + Math.round(n).toLocaleString(); }
    function bkNum(p) { var i = BK_FORM.querySelector('.bk-num[data-for="' + p + '"]'); return i ? parseFloat(i.value) || 0 : 0; }
    function bkExamples() {
        var dep = {
            one_month: BK_RENT,
            months: BK_RENT * bkNum('months'),
            percentage: BK_RENT * bkNum('percentage') / 100,
            fixed: bkNum('fixed'),
            none: 0
        };
        BK_FORM.querySelectorAll('.bk-eg').forEach(function (el) {
            var d = dep[el.dataset.eg] || 0;
            el.textContent = d > 0
                ? @json(__('e.g. rent')) + ' ' + bkFmt(BK_RENT) + ' → ' + @json(__('deposit')) + ' ' + bkFmt(d) + ' · ' + @json(__('pays')) + ' ' + bkFmt(BK_RENT + d) + ' ' + @json(__('to move in'))
                : @json(__('e.g. rent')) + ' ' + bkFmt(BK_RENT) + ' → ' + @json(__('pays')) + ' ' + bkFmt(BK_RENT) + ' ' + @json(__('to move in'));
        });
    }
    BK_FORM.querySelectorAll('.bk-num').forEach(function (i) { i.addEventListener('input', bkExamples); });
    bkExamples();

    function bkShowOptions() {
        BK_FORM.hidden = false;
        var b = document.getElementById('bkChangeBtn'); if (b) b.hidden = true;
    }
    // Back out of "Change" without saving: hide the options + any preview, restore the Change button.
    function bkHideOptions() {
        BK_FORM.hidden = true;
        document.getElementById('bkPreview').hidden = true;
        var b = document.getElementById('bkChangeBtn'); if (b) b.hidden = false;
    }

    function bkPreview() {
        var sel = bkSelected();
        bkPost(BK_URLS.preview, sel).then(function (res) {
            if (!res.status) { toastr.error(res.message); return; }
            var d = res.data;
            document.getElementById('bkPrevSum').innerHTML = '<strong>' + bkEsc(d.label) + '</strong> — '
                + (d.changed ? bkEsc(d.changed.toLocaleString()) + ' ' + @json(__('of your')) + ' ' + bkEsc(d.total.toLocaleString()) + ' ' + @json(__('units will get a new deposit.'))
                             : @json(__('your units already match — nothing changes.')));
            document.getElementById('bkPrevMixed').hidden = !(sel.policy === 'fixed' && d.mixed_rents);
            var cap = document.getElementById('bkPrevCap');
            cap.hidden = d.shown >= d.total;
            cap.textContent = @json(__('Showing')) + ' ' + d.shown + ' ' + @json(__('of')) + ' ' + d.total.toLocaleString() + ' ' + @json(__('units (changes first).'));
            var rows = d.units.map(function (u) {
                return '<tr class="' + (u.changed ? 'is-changed' : '') + '"><td>' + bkEsc(u.unit) + '<small>' + bkEsc(u.property) + '</small></td><td>' + bkEsc(u.rent_fmt) + '</td><td>' + bkEsc(u.before_fmt) + '</td><td><strong>' + bkEsc(u.after_fmt) + '</strong></td></tr>';
            }).join('');
            document.getElementById('bkPrevRows').innerHTML = rows || '<tr><td colspan="4">' + @json(__('No units yet.')) + '</td></tr>';
            var box = document.getElementById('bkPreview');
            box.hidden = false;
            // Bring the Confirm/Cancel buttons to the middle of the screen — never under the header
            // or below the fold.
            document.getElementById('bkPrevActions').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }).catch(function () { toastr.error(@json(__('Something went wrong.'))); });
    }

    // The confirm card IS the confirmation — no second pop-up.
    function bkSave() {
        var btn = document.getElementById('bkConfirmBtn');
        btn.disabled = true;
        bkPost(BK_URLS.save, bkSelected()).then(function (res) {
            if (!res.status) { btn.disabled = false; toastr.error(res.message); return; }
            toastr.success(res.message);
            setTimeout(function () { window.location.reload(); }, 700);
        }).catch(function () { btn.disabled = false; toastr.error(@json(__('Something went wrong.'))); });
    }

    var IB_URLS = { options: @json(route('owner.booking.instant-book.options')), toggle: @json(route('owner.booking.instant-book.toggle', ['property' => '__ID__'])) };

    // "Unsaved changes" shows (and the button pulses) as soon as an option changes.
    (function () {
        var f = document.getElementById('ibOptions');
        if (!f) return;
        f.addEventListener('change', function () {
            document.getElementById('ibDirty').hidden = false;
            document.getElementById('ibSaveBtn').classList.add('is-dirty');
        });
    })();

    function ibSaveOptions() {
        var f = document.getElementById('ibOptions');
        var btn = document.getElementById('ibSaveBtn');
        btn.disabled = true;
        bkPost(IB_URLS.options, {
            screening: f.querySelector('input[name=screening]').checked ? 1 : 0,
            first_month: (f.querySelector('input[name=first_month]:checked') || {}).value || 'prorate'
        }).then(function (res) {
            btn.disabled = false;
            if (!res.status) { toastr.error(res.message); return; }
            toastr.success(res.message);
            document.getElementById('ibDirty').hidden = true;
            btn.classList.remove('is-dirty');
        }).catch(function () { btn.disabled = false; toastr.error(@json(__('Something went wrong.'))); });
    }

    function ibToggle(cb) {
        var on = cb.checked;
        bkPost(IB_URLS.toggle.replace('__ID__', cb.dataset.id), { on: on ? 1 : 0 }).then(function (res) {
            if (!res.status) { cb.checked = !on; toastr.error(res.message); return; }
            toastr.success(res.message);
        }).catch(function () { cb.checked = !on; toastr.error(@json(__('Something went wrong.'))); });
    }

    // Typing in an option's number box selects that option.
    document.querySelectorAll('#policyForm .bk-num').forEach(function (inp) {
        inp.addEventListener('focus', function () {
            var r = document.querySelector('#policyForm input[name=policy][value="' + inp.dataset.for + '"]');
            if (r) r.checked = true;
        });
    });
</script>
@endsection

@push('style')
<style>
.bk-wrap { max-width: 980px; }
.bk-head { margin-bottom: 18px; }
.bk-title { font-size: 22px; font-weight: 700; color: #0B1E3A; margin: 0 0 4px; }
.bk-sub { color: #6b7280; font-size: 13.5px; margin: 0; }
.bk-card { border: 0.5px solid #e5e7eb; border-radius: 14px; padding: 18px; margin-bottom: 18px; }
.bk-card-head { display: flex; gap: 12px; align-items: flex-start; margin-bottom: 14px; }
.bk-ic { flex-shrink: 0; width: 38px; height: 38px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; font-size: 19px; color: #185FA5; background: #E6F1FB; }
.bk-card-title { font-size: 16px; font-weight: 700; margin: 0 0 2px; color: #111827; }
.bk-card-sub { font-size: 12.5px; color: #6b7280; margin: 0; line-height: 1.5; }
.bk-current { display: flex; gap: 10px; padding: 12px 14px; border-radius: 10px; background: #FFF8EB; border: 0.5px solid #F5D9A8; color: #8A5A12; margin-bottom: 14px; font-size: 12.5px; line-height: 1.55; }
.bk-current i { font-size: 18px; margin-top: 1px; }
.bk-current > div { display: flex; flex-direction: column; gap: 4px; }
.bk-current strong { color: #5C3B06; font-size: 13px; }
.bk-current.is-set { background: #EAF6F0; border-color: #A7DCC2; color: #24614A; }
.bk-current.is-set strong { color: #0F4A35; }
.bk-chip { display: inline-block; font-weight: 600; background: #fff; border: 0.5px solid #F5D9A8; border-radius: 99px; padding: 1px 8px; margin: 2px 2px 0 0; }
.bk-options { display: flex; flex-direction: column; gap: 8px; }
.bk-opt { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 10px; border: 0.5px solid #e5e7eb; cursor: pointer; transition: border-color .15s, background .15s; }
.bk-opt:hover { border-color: #B5D4F4; }
.bk-opt:has(input[name=policy]:checked) { border-color: #185FA5; background: #F4F9FE; }
.bk-opt > input { margin-top: 4px; accent-color: #185FA5; }
.bk-opt-body { display: flex; flex-direction: column; gap: 3px; font-size: 12.5px; color: #6b7280; }
.bk-opt-body strong { font-size: 13.5px; color: #111827; }
.bk-rec { font-style: normal; font-size: 11px; font-weight: 600; color: #0F6E56; background: #E1F5EE; border-radius: 99px; padding: 1px 8px; margin-left: 6px; }
.bk-inline { display: inline-flex; align-items: center; gap: 6px; color: #374151; }
.bk-num { width: 80px; border: 0.5px solid #d1d5db; border-radius: 8px; padding: 5px 8px; font-size: 13px; }
.bk-num-wide { width: 130px; }
.bk-warn-note { font-size: 11.5px; color: #B45309; }
.bk-actions { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
.bk-btn { display: inline-flex; align-items: center; gap: 6px; border-radius: 9px; font-size: 13px; font-weight: 600; padding: 9px 16px; cursor: pointer; border: 0.5px solid transparent; }
.bk-btn-primary { background: #185FA5; color: #fff; }
.bk-btn-primary:hover { background: #134D87; color: #fff; }
.bk-btn-ghost { background: #fff; color: #374151; border-color: #d1d5db; }
.bk-btn-ghost:hover { background: #f9fafb; color: #111827; }
.bk-preview { margin-top: 16px; padding: 14px; border-radius: 12px; border: 0.5px solid #B5D4F4; background: #F8FBFF; }
.bk-preview-head { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-bottom: 8px; font-size: 13px; }
.bk-preview-head span { color: #6b7280; }
.bk-warn { display: flex; gap: 8px; padding: 9px 12px; border-radius: 9px; background: #FFF4E5; border: 0.5px solid #F5C98A; color: #92400E; font-size: 12.5px; margin-bottom: 10px; }
.bk-table-wrap { max-height: 340px; overflow: auto; border-radius: 9px; border: 0.5px solid #e5e7eb; background: #fff; }
.bk-table { width: 100%; font-size: 12.5px; border-collapse: collapse; }
.bk-table th { position: sticky; top: 0; background: #f9fafb; text-align: left; font-weight: 600; color: #6b7280; padding: 8px 10px; border-bottom: 0.5px solid #e5e7eb; }
.bk-table td { padding: 8px 10px; border-bottom: 0.5px solid #f3f4f6; color: #374151; }
.bk-table td small { display: block; color: #9ca3af; font-size: 11px; }
.bk-table tr.is-changed td { background: #FFFBEB; }
.bk-foot { font-size: 11.5px; color: #9ca3af; margin: 8px 0 0; }
.bk-current .bk-btn { margin-left: auto; align-self: center; }
.bk-details { margin-top: 4px; }
.bk-details summary { cursor: pointer; font-size: 12px; font-weight: 600; color: #185FA5; list-style: revert; }
.bk-chips { margin-top: 6px; }
.bk-chip-more { font-size: 11.5px; color: #8A5A12; }
.bk-eg { font-size: 12px; color: #0F6E56; }
.bk-preview-title { font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 4px; }
.bk-preview-sum { font-size: 13px; color: #374151; margin: 0 0 4px; }
.bk-btn:disabled { opacity: .6; cursor: default; }
.bk-inline-form { list-style: none; border: none !important; padding: 0 !important; background: none !important; }
.bk-inline-form .cs-mpesa { margin: 0 0 4px 0; }
.bk-ic-amber { color: #B45309; background: #FEF3E2; }
.bk-flow { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin: 0 0 14px; font-size: 12px; }
.bk-flow span { padding: 3px 10px; border-radius: 99px; background: #F3F4F6; color: #374151; font-weight: 600; }
.bk-flow span.is-end { background: #E1F5EE; color: #0F6E56; }
.bk-flow i { color: #9ca3af; }
.bk-sub-title { font-size: 11px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase; color: #9ca3af; margin: 16px 0 8px; }
.bk-sec-head { margin: 22px 0 10px; }
.bk-sec-title { font-size: 15px; font-weight: 700; color: #111827; margin: 0; }
.bk-sec-sub { font-size: 12.5px; color: #6b7280; margin: 2px 0 0; }
.bk-panel { margin-top: 22px; border: 0.5px solid #d9e2ec; border-radius: 12px; background: #FBFCFE; overflow: hidden; }
.bk-panel-head { padding: 14px 16px 10px; border-bottom: 0.5px solid #e5e7eb; background: #fff; }
.bk-panel-body { padding: 14px 16px; display: flex; flex-direction: column; gap: 14px; }
.bk-panel-foot { display: flex; justify-content: flex-end; align-items: center; gap: 12px; padding: 12px 16px; border-top: 0.5px solid #e5e7eb; background: #fff; }
.bk-panel-body > .bk-fm { border-top: 0.5px solid #e5e7eb; padding-top: 14px; }
.bk-dirty { font-size: 12px; font-weight: 600; color: #B45309; }
.bk-btn.is-dirty { box-shadow: 0 0 0 3px rgba(24, 95, 165, .22); }
.bk-checks { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
.bk-checks li { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; border: 0.5px solid #e5e7eb; }
.bk-checks li > i { font-size: 18px; }
.bk-checks li > div { flex: 1; display: flex; flex-direction: column; gap: 1px; font-size: 12px; color: #6b7280; }
.bk-checks li strong { font-size: 13px; color: #111827; }
.bk-checks li em { font-style: normal; font-size: 10.5px; font-weight: 600; margin-left: 6px; color: #9ca3af; }
.bk-checks li.is-ok > i { color: #1D9E75; }
.bk-checks li.is-missing { border-color: #F5C2C2; background: #FFF7F7; }
.bk-checks li.is-missing > i { color: #DC2626; }
.bk-checks li.is-optional > i { color: #9ca3af; }
.bk-checks li.is-waiting { border-color: #F3D9A4; background: #FFFAEF; }
.bk-checks li.is-waiting > i { color: #D97706; }
.bk-btn-sm { padding: 6px 12px; font-size: 12px; white-space: nowrap; }
.bk-ib-opts { display: flex; flex-direction: column; gap: 10px; align-items: flex-start; }
.bk-switch-row { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
.bk-switch-row input { margin-top: 3px; accent-color: #185FA5; }
.bk-switch-row span { display: flex; flex-direction: column; font-size: 13px; color: #111827; }
.bk-switch-row small { font-size: 12px; color: #6b7280; }
.bk-fm { width: 100%; }
.bk-fm-title { font-size: 13px; font-weight: 700; color: #111827; margin-bottom: 6px; }
.bk-fm-opt { display: flex; gap: 10px; align-items: flex-start; padding: 9px 12px; border-radius: 10px; border: 0.5px solid #e5e7eb; margin-bottom: 6px; cursor: pointer; }
.bk-fm-opt:has(input:checked) { border-color: #185FA5; background: #F4F9FE; }
.bk-fm-opt input { margin-top: 3px; accent-color: #185FA5; }
.bk-fm-opt span { display: flex; flex-direction: column; gap: 2px; font-size: 13px; color: #111827; }
.bk-fm-opt small { font-size: 12px; color: #6b7280; }
.bk-fm-note { font-size: 11.5px; color: #9ca3af; margin: 2px 0 0; }
.bk-props { display: flex; flex-direction: column; gap: 6px; }
.bk-prop { display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; border-radius: 10px; border: 0.5px solid #e5e7eb; cursor: pointer; }
.bk-prop-name { font-size: 13px; font-weight: 600; color: #111827; }
.bk-prop-name small { font-weight: 400; color: #9ca3af; margin-left: 6px; }
.bk-toggle { appearance: none; width: 38px; height: 22px; border-radius: 99px; background: #d1d5db; position: relative; cursor: pointer; transition: background .15s; }
.bk-toggle::after { content: ""; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
.bk-toggle:checked { background: #1D9E75; }
.bk-toggle:checked::after { transform: translateX(16px); }
.bk-toggle:disabled { opacity: .45; cursor: not-allowed; }
</style>
@endpush
