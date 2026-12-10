"use strict";

// One-PIN bundle (2026-12-10): the ticked invoices in ONE M-Pesa prompt. The server re-checks the
// invoices (the tenant's own, unpaid, payable) and recomputes the total; this is only the choice.
//
// Two layouts share this script:
//  - checklist mode (pay link): the [data-cs-bundle] panel holds the .cs-bundle__pick checkboxes;
//  - table mode (tenant portal): the panel has data-source="#allDataTable" and the checkboxes live
//    in the invoice table's rows. Ticks are read from EVERY row the table holds (all pages, any
//    filter), so changing page or tapping "Unpaid" never loses a selection.
(function () {
    var panel = document.querySelector("[data-cs-bundle]");
    if (!panel) return;
    var btn = document.querySelector(panel.dataset.button);
    if (!btn) return;
    var source = panel.dataset.source || null;

    function allPicks() {
        // The read-only API for an EXISTING table (calling .DataTable() mid-initialisation would try to
        // build a second instance).
        if (source && window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable(source)) {
            return jQuery(new jQuery.fn.dataTable.Api(source).rows().nodes()).find(".cs-bundle__pick").toArray();
        }
        var root = source ? document.querySelector(source) : panel;
        return root ? Array.prototype.slice.call(root.querySelectorAll(".cs-bundle__pick")) : [];
    }
    function picks() { return allPicks().filter(function (el) { return el.checked; }); }
    function money(n) { return Number(n).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
    function total(list) { return (list || picks()).reduce(function (s, el) { return s + (parseFloat(el.dataset.amount) || 0); }, 0); }
    function fill(sel, text) { document.querySelectorAll(sel).forEach(function (el) { el.textContent = text; }); }

    function refresh() {
        var chosen = picks(), n = chosen.length, t = total(chosen), every = allPicks();
        var unit = n === 0 && btn.dataset.unitNone ? btn.dataset.unitNone
            : (n === 1 ? (btn.dataset.unitOne || "1 invoice") : (btn.dataset.unit || ":count invoices")).replace(":count", n);
        var label = (n === 1 ? btn.dataset.labelOne : btn.dataset.label).replace(":count", n).replace(":total", money(t));
        fill("[data-cs-bundle-count]", unit);
        fill("[data-cs-bundle-total]", "KES " + money(t));
        document.querySelectorAll("[data-cs-bundle-label]").forEach(function (el) { el.textContent = n ? label : (btn.dataset.none || "Tick invoices to pay"); });
        btn.textContent = n ? label : (btn.dataset.none || "Tick invoices to pay");
        // With a folded list (pay link) the empty button stays tappable: it opens the list to choose from.
        btn.disabled = n === 0 && !panel.querySelector("details");
        document.querySelectorAll("[data-cs-bundle-proxy]").forEach(function (el) { el.disabled = n === 0; });
        document.querySelectorAll("[data-cs-bundle-bar]").forEach(function (el) { el.classList.toggle("is-empty", n === 0); });
        var all = document.querySelector("[data-cs-bundle-all]");
        if (all) {
            all.checked = n > 0 && n === every.length;
            all.indeterminate = n > 0 && n < every.length;
        }
        every.forEach(function (el) {
            var row = el.closest("tr");
            if (row) row.classList.toggle("is-picked", el.checked);
        });
    }
    function setAll(on) { allPicks().forEach(function (el) { el.checked = on; }); refresh(); }

    document.addEventListener("change", function (e) {
        if (e.target.classList && e.target.classList.contains("cs-bundle__pick")) refresh();
        if (e.target.hasAttribute && e.target.hasAttribute("data-cs-bundle-all")) setAll(e.target.checked);
    });
    document.querySelectorAll("[data-cs-bundle-select-all]").forEach(function (el) {
        el.addEventListener("click", function (e) {
            e.preventDefault();
            var fold = panel.querySelector("details");
            if (fold) fold.open = true;
            setAll(true);
            if (!panel.contains(el)) panel.scrollIntoView({ behavior: "smooth", block: "center" });
        });
    });
    // The phone bar's button just presses the panel's own button.
    document.querySelectorAll("[data-cs-bundle-proxy]").forEach(function (el) {
        el.addEventListener("click", function () { btn.click(); });
    });
    // Phones: DataTables' responsive mode makes the WHOLE first cell the "show more" (+) control, and
    // the tick box sits in that cell, so one tap ticked AND expanded the row. Stop taps on a tick box
    // before they reach the table's handlers (capture phase); the box still toggles and its change
    // event still updates the total.
    if (source) {
        var table = document.querySelector(source);
        if (table) {
            ["click", "mousedown", "mouseup", "touchstart", "touchend"].forEach(function (type) {
                table.addEventListener(type, function (e) {
                    if (e.target && e.target.closest && e.target.closest(".inv-pick")) e.stopPropagation();
                }, true);
            });
        }
    }

    // The table may finish building after this script; recount once it has.
    if (source && window.jQuery) jQuery(source).on("init.dt draw.dt", function () { setTimeout(refresh, 0); });
    refresh();

    function error(msg) { if (window.toastr) toastr.error(msg); else alert(msg); }
    function busy(on) { if (window.mpesaWait) { on ? mpesaWait.show({ amount: total() }) : mpesaWait.hide(); } }

    function waitForMpesa(data) {
        var url = data.redirect_url;
        var timer = setTimeout(function () { window.location.href = url; }, 120000);
        var pusher = new Pusher(window.Laravel.pusher_key, { cluster: window.Laravel.pusher_cluster });
        var channel = pusher.subscribe("transaction." + data.transaction_id);
        channel.bind("MpesaTransactionDeclined", function () { clearTimeout(timer); window.location.href = url + "&callback=true&stk_success=false"; });
        channel.bind("MpesaTransactionProcessed", function () { clearTimeout(timer); window.location.href = url + "&callback=true&stk_success=true"; });
    }

    btn.addEventListener("click", function () {
        var phone = document.querySelector(panel.dataset.phone);
        var account = panel.dataset.account ? document.querySelector(panel.dataset.account) : null;
        var chosen = picks();
        if (!chosen.length) {
            var fold = panel.querySelector("details");
            if (fold && !fold.open) { fold.open = true; panel.scrollIntoView({ behavior: "smooth", block: "center" }); return; }
            error("Tick at least one invoice to pay.");
            return;
        }
        if (!phone || !phone.value.trim()) { error("Please enter the M-Pesa number to send the prompt to."); if (phone) phone.focus(); return; }
        if (account && !account.value) { error("Please choose the account you're paying to."); return; }

        var fd = new FormData();
        fd.append("_token", panel.dataset.csrf);
        fd.append("mpesa_number", phone.value.trim());
        if (account) fd.append("mpesa_account_id", account.value);
        chosen.forEach(function (el) { fd.append("invoice_ids[]", el.value); });

        busy(true);
        fetch(panel.dataset.url, { method: "POST", body: fd, headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) { waitForMpesa(data); return; }
                busy(false);
                error(data.error || (data.errors ? Object.values(data.errors)[0][0] : "Payment failed. Please try again."));
            })
            .catch(function () { busy(false); error("Payment failed. Please try again."); });
    });
})();
