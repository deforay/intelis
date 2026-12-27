'use strict';

/**
 * A list that shows its rows first and its total later (public/assets/js/main.js),
 * run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/list-total.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js'), 'utf8');
const start = page.indexOf('// The total comes later: a table');
const end = page.indexOf('// Until the first page loads again');
assert.ok(start > 0 && end > start, 'the block is found');
// dtApi() and the helpers that read the table through it
const helpers = page.slice(page.indexOf('// DataTables hands its settings'), page.indexOf("$(document).on('init.dt'"));
assert.match(helpers, /function dtFirstRow/);
const source = helpers + page.slice(start, end);

function list({ later = true } = {}) {
    const events = {};
    const document = {};
    const state = {};
    const counts = [];
    const told = [];
    const info = {};
    const settings = {};
    let draws = 0;
    const lastRow = () => settings.displayStart + settings.rows;
    const footer = () => {
        // Two totals that differ make the table say "filtered from".
        assert.equal(settings.recordsTotal, settings.recordsDisplay);
        info.text = `${settings.displayStart + 1} to ${lastRow()} of ${settings.recordsDisplay}`;
    };
    const drawCallback = () => assert.fail('the total does not draw the page again');
    settings.callbacks = { draw: [footer, () => { info.pages = settings.recordsDisplay; }, drawCallback] };
    const onDocument = { on: (name, fn) => { events[name] = fn; return onDocument; } };
    const $ = (target) => {
        if (target === document) {
            return onDocument;
        }
        if (target === '#total') {
            return { val: (total) => { info.field = total; if (total !== '') { told.push(total); } } };
        }
        if (target === '.dt-info') {
            return { each: (fn) => fn.call(info) };
        }
        return target === info
            ? {
                text: (text) => { info.text = text; },
                append: (html) => { info.html = html; info.text += ` |${html.replace(/<[^>]+>/g, '')}`; },
            }
            : { hasClass: () => later, data: () => 'total' };
    };
    // Going to a page only shows once the list draws, without a new start at page 1.
    const page = (to) => ({ draw: (reset) => { assert.equal(reset, false); info.went = to; } });
    page.info = () => ({
        start: settings.displayStart, end: lastRow(), recordsDisplay: settings.recordsDisplay,
    });
    $.fn = {
        dataTable: {
            Api: function () {
                this.page = page;
                this.init = () => ({ drawCallback });
                this.table = () => ({ node: () => 'the table', container: () => 'the wrapper' });
            },
        },
    };
    $.each = (all, fn) => Object.entries(all).forEach(([key, value]) => fn(key, value));
    $.ajax = (options) => {
        const request = { data: options.data, always: [] };
        const chain = {
            done: (fn) => { request.done = fn; return chain; },
            fail: (fn) => { request.fail = fn; return chain; },
            always: (fn) => { request.end = fn; return chain; },
        };
        counts.push(request);
        return chain;
    };
    const context = vm.createContext({
        $,
        document,
        dtState: () => state,
        htmlText: (text) => text,
        intelisSettings: {
            texts: { countingTotal: 'counting total...', table: { info: '_START_ to _END_ of _TOTAL_' } },
        },
    });
    vm.runInContext(source, context);

    return {
        counts,
        told,
        info,
        /** The answer to a page of ten rows, as the server sends it. */
        load(first, rows, { filter = '', header = 'later', total = 0, late = false } = {}) {
            draws++;
            const request = { draw: draws, start: first, length: 10 };
            events['preXhr.dt']({}, settings, request);
            state.xhr = {
                dtRequest: { url: '/list', data: `sEcho=${first}&iDisplayStart=${first}&lab=3&sSearch=${filter}` },
                getResponseHeader: () => header,
            };
            const json = { sEcho: String(draws - (late ? 1 : 0)), iTotalRecords: total, iTotalDisplayRecords: total, aaData: Array(rows).fill([]) };
            events['xhr.dt']({}, settings, json);
            if (late) {
                return null;
            }
            Object.assign(settings, { rows, displayStart: first, recordsTotal: json.iTotalRecords, recordsDisplay: json.iTotalDisplayRecords });
            footer();
            events['draw.dt']({}, settings);
            return { asked: request.countLater, again: request.countAgain, total: json.iTotalDisplayRecords, info: info.text };
        },
        reload: () => context.dtForgetTotal(settings),
        print(count) {
            const before = (settings.printedRows || {})[settings.displayStart] || 0;
            settings.printedRows = { [settings.displayStart]: before + count };
            context.dtCountAgain(settings, count);
        },
        counted(index, total) {
            counts[index].done({ iTotalDisplayRecords: total });
            counts[index].end();
            return info.text;
        },
        failed(index) {
            counts[index].fail();
            counts[index].end();
            return info.text;
        },
    };
}

test('a full page shows at once, with one more page to go to, and its total follows', () => {
    const results = list();
    const { asked, total, info } = results.load(0, 10);
    assert.deepEqual([asked, total, info], [1, 11, '1 to 10 | counting total...']);
    assert.equal(results.info.field, '', 'the print checks have no total yet');
    assert.match(results.info.html, /fa-spinner fa-spin/);
    assert.match(results.counts[0].data, /&lab=3&sSearch=&countOnly=1$/);
    assert.equal(results.counted(0, 57), '1 to 10 of 57');
    assert.deepEqual(results.told, [57]);
});

test('the next page of the same list waits for the same count', () => {
    const results = list();
    results.load(0, 10);
    results.load(10, 10);
    assert.equal(results.counts.length, 1);
    assert.equal(results.counted(0, 57), '11 to 20 of 57');
    assert.equal(results.load(20, 10).total, 57, 'the total known so far stays while it is counted again');
});

test('a page that is not full needs no count', () => {
    const results = list();
    assert.equal(results.load(20, 4).total, 24);
    assert.equal(results.load(0, 0).total, 0);
    assert.equal(results.counts.length, 0);
    assert.deepEqual(results.told, [24, 0]);
});

test('the total of an earlier search does not show under a newer one', () => {
    const results = list();
    results.load(0, 10);
    results.load(0, 10, { filter: 'VL01' });
    assert.equal(results.counts.length, 2);
    assert.equal(results.counted(0, 57), '1 to 10 | counting total...');
    assert.equal(results.counted(1, 12), '1 to 10 of 12');
});

test('a search with few results keeps its own total when an older count ends', () => {
    const results = list();
    results.load(0, 10);
    results.load(0, 3, { filter: 'VL01' });
    assert.equal(results.counted(0, 57), '1 to 3 of 3');
    assert.deepEqual(results.told, [3]);
});

test('a late answer to an earlier request changes nothing', () => {
    const results = list();
    results.load(0, 10);
    results.load(0, 3, { filter: 'VL01', late: true });
    assert.equal(results.counted(0, 57), '1 to 10 of 57');
});

test('a print during a count starts it again, and the first total after it is new', () => {
    const results = list();
    results.load(0, 10);
    results.print(2);
    assert.equal(results.counts.length, 2);
    assert.match(results.counts[1].data, /&countAgain=1&countOnly=1$/);
    assert.equal(results.counted(0, 57), '1 to 10 | counting total...', 'the count from before the print');
    assert.equal(results.counted(1, 55), '1 to 10 of 57', 'printed rows keep their place in the pages');
    assert.deepEqual(results.told, [55], 'the page itself gets the real total');
    results.print(1);
    const next = results.load(10, 10);
    assert.deepEqual([next.again, next.total], [1, 54]);
    assert.equal(results.load(20, 10).again, undefined);
});

test('a reload after a print counts again, also while a count is running', () => {
    const results = list();
    results.load(0, 10);
    results.reload();
    assert.equal(results.load(0, 10).again, 1);
    assert.equal(results.counts.length, 2);
    assert.equal(results.counted(0, 57), '1 to 10 | counting total...');
    assert.equal(results.counted(1, 47), '1 to 10 of 47');
});

test('a full last page offers one more until it is counted again', () => {
    const results = list();
    results.load(0, 10);
    results.counted(0, 10);
    assert.equal(results.load(0, 10).total, 11);
    assert.equal(results.failed(1), '1 to 10 of 10+');
});

test('the total also reaches the page buttons', () => {
    const results = list();
    results.load(0, 10);
    results.counted(0, 10);
    assert.equal(results.info.pages, 10, 'Next closes after a full last page');
});

test('an empty page shows that the total from before is wrong', () => {
    const results = list();
    results.load(0, 10);
    results.counted(0, 57);
    assert.equal(results.load(10, 0).total, 10);
    results.failed(1);
    assert.equal(results.info.went, 'previous');
});

test('an empty page goes back when the count fails', () => {
    const results = list();
    results.load(0, 10);
    results.load(10, 0);
    results.failed(0);
    assert.equal(results.info.went, 'previous');
});

test('a page past the end goes to the last page once the total is known', () => {
    const results = list();
    results.load(0, 10);
    assert.equal(results.load(10, 0).total, 10, 'Next is closed there, also when the count fails');
    results.counted(0, 10);
    assert.equal(results.info.went, 'last');
});

test('a total the server knows shows at once', () => {
    const results = list();
    assert.equal(results.load(0, 10, { header: null, total: 57 }).total, 57);
    assert.equal(results.counts.length, 0);
});

test('a count that fails leaves the rows and says there are more', () => {
    const results = list();
    results.load(0, 10);
    assert.equal(results.failed(0), '1 to 10 of 10+');
});

test('a count without a total is a count that fails', () => {
    for (const answer of [undefined, 'x']) {
        const results = list();
        results.load(0, 10);
        assert.equal(results.counted(0, answer), '1 to 10 of 10+');
    }
});

test('a page past the end goes to the last page also when the server knows the total', () => {
    const results = list();
    results.load(10, 0, { header: null, total: 10 });
    assert.equal(results.info.went, 'last');
});

test('only a table that asks for it gets its total later', () => {
    const results = list({ later: false });
    assert.equal(results.load(0, 10, { total: 57 }).asked, undefined);
    assert.equal(results.counts.length, 0);
});
