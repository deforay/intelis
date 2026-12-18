/**
 * csvSafeCell(value): a CSV field that a spreadsheet program shows as text,
 * never runs. The same rule as SpreadsheetUtility::csvValue() in PHP.
 *
 * Excel reads every CSV field as if typed, so text that starts with
 * = + - @, a tab or a carriage return would run as a formula. Such text gets a
 * leading apostrophe, which marks typed text as text. A plain number such as
 * -2, +1.5 or -3e4 stays as it is.
 *
 * csvSafeData(data): the same for a DataTables Buttons export, given as the
 * exportOptions customizeData option. It changes the header, body and footer
 * in place.
 *
 * csvLine(values): one CSV line for a download the page builds itself. Each
 * value goes through csvSafeCell(), is quoted, and has its quotes doubled.
 * null and undefined are written as empty fields, 0 and false as written.
 *
 * check-spreadsheet-cells refuses a csvHtml5 button without csvSafeData, and
 * a text/csv download built without csvLine().
 */
(function (window) {
    'use strict';

    var FORMULA_STARTS = ['=', '+', '-', '@', '\t', '\r'];
    var PLAIN_NUMBER = /^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/;

    function csvSafeCell(value) {
        if (typeof value !== 'string' || value === '') {
            return value;
        }
        if (FORMULA_STARTS.indexOf(value.charAt(0)) === -1 || PLAIN_NUMBER.test(value)) {
            return value;
        }
        return "'" + value;
    }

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

    function csvLine(values) {
        return values.map(function (value) {
            var text = value === null || value === undefined ? '' : String(value);
            return '"' + csvSafeCell(text).replace(/"/g, '""') + '"';
        }).join(',');
    }

    window.csvSafeCell = csvSafeCell;
    window.csvLine = csvLine;
    window.csvSafeData = csvSafeData;
})(window);
