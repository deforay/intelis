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
        const chain = {
            show: () => chain, hide: () => chain, val: () => chain, addClass: () => chain, removeClass: () => chain,
            prop: (name, value) => { if (isField) { field[name] = value; } return chain; },
            toggleClass: (name, on) => { if (isField && name === 'isRequired') { field.required = on; } return chain; },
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

for (const answer of ['no', '']) {
    test(`changing the rejection to '${answer}' asks for it again`, () => {
        const { field, changeReject: change } = load();
        change('yes');
        change(answer);
        assert.deepEqual(field, { disabled: false, required: true });
    });
}
