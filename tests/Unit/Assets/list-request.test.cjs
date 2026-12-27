'use strict';

/**
 * What a list asks its page for (public/assets/js/main.js.php), run with Node's own
 * test runner:
 *
 *   node --test tests/Unit/Assets/list-request.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js.php'), 'utf8');
const start = page.indexOf('// What a list asks its page for');
const end = page.indexOf('// The total comes later: a table');
assert.ok(start > 0 && end > start, 'the block is found');

const sent = [];
const context = vm.createContext({
    $: {
        each: (all, fn) => Object.entries(all).forEach(([key, value]) => fn(key, value)),
        extend: Object.assign,
        ajax: (options) => sent.push(options),
    },
});
vm.runInContext(page.slice(start, end), context);

const column = (data, orderable, search = '') => ({
    data, name: '', searchable: true, orderable, search: { value: search, regex: false },
});
const request = {
    draw: 3,
    columns: [column(0, true), column(1, false, 'VL')],
    order: [{ column: 1, dir: 'desc' }, { column: 0, dir: 'asc' }],
    start: 20,
    length: 10,
    search: { value: 'reed', regex: false },
    countLater: 1,
};

test('a list asks with the names the pages read', () => {
    let answer = null;
    context.listRequest('get-samples.php', () => ({ lab: '7' }))(
        request, (json) => { answer = json; }
    );
    const { data, success, ...options } = sent.pop();
    assert.deepEqual(options, { dataType: 'json', type: 'POST', url: 'get-samples.php' });
    assert.deepEqual(Object.fromEntries(data.map(({ name, value }) => [name, value])), {
        countLater: 1, sEcho: 3, iColumns: 2, sColumns: ',', iDisplayStart: 20, iDisplayLength: 10,
        mDataProp_0: 0, sSearch_0: '', bRegex_0: false, bSearchable_0: true, bSortable_0: true,
        mDataProp_1: 1, sSearch_1: 'VL', bRegex_1: false, bSearchable_1: true, bSortable_1: false,
        sSearch: 'reed', bRegex: false,
        iSortCol_0: 1, sSortDir_0: 'desc', iSortCol_1: 0, sSortDir_1: 'asc', iSortingCols: 2,
        lab: '7',
    });
    success({ aaData: [] });
    assert.deepEqual(answer, { aaData: [] });
});

test('a list without filters, with more options for the request', () => {
    const complete = () => {};
    context.listRequest('get-samples.php', null, { complete })(request, () => {});
    assert.equal(sent.pop().complete, complete);
});

test('a list that loads all its rows at once asks for no page', () => {
    context.listRequest('get-samples.php')([], () => {});
    assert.equal(sent.pop().data.length, 0);
});
