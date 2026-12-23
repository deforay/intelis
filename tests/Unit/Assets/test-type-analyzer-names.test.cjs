'use strict';

/**
 * gtAnalyzerProblem() in app/generic-tests/configuration/_test-type-form.php,
 * which stops a Custom Test whose analyzer results could not be recorded.
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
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
const match = page.match(/function gtAnalyzerProblem\(groups\) \{[\s\S]*?\n\t\}\n/);
assert.ok(match, 'the page has gtAnalyzerProblem()');
const context = {};
vm.runInNewContext(match[0] + '\nthis.problem = gtAnalyzerProblem;', context);
const problem = (groups) => {
    const found = context.problem(groups);
    return found === null ? null : [found.problem, found.group];
};

test('a group without analyzer names can have any number of methods', () => {
    assert.equal(problem([{ names: ' , ', methods: ['7', '8', '9'] }, { names: 'HPV16', methods: ['1'] }]), null);
});

test('a group with analyzer names needs exactly one method', () => {
    assert.deepEqual(problem([{ names: '', methods: ['7', '8'] }, { names: 'HPV16', methods: ['1', '2'] }]), ['method', 1]);
});

test('a name is in one group only, whatever its case and spaces', () => {
    assert.deepEqual(problem([{ names: 'A, HPV  16', methods: ['1'] }, { names: 'hpv 16', methods: ['2'] }]), ['name', 1]);
    assert.equal(problem([{ names: 'A; a, constructor', methods: ['1'] }, { names: 'B', methods: ['2'] }]), null);
});

test('a group with analyzer names shares its method with no other group', () => {
    assert.deepEqual(problem([{ names: 'A', methods: ['1'] }, { names: 'B', methods: ['1'] }]), ['shared', 0]);
    assert.deepEqual(problem([{ names: '', methods: ['1', '2'] }, { names: 'B', methods: ['2'] }]), ['shared', 1]);
    assert.equal(problem([{ names: '', methods: ['1'] }, { names: '', methods: ['1'] }]), null);
});

test('a new result group takes a key no group on the page has', () => {
    const code = page.match(/function nextResultGroup\(names\) \{[\s\S]*?\n\t\}\n/);
    assert.ok(code, 'the page has nextResultGroup()');
    const found = {};
    vm.runInNewContext(code[0] + '\nthis.next = nextResultGroup;', found);
    const field = (group) => `resultConfig[result_type][${group}]`;
    assert.equal(found.next([field(1), field(2)]), 3);
    assert.equal(found.next([field(4), field(2)]), 5);
    assert.equal(found.next([]), 1);
    const add = page.match(/function addTbRow\(obj\) \{[\s\S]*?\n\t\}\n/);
    assert.match(add[0], /sampleCounter = nextResultGroup\(/);
});

test('the form is saved only when the analyzer names are clear', () => {
    const code = ['validateNow', 'gtAnalyzerNamesAreClear', 'gtAnalyzerProblem'].map((name) => {
        const found = page.match(new RegExp(`function ${name}\\([^)]*\\) \\{[\\s\\S]*?\\n\\t\\}\\n`));
        assert.ok(found, `the page has ${name}()`);
        return found[0].replace(/<\?=[\s\S]*?\?>/g, 'text');
    }).join('\n');
    // The page's result groups: the names typed in each, and its selected methods.
    const saves = (groups) => {
        const inputs = groups.map((group) => ({ value: group.names, methods: group.methods, scrollIntoView() {} }));
        const jQuery = (what) => ({
            get: () => inputs,
            css() {},
            closest: () => ({
                find: () => ({ map: (value) => ({ get: () => what.methods.map((m) => value.call({ value: m })) }) }),
            }),
        });
        jQuery.blockUI = () => {};
        let submitted = 0;
        vm.runInNewContext(`${code}\nvalidateNow();`, {
            $: jQuery,
            alert() {},
            deforayValidator: { init: () => true },
            gtAllGroupsHaveMethod: () => true,
            document: { getElementById: () => ({ submit: () => { submitted++; } }) },
        });
        return submitted;
    };
    assert.equal(saves([{ names: 'A', methods: ['1'] }, { names: 'B', methods: ['2'] }]), 1);
    assert.equal(saves([{ names: 'A', methods: ['1'] }, { names: 'a', methods: ['2'] }]), 0);
    assert.equal(saves([{ names: 'A', methods: ['1'] }, { names: 'B', methods: ['1'] }]), 0);
    assert.equal(saves([{ names: 'A', methods: ['1', '2'] }]), 0);
});
