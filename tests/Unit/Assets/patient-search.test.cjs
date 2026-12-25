'use strict';

/**
 * setPatientDetails() of the request and result forms, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/patient-search.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * Every form that ticks a pregnancy and a breastfeeding answer is covered, new ones too.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');

function phpFiles(folder) {
    return fs.readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(folder, entry.name);
        if (entry.isDirectory()) {
            return phpFiles(file);
        }
        return entry.name.endsWith('.php') ? [file] : [];
    });
}

/** The source of setPatientDetails(), up to the brace that closes it. */
function sourceOf(page) {
    const start = page.indexOf('function setPatientDetails(');
    if (start === -1) {
        return null;
    }
    let depth = 0;
    for (let i = page.indexOf('{', start); i < page.length; i++) {
        depth += page[i] === '{' ? 1 : page[i] === '}' ? -1 : 0;
        if (depth === 0) {
            return page.slice(start, i + 1).replace(/<\?(?:php|=)[\s\S]*?\?>|\/\*[\s\S]*?\*\//g, '');
        }
    }
    return null;
}

/** The boxes the form ticks for this patient. */
function ticked(source, patient) {
    const boxes = new Set();
    const $ = (selector) => new Proxy({}, {
        get: (_, method) => (...args) => {
            if (method === 'prop' && args[0] === 'checked' && args[1] === true) {
                boxes.add(selector);
            }
            return $(selector);
        },
    });
    const context = vm.createContext({ $, jQuery: $, getAge() {}, checkARTValue() {}, console });
    vm.runInContext(source, context);
    context.setPatientDetails(JSON.stringify(patient));
    return [...boxes].filter((box) => /preg|breast/i.test(box)).map((box) => box.toLowerCase()).sort();
}

const forms = phpFiles(path.join(root, 'app'))
    .map((file) => [path.relative(root, file), sourceOf(fs.readFileSync(file, 'utf8'))])
    .filter(([, source]) => source && /#breastfeedingYes"\)\.prop/i.test(source));

test('the forms are found', () => {
    assert.ok(forms.length >= 7, `only ${forms.length} forms found`);
});

for (const [file, source] of forms) {
    test(`${file} takes each answer from its own field`, () => {
        const patient = { gender: 'female', is_pregnant: 'yes', is_breastfeeding: 'no' };
        assert.deepEqual(ticked(source, patient), ['#breastfeedingno', '#pregyes']);
        assert.deepEqual(
            ticked(source, { ...patient, is_pregnant: 'no', is_breastfeeding: 'yes' }),
            ['#breastfeedingyes', '#pregno']
        );
        // A patient without a breastfeeding answer gets none from the pregnancy answer.
        assert.deepEqual(ticked(source, { gender: 'female', is_pregnant: 'yes' }), ['#pregyes']);
    });
}

// The patient section of a result page is locked and not sent, so a search there changes nothing.
test('no result page offers a patient search', () => {
    const pages = fs.readdirSync(path.join(root, 'app'))
        .map((module) => path.join(root, 'app', module, 'results'))
        .filter((folder) => fs.existsSync(folder))
        .flatMap(phpFiles);
    assert.ok(pages.length > 0);
    const offering = pages.filter((file) => /showPatientList|setPatientDetails/.test(fs.readFileSync(file, 'utf8')));
    assert.deepEqual(offering.map((file) => path.relative(root, file)), []);
});
