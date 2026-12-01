@extends('tenant.layouts.app')

@section('content')
@php $signed = $agreement->status === 'signed'; $declined = $agreement->status === 'declined'; @endphp
<div class="main-content">
    <div class="page-content">
        <div class="container-fluid">
            <div class="page-content-wrapper bg-white p-30 radius-20">
                <div class="container" style="max-width:820px;">

                    <div class="ag-header mb-4">
                        <div>
                            <h2 class="ag-title">{{ $agreement->title }}</h2>
                            <p class="ag-sub">{{ __('From') }} {{ optional($agreement->owner)->name }} &middot;
                                @include('agreement.partials.status-badge', ['status' => $agreement->status])</p>
                        </div>
                        <a href="{{ route('tenant.agreement.index') }}" class="ag-btn ag-btn--ghost">{{ __('Back') }}</a>
                    </div>

                    {{-- Agreement document --}}
                    <script>
                        // Grow the sandboxed agreement frame to its full content height; re-fit on resize/rotate.
                        window.agFitDoc = window.agFitDoc || function (f) {
                            try {
                                var d = f.contentDocument; if (!d || !d.body) return;
                                f.style.minHeight = '0';
                                f.style.height = (d.body.scrollHeight + 4) + 'px'; // body (auto height) tracks content, so it can shrink too
                            } catch (e) { /* not measurable — the min-height fallback stays */ }
                        };
                        window.addEventListener('resize', function () {
                            document.querySelectorAll('.ag-doc__frame--fit').forEach(function (f) { agFitDoc(f); });
                        });
                    </script>
                    <div class="ag-doc">
                        @if ($agreement->source === 'upload')
                            {{-- Owner-uploaded PDF — served through a scoped route (auth + tenant match). --}}
                            <iframe class="ag-doc__frame" src="{{ route('tenant.agreement.document', $agreement->id) }}#toolbar=1"></iframe>
                        @else
                            {{-- Template HTML — sandboxed so owner-authored HTML can't run script here. --}}
                            {{-- Sized to its content (no inner scroll — on phones that read as "the agreement ends after
                                 clause 2"). allow-same-origin only lets THIS page measure the height; without
                                 allow-scripts the owner-authored HTML still can't run anything or submit forms. --}}
                            <iframe class="ag-doc__frame ag-doc__frame--fit" sandbox="allow-same-origin" scrolling="no"
                                onload="window.agFitDoc && agFitDoc(this)"
                                srcdoc="{{ '<!doctype html><meta charset=utf-8><style>body{font-family:system-ui,Segoe UI,Roboto,sans-serif;color:#1f2937;font-size:14px;line-height:1.6;padding:22px;margin:0}h2{font-size:18px}h3{font-size:15px}</style>' . $agreement->body }}"></iframe>
                        @endif
                    </div>

                    @if ($signed)
                        <div class="ag-note ag-note--green mt-4">
                            <strong>{{ __('You signed this agreement') }}</strong>
                            {{ optional($agreement->signed_at)->format('d M Y, g:i A') }}.
                            @if ($agreement->source === 'upload')
                                <a href="{{ route('tenant.agreement.document', $agreement->id) }}" target="_blank" class="ag-link">{{ __('Agreement') }}</a>
                                @if ($agreement->signed_file_id)
                                    &middot; <a href="{{ route('tenant.agreement.download', $agreement->id) }}" class="ag-link">{{ __('Certificate') }}</a>
                                @endif
                            @elseif ($agreement->signed_file_id)
                                <a href="{{ route('tenant.agreement.download', $agreement->id) }}" class="ag-link">{{ __('Download your copy') }}</a>
                            @endif
                        </div>
                    @elseif ($declined)
                        <div class="ag-note ag-note--coral mt-4">{{ __('You declined this agreement.') }}</div>
                    @else
                        {{-- ── Signing form ── --}}
                        <form action="{{ route('tenant.agreement.sign', $agreement->id) }}" method="POST" id="signForm" class="ag-sign mt-4">
                            @csrf
                            <input type="hidden" name="signature_method" id="signature_method" value="typed">
                            <input type="hidden" name="signature_data" id="signature_data">
                            {{-- Fingerprint of the terms shown above — sign() refuses if they changed meanwhile. --}}
                            <input type="hidden" name="terms_hash" value="{{ \App\Services\Agreement\AgreementService::termsHash($agreement) }}">

                            <h3 class="ag-sign__h">{{ __('Sign this agreement') }}</h3>
                            <p class="ag-sign__lead">{{ __('Three quick steps. Nothing is signed until you press "Sign agreement" at the end.') }}</p>

                            {{-- ── Step 1: signature ── --}}
                            <div class="ag-step">
                                <div class="ag-step__head"><span class="ag-step__n">1</span>{{ __('Your signature') }}</div>
                                <div class="mb-3">
                                    <label class="ag-label" for="signer_full_name">{{ __('Your full name') }}</label>
                                    <input type="text" name="signer_full_name" id="signer_full_name" class="ag-input"
                                           value="{{ auth()->user()->name }}" required autocomplete="name">
                                </div>
                                <div class="ag-sig-tabs">
                                    <button type="button" class="ag-sig-tab is-active" data-mode="typed">{{ __('Type') }}</button>
                                    <button type="button" class="ag-sig-tab" data-mode="drawn">{{ __('Draw') }}</button>
                                </div>
                                <div id="sigTyped" class="ag-sig-preview" aria-hidden="false">{{ auth()->user()->name }}</div>
                                <div id="sigDrawn" class="ag-sig-canvas-wrap" style="display:none;">
                                    <canvas id="sigCanvas" class="ag-sig-canvas" width="600" height="150"></canvas>
                                    <p class="ag-hint">{{ __('Use your finger or mouse to sign in the box.') }}</p>
                                    <button type="button" id="sigClear" class="ag-btn ag-btn--ghost" style="margin-top:8px;padding:6px 14px;font-size:12.5px;">
                                        <i class="ri-eraser-line"></i>{{ __('Clear') }}
                                    </button>
                                </div>
                            </div>

                            {{-- ── Step 2: confirm it's you (SMS code) ──
                                 The code box only appears AFTER a code was actually sent, so nobody reads
                                 "enter the code" before one exists. --}}
                            @php
                                // The code goes by SMS when there's a number (platform-funded), else by email.
                                $agChannel = \App\Services\Agreement\AgreementService::otpChannelFor(auth()->user());
                                $agPhone   = \App\Services\Agreement\AgreementService::otpDestinationMasked(auth()->user());
                                // A code already sent and still valid (page reloaded, wrong code, terms refreshed) → keep the box open.
                                $otpLive = $agreement->sign_otp && $agreement->sign_otp_expires_at && $agreement->sign_otp_expires_at->isFuture();
                            @endphp
                            <div class="ag-step" id="otpStep">
                                <div class="ag-step__head"><span class="ag-step__n">2</span>{{ __('Confirm it\'s you') }}</div>
                                @if ($agChannel === 'none')
                                    <div class="ag-note ag-note--coral">{{ __('We can\'t send you a signing code because there\'s no phone number or working email on your account. Please contact your property manager to add one.') }}</div>
                                @else
                                <p class="ag-step__text" id="otpIntro">
                                    @if ($agChannel === 'email')
                                        {{ __('We\'ll email a 6-digit code to') }} <strong>{{ $agPhone }}</strong>.
                                    @else
                                        {{ __('We\'ll text a 6-digit code to your phone number') }} <strong>{{ $agPhone }}</strong>.
                                    @endif
                                    {{ __('You\'ll type it in below to confirm it\'s really you signing.') }}
                                </p>
                                <button type="button" id="sendOtpBtn" class="ag-btn ag-btn--primary ag-otp-send" @if($otpLive) hidden @endif>
                                    <i class="{{ $agChannel === 'email' ? 'ri-mail-send-line' : 'ri-message-3-line' }}"></i><span id="sendOtpLabel">{{ $agChannel === 'email' ? __('Email me my code') : __('Text me my code') }}</span>
                                </button>
                                <div id="otpMsg" class="ag-otp-msg {{ $otpLive ? 'is-ok' : '' }}" role="status" aria-live="polite">@if($otpLive){{ __('A code was already sent to :phone — use the latest one.', ['phone' => $agPhone]) }}@endif</div>

                                <div id="otpEntry" class="ag-otp-entry" @unless($otpLive) hidden @endunless>
                                    <label class="ag-label" for="otp">{{ $agChannel === 'email' ? __('Enter the 6-digit code from the email') : __('Enter the 6-digit code from the text message') }}</label>
                                    <input type="text" name="otp" id="otp" class="ag-input ag-otp-input"
                                           inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="••••••" autocomplete="one-time-code">
                                    <p class="ag-hint">{{ __('The code works for 5 minutes.') }}
                                        <button type="button" id="resendOtpBtn" class="ag-resend" @unless($otpLive) disabled @endunless>{{ __('Didn\'t get it? Send again') }}</button>
                                    </p>
                                </div>
                                @endif {{-- /channel none --}}
                            </div>

                            {{-- ── Step 3: agree + sign ── --}}
                            <div class="ag-step ag-step--last">
                                <div class="ag-step__head"><span class="ag-step__n">3</span>{{ __('Agree and sign') }}</div>
                                <label class="ag-consent">
                                    <input type="checkbox" name="consent" value="1" required>
                                    <span>{{ __('I have read this agreement and I agree to sign it electronically. I understand this signature is legally binding.') }}</span>
                                </label>
                                <div class="mt-3">
                                    <button type="submit" class="ag-btn ag-btn--primary ag-sign-submit">{{ __('Sign agreement') }}</button>
                                </div>
                            </div>
                        </form>

                        {{-- Decline --}}
                        <div class="ag-decline mt-3">
                            <button type="button" class="ag-decline__toggle" id="declineToggle">{{ __('Not ready to sign? Decline this agreement') }}</button>
                            <form action="{{ route('tenant.agreement.decline', $agreement->id) }}" method="POST" id="declineForm" style="display:none; margin-top:12px;">
                                @csrf
                                <label class="ag-label">{{ __('Reason (optional)') }}</label>
                                <textarea name="reason" rows="2" class="ag-input" style="max-width:100%;" placeholder="{{ __('Let your landlord know why…') }}"></textarea>
                                <div class="mt-2 d-flex gap-2">
                                    <button type="button" class="ag-btn ag-btn--ghost" id="declineCancel">{{ __('Cancel') }}</button>
                                    <button type="submit" class="ag-btn" style="background:#993C1D;color:#fff;">{{ __('Decline Agreement') }}</button>
                                </div>
                            </form>
                        </div>
                    @endif

                </div>
            </div>
        </div>
    </div>
</div>

{{-- Inline (works across layouts) --}}
<script>
(function () {
    var otpUrl = "{{ route('tenant.agreement.otp', $agreement->id) }}";
    var csrf   = "{{ csrf_token() }}";

    // ── Signature tabs ──
    var methodEl = document.getElementById('signature_method');
    var typedEl  = document.getElementById('sigTyped');
    var drawnEl  = document.getElementById('sigDrawn');
    var nameEl   = document.getElementById('signer_full_name');
    if (nameEl && typedEl) {
        nameEl.addEventListener('input', function () { typedEl.textContent = nameEl.value || ''; });
    }
    document.querySelectorAll('.ag-sig-tab').forEach(function (tab) {
        tab.addEventListener('click', function () {
            document.querySelectorAll('.ag-sig-tab').forEach(function (t) { t.classList.remove('is-active'); });
            tab.classList.add('is-active');
            var mode = tab.getAttribute('data-mode');
            methodEl.value = mode;
            typedEl.style.display = mode === 'typed' ? '' : 'none';
            drawnEl.style.display = mode === 'drawn' ? '' : 'none';
        });
    });

    // ── Canvas signature ──
    var canvas = document.getElementById('sigCanvas');
    var drawn = false;
    if (canvas) {
        var ctx = canvas.getContext('2d');
        ctx.lineWidth = 2; ctx.lineCap = 'round'; ctx.strokeStyle = '#111827';
        var drawing = false, last = null;
        function pos(e) {
            var r = canvas.getBoundingClientRect();
            var p = e.touches ? e.touches[0] : e;
            return { x: (p.clientX - r.left) * (canvas.width / r.width), y: (p.clientY - r.top) * (canvas.height / r.height) };
        }
        function start(e) { drawing = true; last = pos(e); e.preventDefault(); }
        function move(e) { if (!drawing) return; var p = pos(e); ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke(); last = p; drawn = true; e.preventDefault(); }
        function end() { drawing = false; }
        canvas.addEventListener('mousedown', start); canvas.addEventListener('mousemove', move); document.addEventListener('mouseup', end);
        canvas.addEventListener('touchstart', start, {passive:false}); canvas.addEventListener('touchmove', move, {passive:false}); canvas.addEventListener('touchend', end);
        var clr = document.getElementById('sigClear');
        if (clr) clr.addEventListener('click', function () { ctx.clearRect(0, 0, canvas.width, canvas.height); drawn = false; });
    }

    // ── Request OTP (step 2) ──
    // Before sending: only the "Text me my code" button. After a real send: the code box appears,
    // the button steps aside, and "Send again" unlocks after a short countdown.
    var sendBtn   = document.getElementById('sendOtpBtn');
    var resendBtn = document.getElementById('resendOtpBtn');
    var otpMsg    = document.getElementById('otpMsg');
    var otpEntry  = document.getElementById('otpEntry');
    var otpInput  = document.getElementById('otp');
    var resendTxt = resendBtn ? resendBtn.textContent : '';
    var cdTimer   = null;

    function otpNote(text, kind) { otpMsg.textContent = text || ''; otpMsg.className = 'ag-otp-msg' + (kind ? ' is-' + kind : ''); }
    function startCountdown(sec) {
        if (!resendBtn) return;
        clearInterval(cdTimer); resendBtn.disabled = true;
        cdTimer = setInterval(function () {
            sec--;
            if (sec <= 0) { clearInterval(cdTimer); resendBtn.disabled = false; resendBtn.textContent = resendTxt; return; }
            resendBtn.textContent = resendTxt + ' (' + sec + 's)';
        }, 1000);
        resendBtn.textContent = resendTxt + ' (' + sec + 's)';
    }
    function requestCode(btn) {
        btn.disabled = true;
        otpNote(@js(__('Sending your code…')));
        fetch(otpUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.status) {
                    otpNote((d && d.message) || @js(__('We couldn\'t send the code. Please try again.')), 'err');
                    btn.disabled = false;
                    return;
                }
                otpNote((d.data && d.data.channel === 'email')
                    ? @js(__('Code emailed to :to. Check your inbox (and spam).', ['to' => $agPhone]))
                    : @js(__('Code sent to :to. Check your text messages.', ['to' => $agPhone])), 'ok');
                if (sendBtn) sendBtn.hidden = true;
                otpEntry.hidden = false;
                if (otpInput) {
                    // DEV convenience: the server returns the code only when app.debug is on.
                    if (d.data && d.data.dev_otp) otpInput.value = d.data.dev_otp;
                    otpInput.focus();
                }
                startCountdown(30);
            })
            .catch(function () { otpNote(@js(__('We couldn\'t send the code. Check your connection and try again.')), 'err'); btn.disabled = false; });
    }
    if (sendBtn) sendBtn.addEventListener('click', function () { requestCode(sendBtn); });
    if (resendBtn) resendBtn.addEventListener('click', function () { requestCode(resendBtn); });

    // ── Decline toggle ──
    var dToggle = document.getElementById('declineToggle');
    var dForm   = document.getElementById('declineForm');
    var dCancel = document.getElementById('declineCancel');
    if (dToggle && dForm) {
        dToggle.addEventListener('click', function () { dForm.style.display = ''; dToggle.style.display = 'none'; });
        if (dCancel) dCancel.addEventListener('click', function () { dForm.style.display = 'none'; dToggle.style.display = ''; });
    }

    // ── On submit, capture the drawn signature ──
    var form = document.getElementById('signForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            var code = (otpInput && otpInput.value || '').replace(/\D/g, '');
            if (code.length !== 6) {
                e.preventDefault();
                var m = otpEntry && !otpEntry.hidden
                    ? @js(__('Enter the 6-digit code we texted you (step 2).'))
                    : @js(__('First tap "Text me my code" in step 2 to confirm it\'s you.'));
                window.toastr ? toastr.error(m) : csAlert(m);
                document.getElementById('otpStep').scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (methodEl.value === 'drawn') {
                if (!drawn) { e.preventDefault(); (window.toastr ? toastr.error("{{ __('Please draw your signature, or switch to Type.') }}") : csAlert("{{ __('Please draw your signature, or switch to Type.') }}")); return; }
                document.getElementById('signature_data').value = canvas.toDataURL('image/png');
            }
        });
    }
})();
</script>
@endsection

@push('style')
    @include('agreement.partials.styles')
    <style>
        .ag-doc { border:0.5px solid #e5e7eb; border-radius:12px; overflow:hidden; background:#fff; }
        .ag-doc__frame { width:100%; height:420px; border:none; display:block; background:#fff; }
        .ag-doc__frame--fit { height:auto; min-height:420px; overflow:hidden; }
        .ag-note { padding:12px 16px; border-radius:10px; font-size:13px; }
        .ag-note--green { background:#E1F5EE; color:#0F6E56; border:0.5px solid #A7DFC9; }
        .ag-note--coral { background:#FAECE7; color:#993C1D; border:0.5px solid #F5C4B3; }
        .ag-sign { border:0.5px solid #e5e7eb; border-radius:12px; padding:20px; background:#fafafa; }
        .ag-sign__h { font-size:15px; font-weight:600; color:#111827; margin:0 0 4px; }
        .ag-sign__lead { font-size:12.5px; color:#6b7280; margin:0 0 16px; }
        .ag-step { position:relative; padding:0 0 20px 40px; margin-bottom:20px; border-bottom:0.5px solid #e5e7eb; }
        .ag-step--last { border-bottom:none; margin-bottom:0; padding-bottom:0; }
        .ag-step__head { font-size:14px; font-weight:600; color:#111827; margin-bottom:10px; min-height:28px; display:flex; align-items:center; }
        .ag-step__n { position:absolute; left:0; top:0; width:28px; height:28px; border-radius:50%; background:#185FA5; color:#fff;
            font-size:13px; font-weight:700; display:grid; place-items:center; }
        .ag-step__text { font-size:13px; color:#4b5563; line-height:1.55; margin:0 0 12px; }
        .ag-otp-send { padding:10px 18px; }
        .ag-otp-msg { font-size:12.5px; margin-top:8px; }
        .ag-otp-msg:empty { display:none; }
        .ag-otp-msg.is-ok { color:#0F6E56; }
        .ag-otp-msg.is-err { color:#993C1D; }
        .ag-otp-entry { margin-top:12px; }
        .ag-otp-input { max-width:200px; font-size:20px; letter-spacing:.35em; text-align:center; }
        .ag-resend { background:none; border:none; padding:0; margin-left:6px; font-size:11.5px; font-weight:600; color:#185FA5; cursor:pointer; }
        .ag-resend:disabled { color:#9ca3af; cursor:default; }
        .ag-sign-submit { padding:11px 22px; font-size:14px; }
        @media (max-width:575.98px) {
            .ag-step { padding-left:0; }
            .ag-step__n { position:static; margin-right:10px; flex:none; }
            .ag-otp-send, .ag-sign-submit { width:100%; justify-content:center; }
        }
        .ag-input { width:100%; max-width:420px; border:0.5px solid #e5e7eb; border-radius:9px; padding:10px 13px; font-size:14px; outline:none; background:#fff; }
        .ag-input:focus { border-color:#185FA5; box-shadow:0 0 0 3px rgba(24,95,165,.1); }
        .ag-sig-tabs { display:inline-flex; background:#eef1f4; border-radius:8px; padding:3px; margin-bottom:10px; }
        .ag-sig-tab { background:transparent; border:none; font-size:12px; font-weight:500; color:#6b7280; padding:5px 14px; border-radius:6px; cursor:pointer; }
        .ag-sig-tab.is-active { background:#fff; color:#111827; box-shadow:0 1px 3px rgba(0,0,0,.08); }
        .ag-sig-preview { min-height:56px; display:flex; align-items:center; padding:6px 14px; background:#fff; border:0.5px solid #e5e7eb; border-radius:9px;
            font-family:'Brush Script MT','Segoe Script',cursive; font-size:30px; color:#111827; max-width:420px; }
        .ag-sig-canvas { width:100%; max-width:420px; height:150px; background:#fff; border:0.5px dashed #cbd5e1; border-radius:9px; touch-action:none; cursor:crosshair; }
        .ag-consent { display:flex; align-items:flex-start; gap:10px; font-size:12.5px; color:#374151; line-height:1.5; }
        .ag-consent input { margin-top:3px; width:16px; height:16px; accent-color:#185FA5; flex:none; }
        .ag-decline { text-align:center; }
        .ag-decline__toggle { background:none; border:none; color:#9ca3af; font-size:12.5px; cursor:pointer; text-decoration:underline; }
        .ag-decline__toggle:hover { color:#993C1D; }
        .ag-decline form { text-align:left; max-width:520px; margin:12px auto 0; }
    </style>
@endpush
