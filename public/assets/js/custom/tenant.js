// Response handler
function closeStatusChange(data) {
    var output = "";
    var type = "error";
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    if (data["status"] == true) {
        output = output + data["message"];
        type = "success";
        $("#tenantCloseModal").modal("hide");
        $(".remove-tenants-item").addClass("d-none");
        alertAjaxMessage(type, output);
    } else {
        commonHandler(data);
    }
}

function deleteShowResponse(data) {
    var output = "";
    var type = "error";
    if (data["status"] == true) {
        output = output + data["message"];
        type = "success";
        window.location.href = $("#tenantListRoute").val();
        alertAjaxMessage(type, output);
    } else {
        commonHandler(data);
    }
}

function stepChange(data) {
    var output = "";
    var type = "error";
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    if (data["status"] == true) {
        output = output + data["message"];
        type = "success";
        $("input[name='id']").val(data.data.id);
        // Reconnected their own past tenant: the account keeps its own name, email and phone (the account is
        // the person's, the tenancy comes and goes), so the form shows those and locks them.
        if (data.data.account) {
            var $f1 = $("input[name='step'][value='1']").closest("form");
            $.each(data.data.account, function (k, v) {
                $f1.find("[name='" + k + "']").val(v || "").prop("readonly", true).css({ background: "#F3F4F6", cursor: "not-allowed" });
            });
        }
        // Someone who already has their own account (claim with consent): the owner finishes the whole
        // setup, held on the request; Save sends it, and their yes makes the tenancy active.
        if (data.data.claim_id) {
            $("input[name='claim_id']").val(data.data.claim_id);
            if (data.data.claim_name) {
                $("[data-claim-hold-name]").text(data.data.claim_name);
            }
            $("[data-claim-hold-note]").removeClass("d-none");
            $("[data-claim-finish]").val($("[data-claim-finish]").data("send-label"));
        }
        nextStep(data.data.step);
        alertAjaxMessage(type, output);
    } else {
        // Soft hold: the unit is waiting for someone else to confirm. Ask; going ahead withdraws that request.
        var body = data && data.responseJSON ? data.responseJSON : null;
        if (body && body.data && body.data.hold_warning && typeof csConfirm === "function") {
            var $form = $("input[name='step'][value='2']").closest("form");
            csConfirm({
                title: $("#claimHoldTitle").val() || "Unit on hold",
                message: body.data.hold_warning,
                confirmText: $("#claimHoldConfirm").val() || "Go ahead",
            }).then(function (ok) {
                if (!ok) return;
                $form.find("input[name='release_hold']").val("1");
                $form.trigger("submit");
                $form.find("input[name='release_hold']").val("");
            });
            return;
        }
        commonHandler(data);
    }
}

// State selector
var thisStateSelector;
// Get unit
$(document).on("change", ".property_id", function () {
    var selectedPropertyId = $(this).val();
    var route = $("#getPropertyWithUnitsByIdRoute").val();

    if (!selectedPropertyId) {
        // If empty, hide property info and clear unit options
        $("#lease_start_date").val('');
        $("#lease_end_date").val('');
        $("#propertyInformation").addClass("d-none");
        $(".unit_id").html('<option value="">--Select Unit--</option>');
        $(".property-item-title").find("a").html('');
        $(".property-item-title").find("a").attr("href", "#");
        $(".property-item-address").find("p").html('');
        $(".propertyImg").attr("src", '');
        return;
    }
    commonAjax("GET", route, getPropertyWithUnitsRes, getPropertyWithUnitsRes, {
        property_id: selectedPropertyId,
    });
});

function getPropertyWithUnitsRes(response) {
    if (response.data.units) {
        $("#propertyInformation").removeClass("d-none");
        unitsCollection = response.data.units;
        var unitOptionsHtml = response.data.units
            .map(function (opt) {
                // A unit held for someone who still has to confirm is still choosable (soft hold), but says so.
                var label = opt.name + (opt.held_for ? " — " + opt.held_for : "");
                return (
                    '<option value="' + opt.id + '">' + $("<div>").text(label).html() + "</option>"
                );
            })
            .join("");
        var unitsHtml =
            '<option value="">--Select Unit--</option>' + unitOptionsHtml;
        $(".unit_id").html(unitsHtml);
        $(".propertyImg").attr("src", response.data.image);
        $(".property-item-title").find("a").html(response.data.name);
        var propertyShowRoute = $("#propertyShowRoute").val();
        $(".property-item-title")
            .find("a")
            .attr("href", propertyShowRoute.replace("0", response.data.id));
        $(".property-item-address").find("p").html(response.data.address);

        $("#general_rent").val(0);
        $("#incident_receipt").val(0);
        $("#late_fee").val(0);
        $("#security_deposit").val(0);
    } else {
        unitsCollection = [];
        $("#propertyInformation").addClass("d-none");
        $(".unit_id").html('<option value="">--Select Unit--</option>');
    }
}

// Show data by unit
$(document).on("change", "#unitId", function () {
    var id = $(this).val();

    if (!id) {
        // Clear all the dependent fields since no unit is selected
        $("#unit_name").html('');
        $("#lease_start_date").val('');
        $("#lease_end_date").val('');
        $("#general_rent").val('');
        $("#incident_receipt").val('');
        $("#payment_due_on_date").val('');
        $("#late_fee_type").val('');
        $("#late_fee").val('');
        $("#security_deposit_type").val('');
        $("#security_deposit").val('');
        return;
    }

    // Find the selected unit in the collection
    var unit = unitsCollection.find((x) => x.id == id);
    
    if (!unit) {
        console.warn("Unit not found in collection.");
        return;
    }

    // Populate fields
    $("#unit_name").html(unit.name);
    $("#general_rent").val(unit.general_rent);
    $("#incident_receipt").val(unit.incident_receipt);
    $("#payment_due_on_date").val(unit.rent_type == 1 ? unit.monthly_due_day : unit.yearly_due_day);
    $("#late_fee_type").val(unit.late_fee_type);
    $("#late_fee").val(unit.late_fee);
    $("#security_deposit_type").val(unit.security_deposit_type);
    $("#security_deposit").val(unit.security_deposit);
});


// Document remove
$(document).on("click", ".removeDocument", function () {
    thisStateSelector = $(this);
    var route = $(thisStateSelector).data("route");
    Swal.fire({
        title: "Sure! You want to delete?",
        text: "You won't be able to revert this!",
        icon: "warning",
        showCancelButton: true,
        confirmButtonColor: "#3085d6",
        cancelButtonColor: "#d33",
        confirmButtonText: "Yes, Delete It!",
    }).then((result) => {
        if (result.value) {
            commonAjax("GET", route, documentRemovedRes, documentRemovedRes);
        }
    });
});

function documentRemovedRes(response) {
    toastr.success(response.message);
    $(thisStateSelector).parent().parent().parent().remove();
    Swal.fire({
        title: "Deleted",
        html: ' <span style="color:red">Item has been deleted</span> ',
        timer: 6000,
        icon: "success",
    });
}

// Get state
$(document).on("change", ".country_id", function () {
    thisStateSelector = $(this);
    getStateByCountryId($(thisStateSelector).val());
});

function getStateByCountryId(country_id) {
    var getStateListRoute = $("#getStateListRoute").val();
    commonAjax(
        "GET",
        getStateListRoute,
        getStateByCountryRes,
        getStateByCountryRes,
        { country_id: country_id }
    );
}

function getStateByCountryRes(response) {
    var states = response.data.states;
    var optionsHtml = states
        .map(function (opt) {
            return '<option value="' + opt.id + '">' + opt.name + "</option>";
        })
        .join("");
    var html = '<option value="">--Select State--</option>' + optionsHtml;
    var stateId = $(thisStateSelector).closest(".location").find(".state_id");
    var cityId = $(thisStateSelector).closest(".location").find(".city_id");
    $(stateId).html(html);
    $(cityId).html('<option value="">--Select City--</option>');
}

// Get city
$(document).on("change", ".state_id", function () {
    thisStateSelector = $(this);
    getCitiesByState($(thisStateSelector).val());
});

function getCitiesByState(state_id) {
    var getCityListRoute = $("#getCityListRoute").val();
    commonAjax(
        "GET",
        getCityListRoute,
        getCitiesByStateRes,
        getCitiesByStateRes,
        { state_id: state_id }
    );
}

function getCitiesByStateRes(response) {
    var cities = response.data.cities;
    var optionsHtml = cities
        .map(function (opt) {
            return '<option value="' + opt.id + '">' + opt.name + "</option>";
        })
        .join("");
    var html = '<option value="">--Select City--</option>' + optionsHtml;
    var cityId = $(thisStateSelector).closest(".location").find(".city_id");
    $(cityId).html(html);
}

/*---------------------------------
Add Property Stepper Form JS Start
-----------------------------------*/
var current_fs, next_fs, previous_fs;
var opacity;
var current = 1;
var steps = $("fieldset").length;

setProgressBar(current);
function nextStep(stepClassName) {
    current_fs = $("." + stepClassName)
        .parent()
        .parent();
    next_fs = $("." + stepClassName)
        .parent()
        .parent()
        .next();
    //Add Class Active
    $("#progressbar li").eq($("fieldset").index(next_fs)).addClass("active");
    //show the next fieldset
    next_fs.show();
    //hide the current fieldset with style
    current_fs.animate(
        { opacity: 0 },
        {
            step: function (now) {
                // for making fielset appear animation
                opacity = 1 - now;

                current_fs.css({
                    display: "none",
                    position: "relative",
                });
                next_fs.css({ opacity: opacity });
            },
            duration: 500,
        }
    );
    setProgressBar(++current);
    goToList(stepClassName);
}

function goToList(stepClassName) {
    if (stepClassName === "lastStep") {
        var listUrl = $("#tenantListRoute").val();
        // Carry the just-created tenant id so the list auto-opens the move-in first-invoice modal.
        // ONLY for a brand-new tenancy — the edit form carries an `edit_form` hidden field, and an
        // existing tenant is usually already billed, so firing the move-in modal on edit just
        // surfaces a confusing "create first invoice" step that no-ops against the current period.
        var tenantId = $("input[name='id']").val();
        var isEdit = $("input[name='edit_form']").length > 0 && $("input[name='edit_form']").val();
        // A draft finished from the edit page is a NEW tenancy too: it gets the move-in invoice choice.
        var wasDraft = $("input[name='was_draft']").val() === "1";
        var claimId = $("input[name='claim_id']").val();
        if (claimId && !tenantId) {
            // Held for someone with their own account: choose the first invoice now; it is raised when they accept.
            listUrl += (listUrl.indexOf("?") === -1 ? "?" : "&") + "first_invoice_claim=" + claimId;
        } else if (tenantId && (!isEdit || wasDraft)) {
            listUrl += (listUrl.indexOf("?") === -1 ? "?" : "&") + "first_invoice=" + tenantId;
        }
        window.location.href = listUrl;
    }
}

$(".previousStep").on("click", function () {
    current_fs = $(this).parent().parent();
    previous_fs = $(this).parent().parent().prev();

    //Remove class active
    $("#progressbar li")
        .eq($("fieldset").index(current_fs))
        .removeClass("active");
    //show the previous fieldset
    previous_fs.show();
    //hide the current fieldset with style
    current_fs.animate(
        { opacity: 0 },
        {
            step: function (now) {
                // for making fielset appear animation
                opacity = 1 - now;

                current_fs.css({
                    display: "none",
                    position: "relative",
                });
                previous_fs.css({ opacity: opacity });
            },
            duration: 500,
        }
    );
    setProgressBar(--current);
});

function setProgressBar(curStep) {
    var percent = parseFloat(100 / steps) * curStep;
    percent = percent.toFixed();
    $(".progress-bar").css("width", percent + "%");
}

// dropify initial
$(".dropify").dropify({
    messages: {
        default: "Drag and drop a file here or click",
        replace: "Drag and drop or click to replace",
        remove: "Remove",
        error: "Oops, something wrong happened.",
    },
});
// dropzone initial
var dropzonePreviewNode = document.querySelector("#dropzone-preview-list2");
if (dropzonePreviewNode) {
    dropzonePreviewNode.id = "";
    var previewTemplate = dropzonePreviewNode.parentNode.innerHTML;
    dropzonePreviewNode.parentNode.removeChild(dropzonePreviewNode);
    var dropzone = new Dropzone(".dropzone", {
        url: $("#tenantStoreRoute").val(),
        method: "post",
        previewTemplate: previewTemplate,
        previewsContainer: "#dropzone-preview2",
    });
    var CSRF_TOKEN = document
        .querySelector('meta[name="csrf-token"]')
        .getAttribute("content");
    dropzone.on("sending", function (file, xhr, formData) {
        formData.append("_token", CSRF_TOKEN);
        formData.append("id", $("input[name='id']").val());
        formData.append("step", 3);
    });
    dropzone.on("complete", function (file) {
        toastr.success("File Uploaded Successfully");
    });
}
