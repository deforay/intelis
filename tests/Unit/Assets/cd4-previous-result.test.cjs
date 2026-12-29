'use strict';

/**
 * The previous CD4 date and result that the request forms fill in when the user picks a
 * patient and then clicks the reason for testing. Run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/cd4-previous-result.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');

for (const file of ['add-rwanda.php', 'edit-rwanda.php']) {
    test(`${file} fills in the previous date and result of the picked patient`, () => {
        const page = fs.readFileSync(path.join(root, 'app/cd4/requests/forms', file), 'utf8')
            .replace(/<!--[\s\S]*?-->/g, '').replace(/\r/g, '');
        const source = page.match(/^ {5}function showTesting\([\s\S]*?\n {5}\}/m)[0];

        // Only a field that the page has can hold a value, as in the browser
        const values = {};
        const picked = { sample_tested_datetime: '10-Jan-2026', result: '900' };
        const $ = (selector) => {
            const id = selector.slice(1);
            const exists = selector.startsWith('#') && page.includes(`id="${id}"`);
            return {
                hide() {},
                show() {},
                val: (...value) => {
                    if (value.length === 0) {
                        return values[id];
                    }
                    if (exists) {
                        values[id] = value[0];
                    }
                },
            };
        };
        $('#selectedSample').val(JSON.stringify(picked));
        const context = vm.createContext({ $ });
        vm.runInContext(source, context);
        context.showTesting('baselineInitiation');

        for (const reason of ['baselineInitiation', 'assessmentAHD', 'treatmentCoinfection']) {
            const valueOf = (name) => Object.entries(values)
                .find(([id]) => id.toLowerCase() === `${reason}${name}`.toLowerCase())?.[1];
            assert.equal(valueOf('LastCd4Date'), '10-Jan-2026', reason);
            assert.equal(valueOf('LastCd4Result'), '900', reason);
        }
    });
}

// A field whose name the save page does not read is lost without a message.
for (const [form, helper] of [
    ['add-rwanda.php', 'cd4-add-request-helper.php'],
    ['edit-rwanda.php', 'cd4-edit-request-helper.php'],
]) {
    test(`${form} sends each previous CD4 value under the name that is saved`, () => {
        const requests = path.join(root, 'app/cd4/requests');
        const page = fs.readFileSync(path.join(requests, 'forms', form), 'utf8').replace(/<!--[\s\S]*?-->/g, '');
        const read = [...fs.readFileSync(path.join(requests, helper), 'utf8')
            .matchAll(/\$_POST\['(\w+Last(?:Cd4|CrAg)\w+)'\]/gi)].map((match) => match[1]);
        assert.ok(read.length >= 12, `only ${read.length} names found`);
        assert.deepEqual([...new Set(read)].filter((name) => !page.includes(`name="${name}"`)), []);
    });

    test(`${form} sends each reason for testing under the name that the save page knows`, () => {
        const page = fs.readFileSync(path.join(root, 'app/cd4/requests/forms', form), 'utf8');
        for (const reason of ['baselineInitiation', 'assessmentAHD', 'treatmentCoinfection']) {
            assert.ok(page.includes(`id="${reason}" name="reasonForCD4Testing" value="${reason}"`), reason);
        }
    });
}

test('the edit form shows the treatment section by the saved ART answer', () => {
    const page = fs.readFileSync(path.join(root, 'app/cd4/requests/forms/edit-rwanda.php'), 'utf8');
    const answer = page.match(/showArtSection\(\$\("#(\w+)"\)\.val\(\)\)/)[1];
    assert.ok(page.includes(`<select name="${answer}" id="${answer}"`), answer);
});
