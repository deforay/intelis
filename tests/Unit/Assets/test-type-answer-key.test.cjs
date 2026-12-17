'use strict';

/**
 * nextQualitativeOption() in app/generic-tests/configuration/_test-type-form.php,
 * run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/test-type-answer-key.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * Adding an answer to a Custom Test result group gives the new row a key no
 * answer of that group has. It took the clicked row's key plus one, so adding
 * below any but the last answer reused the next answer's field names, and on
 * saving only one of the two was kept.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(
    path.resolve(__dirname, '../../../app/generic-tests/configuration/_test-type-form.php'),
    'utf8'
);

function load() {
    const match = page.match(/function nextQualitativeOption\(names, group\) \{[\s\S]*?\n\t\}\n/);
    assert.ok(match, 'the page has nextQualitativeOption()');
    const context = {};
    vm.runInNewContext(match[0] + '\nthis.nextQualitativeOption = nextQualitativeOption;', context);
    return context.nextQualitativeOption;
}

const field = (group, option) => `resultConfig[qualitative][expectedResult][${group}][${option}]`;

test('a new answer goes after the highest key in its group, wherever it is added', () => {
    const next = load();
    assert.equal(next([field(1, 1), field(1, 2)], 1), 3);
    assert.equal(next([field(1, 1), field(1, 5), field(1, 2)], 1), 6);
});

test('only the group the answer is added to counts', () => {
    const next = load();
    assert.equal(next([field(1, 1), field(2, 7), field(12, 9)], 1), 2);
    assert.equal(next([field(1, 1), field(2, 7)], 2), 8);
});

test('the first answer of an empty group is 1', () => {
    assert.equal(load()([], 3), 1);
});

test('the add button asks for the next unused key, not the clicked row plus one', () => {
    const add = page.match(/function addQualitativeRow\(obj, row1, row2\) \{[\s\S]*?\n\t\}\n/);
    assert.ok(add);
    assert.match(add[0], /row2 = nextQualitativeOption\(/);
});
