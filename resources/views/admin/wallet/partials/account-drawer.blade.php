{{-- Right-hand account drawer, shared by both Wallets & Withdrawals tabs. Any element with
     data-drawer="{JSON url}" data-name="…" opens it. Payload: AdminWalletAccountsService::*Drawer().
     Every value is written with textContent, so names and notes can never inject markup. --}}
<div id="accountDrawer" class="wd-overlay" hidden>
    <div class="wd-panel" role="dialog" aria-modal="true" aria-labelledby="wdName">
        <div class="wd-head">
            <div class="cm-avatar wd-avatar {{ $avatar ?? '' }}" id="wdAvatar"></div>
            <div style="min-width:0">
                <h3 class="wd-title" id="wdName"></h3>
                <p class="wd-sub" id="wdSub"></p>
            </div>
            <button type="button" class="wd-close" id="wdClose" aria-label="{{ __('Close') }}">&times;</button>
        </div>
        <div class="wd-body">
            <p id="wdMessage" class="wd-message"></p>
            <div id="wdContent" hidden></div>
        </div>
        <a id="wdLink" class="wd-link" hidden></a>
    </div>
</div>

@push('script')
<script>
(function () {
    'use strict';
    var overlay = document.getElementById('accountDrawer'), content = document.getElementById('wdContent'),
        message = document.getElementById('wdMessage'), link = document.getElementById('wdLink'),
        closeBtn = document.getElementById('wdClose'), opener = null, request = 0;
    var text = { loading: @json(__('Loading…')), failed: @json(__('Could not load this account. Please try again.')) };

    function el(tag, cls, value) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (value !== undefined && value !== null) node.textContent = value;
        return node;
    }
    function setText(id, value) { document.getElementById(id).textContent = value || ''; }
    function say(value) { message.textContent = value; message.hidden = !value; }

    function render(data) {
        setText('wdName', data.name); setText('wdSub', data.sub);
        content.textContent = '';
        var stats = el('div', 'wd-stats');
        data.stats.forEach(function (s) {
            var box = el('div', 'wd-stat');
            box.appendChild(el('span', 'wd-stat__label', s.label));
            box.appendChild(el('span', 'wd-stat__value wd-tone--' + s.tone, s.value));
            stats.appendChild(box);
        });
        content.appendChild(stats);
        if (data.pending) content.appendChild(el('p', 'wd-pending', data.pending));
        data.sections.forEach(function (section) {
            content.appendChild(el('h4', 'wd-section', section.title));
            if (!section.rows.length) { content.appendChild(el('p', 'wd-empty', section.empty)); return; }
            var wrap = el('div', 'wd-table-wrap'), table = el('table', 'wd-table'), head = el('tr'), thead = el('thead'), body = el('tbody');
            section.head.forEach(function (h) { head.appendChild(el('th', '', h)); });
            thead.appendChild(head); table.appendChild(thead);
            section.rows.forEach(function (row) {
                var tr = el('tr');
                row.forEach(function (cell) {
                    var td = el('td');
                    if (cell !== null && typeof cell === 'object') {
                        td.appendChild(el('span', cell.tone ? 'wd-pill wd-pill--' + cell.tone : 'wd-strong', cell.text));
                    } else {
                        td.textContent = cell;
                    }
                    tr.appendChild(td);
                });
                body.appendChild(tr);
            });
            table.appendChild(body); wrap.appendChild(table); content.appendChild(wrap);
        });
        content.hidden = false;
        link.hidden = !data.link;
        if (data.link) { link.textContent = data.link.label; link.href = data.link.url; }
    }

    function open(trigger) {
        var mine = ++request; // a slow earlier answer must not overwrite the account opened after it
        opener = trigger;
        setText('wdName', trigger.dataset.name); setText('wdSub', '');
        setText('wdAvatar', (trigger.dataset.name || '?').charAt(0).toUpperCase());
        content.hidden = true; link.hidden = true; say(text.loading);
        overlay.hidden = false; document.body.style.overflow = 'hidden'; closeBtn.focus();
        fetch(trigger.dataset.drawer, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (res) { if (mine === request) { say(''); render(res.data); } })
            .catch(function () { if (mine === request) { content.hidden = true; say(text.failed); } });
    }
    function close() {
        if (overlay.hidden) return;
        request++; overlay.hidden = true; document.body.style.overflow = '';
        if (opener) opener.focus();
    }

    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-drawer]');
        if (trigger) { e.preventDefault(); open(trigger); return; }
        if (e.target === overlay) close();
        var toggle = e.target.closest('[data-wa-toggle]');
        if (toggle) {
            var body = document.getElementById(toggle.getAttribute('aria-controls'));
            body.hidden = !body.hidden;
            toggle.setAttribute('aria-expanded', body.hidden ? 'false' : 'true');
        }
    });
    closeBtn.addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
@endpush
