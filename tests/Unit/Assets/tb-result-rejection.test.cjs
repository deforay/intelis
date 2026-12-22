'use strict';

/**
 * changeReject() in app/tb/results/tb-update-result.php, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/tb-result-rejection.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../app/tb/results/tb-update-result.php'), 'utf8');
const changeReject = page.match(/ {4}function changeReject\(val\) \{[\s\S]*?\n {4}\}/)[0].replace(/<\?php[\s\S]*?\?>/g, '');

/** The result page with its final interpretation field, which starts required. */
function load() {
    const field = { disabled: false, required: true };
    const $ = (selector) => {
        const isField = selector.split(',').includes('.final-interpretation');
        const set = (change) => () => { if (isField) { change(); } return chain; };
        const chain = {
            show: () => chain, hide: () => chain, val: () => chain,
            prop: (name, value) => { if (isField) { field[name] = value; } return chain; },
            addClass: (name) => set(() => { if (name === 'isRequired') { field.required = true; } })(),
            removeClass: (name) => set(() => { if (name === 'isRequired') { field.required = false; } })(),
        };
        return chain;
    };
    const context = vm.createContext({ $, checkPostive: () => {} });
    vm.runInContext(changeReject, context);
    return { field, changeReject: context.changeReject };
}

test('a rejected sample needs no final interpretation', () => {
    const { field, changeReject: change } = load();
    change('yes');
    assert.deepEqual(field, { disabled: true, required: false });
});

test('undoing the rejection asks for it again', () => {
    const { field, changeReject: change } = load();
    change('yes');
    change('no');
    assert.deepEqual(field, { disabled: false, required: true });
});

test('it stays required while the rejection question has no answer', () => {
    const { field, changeReject: change } = load();
    change('');
    assert.deepEqual(field, { disabled: false, required: true });
});
