@extends('owner.layouts.app')

@section('content')
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20 bk-wrap">

                <div class="bk-head">
                    <div>
                        <h1 class="bk-title">{{ __('Bookings & Deposits') }}</h1>
                        <p class="bk-sub">{{ __('How new tenants book your units — starting with the one deposit rule every unit follows.') }}</p>
                    </div>
                </div>

                {{-- ── Deposit policy ─────────────────────────────────────────── --}}
                <section class="bk-card" id="depositPolicy">
                    <div class="bk-card-head">
                        <span class="bk-ic"><i class="ri-shield-keyhole-line"></i></span>
                        <div>
                            <h2 class="bk-card-title">{{ __('Deposit policy') }}</h2>
                            <p class="bk-card-sub">{{ __('One rule for all your units. It is written into every unit, goes on the agreement, and is collected with the first rent on the move-in invoice.') }}</p>
                        </div>
                    </div>

                    @if ($policy)
                        <div class="bk-current is-set">
                            <i class="ri-checkbox-circle-fill"></i>
                            <div>
                                <strong>{{ __('Your policy:') }} {{ $policyLabel }}</strong>
                                <span>{{ __('Applied to all your units. Unit deposits are set from here, so they can never drift apart. Changing it only affects new tenancies — existing tenants keep the deposit they agreed to.') }}</span>
                            </div>
                        </div>
                    @else
                        <div class="bk-current">
                            <i class="ri-information-line"></i>
                            <div>
                                <strong>{{ __('No policy set yet — each unit keeps its own deposit for now.') }}</strong>
                                @if (count($currentSummary))
                                    <span>{{ __('Your units today:') }}
                                        @foreach ($currentSummary as $g)
                                            <b class="bk-chip">{{ $g['count'] }} × {{ $g['label'] }}</b>
                                        @endforeach
                                    </span>
                                @else
                                    <span>{{ __('Add units to a property first; the policy will then apply to them automatically.') }}</span>
                                @endif
                                <span>{{ __('Choose one rule below. You will see exactly what changes before anything is saved.') }}</span>
                            </div>
                        </div>
                    @endif

                    @php $cur = $policy['policy'] ?? 'one_month'; $val = $policy['value'] ?? null; @endphp
                    <form id="policyForm" class="bk-options" onsubmit="return false">
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="one_month" @checked($cur === 'one_month')>
                            <span class="bk-opt-body">
                                <strong>{{ __("One month's rent") }} <em class="bk-rec">{{ __('Most common in Kenya') }}</em></strong>
                                <span>{{ __('The tenant pays two months up front: the deposit plus the first rent. Scales with each unit\'s rent.') }}</span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="months" @checked($cur === 'months')>
                            <span class="bk-opt-body">
                                <strong>{{ __('Several months\' rent') }}</strong>
                                <span class="bk-inline">
                                    <input type="number" class="bk-num" data-for="months" min="1" max="12" step="1" value="{{ $cur === 'months' ? (int) $val : 2 }}"> {{ __('months of rent') }}
                                </span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="percentage" @checked($cur === 'percentage')>
                            <span class="bk-opt-body">
                                <strong>{{ __('A percentage of rent') }}</strong>
                                <span class="bk-inline">
                                    <input type="number" class="bk-num" data-for="percentage" min="1" max="1200" step="any" value="{{ $cur === 'percentage' ? $val + 0 : 50 }}"> % {{ __('of each unit\'s rent') }}
                                </span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="fixed" @checked($cur === 'fixed')>
                            <span class="bk-opt-body">
                                <strong>{{ __('A fixed amount') }}</strong>
                                <span class="bk-inline">
                                    {{ getCurrencySymbol() }} <input type="number" class="bk-num bk-num-wide" data-for="fixed" min="1" step="any" value="{{ $cur === 'fixed' ? $val + 0 : '' }}" placeholder="10000">
                                </span>
                                <span class="bk-warn-note">{{ __('The same figure for every unit — usually wrong if your units have different rents. Prefer months of rent.') }}</span>
                            </span>
                        </label>
                        <label class="bk-opt">
                            <input type="radio" name="policy" value="none" @checked($cur === 'none')>
                            <span class="bk-opt-body">
                                <strong>{{ __('No deposit') }}</strong>
                                <span>{{ __('Tenants pay only the first rent to move in. The agreement states that no deposit was taken.') }}</span>
                            </span>
                        </label>

                        <div class="bk-actions">
                            <button type="button" class="bk-btn bk-btn-primary" id="previewBtn" onclick="bkPreview()">
                                <i class="ri-eye-line"></i> {{ __('Preview changes') }}
                            </button>
                        </div>
                    </form>

                    {{-- Preview (filled by bkPreview) --}}
                    <div class="bk-preview" id="bkPreview" hidden>
                        <div class="bk-preview-head">
                            <strong id="bkPrevTitle"></strong>
                            <span id="bkPrevMeta"></span>
                        </div>
                        <div class="bk-warn" id="bkPrevMixed" hidden>
                            <i class="ri-error-warning-line"></i>
                            <span>{{ __('Your units have different rents, so one fixed amount means very different deposits relative to rent. Consider "One month\'s rent" instead.') }}</span>
                        </div>
                        <div class="bk-table-wrap">
                            <table class="bk-table">
                                <thead>
                                    <tr><th>{{ __('Unit') }}</th><th>{{ __('Rent') }}</th><th>{{ __('Deposit now') }}</th><th>{{ __('Deposit after') }}</th></tr>
                                </thead>
                                <tbody id="bkPrevRows"></tbody>
                            </table>
                        </div>
                        <div class="bk-actions">
                            <button type="button" class="bk-btn bk-btn-primary" onclick="bkSave()">
                                <i class="ri-check-line"></i> {{ __('Apply to all units') }}
                            </button>
                            <button type="button" class="bk-btn bk-btn-ghost" onclick="document.getElementById('bkPreview').hidden = true">
                                {{ __('Cancel') }}
                            </button>
                        </div>
                        <p class="bk-foot">{{ __('Existing tenancies are not changed — only units, and the deposit new tenants will agree to.') }}</p>
                    </div>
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

    function bkPreview() {
        var sel = bkSelected();
        bkPost(BK_URLS.preview, sel).then(function (res) {
            if (!res.status) { toastr.error(res.message); return; }
            var d = res.data;
            document.getElementById('bkPrevTitle').textContent = d.label;
            document.getElementById('bkPrevMeta').textContent = d.changed + ' ' + @json(__('of')) + ' ' + d.total + ' ' + @json(__('units change'));
            document.getElementById('bkPrevMixed').hidden = !(sel.policy === 'fixed' && d.mixed_rents);
            var rows = d.units.map(function (u) {
                return '<tr class="' + (u.changed ? 'is-changed' : '') + '"><td>' + bkEsc(u.unit) + '<small>' + bkEsc(u.property) + '</small></td><td>' + bkEsc(u.rent_fmt) + '</td><td>' + bkEsc(u.before_fmt) + '</td><td><strong>' + bkEsc(u.after_fmt) + '</strong></td></tr>';
            }).join('');
            document.getElementById('bkPrevRows').innerHTML = rows || '<tr><td colspan="4">' + @json(__('No units yet.')) + '</td></tr>';
            var box = document.getElementById('bkPreview');
            box.hidden = false;
            box.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }).catch(function () { toastr.error(@json(__('Something went wrong.'))); });
    }

    function bkSave() {
        csConfirm({
            title: @json(__('Apply this deposit policy?')),
            message: @json(__('Every unit takes this deposit rule, and unit deposit fields become read-only (set from here). Existing tenancies keep the deposit they agreed to.')),
            confirmText: @json(__('Apply to all units'))
        }).then(function (ok) {
            if (!ok) return;
            bkPost(BK_URLS.save, bkSelected()).then(function (res) {
                if (!res.status) { toastr.error(res.message); return; }
                toastr.success(res.message);
                setTimeout(function () { window.location.reload(); }, 700);
            }).catch(function () { toastr.error(@json(__('Something went wrong.'))); });
        });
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
</style>
@endpush
