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

const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/csv-cell.js'), 'utf8');

function load(window = {}) {
    vm.runInContext(source, vm.createContext({ window }));
    return window;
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

test('csvLine quotes each value, doubles its quotes and keeps formula-like text as text', () => {
    assert.equal(
        load().csvLine(['=1+1', 'say "hi"', 'A",=1+1,', '-2', 0, false, null, undefined, '']),
        '"\'=1+1","say ""hi""","A"",=1+1,","-2","0","false","","",""'
    );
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
