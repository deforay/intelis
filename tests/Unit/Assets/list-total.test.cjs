'use strict';

/**
 * A list that shows its rows first and its total later (public/assets/js/main.js.php),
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

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js.php'), 'utf8');
const start = page.indexOf('// The total comes later: a table');
const end = page.indexOf('// Until the first page loads again');
assert.ok(start > 0 && end > start, 'the block is found');
const source = page.slice(start, end).replace('<?= _jsTranslate("Counting"); ?>', 'Counting');

function list({ later = true } = {}) {
    const events = {};
    const document = {};
    const state = {};
    const counts = [];
    const told = [];
    const info = {};
    const settings = {
        nTable: {},
        oLanguage: { sInfo: '_START_ to _END_ of _TOTAL_' },
        aanFeatures: { i: [info] },
        oInstance: { fnPageChange: (to) => { info.went = to; } },
        iDraw: 0,
        fnDisplayEnd: () => settings._iDisplayStart + settings.rows,
    };
    const footer = () => {
        info.text = `${settings._iDisplayStart + 1} to ${settings.fnDisplayEnd()} of ${settings._iRecordsDisplay}`;
    };
    settings.aoDrawCallback = [
        { sName: 'information', fn: footer },
        { sName: 'user', fn: () => assert.fail('the total does not draw the page again') },
    ];
    const onDocument = { on: (name, fn) => { events[name] = fn; return onDocument; } };
    const $ = (target) => {
        if (target === document) {
            return onDocument;
        }
        return target === info
            ? { text: (text) => { info.text = text; } }
            : { hasClass: () => later, trigger: (name, [, total]) => told.push(total) };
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
    const context = vm.createContext({ $, document, dtState: () => state });
    vm.runInContext(source, context);

    return {
        counts,
        told,
        info,
        /** The answer to a page of ten rows, as the server sends it. */
        load(first, rows, { filter = '', header = 'later', total = 0, late = false } = {}) {
            settings.iDraw++;
            const request = { iDisplayStart: first, iDisplayLength: 10 };
            events['preXhr.dt']({}, settings, request);
            state.xhr = {
                dtRequest: { url: '/list', data: `sEcho=${first}&iDisplayStart=${first}&lab=3&sSearch=${filter}` },
                getResponseHeader: () => header,
            };
            const json = { sEcho: String(settings.iDraw - (late ? 1 : 0)), iTotalRecords: total, iTotalDisplayRecords: total, aaData: Array(rows).fill([]) };
            events['xhr.dt']({}, settings, json);
            if (late) {
                return null;
            }
            Object.assign(settings, { rows, _iDisplayStart: first, _iRecordsDisplay: json.iTotalDisplayRecords });
            footer();
            events['draw.dt']({}, settings);
            return { asked: request.countLater, again: request.countAgain, total: json.iTotalDisplayRecords, info: info.text };
        },
        print: (count) => context.dtCountAgain(settings, count),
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
    assert.deepEqual([asked, total, info], [1, 11, '1 to 10 of Counting...']);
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
    assert.equal(results.counted(0, 57), '1 to 10 of Counting...');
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
    assert.equal(results.counted(0, 57), '1 to 10 of Counting...', 'the count from before the print');
    assert.equal(results.counted(1, 55), '1 to 10 of 55');
    results.print(1);
    const next = results.load(10, 10);
    assert.deepEqual([next.again, next.total], [1, 54]);
    assert.equal(results.load(20, 10).again, undefined);
});

test('a page past the end goes to the last page once the total is known', () => {
    const results = list();
    results.load(0, 10);
    results.load(10, 0);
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

test('only a table that asks for it gets its total later', () => {
    const results = list({ later: false });
    assert.equal(results.load(0, 10, { total: 57 }).asked, undefined);
    assert.equal(results.counts.length, 0);
});
