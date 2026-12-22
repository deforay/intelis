'use strict';

/**
 * printSavedLabel() in zebra-print.js and dymo-print.js:
 *
 *   node --test tests/Unit/Assets/saved-label.test.cjs
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

/** Load a printer script with a stand-in jQuery, and record what it prints. */
function load(file) {
    const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js', file), 'utf8');
    const onLoad = [];
    const $ = () => ({ ready() {}, on(event, run) { if (event === 'load') { onLoad.push(run); } } });
    const context = vm.createContext({
        $, window: {}, document: {}, console, Date,
        setTimeout: (run) => setTimeout(run, 1),
    });
    vm.runInContext(source, context);
    vm.runInContext('var printed = []; printBarcodeLabel = (...label) => { printed.push([!!globalThis.found, ...label]); };', context);
    return { context, onLoad, run: (code) => vm.runInContext(code, context) };
}

const settle = () => new Promise((done) => setTimeout(done, 30));

test('Zebra waits for the printer, then prints once', async () => {
    const page = load('zebra-print.js');
    page.run("printSavedLabel('S-1', 'Clinic', 'ART-7')");
    await settle();
    assert.equal(page.context.printed.length, 0, 'no printer yet');

    page.run('selected_printer = {}; globalThis.found = true;');
    await settle();
    assert.deepEqual(Array.from(page.context.printed, (l) => Array.from(l)), [[true, 'S-1', 'Clinic', 'ART-7']]);
});

test('Zebra stops waiting, so the user sees that no printer was found', async () => {
    const page = load('zebra-print.js');
    await page.run("printSavedLabel('S-1', 'Clinic', 'ART-7', 20)");
    assert.equal(page.context.printed.length, 1);
});

test('DYMO prints after the page has loaded', async () => {
    const page = load('dymo-print.js');
    page.run("printSavedLabel('S-1', 'Clinic', 'ART-7')");
    await settle();
    assert.equal(page.context.printed.length, 0);

    page.onLoad.forEach((run) => run());
    await settle();
    assert.deepEqual(Array.from(page.context.printed, (l) => Array.from(l)), [[false, 'S-1', 'Clinic', 'ART-7']]);
});
