/**
 * Every CSV file a page makes in the browser holds formula-like text as text.
 * The same rule as SpreadsheetUtility::csvValue() in PHP.
 *
 * Excel reads every CSV field as if typed, so text that starts with
 * = + - @, a tab or a carriage return would run as a formula. Such text gets a
 * leading apostrophe, which marks typed text as text. A plain number such as
 * -2, +1.5 or -3e4 stays as it is.
 *
 * csvDownload(filename, rows) is the one way a page saves a CSV file it builds.
 * check-spreadsheet-cells refuses any other script that names text/csv.
 * A page loads this script with $pageLibraries = ['csv-download'].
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

    window.csvSafeCell = csvSafeCell;
    window.csvLine = csvLine;
    window.csvDownload = csvDownload;
})(window);
