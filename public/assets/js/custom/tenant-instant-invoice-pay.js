"use strict";

// Shared STK waiting overlay (common.partials.mpesa-stk-waiting).
function showMpesaPreloader(amount) { if (window.mpesaWait) mpesaWait.show(amount ? { amount: amount } : {}); }
function hideMpesaPreloader() { if (window.mpesaWait) mpesaWait.hide(); }

// After the STK is sent: wait for the M-Pesa result over Pusher (or 2 minutes), then land on the
// result page. The landing page only reports; the server settles from the M-Pesa callback.
function waitForMpesa(data) {
    var redirectTimeout = setTimeout(function () {
        window.location.href = data["redirect_url"];
    }, 120000);
    var pusher = new Pusher(window.Laravel.pusher_key, { cluster: window.Laravel.pusher_cluster });
    var channel = pusher.subscribe("transaction." + data["transaction_id"]);
    channel.bind("MpesaTransactionDeclined", function () {
        clearTimeout(redirectTimeout);
        window.location.href = data["redirect_url"] + "&callback=true&stk_success=false";
    });
    channel.bind("MpesaTransactionProcessed", function () {
        clearTimeout(redirectTimeout);
        window.location.href = data["redirect_url"] + "&callback=true&stk_success=true";
    });
}

function sendPayment(url, formData, amount) {
    showMpesaPreloader(amount);
    fetch(url, { method: "POST", body: formData, headers: { "Accept": "application/json" } })
        .then(function (response) { return response.json(); })
        .then(function (data) {
            if (data["success"]) {
                waitForMpesa(data);
            } else {
                hideMpesaPreloader();
                toastr.error(data["error"] || (data["errors"] ? Object.values(data["errors"])[0][0] : "Payment failed."));
            }
        })
        .catch(function (error) {
            hideMpesaPreloader();
            toastr.error(error);
        });
}

function checkPayerFields() {
    if ($("#mpesa_number").val() == "") {
        toastr.error("Please enter M-PESA Number");
        return false;
    }
    if ($("#mpesa_account_id").length && !$("#mpesa_account_id").val()) {
        toastr.error("Please choose the account you're paying to");
        return false;
    }
    return true;
}

// ── One month (the link's own invoice) ───────────────────────────────────────
$("#instantPayBtn").on("click", function () {
    if (!checkPayerFields()) {
        $("#instantPayBtn").attr("type", "button");
        return;
    }
    var form = document.getElementById("instant-invoice-pay-form");
    sendPayment(form.action, new FormData(form));
});
