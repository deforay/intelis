'use strict';

/**
 * public/assets/js/test-type-url.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/test-type-url.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The Custom Test add-request page keeps the chosen test in its address.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/test-type-url.js'), 'utf8');
const PAGE = 'https://lab.example/generic-tests/requests/add-request.php';

function load() {
    const window = { URL, URLSearchParams };
    vm.runInNewContext(source, { window, URL, URLSearchParams });
    return window.TestTypeUrl;
}

// The dropdown: a placeholder, HPV, Ebola, and a test saved with no short code.
const OPTIONS = [
    { value: '', short: undefined },
    { value: '1', short: 'HPV' },
    { value: '7', short: 'EBOLA' },
    { value: '9', short: '' },
];

test('the address names the test by its short code, in any case', () => {
    const { pick } = load();
    assert.equal(pick(OPTIONS, '?test=HPV'), '1');
    assert.equal(pick(OPTIONS, '?test=ebola'), '7');
});

test('an older address with the test type id still opens that test', () => {
    const { pick } = load();
    assert.equal(pick(OPTIONS, '?testType=7'), '7');
});

test('the short code wins when the address carries both', () => {
    const { pick } = load();
    assert.equal(pick(OPTIONS, '?test=HPV&testType=7'), '1');
});

test('an address that names no listed test selects nothing', () => {
    const { pick } = load();
    assert.equal(pick(OPTIONS, '?test=MALARIA'), '');
    assert.equal(pick(OPTIONS, "?testType=1']"), '');
    assert.equal(pick(OPTIONS, '?testType='), '');
    assert.equal(pick(OPTIONS, ''), '');
});

test('choosing a test puts its short code in the address and drops the old id', () => {
    const { update } = load();
    assert.equal(update(PAGE + '?testType=7&x=1', '1', 'HPV'), PAGE + '?x=1&test=HPV');
});

test('a test with no short code is named by its id', () => {
    const { update } = load();
    assert.equal(update(PAGE + '?test=HPV', '9', ''), PAGE + '?testType=9');
});

test('clearing the choice removes the test from the address', () => {
    const { update } = load();
    assert.equal(update(PAGE + '?test=HPV&x=1', '', 'HPV'), PAGE + '?x=1');
});
