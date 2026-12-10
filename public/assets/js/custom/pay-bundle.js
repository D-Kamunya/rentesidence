"use strict";

// One-PIN bundle (2026-12-10): the ticked invoices in ONE M-Pesa prompt. Works on any page that
// renders tenant.invoices.partials.pay-bundle. The server re-checks the invoices and recomputes the
// total; after the push we wait on Pusher like a single payment, then land on the result page.
(function () {
    var panel = document.querySelector("[data-cs-bundle]");
    if (!panel) return;
    var btn = document.querySelector(panel.dataset.button);
    if (!btn) return;

    var unitOne = btn.dataset.unitOne || "1 invoice";
    var unitMany = btn.dataset.unit || ":count invoices";

    function picks() { return Array.prototype.slice.call(panel.querySelectorAll(".cs-bundle__pick:checked")); }
    function money(n) { return Number(n).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
    function total() { return picks().reduce(function (s, el) { return s + (parseFloat(el.dataset.amount) || 0); }, 0); }

    function refresh() {
        var n = picks().length, t = total();
        panel.querySelector("[data-cs-bundle-count]").textContent = (n === 1 ? unitOne : unitMany).replace(":count", n);
        panel.querySelector("[data-cs-bundle-total]").textContent = "KES " + money(t);
        btn.textContent = (n === 1 ? btn.dataset.labelOne : btn.dataset.label).replace(":count", n).replace(":total", money(t));
        btn.disabled = n === 0;
    }
    panel.addEventListener("change", function (e) { if (e.target.classList.contains("cs-bundle__pick")) refresh(); });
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
        if (!phone || !phone.value.trim()) { error("Please enter the M-Pesa number to send the prompt to."); return; }
        if (account && !account.value) { error("Please choose the account you're paying to."); return; }
        var chosen = picks();
        if (!chosen.length) { error("Tick at least one invoice to pay."); return; }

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
