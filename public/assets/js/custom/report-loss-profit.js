$(document).on("change", "#property_id", function () {
    dt.ajax.url($("#lossProfitReportRoute").val() + "?property_id=" + $(this).val()).load();
});

var dt = $("#lossProfitDataTable").DataTable({
    processing: true,
    serverSide: true,
    responsive: true,
    ajax: $("#lossProfitReportRoute").val(),
    order: [1, "desc"],
    ordering: false,
    autoWidth: false,
    lengthMenu: [
        [10, 25, 50, 100, -1],
        [10, 25, 50, 100, "All"],
    ],
    drawCallback: function () {
        $(".dataTables_length select").addClass("form-select form-select-sm");
    },
    language: {
        paginate: {
            previous:
                '<span class="iconify" data-icon="icons8:angle-left"></span>',
            next: '<span class="iconify" data-icon="icons8:angle-right"></span>',
        },
    },
    dom: '<"row"<"col-sm-4"l><"col-sm-4"B><"col-sm-4"f>>tr<"bottom"<"row"<"col-sm-6"i><"col-sm-6"p>>><"clear">',
    buttons: [
        {
            extend: "excelHtml5",
            action: function (e, dt, node, config) {
                var base = $("#reportExportRoute").val();
                if (!base) { return; }
                var params = $.param({ format: "csv", property_id: $("#property_id").val() || "" });
                window.open(base + (base.indexOf("?") > -1 ? "&" : "?") + params, "_blank");
            },
            className: "theme-btn theme-button1 default-hover-btn",
            title: "",
        },
        {
            extend: "pdf",
            action: function (e, dt, node, config) {
                var base = $("#reportExportRoute").val();
                if (!base) { return; }
                var params = $.param({ property_id: $("#property_id").val() || "" });
                window.open(base + (base.indexOf("?") > -1 ? "&" : "?") + params, "_blank");
            },
            className: "theme-btn theme-button1 default-hover-btn",
            title: "",
        },
        {
            extend: "copy",
            className: "theme-btn theme-button1 default-hover-btn",
        },
    ],
    columnDefs: [{ className: "text-end", targets: [2, 3, 4] }, { className: "text-center", targets: [1] }],
    footerCallback: function (row, data, start, end, display) {
        var api = this.api();
        $(api.column(2).footer()).html(currencyPrice(api.ajax.json().total_income));
        $(api.column(3).footer()).html(currencyPrice(api.ajax.json().total_expense));
        $(api.column(4).footer()).html(
            currencyPrice(api.ajax.json().total_income - api.ajax.json().total_expense)
        );
    },
    columns: [
        { data: "DT_RowIndex", name: "DT_RowIndex", orderable: false, searchable: false },
        { data: "month", name: "month" },
        { data: "income", name: "income" },
        { data: "expense", name: "expense" },
        { data: "profit_loss", name: "profit_loss" },
    ],
});
