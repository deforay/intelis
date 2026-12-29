'use strict';

/**
 * On an STS the Rwanda VL and CD4 forms need a date of birth or an age, not both.
 * Run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/dob-or-age.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r/g, '');
const source = read('public/assets/js/main.js').match(/^function requireDobWithoutAge\([\s\S]*?\n\}/m)[0];

/** Whether the date of birth is required, after the check, with these ages. */
function isRequired(years, months, wasRequired = true) {
    let required = wasRequired;
    const dob = {
        toggleClass(name, on) {
            assert.equal(name, 'isRequired');
            required = on;
            return dob;
        },
        css() {},
    };
    const context = vm.createContext({
        $: (selector) => (selector === '#dob.requiredWithoutAge'
            ? dob
            : { toArray: () => selector.split(', ').map((box) => ({ value: { '#ageInYears': years, '#ageInMonths': months }[box] })) }),
    });
    vm.runInContext(source, context);
    context.requireDobWithoutAge();
    return required;
}

test('an age in years or in months stands in for the date of birth', () => {
    assert.equal(isRequired('50', ''), false);
    assert.equal(isRequired('', '7'), false);
});

test('the date of birth is required while there is no age, also when an age was removed', () => {
    assert.equal(isRequired('', ''), true);
    assert.equal(isRequired(' ', '', false), true);
});

for (const form of ['vl', 'cd4'].flatMap((type) => ['add', 'edit'].map((page) => `app/${type}/requests/forms/${page}-rwanda.php`))) {
    test(`${form} looks for an age before each check of the form`, () => {
        const page = read(form);
        assert.match(page, /id="dob" class="[^\n]*isRequired requiredWithoutAge/);
        const checks = page.match(/deforayValidator\.init\(/g).length;
        assert.equal(page.match(/requireDobWithoutAge\(\);\n +flag = deforayValidator\.init\(/g)?.length, checks);
    });
}

test('the edit forms show the saved age in months', () => {
    for (const [form, row] of [['vl', 'vlQueryInfo'], ['cd4', 'cd4QueryInfo']]) {
        const box = read(`app/${form}/requests/forms/edit-rwanda.php`).match(/<input[^\n]*id="ageInMonths"[^\n]*/)[0];
        assert.ok(box.includes(`$${row}['patient_age_in_months']`), form);
    }
});
