'use strict';

/**
 * public/assets/js/csv-cell.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/csv-cell.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 * The rule matches SpreadsheetUtility::csvValue() in PHP; the cases mirror
 * SpreadsheetUtilityTest::csvValues().
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');

const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/csv-cell.js'), 'utf8');

function load(window = {}) {
    vm.runInContext(source, vm.createContext({ window }));
    return window;
}

/** A stand-in jQuery with the Buttons csvHtml5 button, recording what its action got. */
function withButtons() {
    const calls = [];
    const csvHtml5 = {
        action(e, dt, button, config) {
            calls.push({ self: this, e, dt, button, config });
            return 'done';
        },
    };
    const $ = {
        extend: (...objects) => Object.assign(...objects),
        fn: { dataTable: { ext: { buttons: { csvHtml5 } } } },
    };
    return { window: { jQuery: $ }, csvHtml5, calls };
}

/** A stand-in page for csvDownload: records the Blob, the link and the timers. */
function withPage() {
    const blobs = [];
    const links = [];
    const revoked = [];
    const timers = [];
    const window = {
        Blob: function (parts, options) {
            blobs.push({ parts, options });
        },
        URL: { createObjectURL: () => 'blob:1', revokeObjectURL: (url) => revoked.push(url) },
        setTimeout: (fn) => timers.push(fn),
        document: {
            createElement: () => {
                const link = { attributes: {}, clicked: 0 };
                link.setAttribute = (name, value) => { link.attributes[name] = value; };
                link.click = () => { link.clicked++; };
                links.push(link);
                return link;
            },
            body: { appendChild: () => {}, removeChild: () => {} },
        },
    };
    return { window, blobs, links, revoked, timers };
}

const cases = [
    ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
    ['+1+1', "'+1+1"],
    ['-1+1', "'-1+1"],
    ['@SUM(A1:A2)', "'@SUM(A1:A2)"],
    ['\t=1+1', "'\t=1+1"],
    ['\r=1+1', "'\r=1+1"],
    ['+256 772 123456', "'+256 772 123456"],
    ['-', "'-"],
    ['-2\n', "'-2\n"],
    ['-2', '-2'],
    ['+1.5', '+1.5'],
    ['-.5', '-.5'],
    ['-3e4', '-3e4'],
    ['-2.', '-2.'],
    ['A=B', 'A=B'],
    [' =1+1', ' =1+1'],
    ['<LDL', '<LDL'],
    ['', ''],
    [-2, -2],
    [null, null],
    [undefined, undefined],
];

for (const [value, expected] of cases) {
    test(`csvSafeCell(${JSON.stringify(value)})`, () => {
        assert.equal(load().csvSafeCell(value), expected);
    });
}

test('csvSafeData changes the header, body and footer of a Buttons export in place', () => {
    const data = {
        header: ['Name', '=Heading'],
        footer: ['-1+1', 'Total'],
        body: [['=1+1', '-2'], ['@x', 'S-1']],
    };
    const result = load().csvSafeData(data);

    assert.equal(result, undefined);
    assert.deepEqual(data.header, ['Name', "'=Heading"]);
    assert.deepEqual(data.footer, ["'-1+1", 'Total']);
    assert.deepEqual(data.body.map((row) => [...row]), [["'=1+1", '-2'], ["'@x", 'S-1']]);
});

test('csvSafeData leaves out the parts an export does not have', () => {
    const data = { header: ['A'], footer: null, body: [['=1']] };
    load().csvSafeData(data);

    assert.equal(data.footer, null);
    assert.deepEqual(data.body.map((row) => [...row]), [["'=1"]]);
});

test('csvLine quotes each value, doubles its quotes and keeps formula-like text as text', () => {
    assert.equal(
        load().csvLine(['=1+1', 'say "hi"', 'A",=1+1,', '-2', 0, false, null, undefined, '']),
        '"\'=1+1","say ""hi""","A"",=1+1,","-2","0","false","","",""'
    );
});

test("every csvHtml5 button runs csvSafeData after the page's own customizeData", () => {
    const { window, csvHtml5, calls } = withButtons();
    load(window);
    const seen = [];
    const config = { exportOptions: { columns: ':visible', customizeData: (data) => seen.push(data.body[0][0]) } };

    const result = csvHtml5.action.call('button-this', 'e', 'dt', 'node', config);

    assert.equal(result, 'done');
    assert.equal(calls[0].self, 'button-this');
    assert.deepEqual([calls[0].e, calls[0].dt, calls[0].button], ['e', 'dt', 'node']);
    const options = calls[0].config.exportOptions;
    assert.equal(options.columns, ':visible');
    const data = { header: ['=H'], body: [['=1+1', '-2']] };
    options.customizeData(data);
    assert.deepEqual(seen, ['=1+1'], "The page's callback sees the data first");
    assert.deepEqual(data.header, ["'=H"]);
    assert.deepEqual(data.body.map((row) => [...row]), [["'=1+1", '-2']]);
    assert.equal(typeof config.exportOptions.customizeData, 'function', "The page's config is left as it was");
    assert.notEqual(config.exportOptions.customizeData, options.customizeData);
});

test('a csvHtml5 button with no exportOptions is made safe too', () => {
    const { window, csvHtml5, calls } = withButtons();
    load(window);
    csvHtml5.action('e', 'dt', 'node', {});

    const data = { body: [['@x']] };
    calls[0].config.exportOptions.customizeData(data);
    assert.deepEqual(data.body.map((row) => [...row]), [["'@x"]]);
});

test('loading the script twice still makes each value safe once', () => {
    const { window, csvHtml5, calls } = withButtons();
    load(window);
    load(window);
    csvHtml5.action('e', 'dt', 'node', {});

    const data = { body: [['=1']] };
    calls[0].config.exportOptions.customizeData(data);
    assert.deepEqual(data.body.map((row) => [...row]), [["'=1"]]);
});

test('csvDownload saves safe, quoted lines as a CSV file', () => {
    const page = withPage();
    load(page.window).csvDownload('snap.csv', [['Name', 'Value'], ['=1+1', 0]]);

    assert.equal(page.blobs.length, 1);
    assert.deepEqual([...page.blobs[0].parts], ['"Name","Value"\n"\'=1+1","0"']);
    assert.equal(page.blobs[0].options.type, 'text/csv;charset=utf-8;');
    assert.deepEqual(page.links[0].attributes, { href: 'blob:1', download: 'snap.csv' });
    assert.equal(page.links[0].clicked, 1);
    assert.deepEqual(page.revoked, [], 'The URL stays until the download has started');
    page.timers.forEach((fn) => fn());
    assert.deepEqual(page.revoked, ['blob:1']);
});

/** The hold SpreadsheetUtility::buttonsWithCsvGuard() prints before this script, from PHP itself. */
function holdScript(message) {
    const autoload = path.resolve(__dirname, '../../../vendor/autoload.php');
    const code = 'require $argv[1]; echo App\\Utilities\\SpreadsheetUtility::csvButtonHold($argv[2]);';
    return execFileSync(process.env.PHP_BINARY || 'php', ['-r', code, '--', autoload, message], { encoding: 'utf8' });
}

/** Runs the hold, then the given guard source, as the page prints them, each its own script. */
function page(guardSource) {
    const buttons = withButtons();
    const alerts = [];
    buttons.window.alert = (text) => alerts.push(text);
    const context = vm.createContext({ window: buttons.window });
    vm.runInContext(holdScript('CSV export is not available.'), context);
    try {
        vm.runInContext(guardSource, context);
    } catch (error) {
        // A browser reports a broken script and runs the next one.
    }
    return { ...buttons, alerts };
}

test('with only the hold, a CSV button refuses to export and says so', () => {
    const { csvHtml5, calls, alerts } = page('');

    csvHtml5.action('e', 'dt', 'node', {});

    assert.equal(calls.length, 0);
    assert.deepEqual(alerts, ['CSV export is not available.']);
});

test('the guard after the hold puts back a safe export', () => {
    const { csvHtml5, calls, alerts } = page(source);

    csvHtml5.action('e', 'dt', 'node', {});

    assert.deepEqual(alerts, []);
    assert.equal(calls.length, 1);
    assert.equal('unguardedAction' in csvHtml5, false, 'The unguarded action is not left within reach');
    const data = { body: [['=1+1']] };
    calls[0].config.exportOptions.customizeData(data);
    assert.deepEqual(data.body.map((row) => [...row]), [["'=1+1"]]);
});

test('a guard cut short leaves the hold in place', () => {
    const { csvHtml5, calls, alerts } = page(source.slice(0, Math.floor(source.length * 0.9)));

    csvHtml5.action('e', 'dt', 'node', {});

    assert.equal(calls.length, 0);
    assert.deepEqual(alerts, ['CSV export is not available.']);
});
