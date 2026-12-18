/**
 * Every CSV file a page makes in the browser holds formula-like text as text.
 * The same rule as SpreadsheetUtility::csvValue() in PHP.
 *
 * Excel reads every CSV field as if typed, so text that starts with
 * = + - @, a tab or a carriage return would run as a formula. Such text gets a
 * leading apostrophe, which marks typed text as text. A plain number such as
 * -2, +1.5 or -3e4 stays as it is.
 *
 * SpreadsheetUtility::buttonsWithCsvGuard() prints this script inline on every
 * page (main.js.php), after the DataTables Buttons HTML5 script and a hold that
 * makes CSV buttons refuse to export. Running it does two things:
 *
 * - Every DataTables CSV button (csvHtml5, and 'csv', which resolves to it)
 *   exports again, its data run through csvSafeData() after any customizeData
 *   the page gives. A page needs no option for this. If this script does not
 *   run, the hold stays and CSV buttons refuse to export.
 * - csvDownload(filename, rows) is the one way a page saves a CSV file it
 *   builds itself.
 *
 * check-spreadsheet-cells refuses the Buttons HTML5 script loaded any other
 * way, and any other script that names text/csv.
 */
(function (window) {
    'use strict';

    var FORMULA_STARTS = ['=', '+', '-', '@', '\t', '\r'];
    var PLAIN_NUMBER = /^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/;

    /** One field: formula-like text gets a leading apostrophe. */
    function csvSafeCell(value) {
        if (typeof value !== 'string' || value === '') {
            return value;
        }
        if (FORMULA_STARTS.indexOf(value.charAt(0)) === -1 || PLAIN_NUMBER.test(value)) {
            return value;
        }
        return "'" + value;
    }

    /** A Buttons export's header, body and footer, changed in place. */
    function csvSafeData(data) {
        ['header', 'footer'].forEach(function (part) {
            if (Array.isArray(data[part])) {
                data[part] = data[part].map(csvSafeCell);
            }
        });
        if (Array.isArray(data.body)) {
            data.body = data.body.map(function (row) {
                return row.map(csvSafeCell);
            });
        }
    }

    /**
     * One CSV line: each value through csvSafeCell(), quoted, its quotes
     * doubled. null and undefined are written as empty fields, 0 and false
     * as written.
     */
    function csvLine(values) {
        return values.map(function (value) {
            var text = value === null || value === undefined ? '' : String(value);
            return '"' + csvSafeCell(text).replace(/"/g, '""') + '"';
        }).join(',');
    }

    /** Saves rows, each a list of values, as a CSV file named filename. */
    function csvDownload(filename, rows) {
        var text = rows.map(csvLine).join('\n');
        var blob = new window.Blob([text], { type: 'text/csv;charset=utf-8;' });
        var url = window.URL.createObjectURL(blob);
        var link = window.document.createElement('a');
        link.setAttribute('href', url);
        link.setAttribute('download', filename);
        window.document.body.appendChild(link);
        link.click();
        window.document.body.removeChild(link);
        // Freed a moment later: some browsers drop a download whose URL is freed at once.
        window.setTimeout(function () {
            window.URL.revokeObjectURL(url);
        }, 1000);
    }

    /**
     * Puts csvSafeData() after the customizeData of every CSV button. Loading
     * the script twice wraps the button twice, which changes nothing: a value
     * that starts with an apostrophe is left as it is.
     */
    function guardCsvButtons($) {
        var buttons = $ && $.fn && $.fn.dataTable && $.fn.dataTable.ext && $.fn.dataTable.ext.buttons;
        var csv = buttons && buttons.csvHtml5;
        if (!csv) {
            return;
        }
        // The hold printed before this script keeps the real action aside.
        var action = typeof csv.unguardedAction === 'function' ? csv.unguardedAction : csv.action;
        delete csv.unguardedAction;
        csv.action = function (e, dt, button, config) {
            var options = $.extend({}, config.exportOptions);
            var own = options.customizeData;
            options.customizeData = function (data) {
                if (typeof own === 'function') {
                    own(data);
                }
                csvSafeData(data);
            };
            return action.call(this, e, dt, button, $.extend({}, config, { exportOptions: options }));
        };
    }

    window.csvSafeCell = csvSafeCell;
    window.csvSafeData = csvSafeData;
    window.csvLine = csvLine;
    window.csvDownload = csvDownload;
    guardCsvButtons(window.jQuery);
})(window);
