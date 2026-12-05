{{-- Paused account: grey out everything that would be refused, so the owner isn't sent to fill in a
     form only to be thrown out on submit. Mirrors EnforceOwnerStanding (the real guard) via
     App\Services\PausedLockUi; loaded only for a paused owner. --}}
@php
    $lockCfg = \App\Services\PausedLockUi::config() + [
        'title'   => __('On hold while your account is paused'),
        'message' => __('Your account is paused, so this is on hold. Renew or switch plan to carry on.')
            . ' <a href="' . e(route('owner.subscription.index')) . '" style="color:inherit;text-decoration:underline;font-weight:700">' . e(__('Renew or switch plan')) . '</a>',
    ];
@endphp
<style>
    .cs-paused-locked{opacity:.5!important;cursor:not-allowed!important;filter:grayscale(.35)}
    .cs-paused-locked *{cursor:not-allowed!important}
    .cs-paused-note{background:#FDF5E6;border:1px solid #F1DDB0;color:#5C4712;border-radius:12px;padding:12px 16px;font-size:14px;line-height:1.55;margin:0 0 18px}
</style>
<script>
(function () {
    var C = @json($lockCfg);
    var forms = C.forms.map(function (r) { return new RegExp(r); });
    var entries = C.entries.map(function (r) { return new RegExp(r); });
    var pathOf = function (u) { try { return new URL(u, location.href).pathname; } catch (e) { return ''; } };
    var any = function (list, p) { for (var i = 0; i < list.length; i++) { if (list[i].test(p)) return true; } return false; };

    function lockedForm(f) {
        if (!f || f.nodeName !== 'FORM' || (f.getAttribute('method') || 'get').toLowerCase() === 'get') return false;
        return any(forms, pathOf(f.getAttribute('action') || location.href));
    }
    function lockedEl(el) {
        if (!el || !el.closest) return null;
        var m = el.closest('[data-paused-lock]');
        if (m) return m;
        var a = el.closest('a[href]');
        if (a && any(entries, pathOf(a.getAttribute('href')))) return a;
        var t = el.closest('[data-bs-target],[data-target]');
        if (t && C.modals.indexOf(t.getAttribute('data-bs-target') || t.getAttribute('data-target')) > -1) return t;
        var b = el.closest('button, input[type=submit]');
        if (b && b.form && (b.type || '').toLowerCase() === 'submit' && lockedForm(b.form)) return b;
        return null;
    }
    function say() {
        if (window.toastr) { toastr.warning(C.message); } else { alert(C.message.replace(/<[^>]+>/g, '')); }
    }
    function block(e) { e.preventDefault(); e.stopImmediatePropagation(); say(); }

    // WINDOW capture phase: the very first stop of every event. Bootstrap 5 delegates its data-api
    // (data-bs-toggle="modal") with a CAPTURE listener on document, registered before this script — so a
    // document-level guard ran second and the "greyed" button still opened its modal. Window capture
    // always runs before anything registered on document, so nothing opens or posts.
    window.addEventListener('click', function (e) { if (lockedEl(e.target)) block(e); }, true);
    window.addEventListener('submit', function (e) { if (lockedForm(e.target)) block(e); }, true);

    function paint() {
        var mark = function (el) { if (el && !el.classList.contains('cs-paused-locked')) { el.classList.add('cs-paused-locked'); el.setAttribute('title', C.title); el.setAttribute('aria-disabled', 'true'); } };
        document.querySelectorAll('[data-paused-lock], a[href], [data-bs-target], [data-target]').forEach(function (el) { if (lockedEl(el) === el) mark(el); });
        document.querySelectorAll('form').forEach(function (f) {
            if (lockedForm(f)) f.querySelectorAll('button, input[type=submit]').forEach(function (b) { if ((b.type || '').toLowerCase() === 'submit') mark(b); });
        });
    }
    var queued = false;
    var later = function () { if (!queued) { queued = true; setTimeout(function () { queued = false; paint(); }, 150); } };
    document.addEventListener('DOMContentLoaded', function () {
        paint();
        new MutationObserver(later).observe(document.body, { childList: true, subtree: true }); // table rows, modals
    });
})();
</script>
