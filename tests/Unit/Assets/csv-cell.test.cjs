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

function load() {
    const window = {};
    vm.runInContext(source, vm.createContext({ window }));
    return window;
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
