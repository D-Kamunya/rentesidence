// Global preloader cleanup
$(document).ajaxComplete(function() {
    setTimeout(function() {
        if (typeof $.LoadingOverlay !== 'undefined') {
            try { $.LoadingOverlay("hide"); } catch(e) {}
        }
        $('.preloader, .loader, .loading-overlay, #preloader, .spinner-overlay').hide();
        $('.pace, .pace-progress, .pace-inactive').hide();
        $('body').removeClass('loading');
    }, 50);
});

// Safety net: hide preloader every 2 seconds if still visible
setInterval(function() {
    var preloader = document.querySelector('.preloader, .loader, .loading-overlay, #preloader');
    if (preloader && preloader.style.display !== 'none') {
        preloader.style.display = 'none';
    }
}, 2000);

// State selector
var thisStateSelector;
var property_id = $("#property_id").val();
var propertyUnitIds = [];
getPropertyInformation(property_id);

// Response handler
function stepChange(response) {
    var output = "";
    var type = "error";
    $(".error-message").remove();
    $(".is-invalid").removeClass("is-invalid");
    
    hidePreloader();
    
    if (response["status"] == true) {
        output = output + response["message"];
        type = "success";
        toastr.success(response.data.message);
        $("#addHtmlForm").html(response.data.view);
        
        // Sync persistent property_id input
        property_id = $(".property_id").val() || property_id;
        if (property_id) {
            $("#property_id").val(property_id);
        }
        
        if (response.data.step == 3) {
            initUnitImagePreviewer();
        }
        stepActiveClass(response.data.step);
        if (response.data.step == 4) {
            propertyUnitIds = response.data.propertyUnitIds;
        }
        
        datePicker();
        if (response.data.step == 5) {
            setTimeout(function() {
                thumbmnilImage();
                dropzone();
            }, 300);
        }
        alertAjaxMessage(type, output);
    } else {
        commonHandler(response);
    }
    
    setTimeout(hidePreloader, 500);
}

// Helper function to hide preloader
function hidePreloader() {
    if (typeof $.LoadingOverlay !== 'undefined') {
        try { $.LoadingOverlay("hide"); } catch(e) {}
    }
    $('.preloader, .loader, .loading-overlay, #preloader, .spinner-overlay').hide();
    $('.pace, .pace-progress, .pace-inactive').hide();
    $('body').removeClass('loading');
}

// Go to Step
function stepActiveClass(step) {
    $("#accountInformationStep").toggleClass("active", step >= 1);
    $("#locationStep").toggleClass("active", step >= 2);
    $("#unitStep").toggleClass("active", step >= 3);
    $("#rentChargesStep").toggleClass("active", step >= 4);
    $("#imageStep").toggleClass("active", step >= 5);
}

function datePicker() {
    $(".datepicker").datepicker({
        dateFormat: "yy-mm-dd",
        duration: "fast",
    });
}

function thumbmnilImage() {
    var fileInput = document.querySelector("#app-logo-profile-img-file-input");
    var previewImg = document.querySelector(".app-logo-user-profile-image");
    
    if (!fileInput || !previewImg) return;
    
    var newInput = fileInput.cloneNode(true);
    fileInput.parentNode.replaceChild(newInput, fileInput);
    
    newInput.addEventListener("change", function () {
        var file = this.files[0];
        if (!file) return;
        
        var reader = new FileReader();
        reader.onload = function(e) {
            previewImg.src = e.target.result;
        };
        reader.readAsDataURL(file);
    });
}

// Client-side resize function for thumbnail
function resizeAndUpload(input, file) {
    var maxWidth = 800;
    var maxHeight = 600;
    
    var img = new Image();
    var reader = new FileReader();
    
    reader.onload = function(e) {
        img.src = e.target.result;
    };
    
    img.onload = function() {
        var canvas = document.createElement('canvas');
        var ctx = canvas.getContext('2d');
        
        var width = img.width;
        var height = img.height;
        
        if (width > maxWidth) {
            height *= maxWidth / width;
            width = maxWidth;
        }
        if (height > maxHeight) {
            width *= maxHeight / height;
            height = maxHeight;
        }
        
        canvas.width = width;
        canvas.height = height;
        ctx.drawImage(img, 0, 0, width, height);
        
        canvas.toBlob(function(blob) {
            var resizedFile = new File([blob], file.name, {
                type: 'image/jpeg',
                lastModified: Date.now()
            });
            
            var formData = new FormData();
            formData.append('file', resizedFile);
            formData.append('_token', $('meta[name="csrf-token"]').attr('content'));
            
            $.ajax({
                url: input.dataset.route,
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: function(response) {
                    toastr.success('Thumbnail updated');
                },
                error: function(error) {
                    toastr.error('Upload failed');
                }
            });
        }, 'image/jpeg', 0.85);
    };
    
    reader.readAsDataURL(file);
}

function dropzone() {
    var dropzoneEl = document.querySelector(".dropzone");
    if (!dropzoneEl || dropzoneEl.classList.contains('dz-clickable')) return;
    
    var route = $("#imageStoreRoute").val() + "/" + $(".property_id").val();
    
    var dropzone = new Dropzone(".dropzone", {
        method: "post",
        url: route,
        headers: {
            "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
        },
        resizeWidth: 1200,
        resizeHeight: 900,
        resizeQuality: 0.8,
        resizeMethod: 'contain',
        thumbnailWidth: 200,
        thumbnailHeight: 150,
        thumbnailMethod: 'crop',
        maxFilesize: 5,
        acceptedFiles: 'image/jpeg,image/png,image/jpg',
        previewTemplate: '<div class="dz-preview dz-file-preview"><div class="dz-image"><img data-dz-thumbnail /></div><div class="dz-remove" data-dz-remove>Remove</div></div>',
        previewsContainer: "#dropzone-preview",
        success: function(response) {
            toastr.success("Uploaded Successfully");
        },
        error: function(error) {
            if (error.status) {
                toastr.error(error.responseJSON.message);
            }
        },
    });
}

// ────────────────────────────────────────────────────────
// BACK BUTTON HANDLERS - Use persistent #property_id input
// ────────────────────────────────────────────────────────
$(document).on("click", ".locationBack", function () {
    var current_property_id = $("#property_id").val() || property_id;
    console.log('locationBack - property_id:', current_property_id);
    getPropertyInformation(current_property_id);
    stepActiveClass(1);
});

$(document).on("click", ".unitBack", function () {
    var current_property_id = $("#property_id").val() || property_id;
    console.log('unitBack - property_id:', current_property_id);
    getLocation(current_property_id);
    stepActiveClass(2);
});

$(document).on("click", ".rentChargeBack", function () {
    var current_property_id = $("#property_id").val() || property_id;
    console.log('rentChargeBack - property_id:', current_property_id);
    getUnitByPropertyId(current_property_id);
    stepActiveClass(3);
});

$(document).on("click", ".imageBack", function () {
    var current_property_id = $("#property_id").val() || property_id;
    console.log('imageBack - property_id:', current_property_id);
    getRentCharge(current_property_id);
    stepActiveClass(4);
});

// ────────────────────────────────────────────────────────
// GET PROPERTY INFORMATION (Step 1)
// ────────────────────────────────────────────────────────
function getPropertyInformation(property_id) {
    var getPropertyInformationRoute = $("#getPropertyInformationRoute").val();
    commonAjax(
        "GET",
        getPropertyInformationRoute,
        getPropertyInformationRes,
        getPropertyInformationRes,
        { property_id: property_id }
    );
}

function getPropertyInformationRes(response) {
    $("#addHtmlForm").html(response.data);
    datePicker();
}

// ────────────────────────────────────────────────────────
// GET LOCATION (Step 2)
// ────────────────────────────────────────────────────────
function getLocation(property_id) {
    console.log('getLocation called, property_id:', property_id);
    if (!property_id || property_id === 'null' || property_id === '') {
        property_id = $("#property_id").val();
        console.log('Fallback property_id from persistent input:', property_id);
    }
    if (!property_id) {
        console.error('PROPERTY ID IS MISSING!');
        return;
    }
    var getLocationRoute = $("#getLocationRoute").val();
    commonAjax("GET", getLocationRoute, getLocationRes, getLocationRes, {
        property_id: property_id,
    });
}

function getLocationRes(response) {
    $("#addHtmlForm").html(response.data.view);
    property_id = $("#property_id").val();
    datePicker();
}

// ────────────────────────────────────────────────────────
// GET UNITS (Step 3)
// ────────────────────────────────────────────────────────
function getUnitByPropertyId(property_id) {
    var getUnitRoute = $("#getUnitRoute").val();
    commonAjax("GET", getUnitRoute, getUnitRes, getUnitRes, {
        property_id: property_id,
    });
}

function getUnitRes(response) {
    $("#addHtmlForm").html(response.data.view);
    datePicker();
    initUnitImagePreviewer();
}

// ────────────────────────────────────────────────────────
// GET RENT CHARGES (Step 4)
// ────────────────────────────────────────────────────────
function getRentCharge(property_id) {
    var getRentChargeRoute = $("#getRentChargeRoute").val();
    commonAjax("GET", getRentChargeRoute, getRentChargeRes, getRentChargeRes, {
        property_id: property_id,
    });
}

function getRentChargeRes(response) {
    $("#addHtmlForm").html(response.data.view);
    datePicker();
}

// ────────────────────────────────────────────────────────
// UNIT EDIT & ADD
// ────────────────────────────────────────────────────────
$(document).on("click", ".unit-edit", function () {
    let detailsUrl = $(this).data("detailsurl");
    commonAjax("GET", detailsUrl, getDataEditRes, getDataEditRes);
});

// Add-unit: show "Used as" only when the chosen property is used for BOTH.
$(document).on("change", "#addUnitModal select[name=property_id]", function () {
    var mixed = $(this).find("option:selected").data("usage") === "mixed";
    $("#addUnitModal .js-unit-usage").prop("hidden", !mixed);
});

$(document).on("click", ".add-unit", function () {
    var selector = $("#addUnitModal");
    selector.find(".is-invalid").removeClass("is-invalid");
    selector.find(".error-message").remove();
    selector.find(".select_rent_type").removeClass("active");
    selector.find(".add-tab-pane").removeClass("active");
    selector.find("form").trigger("reset");
    selector.modal("show");
});

// Condition / parking pickers: select the unit's value; an old free-text value that isn't one of the
// choices is added as its own option, so saving never wipes it. "N/A"-style values mean nothing.
function csSetUnitChoice($select, value) {
    $select.find("option[data-legacy]").remove();
    var v = $.trim(value || "");
    if (["", "n/a", "na", "none", "nil", "-", "--", "no"].indexOf(v.toLowerCase()) !== -1) { $select.val(""); return; }
    var match = $select.find("option").filter(function () { return this.value.toLowerCase() === v.toLowerCase(); }).first();
    if (!match.length) { match = $("<option data-legacy>").val(v).text(v).appendTo($select); }
    $select.val(match.val());
}

// Property wizard, unit step: copy unit 1's rooms, size, condition, parking and amenities to every
// other unit (names, descriptions and photos stay per unit).
$(document).on("click", ".js-unit-copy-first", function () {
    var cards = $(this).closest("form").find(".unt-card");
    if (cards.length < 2) return;
    var first = cards.first();
    cards.slice(1).each(function () {
        var card = $(this);
        first.find("[data-uf-copy]").each(function () {
            card.find('[data-uf-copy="' + $(this).data("uf-copy") + '"]').val($(this).val());
        });
        first.find("input[data-uf-key]").each(function () {
            card.find('input[data-uf-key="' + $(this).data("uf-key") + '"]').prop("checked", this.checked);
        });
        card.find("input.uf-other").val(first.find("input.uf-other").val());
    });
    var btn = $(this);
    var label = btn.data("label") || btn.html();
    btn.data("label", label).html("\u2713 " + (btn.data("done") || "Copied to all units"));
    setTimeout(function () { btn.html(label); }, 2200);
});

function getDataEditRes(response) {
    var selector = $(".edit_modal");
    selector.find(".is-invalid").removeClass("is-invalid");
    selector.find(".error-message").remove();
    selector.modal("show");

    var imageUrl = response.data.unit.folder_name + "/" + response.data.unit.file_name;
    var domain = window.location.origin;
    var unitImage = domain + "/storage/" + imageUrl;

    if (response.data.unit.file_name !== null && response.data.unit.file_name !== undefined) {
        document.getElementById("unit-image").setAttribute("src", unitImage);
    } else {
        document.getElementById("unit-image").setAttribute("src", domain + "/assets/images/no-image.jpg");
    }
    
    selector.find(".edit-unit-name").text(response.data.unit.unit_name || "Unit");
    selector.find("input[name=property_id]").val(response.data.property.id);
    selector.find("input[name=unit_id]").val(response.data.unit.id);
    selector.find("input[name=unit_name]").val(response.data.unit.unit_name);
    selector.find("input[name=bedroom]").val(response.data.unit.bedroom);
    selector.find("input[name=bath]").val(response.data.unit.bath);
    selector.find("input[name=kitchen]").val(response.data.unit.kitchen);
    selector.find("input[name=square_feet]").val(response.data.unit.square_feet);
    // Amenities checklist: the server splits the stored list into ticked keys + "Other" words.
    var amen = response.data.amenities || { keys: [], other: "" };
    selector.find("input[name='amenity_keys[]']").each(function () {
        this.checked = amen.keys.indexOf(this.value) !== -1;
    });
    selector.find("input[name=amenities_other]").val(amen.other || "");
    csSetUnitChoice(selector.find("select[name=condition]"), response.data.unit.condition);
    csSetUnitChoice(selector.find("select[name=parking]"), response.data.unit.parking);
    selector.find("input[name=general_rent]").val(response.data.unit.general_rent);
    // "Used as" only for a property used for BOTH; a unit there defaults to residential.
    var isMixed = (response.data.property && response.data.property.usage) === "mixed";
    selector.find(".js-unit-usage").prop("hidden", !isMixed);
    selector.find("select[name=usage]").val(response.data.unit.usage || "residential");
    
    if (response.data.unit.security_deposit_type === 0) {
        $('#security_deposit_type option[value="0"]').prop("selected", true);
    } else if (response.data.unit.security_deposit_type === 1) {
        $('#security_deposit_type option[value="1"]').prop("selected", true);
    }
    
    if (response.data.unit.late_fee_type === 0) {
        $('#late_fee_type option[value="0"]').prop("selected", true);
    } else if (response.data.unit.late_fee_type === 1) {
        $('#late_fee_type option[value="1"]').prop("selected", true);
    }

    if (response.data.unit.rent_type === 1) {
        $("#monthly-unit-block-tab").addClass("active");
        selector.find("input[name=monthly_due_day]").val(response.data.unit.monthly_due_day);
        selector.find("input[name=rent_type]").val(response.data.unit.rent_type);
        $("#monthly-unit-block-tab-pane").addClass("show active");
    } else if (response.data.unit.rent_type === 2) {
        $("#yearly-unit-block-tab").addClass("active");
        selector.find("input[name=yearly_due_day]").val(response.data.unit.yearly_due_day);
        selector.find("input[name=rent_type]").val(response.data.unit.rent_type);
        $("#yearly-unit-block-tab-pane").addClass("show active");
    } else if (response.data.unit.rent_type === 3) {
        $("#custom-unit-block-tab").addClass("active");
        selector.find("input[name=lease_start_date]").val(response.data.unit.lease_start_date);
        selector.find("input[name=lease_end_date]").val(response.data.unit.lease_end_date);
        selector.find("input[name=lease_payment_due_date]").val(response.data.unit.lease_payment_due_date);
        selector.find("input[name=rent_type]").val(response.data.unit.rent_type);
        $("#custom-unit-block-tab-pane").addClass("show active");
    }
    
    selector.find("input[name=security_deposit]").val(response.data.unit.security_deposit);
    selector.find("input[name=late_fee]").val(response.data.unit.late_fee);
    selector.find("input[name=incident_receipt]").val(response.data.unit.incident_receipt);
    selector.find("input[name=description]").val(response.data.unit.description);
}

// ────────────────────────────────────────────────────────
// OTHER EVENT HANDLERS
// ────────────────────────────────────────────────────────
$(document).on("change", "#sameUnitRent", function () {
    if ($(this).prop("checked")) {
        var select_unit_id = $("#select_unit_id").val();
        if (select_unit_id == "") {
            $(this).prop("checked", false);
            toastr.error("Select unit name");
        } else {
            var general_rent = $("#general_rent" + select_unit_id).val();
            var security_deposit = $("#security_deposit" + select_unit_id).val();
            var late_fee = $("#late_fee" + select_unit_id).val();
            var incident_receipt = $("#incident_receipt" + select_unit_id).val();
            if (general_rent != "") {
                for (let i = 0; i < propertyUnitIds.length; i++) {
                    $("#general_rent" + propertyUnitIds[i]).val(general_rent);
                    $("#security_deposit" + propertyUnitIds[i]).val(security_deposit);
                    $("#late_fee" + propertyUnitIds[i]).val(late_fee);
                    $("#incident_receipt" + propertyUnitIds[i]).val(incident_receipt);
                }
            } else {
                $(this).prop("checked", false);
                toastr.error("Provide general rent");
            }
        }
    } else {
        $(this).prop("checked", false);
    }
});

$(document).on("click", ".select_property_type", function () {
    var select_property_type = $(this).data("property_type");
    $("#property_type").val(select_property_type);
});

$(document).on("click", ".select_unit_type", function () {
    var select_unit_type = $(this).data("unit_type");
    $("#unit_type").val(select_unit_type);
});

$(document).on("click", ".select_rent_type", function () {
    var select_rent_type = $(this).data("rent_type");
    var id = $(this).data("id");
    $("#rent_type" + id).val(select_rent_type);
});

$(document).on("click", ".add-select_rent_type", function () {
    var select_rent_type = $(this).data("add-rent_type");
    $("#add_rent_type").val(select_rent_type);
});

$(document).on("change", ".thumbnailImage", function () {
    var thumbnailImageRoute = $(this).data("route");
    var fd = new FormData();
    var files = $(".thumbnailImage")[0].files;
    if (files.length > 0) {
        fd.append("file", files[0]);
        commonAjax("POST", thumbnailImageRoute, getThumbnailImageRes, getThumbnailImageRes, fd);
    } else {
        (window.toastr ? toastr.error("Please select a file.") : (window.csAlert && csAlert("Please select a file.")));
    }
});

function getThumbnailImageRes(response) {
    toastr.success(response.message);
}

$(document).on("keyup", ".map_link", function () {
    $("#map_link_iframe").attr("src", $(".map_link").val());
});

$(document).on("click", ".remove-field", function () {
    $(this).parent(".multi-field").remove();
});

$(document).on("click", ".removeImage", function () {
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
    $(thisStateSelector)
        .parent(".dropzone-remove-icon")
        .closest(".dropzone-img-wrap")
        .closest("#dropzone-preview-list")
        .remove();
    Swal.fire({
        title: "Deleted",
        html: ' <span style="color:red">Item has been deleted</span> ',
        timer: 6000,
        icon: "success",
    });
}

$(document).on("click", ".add-field", function () {
    $(".multi-fields").append(
        `<div class="multi-field border-bottom pb-25 mb-25">
            <input type="hidden" name="multiple[id][]" value="">
            <div class="row">
                <div class="col-md-6 col-lg-6 col-xl-3 mb-25">
                    <label class="label-text-title color-heading font-medium mb-2">Unit Name</label>
                    <input type="text" name="multiple[unit_name][]" class="form-control" placeholder="Enter your unit name">
                </div>
                <div class="col-md-6 col-lg-6 col-xl-3 mb-25">
                    <label class="label-text-title color-heading font-medium mb-2">Bedroom</label>
                    <input type="number" name="multiple[bedroom][]" class="form-control" placeholder="0">
                </div>
                <div class="col-md-6 col-lg-6 col-xl-3 mb-25">
                    <label class="label-text-title color-heading font-medium mb-2">Baths</label>
                    <input type="number" name="multiple[bath][]" class="form-control" placeholder="0">
                </div>
                <div class="col-md-6 col-lg-6 col-xl-3 mb-25">
                    <label class="label-text-title color-heading font-medium mb-2">Kitchen</label>
                    <input type="number" name="multiple[kitchen][]" class="form-control" placeholder="0">
                </div>
            </div>
            <button type="button" class="remove-field red-color">Remove</button>
        </div>`
    );
});

function initUnitImagePreviewer() {
    const inputs = document.querySelectorAll('.multiple-images');

    inputs.forEach((input) => {
        if (input.dataset.previewBound === "true") return;
        input.dataset.previewBound = "true";

        let previewContainer = input.closest('.row')?.nextElementSibling;
        if (!previewContainer || !previewContainer.classList.contains('image-preview-container')) {
            previewContainer = document.createElement('div');
            previewContainer.classList.add('image-preview-container', 'mt-2');
            input.closest('.row')?.after(previewContainer);
        }

        previewContainer.style.display = 'flex';
        previewContainer.style.flexWrap = 'nowrap';
        previewContainer.style.overflowX = 'auto';
        previewContainer.style.width = '100%';
        previewContainer.style.gap = '12px';
        previewContainer.style.padding = '10px 0';
        previewContainer.style.scrollbarWidth = 'thin';
        previewContainer.style.scrollbarColor = '#ccc transparent';
        previewContainer.style.borderTop = '1px solid #eee';

        input.addEventListener('change', function () {
            previewContainer.innerHTML = '';

            let filesArray = Array.from(this.files);

            filesArray.forEach((file, index) => {
                if (!file.type.startsWith('image/')) return;

                const reader = new FileReader();
                reader.onload = e => {
                    const wrapper = document.createElement('div');
                    wrapper.style.position = 'relative';
                    wrapper.style.display = 'inline-block';

                    const img = document.createElement('img');
                    img.src = e.target.result;
                    img.style.width = '150px';
                    img.style.height = '150px';
                    img.style.objectFit = 'cover';
                    img.style.borderRadius = '8px';
                    img.style.boxShadow = '0 2px 6px rgba(0,0,0,0.15)';
                    img.style.flexShrink = '0';

                    const removeBtn = document.createElement('button');
                    removeBtn.innerHTML = '<i class="ri-delete-bin-5-line"></i>';
                    removeBtn.style.fontSize = '18px';
                    removeBtn.type = 'button';
                    removeBtn.style.position = 'absolute';
                    removeBtn.style.top = '5px';
                    removeBtn.style.right = '5px';
                    removeBtn.style.background = 'rgba(0,0,0,0.6)';
                    removeBtn.style.color = '#fff';
                    removeBtn.style.border = 'none';
                    removeBtn.style.borderRadius = '50%';
                    removeBtn.style.width = '24px';
                    removeBtn.style.height = '24px';
                    removeBtn.style.cursor = 'pointer';
                    removeBtn.style.fontSize = '16px';
                    removeBtn.style.lineHeight = '22px';
                    removeBtn.style.textAlign = 'center';

                    removeBtn.addEventListener('click', () => {
                        wrapper.remove();
                        filesArray.splice(index, 1);
                        const dataTransfer = new DataTransfer();
                        filesArray.forEach(f => dataTransfer.items.add(f));
                        input.files = dataTransfer.files;
                    });

                    wrapper.appendChild(img);
                    wrapper.appendChild(removeBtn);
                    previewContainer.appendChild(wrapper);
                };
                reader.readAsDataURL(file);
            });
        });
    });
}

// delete unit image
document.addEventListener('click', function (e) {
    if (e.target.closest('.remove-existing-image')) {
        let button = e.target.closest('.remove-existing-image');
        let imageId = button.dataset.imageId;
        let csrf = document.querySelector('meta[name="csrf-token"]').getAttribute("content");

        fetch(`/owner/unit-image/${imageId}`, {
            method: "DELETE",
            headers: {
                "X-CSRF-TOKEN": csrf,
                "Accept": "application/json",
            }
        })
        .then(response => response.json())
        .then(data => {
            if (data.success || data.status === 'success') {
                button.closest('.existing-unit-image-box').remove();
            } else {
                console.error("Error:", data);
                (window.toastr ? toastr.error("Server error!") : (window.csAlert && csAlert("Server error!")));
            }
        })
        .catch(err => console.error("Fetch error:", err));
    }
});

// Kill any AJAX request that takes more than 30 seconds
$(document).ajaxSend(function(event, xhr, settings) {
    var timeout = 30000;
    var timer = setTimeout(function() {
        xhr.abort();
        console.error('AJAX request timed out:', settings.url);
        if (typeof $.LoadingOverlay !== 'undefined') {
            try { $.LoadingOverlay("hide"); } catch(e) {}
        }
    }, timeout);
    
    xhr.always(function() {
        clearTimeout(timer);
    });
});