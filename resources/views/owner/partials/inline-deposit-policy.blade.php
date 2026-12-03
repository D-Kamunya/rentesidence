{{--
    Inline deposit-rule quick setup (dashboard setup checklist). The common choices only; anything
    else (a percentage, a fixed amount, more months) → the full Bookings & Deposits page.
    Asks for confirmation only when units ALREADY carry a different deposit — never a silent overwrite.
--}}
@php
    $dpSvc   = app(\App\Services\DepositPolicyService::class);
    $dpRent  = $dpSvc->exampleRent((int) auth()->id());
    $dpSym   = trim((string) getCurrencySymbol()) ?: 'KES';
@endphp
<div class="cs-dep" id="csDep" hidden data-rent="{{ $dpRent }}" data-sym="{{ $dpSym }}">
    <div class="cs-dep__opts">
        <label class="cs-dep__opt is-on"><input type="radio" name="csDepPolicy" value="one_month" data-months="1" checked onchange="csDepPick(this)"> {{ __("One month's rent") }} <em>{{ __('Most common') }}</em></label>
        <label class="cs-dep__opt"><input type="radio" name="csDepPolicy" value="months" data-months="2" onchange="csDepPick(this)"> {{ __("Two months' rent") }}</label>
        <label class="cs-dep__opt"><input type="radio" name="csDepPolicy" value="none" data-months="0" onchange="csDepPick(this)"> {{ __('No deposit') }}</label>
    </div>
    <p class="cs-dep__eg" id="csDepEg"></p>
    <div class="cs-dep__err" id="csDepErr" hidden></div>
    <div class="cs-dep__actions">
        <button type="button" class="cs-dep__save" id="csDepSave" onclick="csDepSave()">{{ __('Save deposit rule') }}</button>
        <a href="{{ route('owner.booking.index') }}" class="cs-dep__adv">{{ __('Other options') }}</a>
    </div>
    <p class="cs-dep__hint">{{ __('Applies to all your units. You can change it anytime under Tenants → Bookings & Deposits.') }}</p>
</div>
@once
<style>
    .cs-dep{margin:12px 0 2px 33px;padding:14px;background:#F7FAFD;border:1px solid #DCE7F2;border-radius:12px;}
    .cs-dep[hidden]{display:none;}
    .cs-dep__opts{display:flex;flex-wrap:wrap;gap:6px;}
    .cs-dep__opt{font-size:12.5px;font-weight:700;color:#5a626d;padding:7px 12px;border-radius:9px;border:1px solid #dbe2ea;background:#fff;cursor:pointer;user-select:none;}
    .cs-dep__opt.is-on{border-color:#185FA5;color:#185FA5;box-shadow:0 0 0 3px rgba(24,95,165,.10);}
    .cs-dep__opt input{position:absolute;opacity:0;width:0;height:0;}
    .cs-dep__opt em{font-style:normal;font-size:10.5px;color:#0F6E56;background:#E1F5EE;border-radius:99px;padding:1px 7px;margin-left:4px;}
    .cs-dep__eg{margin:10px 0 0;font-size:12.5px;color:#374151;}
    .cs-dep__err{margin-top:10px;font-size:12.5px;color:#B42318;background:#FEF3F2;border:1px solid #FDA29B;border-radius:8px;padding:7px 10px;}
    .cs-dep__err[hidden]{display:none;}
    .cs-dep__actions{display:flex;align-items:center;gap:14px;margin-top:12px;}
    .cs-dep__save{font-size:13.5px;font-weight:700;color:#fff;background:#185FA5;border:none;border-radius:9px;padding:10px 18px;cursor:pointer;font-family:inherit;}
    .cs-dep__save:hover{background:#0F4A84;}
    .cs-dep__save:disabled{opacity:.6;cursor:default;}
    .cs-dep__adv{font-size:12.5px;font-weight:600;color:#6b7280;text-decoration:none;}
    .cs-dep__adv:hover{color:#185FA5;}
    .cs-dep__hint{margin:10px 0 0;font-size:12px;color:#8a9099;line-height:1.5;}
    @media(max-width:520px){.cs-dep{margin-left:0;}}
</style>
<script>
    (function () {
        var box = document.getElementById('csDep');
        if (!box) return;
        var rent = parseFloat(box.dataset.rent) || 20000, sym = box.dataset.sym || 'KES';
        function fmt(n) { return sym + ' ' + Math.round(n).toLocaleString(); }
        function picked() { return box.querySelector('input[name="csDepPolicy"]:checked'); }
        function example() {
            var m = parseInt((picked() || {}).dataset ? picked().dataset.months : 1, 10) || 0;
            var dep = rent * m;
            document.getElementById('csDepEg').textContent = m
                ? @json(__('Example: rent')) + ' ' + fmt(rent) + ' → ' + @json(__('deposit')) + ' ' + fmt(dep) + '. ' + @json(__('A new tenant pays')) + ' ' + fmt(rent + dep) + ' ' + @json(__('to move in.'))
                : @json(__('Example: rent')) + ' ' + fmt(rent) + ' → ' + @json(__('a new tenant pays')) + ' ' + fmt(rent) + ' ' + @json(__('to move in.'));
        }
        function err(m) { var e = document.getElementById('csDepErr'); e.textContent = m || ''; e.hidden = !m; }
        function post(url, body) {
            return fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': @json(csrf_token()), 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(body)
            }).then(function (r) { return r.json(); });
        }
        window.csDepToggle = function () { box.hidden = !box.hidden; if (!box.hidden) example(); };
        window.csDepPick = function (radio) {
            box.querySelectorAll('.cs-dep__opt').forEach(function (l) { l.classList.remove('is-on'); });
            radio.closest('.cs-dep__opt').classList.add('is-on');
            example();
        };
        window.csDepSave = function () {
            var r = picked(); if (!r) return;
            var body = { policy: r.value, value: r.value === 'months' ? r.dataset.months : '' };
            var btn = document.getElementById('csDepSave');
            err('');
            post(@json(route('owner.booking.deposit-policy.preview')), body).then(function (p) {
                if (!p.status) { err(p.message); return; }
                var go = function () {
                    btn.disabled = true;
                    post(@json(route('owner.booking.deposit-policy.save')), body).then(function (res) {
                        if (res.status) { window.location.reload(); return; }
                        btn.disabled = false; err(res.message);
                    }).catch(function () { btn.disabled = false; err(@json(__('Network error. Please try again.'))); });
                };
                // Only ask when units already carry a DIFFERENT deposit — otherwise just save.
                if (p.data.overwrites > 0 && typeof csConfirm === 'function') {
                    csConfirm({
                        title: @json(__('Replace existing unit deposits?')),
                        message: p.data.overwrites + ' ' + @json(__('of your units have a different deposit today. They will all use')) + ' "' + p.data.label + '". ' + @json(__('Your current tenants keep the deposit they agreed to.')),
                        confirmText: @json(__('Apply to all units'))
                    }).then(function (ok) { if (ok) go(); });
                } else { go(); }
            }).catch(function () { err(@json(__('Network error. Please try again.'))); });
        };
        example();
    })();
</script>
@endonce
