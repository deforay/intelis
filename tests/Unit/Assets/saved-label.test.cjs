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
function load(file, { realPrint = false, ...globals } = {}) {
    const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js', file), 'utf8');
    const onLoad = [];
    const $ = () => ({ ready() {}, hide() {}, show() {}, text() {}, on(event, run) { if (event === 'load') { onLoad.push(run); } } });
    const context = vm.createContext({
        $, window: {}, document: {}, console: { log() {}, warn() {}, error() {} }, Date, ...globals,
        setTimeout: (run) => setTimeout(run, 1),
    });
    vm.runInContext(source, context);
    if (!realPrint) {
        vm.runInContext('var printed = []; printBarcodeLabel = (...label) => { printed.push([!!globalThis.found, ...label]); };', context);
    }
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

test('Zebra stops waiting, and tells the user that no printer was found', async () => {
    const said = [];
    const page = load('zebra-print.js', { realPrint: true, toast: { error: (text) => said.push(text) } });
    await page.run("printSavedLabel('S-1', 'Clinic', 'ART-7', 20)");
    assert.deepEqual(said, ['No printer selected. Please select a printer first.']);
});

test('Zebra tells the user, in the language of the page, that the label template is missing', async () => {
    const said = [];
    const page = load('zebra-print.js', { realPrint: true, toast: { error: (text) => said.push(text) } });
    page.run("window.zebraMessages = { noFormat: 'Aucun format' }; selected_printer = {};");
    await page.run("printSavedLabel('S-1', 'Clinic', 'ART-7')");
    assert.deepEqual(said, ['Aucun format']);
});

test('Zebra prints the clinic name as it is stored', async () => {
    const page = load('zebra-print.js', { realPrint: true, toast: { success() {} } });
    page.run(`zebraFormat = '^FDFACILITY^FS'; sent = []; currentZebraPrinter = null;
        logPrinterDiagnostics = primePrinter = async () => {};
        selected_printer = { send: (zpl) => sent.push(zpl) };`);
    await page.run("printSavedLabel('S-1', 'HIV+ Clinic 100%', '')");
    assert.deepEqual(Array.from(page.context.sent), ['^FDHIV+ Clinic 100%^FS']);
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
