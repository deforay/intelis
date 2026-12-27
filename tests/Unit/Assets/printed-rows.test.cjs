'use strict';

/**
 * What a print does to the "not yet printed" list (public/assets/js/main.js), run
 * with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/printed-rows.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js'), 'utf8');
const start = page.indexOf('// Until the first page loads again');
const end = page.indexOf('// The readable message of a failed AJAX call');
assert.ok(start > 0 && end > start, 'the block is found');
// dtApi() and the helpers that read the table through it
const helpers = page.slice(page.indexOf('// DataTables hands its settings'), page.indexOf("$(document).on('init.dt'"));
assert.match(helpers, /function dtFirstRow/);
const source = helpers + page.slice(start, end);

/** A list of ten results a page: 11 to 20 are on the page shown. */
function list() {
    const events = {};
    const tab = {};
    const document = {};
    const rows = new Set();
    for (let id = 11; id <= 20; id++) {
        rows.add(String(id));
    }
    const state = { rows, reloads: 0, printedReloads: 0, unticked: [], ticked: new Set(), warnings: [], opened: [] };
    const settings = {};
    const table = {};
    state.first = 10;
    const boxes = (ids) => ({
        length: ids.length,
        filter: (by) => boxes(ids.filter((id) => (by === ':checked' ? state.ticked.has(id) : by.call({ value: id })))),
        trigger: () => state.unticked.push(...ids),
        closest: () => ({ remove: () => ids.forEach((id) => rows.delete(id)) }),
    });
    const onDocument = { on: (name, fn) => { events[name] = fn; return onDocument; } };
    const onTable = {
        find: () => boxes([...rows]),
        off: () => onTable,
        on: (name, fn) => { events[name.replace('.everyTable', '')] = fn; return onTable; },
    };
    const onTab = {
        off: (name) => { delete tab[name]; return onTab; },
        one: (name, fn) => { tab[name] = fn; return onTab; },
    };
    const each = (object, fn) => Object.entries(object).forEach(([key, value]) => fn(key, value));
    const $ = (target) => {
        if (target === document) {
            return onDocument;
        }
        return target === table ? onTable : onTab;
    };
    $.each = each;
    const page = (to) => { assert.equal(to, 'first'); state.first = 0; };
    page.info = () => ({ start: state.first });
    $.fn = {
        dataTable: {
            Api: function () {
                this.page = page;
                this.table = () => ({ node: () => table });
            },
        },
    };
    const context = vm.createContext({
        $,
        window: { open: (url) => state.opened.push(url) },
        document,
        intelisSettings: {
            texts: { changedInPdf: 'Do not use their pages', pdfNotOpened: 'The PDF was not opened' },
        },
        dtCountAgain: (settings, count) => { state.recounted = count; },
        dtForgetTotal: (table) => { state[table === settings ? 'forgot' : 'printedForgot'] = true; },
    });
    vm.runInContext(source, context);
    events['preInit.dt']({}, settings);
    context.showChangedResults = (message, codes, advice, open) => state.warnings.push({ message, codes, open });

    const unprinted = { settings: () => [settings], draw: () => { state.reloads++; } };
    const printed = { settings: () => [{}], draw: () => { state.printedReloads++; } };
    return Object.assign(state, {
        settings,
        print: (...ids) => context.removePrintedRows(unprinted, printed, ids, ids),
        /** The server marked only some of the samples asked for. */
        printMarking: (ids, marked) => context.removePrintedRows(unprinted, printed, ids, marked),
        open: (answer) => context.openResultPdf(answer),
        fire: (name) => events[name]({}, settings),
        openPrintedTab: () => Object.values(tab).forEach((fn) => fn()),
        /** The first row asked of the server, and the total the pager then shows. */
        goTo(first, total) {
            state.first = first;
            const request = { start: first, length: 10 };
            events['preXhr.dt']({}, settings, request);
            const answer = { iTotalRecords: String(total), iTotalDisplayRecords: String(total) };
            events['xhr.dt']({}, settings, answer);
            // Two totals that differ make the table say "filtered from".
            assert.equal(answer.iTotalRecords, answer.iTotalDisplayRecords);
            events['draw.dt']({}, settings);
            state.asked = request.length;
            return [request.start, Number(answer.iTotalDisplayRecords)];
        },
    });
}

test('printed rows leave the page without a reload', () => {
    const results = list();
    results.print('12');
    results.print('13', '14');
    assert.equal(results.reloads, 0);
    assert.deepEqual([...results.rows], ['11', '15', '16', '17', '18', '19', '20']);
});

test('the next page starts at the first result not seen yet, and the last page stays in reach', () => {
    const results = list();
    results.print('12');
    results.print('13', '14');
    // 31 results, 3 of them printed: the third page still holds the last one.
    assert.deepEqual(results.goTo(20, 28), [17, 31]);
    assert.deepEqual(results.goTo(30, 28), [27, 31]);
});

test('a print makes the list count again', () => {
    const results = list();
    results.print('13', '14');
    assert.equal(results.recounted, 2);
});

test('no result is skipped on the way back, and the first page starts the count again', () => {
    const results = list();
    results.print('12');
    assert.deepEqual(results.goTo(10, 30), [10, 31]);
    assert.equal(results.asked, 9, 'the first row of the next page does not show twice');
    assert.deepEqual(results.goTo(0, 30), [0, 30]);
    assert.deepEqual(results.goTo(20, 30), [20, 30]);
});

test('a new page size after a print starts at the first page', () => {
    const results = list();
    results.fire('length.dt');
    assert.equal(results.first, 10);
    results.print('12');
    results.fire('length.dt');
    assert.equal(results.first, 0);
});

test('the list reloads when the page cannot tell what is left', () => {
    const otherPage = list();
    otherPage.print('12', '35');
    assert.equal(otherPage.reloads, 1);

    const wholeList = list();
    wholeList.print();
    assert.equal(wholeList.reloads, 1);

    const wholePage = list();
    wholePage.print(...wholePage.rows);
    assert.equal(wholePage.reloads, 1);
    assert.ok(wholePage.forgot, 'the total from before the print is not used');

    const loading = list();
    loading.settings.rowsLoading = true;
    loading.print('12');
    assert.equal(loading.reloads, 1);
    loading.fire('draw.dt');
    loading.print('12');
    assert.equal(loading.reloads, 1);
});

test('the list reloads when the server did not mark a sample as printed', () => {
    const results = list();
    results.printMarking(['12', '13'], ['12']);
    assert.equal(results.reloads, 1);
    assert.ok(results.forgot, 'the total from before the print is not used');
    assert.ok(results.rows.has('13'), 'the sample is not taken off the list');
});

test('a PDF with old results opens only from the pop-up that names them', () => {
    const results = list();
    results.open({ file: 'one', printed: ['12'], changed: [] });
    assert.deepEqual(results.opened, ['/download.php?f=one']);
    assert.deepEqual(results.warnings, []);

    results.open({ file: 'two', printed: ['12'], changed: ['VL001', 'VL007'] });
    assert.equal(results.opened.length, 1, 'not before the user has seen the warning');
    assert.match(results.warnings[0].message, /Do not use their pages/);
    assert.deepEqual(results.warnings[0].codes, ['VL001', 'VL007']);
    results.warnings[0].open();
    assert.equal(results.opened[1], '/download.php?f=two');

    results.open({ file: null, printed: [], changed: ['VL001'] });
    assert.match(results.warnings[1].message, /was not opened/);
    assert.equal(results.warnings[1].open, null);
});

test('a ticked row that is printed alone leaves the selection', () => {
    const results = list();
    results.ticked.add('12').add('15');
    results.print('12');
    assert.deepEqual(results.unticked, ['12']);
});

test('the printed list reloads once, when its tab opens', () => {
    const results = list();
    results.print('12');
    results.print('13');
    assert.equal(results.printedReloads, 0);
    results.openPrintedTab();
    assert.equal(results.printedReloads, 1);
    assert.ok(results.printedForgot, 'and counts again');
});
