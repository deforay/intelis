'use strict';

/**
 * What a print does to the "not yet printed" list (public/assets/js/main.js.php), run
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

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js.php'), 'utf8');
const start = page.indexOf('// Lists of results not yet printed');
const end = page.indexOf('// The readable message of a failed AJAX call');
assert.ok(start > 0 && end > start, 'the block is found');
const source = page.slice(start, end);

/** A list of ten results a page: 11 to 20 are on the page shown. */
function list() {
    const events = {};
    const tab = {};
    const document = {};
    const rows = new Set();
    for (let id = 11; id <= 20; id++) {
        rows.add(String(id));
    }
    const state = { rows, reloads: 0, printedReloads: 0, unticked: [], ticked: new Set() };
    const settings = { nTable: {}, _iDisplayStart: 10 };
    const boxes = (ids) => ({
        length: ids.length,
        filter: (by) => boxes(ids.filter((id) => (by === ':checked' ? state.ticked.has(id) : by.call({ value: id })))),
        trigger: () => state.unticked.push(...ids),
        closest: () => ({ remove: () => ids.forEach((id) => rows.delete(id)) }),
    });
    const onDocument = { on: (name, fn) => { events[name] = fn; return onDocument; } };
    const onTab = {
        off: (name) => { delete tab[name]; return onTab; },
        one: (name, fn) => { tab[name] = fn; return onTab; },
    };
    const $ = (target) => {
        if (target === document) {
            return onDocument;
        }
        return target === settings.nTable ? { find: () => boxes([...rows]) } : onTab;
    };
    const context = vm.createContext({ $, document });
    vm.runInContext(source, context);

    const unprinted = { fnSettings: () => settings, fnDraw: () => { state.reloads++; } };
    const printed = { fnDraw: () => { state.printedReloads++; } };
    return Object.assign(state, {
        settings,
        print: (...ids) => context.removePrintedRows(unprinted, printed, ids),
        fire: (name) => events[name]({}, settings),
        openPrintedTab: () => Object.values(tab).forEach((fn) => fn()),
        goTo(first) {
            settings._iDisplayStart = first;
            events['page.dt']({}, settings);
            return settings._iDisplayStart;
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

test('the next page starts at the first result not seen yet', () => {
    const results = list();
    results.print('12');
    results.print('13', '14');
    assert.equal(results.goTo(20), 17);
});

test('the page before stays where it was, and a reload starts the count again', () => {
    const results = list();
    results.print('12');
    assert.equal(results.goTo(0), 0);
    results.fire('draw.dt');
    assert.equal(results.goTo(20), 20);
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

    const loading = list();
    loading.fire('preXhr.dt');
    loading.print('12');
    assert.equal(loading.reloads, 1);
    loading.fire('draw.dt');
    loading.print('12');
    assert.equal(loading.reloads, 1);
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
});
