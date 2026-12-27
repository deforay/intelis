'use strict';

/**
 * The search box of the server-side tables (public/assets/js/main.js), run with
 * Node's own test runner:
 *
 *   node --test tests/Unit/Assets/list-search.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The block runs as the page runs it, against a stand-in table and a clock the tests move.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js'), 'utf8');
const start = page.indexOf('var DT_SEARCH_DELAY');
const end = page.indexOf('// DataTables loading (styles in style.css)');
assert.ok(start > 0 && end > start, 'the search block is found');
const source = page.slice(start, end);

function table({ serverSide = true } = {}) {
    const searches = [];
    const handlers = {};
    const timers = new Map();
    let now = 0;
    let nextTimer = 1;
    let init;
    let shown = '';
    const input = { value: '' };
    const box = {
        off(name) { handlers[`off ${name}`] = true; return box; },
        on(name, fn) { handlers[name] = fn; return box; },
    };
    const $ = (target) => (target === document ? { on: (name, fn) => { init = fn; } } : box);
    const document = {};
    $.fn = {
        dataTable: {
            Api: function () {
                this.page = { info: () => ({ serverSide }) };
                this.table = () => ({ container: () => 'the wrapper' });
                this.search = (text) => {
                    if (text === undefined) {
                        return shown;
                    }
                    shown = text;
                    return { draw: () => searches.push(text) };
                };
            },
        },
    };
    vm.runInContext(source, vm.createContext({
        $,
        document,
        setTimeout: (fn, wait, ...args) => { timers.set(nextTimer, { at: now + wait, fn, args }); return nextTimer++; },
        clearTimeout: (id) => timers.delete(id),
    }));
    init({}, {});

    return {
        searches,
        handlers,
        type(text) {
            input.value = text;
            handlers['input.dtTyped'].call(input);
        },
        enter() {
            let kept = true;
            handlers['keydown.dtTyped'].call(input, { key: 'Enter', preventDefault: () => { kept = false; } });
            return kept;
        },
        wait(ms) {
            now += ms;
            for (const [id, timer] of [...timers]) {
                if (timer.at <= now) {
                    timers.delete(id);
                    timer.fn(...timer.args);
                }
            }
        },
    };
}

test('typing sends one search, once it stops', () => {
    const list = table();
    for (const text of ['V', 'VL', 'VL0', 'VL00']) {
        list.type(text);
        list.wait(400);
    }
    assert.deepEqual(list.searches, []);
    list.wait(400);
    assert.deepEqual(list.searches, ['VL00']);
});

test('Enter searches at once, and once', () => {
    const list = table();
    list.type('VL0001');
    assert.equal(list.enter(), false, 'Enter does not submit the page');
    list.wait(1000);
    assert.deepEqual(list.searches, ['VL0001']);
});

test('text put back as it was sends nothing, and clearing the box shows the list again', () => {
    const list = table();
    list.type('VL');
    list.wait(1000);
    list.type('VL0');
    list.type('VL');
    list.wait(1000);
    list.type('');
    list.wait(1000);
    assert.deepEqual(list.searches, ['VL', '']);
});

test("the table's own search handlers are replaced, only on tables that ask the server", () => {
    assert.ok(table().handlers['off .DT']);
    assert.deepEqual(table({ serverSide: false }).handlers, {});
});
