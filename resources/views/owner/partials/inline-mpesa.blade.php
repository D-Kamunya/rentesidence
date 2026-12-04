{{--
    Inline M-Pesa Till/Paybill quick setup — ONE form shared by the dashboard setup checklist and
    Tenants → Bookings & Deposits, so owners never have to dig into Settings to get paid.
    @param string $moreUrl   link for "More options" (full gateway settings)
    @param bool   $open      render expanded (default: collapsed, toggled by csMpesaToggle())
--}}
                    <div class="cs-mpesa" id="csMpesa" {{ !empty($open) ? '' : 'hidden' }}>
                        <div class="cs-mpesa__types" role="tablist">
                            <label class="cs-mpesa__type is-on"><input type="radio" name="csMpesaType" value="TILLNUMBER" checked onchange="csMpesaSwitch(this)"> {{ __('Till number') }}</label>
                            <label class="cs-mpesa__type"><input type="radio" name="csMpesaType" value="PAYBILL" onchange="csMpesaSwitch(this)"> {{ __('Paybill') }}</label>
                        </div>
                        <div class="cs-mpesa__fields" data-cs-mpesa-fields="TILLNUMBER">
                            <input type="text" inputmode="numeric" autocomplete="off" id="csMpesaTill" class="cs-mpesa__input" placeholder="{{ __('Till number (e.g. 5203988)') }}">
                        </div>
                        <div class="cs-mpesa__fields" data-cs-mpesa-fields="PAYBILL" hidden>
                            <input type="text" inputmode="numeric" autocomplete="off" id="csMpesaPaybill" class="cs-mpesa__input" placeholder="{{ __('Paybill number') }}">
                            <input type="text" autocomplete="off" id="csMpesaAccName" class="cs-mpesa__input" placeholder="{{ __('Account number') }}">
                        </div>
                        <div class="cs-mpesa__err" id="csMpesaErr" hidden></div>
                        <div class="cs-mpesa__actions">
                            <button type="button" class="cs-mpesa__save" id="csMpesaSave" onclick="csMpesaSave()">{{ __('Save & activate') }}</button>
                            <a href="{{ $moreUrl }}" class="cs-mpesa__adv">{{ __('More options') }}</a>
                        </div>
                        <p class="cs-mpesa__hint">{{ __('Rent is paid straight to this M-Pesa, for every property that doesn\'t have its own account. To use different accounts for different properties, open More options. You can change it anytime in Settings.') }}</p>
                    </div>
@once
<style>
    /* Inline M-Pesa quick-setup */
    .cs-mpesa{margin:12px 0 2px 33px;padding:14px;background:#F7FAFD;border:1px solid #DCE7F2;border-radius:12px;}
    .cs-mpesa[hidden]{display:none;}
    .cs-mpesa__types{display:inline-flex;background:#eef1f5;border-radius:10px;padding:3px;gap:2px;margin-bottom:12px;}
    .cs-mpesa__type{font-size:12.5px;font-weight:700;color:#5a626d;padding:6px 14px;border-radius:8px;cursor:pointer;user-select:none;transition:.15s;}
    .cs-mpesa__type.is-on{background:#fff;color:#185FA5;box-shadow:0 1px 2px rgba(16,24,40,.08);}
    .cs-mpesa__type input{position:absolute;opacity:0;width:0;height:0;}
    .cs-mpesa__fields{display:flex;flex-wrap:wrap;gap:8px;}
    .cs-mpesa__fields[hidden]{display:none;}
    .cs-mpesa__input{flex:1;min-width:170px;font-size:14px;padding:10px 12px;border:1px solid #cfd6de;border-radius:9px;background:#fff;color:#1b1e22;}
    .cs-mpesa__input:focus{outline:none;border-color:#185FA5;box-shadow:0 0 0 3px rgba(24,95,165,.12);}
    .cs-mpesa__err{margin-top:10px;font-size:12.5px;color:#B42318;background:#FEF3F2;border:1px solid #FDA29B;border-radius:8px;padding:7px 10px;}
    .cs-mpesa__err[hidden]{display:none;}
    .cs-mpesa__actions{display:flex;align-items:center;gap:14px;margin-top:12px;}
    .cs-mpesa__save{font-size:13.5px;font-weight:700;color:#fff;background:#185FA5;border:none;border-radius:9px;padding:10px 18px;cursor:pointer;transition:.15s;font-family:inherit;}
    .cs-mpesa__save:hover{background:#0F4A84;}
    .cs-mpesa__save:disabled{opacity:.6;cursor:default;}
    .cs-mpesa__adv{font-size:12.5px;font-weight:600;color:#6b7280;text-decoration:none;}
    .cs-mpesa__adv:hover{color:#185FA5;}
    .cs-mpesa__hint{margin:10px 0 0;font-size:12px;color:#8a9099;line-height:1.5;}
    @media(max-width:520px){.cs-mpesa{margin-left:0;}}
</style>
<script>
    (function () {
        // --- Inline M-Pesa quick setup ---
        var box = document.getElementById('csMpesa');
        window.csMpesaToggle = function () {
            if (!box) return;
            box.hidden = !box.hidden;
            if (!box.hidden) { var f = box.querySelector('.cs-mpesa__input'); if (f) f.focus(); }
        };
        window.csMpesaSwitch = function (radio) {
            if (!box) return;
            box.querySelectorAll('.cs-mpesa__type').forEach(function (l) { l.classList.remove('is-on'); });
            if (radio.closest('.cs-mpesa__type')) radio.closest('.cs-mpesa__type').classList.add('is-on');
            box.querySelectorAll('[data-cs-mpesa-fields]').forEach(function (g) {
                g.hidden = g.getAttribute('data-cs-mpesa-fields') !== radio.value;
            });
        };
        function csMpesaErr(msg) {
            var e = document.getElementById('csMpesaErr');
            if (!e) return;
            e.textContent = msg; e.hidden = !msg;
        }
        window.csMpesaSave = function () {
            if (!box) return;
            var type = (box.querySelector('input[name="csMpesaType"]:checked') || {}).value || 'TILLNUMBER';
            var body = { account_type: type };
            if (type === 'TILLNUMBER') {
                body.till_number = (document.getElementById('csMpesaTill').value || '').trim();
                if (!/^\d{5,10}$/.test(body.till_number)) { csMpesaErr('{{ __('Enter a valid Till number (5–10 digits).') }}'); return; }
            } else {
                body.paybill_number = (document.getElementById('csMpesaPaybill').value || '').trim();
                body.account_name = (document.getElementById('csMpesaAccName').value || '').trim();
                if (!/^\d{5,10}$/.test(body.paybill_number)) { csMpesaErr('{{ __('Enter a valid Paybill number (5–10 digits).') }}'); return; }
                if (!body.account_name) { csMpesaErr('{{ __('Enter the account number.') }}'); return; }
            }
            csMpesaErr('');

            // The actual save, run only after the owner confirms the destination.
            function doSave() {
                var btn = document.getElementById('csMpesaSave');
                if (btn) { btn.disabled = true; btn.textContent = '{{ __('Saving…') }}'; }
                var params = new URLSearchParams(body);
                fetch('{{ route('owner.setting.gateway.quick-mpesa') }}', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
                    credentials: 'same-origin', body: params.toString()
                }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                  .then(function (res) {
                      if (res.ok && res.j && res.j.status) { window.location.reload(); return; }
                      csMpesaErr((res.j && res.j.message) || '{{ __('Could not save. Please try again.') }}');
                      if (btn) { btn.disabled = false; btn.textContent = '{{ __('Save & activate') }}'; }
                  }).catch(function () {
                      csMpesaErr('{{ __('Network error. Please try again.') }}');
                      if (btn) { btn.disabled = false; btn.textContent = '{{ __('Save & activate') }}'; }
                  });
            }

            // Confirm-where-you-get-paid guard — mirrors Settings → gateway. Rent goes straight to
            // whatever number is typed, so show it back and make the owner verify before committing.
            var dest = type === 'TILLNUMBER'
                ? '{{ __('Till') }} ' + body.till_number
                : '{{ __('Paybill') }} ' + body.paybill_number + (body.account_name ? '  ·  {{ __('Acc') }}: ' + body.account_name : '');
            if (typeof csConfirm === 'function') {
                csConfirm({
                    title: '{{ __('Confirm where you get paid') }}',
                    message: '{{ __('Rent will be paid to:') }}\n\n' + dest + '\n\n{{ __('Check every number is exactly right — money goes straight here.') }}',
                    tone: 'warning',
                    confirmText: @js(__("Yes, that's correct"))
                }).then(function (ok) { if (ok) doSave(); });
            } else {
                doSave();
            }
        };
    })();
</script>
@endonce
