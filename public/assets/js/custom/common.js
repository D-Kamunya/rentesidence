// Number boxes: scrolling over a focused number box must scroll the PAGE, never change the value.
// (2026-12-08: an owner typed 1 in an invoice amount, scrolled on to the next field and saved -1.)
// Releasing focus before the wheel's default action leaves the value as typed; arrow keys still work.
document.addEventListener('wheel', function (e) {
    var el = document.activeElement;
    if (el && el === e.target && el.tagName === 'INPUT' && el.type === 'number') {
        el.blur();
    }
}, { passive: true });

$(document).on("submit", "form.ajax", function (event) {
    event.preventDefault();
    var $form = $(this);
    var enctype = $form.prop("enctype");
    if (!enctype) {
        enctype = "application/x-www-form-urlencoded";
    }
    var handler = window[$form.data("handler")];
    commonAjax(
        $form.prop("method"),
        $form.prop("action"),
        function (response) {
            // Saved: its handler usually reloads or re-renders, so keep the button locked a moment
            // (no duplicate on a second tap). A refusal unlocks at once so the owner can fix and retry.
            if (response && response.status === true) $form.data("csBusyHold", true);
            if (typeof handler === "function") return handler.apply(this, arguments);
        },
        handler,
        new FormData($form[0])
    );
});

function commonAjax(type, url, successHandler, errorHandler, data) {
    var ajaxData = {
        type: type,
        url: url,
        dataType: "json",
        success: successHandler,
        error: errorHandler,
    };
    if (typeof data != "undefined") {
        ajaxData.data = data;
    }
    if (type == "POST" || type == "post") {
        ajaxData.encType = "enctype";
        ajaxData.contentType = false;
        ajaxData.processData = false;
    }
    $.ajax(ajaxData);
}

function getShowMessage(response) {
    var output = "";
    var type = "error";
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    if (response["status"] == true) {
        output = output + response["message"];
        type = "success";
        toastr.success(response.message);
        location.reload();
    } else {
        commonHandler(response);
    }
}

function commonHandler(data) {
    var output = "";
    var type = "error";
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    if (data["status"] == false) {
        output = output + data["message"];
    } else if (data["status"] === 422) {
        var errors = data["responseJSON"]["errors"];
        output = getValidationError(errors);
    } else if (typeof data["responseJSON"]["error"] !== "undefined") {
        output = data["responseJSON"]["error"];
    } else {
        output = data["responseJSON"]["message"];
    }
    alertAjaxMessage(type, output);
}

function alertAjaxMessage(type, message) {
    if (type === "success") {
        toastr.success(message);
    } else if (type === "error") {
        toastr.error(message);
    } else if (type === "warning") {
        toastr.error(message);
    } else {
        return false;
    }
}

function getValidationError(errors) {
    var output = "Validation Errors";
    $.each(errors, function (index, items) {
        if (index.indexOf(".") != -1) {
            var name = index.split(".");
            var getName = name.slice(0, -1).join("-");
            var i = name.slice(-1);
            var itemSelect = $(document).find("." + getName + ":eq(" + i + ")");
            itemSelect.addClass("is-invalid");
            itemSelect
                .closest("div")
                .append(
                    '<span class="text-danger p-2 error-message">' +
                        items[0] +
                        "</span>"
                );
        } else {
            var itemSelect = $("[name='" + index + "']");
            itemSelect.addClass("is-invalid");
            itemSelect
                .closest("div")
                .append(
                    '<span class="text-danger p-2 error-message">' +
                        items[0] +
                        "</span>"
                );
        }
    });
    return output;
}

// ── "This button is working" — ONE shared busy state for every submit (queue 2026-12-09 #7) ──────
// Used to be a silent 5 s disable with no visual change, so forms looked frozen. Now the clicked
// button shows a spinner (its own label kept, so nothing jumps) and every submit in the form locks:
//  - a normal POST form: busy until the next page loads (Back-button restore unlocks it);
//  - an AJAX form (form.ajax or any handler that fires a jQuery request): busy until the request
//    settles; a successful form.ajax save stays locked a moment longer, because its handler usually
//    reloads or re-renders, so a second tap can't create a duplicate;
//  - a submit some handler cancelled with nothing in flight (validation, a dialog): left alone;
//  - a page that already disabled its own button, GET/download forms and data-no-busy: left alone.
(function () {
    if (document.getElementById("cs-busy-style")) return;
    var css = document.createElement("style");
    css.id = "cs-busy-style";
    css.textContent =
        ".cs-busy{cursor:progress!important}" +
        // The clicked button stays at full strength ("working"), whatever a page's own :disabled fade.
        ".cs-busy-main,.cs-busy-main:disabled,.cs-busy-main[disabled]{opacity:1!important;filter:none!important}" +
        ".cs-busy .cs-spin{display:inline-block;width:14px;height:14px;margin-right:7px;vertical-align:-2px;" +
        "border-radius:50%;border:2px solid currentColor;border-right-color:transparent;opacity:.85;" +
        "animation:cs-spin .75s linear infinite;flex:none}" +
        "@keyframes cs-spin{to{transform:rotate(360deg)}}";
    document.head.appendChild(css);
})();

var CS_BUSY_SUBMITS = "button[type=submit], button:not([type]), input[type=submit]";

window.csBusy = function (form, on, submitter) {
    var $form = $(form);
    if (!$form.length) return;
    var $btns = $form.find(CS_BUSY_SUBMITS);
    if (on) {
        if ($form.data("csBusy")) return;
        $form.data("csBusy", true).attr("aria-busy", "true");
        var $main = submitter && $btns.is(submitter) ? $(submitter) : $btns.first();
        $btns.each(function () {
            var $b = $(this);
            $b.data("csBusyWas", $b.prop("disabled")).prop("disabled", true).addClass("cs-busy");
        });
        if ($main.length) {
            if ($main.is("input")) {
                $main.data("csBusyHtml", $main.val()).val($main.val() + "…");
            } else {
                $main.data("csBusyHtml", $main.html());
                var label = $main.attr("data-busy-label");
                $main.html('<span class="cs-spin" aria-hidden="true"></span>' + (label ? $("<span>").text(label).html() : $main.html()));
            }
            $main.attr("aria-busy", "true").addClass("cs-busy-main");
        }
    } else {
        if (!$form.data("csBusy")) return;
        $form.removeData("csBusy").removeAttr("aria-busy");
        clearTimeout($form.data("csBusyTimer"));
        $btns.each(function () {
            var $b = $(this);
            $b.prop("disabled", !!$b.data("csBusyWas")).removeClass("cs-busy");
            if ($b.hasClass("cs-busy-main")) {
                var was = $b.data("csBusyHtml");
                if ($b.is("input")) { $b.val(was); } else { $b.html(was); }
                $b.removeClass("cs-busy-main").removeAttr("aria-busy");
            }
        });
    }
};

function csBusyRelease(form, ms) {
    var $form = $(form);
    clearTimeout($form.data("csBusyTimer"));
    $form.data("csBusyTimer", setTimeout(function () { window.csBusy(form, false); }, ms));
}

document.addEventListener("submit", function (e) {
    if (e.target && e.target.tagName === "FORM") e.target.__csActiveBefore = $.active;
}, true);

$(document).on("submit", "form", function (e) {
    var form = this;
    var method = (form.getAttribute("method") || "get").toLowerCase();
    if (method === "get" || form.target === "_blank" || form.hasAttribute("data-no-busy")) return;
    var submitter = e.originalEvent && e.originalEvent.submitter;
    // Requests in flight BEFORE any handler ran (recorded in the capture phase below), so a handler
    // that fires its own request is noticed even if it ran before this one.
    var activeBefore = typeof form.__csActiveBefore === "number" ? form.__csActiveBefore : $.active;
    // Decide AFTER every other submit handler has run (they may cancel, or fire their own request).
    setTimeout(function () {
        var prevented = e.isDefaultPrevented() || (e.originalEvent && e.originalEvent.defaultPrevented);
        var $btns = $(form).find(CS_BUSY_SUBMITS);
        if (!$btns.length || $btns.filter(":disabled").length === $btns.length) return; // page handles its own
        if (!prevented) {
            window.csBusy(form, true, submitter);   // navigating: the next page replaces this one
            csBusyRelease(form, 20000);             // safety net if the browser never leaves
        } else if ($.active > activeBefore || $(form).hasClass("ajax")) {
            window.csBusy(form, true, submitter);   // AJAX in flight: released when it settles
            csBusyRelease(form, 30000);
            $(document).one("ajaxStop", function () {
                // A successful form.ajax save asked commonAjax to hold the lock briefly (see below).
                csBusyRelease(form, $(form).data("csBusyHold") ? 4000 : 0);
                $(form).removeData("csBusyHold");
            });
        }
    }, 0);
});

// Restored from the Back/Forward cache: nothing is in flight any more.
window.addEventListener("pageshow", function (ev) {
    if (ev.persisted) $("form").each(function () { window.csBusy(this, false); });
});

// Editing a form again after a stalled submit unlocks it (never mid-request).
$(document).on("keyup change paste", "input, select, textarea", function () {
    var form = $(this).closest("form");
    if (form.data("csBusy")) return;
    form.find("button[type=submit]").attr("disabled", false);
});

function currencyPrice($price) {
    if (currencyPlacement == "after")
        return (
            $price.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",") +
            " " +
            currencySymbol
        );
    else {
        return (
            currencySymbol +
            $price.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",")
        );
    }
}

function gatewayCurrencyPrice($price, $currency = "USD") {
    if (currencyPlacement == "after") return $price + " " + $currency;
    else {
        return $currency + " " + $price;
    }
}

function dateFormat(date, format = "MM-DD-YYYY") {
    return moment(date).format(format);
}

function deleteItem(url, id, message) {
    csConfirm({
        title: "Delete this item?",
        message: message || "This can't be undone.",
        tone: "danger",
        confirmText: "Delete",
    }).then(function (ok) {
        if (!ok) return;
        $.ajax({
            type: "GET",
            url: url,
            success: function (data) {
                toastr.success(data.message);
                location.reload();
            },
            error: function (error) {
                toastr.error(error.responseJSON.message);
            },
        });
    });
}

$(document).on("click", ".deleteItem", function () {
    let form_id = this.dataset.formid;
    csConfirm({
        title: "Delete this item?",
        message: "This can't be undone.",
        tone: "danger",
        confirmText: "Delete",
    }).then(function (ok) {
        if (ok) $("#" + form_id).submit();
    });
});

$(document).on("click", ".subscriptionCancel", function () {
    let stateSelect = $(this);
    csConfirm({
        title: "Cancel this subscription?",
        message: "The plan ends today and isn't restored — to get it back you choose a plan again. Your data stays.",
        tone: "danger",
        confirmText: "Yes, cancel",
    }).then(function (ok) {
        if (ok) stateSelect.closest("form").submit();
    });
});

$(document).on("click", "a.delete", function () {
    const selector = $(this);
    const isReload = $(this).data("reload");
    const url = $(this).data("url");
    csConfirm({
        title: "Delete this item?",
        message: "This can't be undone.",
        tone: "danger",
        confirmText: "Delete",
    }).then(function (ok) {
        if (!ok) return;
        $.ajax({
            type: "GET",
            url: url,
            success: function (data) {
                selector.closest(".removable-item").fadeOut("fast");
                toastr.success(data && data.message ? data.message : "Deleted successfully");
                if (typeof isReload != "undefined") location.reload();
            },
        });
    });
});

$(document).on("click", ".statusChange", function () {
    let url = this.dataset.url;
    let id = this.dataset.id;
    let status = this.dataset.status;
    csConfirm({
        title: "Change status?",
        message: "This will update the item's status.",
        tone: "warning",
        confirmText: "Change status",
    }).then(function (ok) {
        if (!ok) return;
        $.ajax({
            type: "GET",
            url: url,
            data: { id: id, status: status },
            success: function (data) {
                toastr.success(data.message);
                location.reload();
            },
            error: function (error) {
                toastr.error(error.responseJSON.message);
            },
        });
    });
});

$(document).on("input", "#topSearch", function (e) {
    commonAjax("GET", $("#topSearchRoute").val(), topSearchRes, topSearchRes, {
        keyword: $(this).val(),
    });
    function topSearchRes(response) {
        if (response.status == true) {
            $("#topSearchContent").html(response.data);
        } else {
            $("#topSearchContent").html("");
        }
    }
});

function visualNumberFormat(value) {
    try {
        if (
            value == null ||
            value == undefined ||
            isNaN(value) ||
            value == ""
        ) {
            return "0.00";
        }
        value = parseFloat(value);
        if (Number.isInteger(value)) {
            return value.toFixed(2);
        }
        const temp = value.toFixed(8);
        const number = temp.split(".");
        let floatValue = number[1];
        floatValue = floatValue.toString();
        const result = floatValue.replace(/[0]+$/, "");
        if (result.length < 2) {
            return value.toFixed(2);
        }

        return `${number[0]}.${result}`;
    } catch (e) {
        return "";
    }
}
window.visualNumberFormat = visualNumberFormat;
