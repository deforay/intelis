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

/** The source of a function of the page, up to the brace that closes it. */
function sourceOf(page, name = 'setPatientDetails') {
    const start = page.indexOf(`function ${name}(`);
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
            if (method === 'val' && args.length === 0) {
                return '';
            }
            if (method === 'is') {
                return false;
            }
            return $(selector);
        },
    });
    const context = vm.createContext({
        $, jQuery: $, getAge() {}, checkARTValue() {}, isAnotherPatient: () => true, console,
    });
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

const isAnotherPatient = sourceOf(
    fs.readFileSync(path.join(root, 'public/assets/js/main.js.php'), 'utf8'),
    'isAnotherPatient'
);

/** A page that keeps the value and the tick of each box, by id. Named groups stand for their ids. */
function filledIn(file, saved, patient) {
    const groups = {
        'input[name="gender"]': ['#genderMale', '#genderFemale', '#genderUnreported'],
        'input[name="breastfeeding"]': ['#breastfeedingYes', '#breastfeedingNo'],
        'input[name="patientPregnant"]': ['#pregYes', '#pregNo'],
        'input[name="isPatientNew"]': ['#isPatientNewYes', '#isPatientNewNo'],
    };
    const state = { ...saved };
    const $ = (selector) => {
        const ids = selector.split(',').map((part) => part.trim()).flatMap((part) => groups[part] ?? [part]);
        const set = (value) => ids.forEach((id) => { state[id] = value; });
        const known = {
            val: (...value) => (value.length ? (set(value[0]), chain) : state[ids[0]]),
            prop: (name, ...value) => {
                if (value.length === 0) {
                    return name === 'defaultValue' ? (saved[`${ids[0]} as loaded`] ?? saved[ids[0]]) : state[ids[0]];
                }
                if (name === 'checked') {
                    set(value[0]);
                }
                return chain;
            },
            data: (name, ...value) => (value.length ? (state[`${ids[0]} ${name}`] = value[0]) : state[`${ids[0]} ${name}`]),
            is: () => state[ids[0]] === true,
        };
        // Any other call, such as show() or trigger(), does nothing here
        const chain = new Proxy(known, { get: (_, name) => known[name] ?? (() => chain) });
        return chain;
    };
    const context = vm.createContext({ $, getAge() {}, updateAgeInfo() {}, checkARTValue() {}, console });
    context.hideFemaleSection = () => { state.femaleSection = 'hidden'; };
    vm.runInContext(isAnotherPatient, context);
    vm.runInContext(sourceOf(fs.readFileSync(path.join(root, file), 'utf8')), context);
    [patient].flat().forEach((picked) => context.setPatientDetails(JSON.stringify(picked)));
    return state;
}

const editForm = 'app/vl/requests/forms/edit-cameroon.php';
const saved = {
    '#artNo': 'A-1', '#patientFirstName': 'Old', '#patientLastName': 'Name', '#patientPhoneNumber': '111',
    '#healthInsuranceCode': 'H-1', '#dob': '01-Jan-1990', '#ageInYears': '36', '#dateOfArtInitiation': '01-Jan-2020',
    '#genderFemale': true, '#pregYes': true, '#noOfPregnancyWeeks': '24', '#noOfBreastfeedingWeeks': '8', '#encryptPII': 'yes',
};

test('picking another patient on the edit form leaves nothing of the earlier one', () => {
    const state = filledIn(editForm, saved, { patient_art_no: 'B-2', name: 'New Person', age_in_months: 7 });
    assert.equal(state['#artNo'], 'B-2');
    assert.equal(state['#patientFirstName'], 'New Person');
    assert.equal(state['#ageInMonths'], '7');
    for (const id of ['#patientLastName', '#patientPhoneNumber', '#healthInsuranceCode', '#dob', '#ageInYears',
        '#dateOfArtInitiation', '#noOfPregnancyWeeks', '#noOfBreastfeedingWeeks']) {
        assert.equal(state[id], '', id);
    }
    assert.equal(state['#genderFemale'], false);
    assert.equal(state['#pregYes'], false);
});

test('picking the same patient on the edit form keeps what the search does not know', () => {
    const state = filledIn(editForm, saved, { patient_art_no: 'A-1', name: 'Old Name', is_encrypted: 'no' });
    assert.equal(state['#healthInsuranceCode'], 'H-1');
    assert.equal(state['#dob'], '01-Jan-1990');
    assert.equal(state['#genderFemale'], true);
    assert.equal(state['#encryptPII'], 'yes');
});

const withMonths = phpFiles(path.join(root, 'app'))
    .filter((file) => /#ageInMonths"\)\.val/.test(sourceOf(fs.readFileSync(file, 'utf8')) ?? ''))
    .map((file) => path.relative(root, file));

test('the forms with a months box are found', () => {
    assert.ok(withMonths.length >= 12, `only ${withMonths.length} forms found`);
});

for (const file of withMonths) {
    test(`${file} puts an age in months in the months box`, () => {
        const state = filledIn(file, {}, { patient_art_no: 'B-2', age_in_years: 0, age_in_months: 7 });
        assert.equal(String(state['#ageInMonths']), '7');
    });
}

// This page reads the age itself before it saves. A baby has an age in months only.
test('the form 4 edit page accepts an age in months', () => {
    const page = fs.readFileSync(path.join(root, editForm), 'utf8');
    const checks = page.slice(page.indexOf('function validateNow(')).split('\n')
        .filter((line) => /^\s*if \(.*(#dob|\bdob\b)/.test(line));
    assert.ok(checks.length > 0);
    checks.forEach((line) => assert.match(line, /ageInMonths/));
});

// The save check takes a date of birth, years or months: none of them is compulsory on its own.
for (const file of ['app/vl/requests/forms/add-cameroon.php', editForm]) {
    test(`${file} makes no age box compulsory when "Unreported" is unticked`, () => {
        const calls = [];
        const $ = (selector) => ({
            is: () => false,
            val() {},
            prop() {},
            removeClass() {},
            addClass: (name) => calls.push(`${selector} ${name}`),
        });
        const context = vm.createContext({ $ });
        vm.runInContext(sourceOf(fs.readFileSync(path.join(root, file), 'utf8'), 'updateAgeInfo'), context);
        context.updateAgeInfo();
        assert.deepEqual(calls, []);
    });

    test(`${file} clears the weeks when the picked patient is male`, () => {
        const state = filledIn(file, { '#artNo': 'B-2', '#noOfPregnancyWeeks': '24', '#noOfBreastfeedingWeeks': '8' },
            { patient_art_no: 'B-2', gender: 'male' });
        assert.equal(state['#noOfPregnancyWeeks'], '');
        assert.equal(state['#noOfBreastfeedingWeeks'], '');
    });
}

// Every VL and CD4 edit form with a patient search.
const editForms = ['vl', 'cd4']
    .flatMap((module) => phpFiles(path.join(root, 'app', module, 'requests/forms')))
    .filter((file) => path.basename(file).startsWith('edit-') && sourceOf(fs.readFileSync(file, 'utf8')))
    .map((file) => path.relative(root, file));

test('the edit forms are found', () => {
    assert.ok(editForms.length >= 4, `only ${editForms.length} forms found`);
});

for (const file of editForms) {
    const page = fs.readFileSync(path.join(root, file), 'utf8').replace(/<!--[\s\S]*?-->/g, '');
    const sexIsAList = /<select[^>]*id="gender"/.test(page);
    const earlier = {
        '#artNo': 'A-1', '#dob': '01-Jan-1990', '#ageInYears': '36', '#ageInMonths': '', '#dateOfArtInitiation': 'd',
        '#gender': 'female', '#genderFemale': true, '#pregYes': true, '#breastfeedingYes': true,
        '#pregnant': 'yes', '#breastfeeding': 'yes', '#trimester': '2',
    };

    test(`${file} leaves no age or sex of the earlier patient`, () => {
        const state = filledIn(file, earlier, { patient_art_no: 'B-2', name: 'New', age_in_months: 7 });
        assert.equal(state['#dob'], '');
        assert.equal(state['#ageInYears'], '');
        assert.equal(String(state['#ageInMonths']), '7');
        if (sexIsAList) {
            assert.equal(state['#gender'], '');
        } else {
            assert.equal(state['#genderFemale'], false);
        }
        if (/<select[^>]*id="pregnant"/.test(page)) {
            assert.deepEqual([state['#pregnant'], state['#breastfeeding'], state['#trimester']], ['', '', '']);
            assert.equal(state.femaleSection, 'hidden');
        } else {
            assert.deepEqual([state['#pregYes'], state['#breastfeedingYes']], [false, false]);
        }
    });

    test(`${file} clears the earlier patient when the new ID is typed before the pick`, () => {
        const typed = { ...earlier, '#artNo': 'B-2', '#artNo as loaded': 'A-1' };
        const state = filledIn(file, typed, { patient_art_no: 'B-2', name: 'New', age_in_months: 7 });
        assert.equal(state['#artNo'], 'B-2');
        assert.equal(state['#dob'], '');
        assert.equal(state['#dateOfArtInitiation'] === 'd' && page.includes('id="dateOfArtInitiation"'), false);
    });

    test(`${file} clears the first pick when a second patient is picked`, () => {
        const state = filledIn(file, earlier, [
            { patient_art_no: 'B-2', name: 'First', dob: '02-Feb-1980' },
            { patient_art_no: '', name: 'Second', age_in_years: 5 },
        ]);
        assert.equal(state['#artNo'], '');
        assert.equal(state['#dob'], '');
        assert.equal(String(state['#ageInYears']), '5');
    });

    test(`${file} keeps the age and sex when the same patient is picked`, () => {
        const state = filledIn(file, earlier, { patient_art_no: 'A-1', name: 'Same' });
        assert.equal(state['#dob'], '01-Jan-1990');
        assert.equal(state['#gender'], 'female');
        assert.equal(state['#genderFemale'], true);
    });
}

// A sex list is filled as a list: ticking boxes that the form does not have changes nothing.
for (const file of phpFiles(path.join(root, 'app/vl/requests/forms'))) {
    const page = fs.readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, '');
    if (!sourceOf(page) || !/<select[^>]*id="gender"/.test(page)) {
        continue;
    }
    test(`${path.relative(root, file)} takes the sex of the picked patient`, () => {
        const state = filledIn(path.relative(root, file), { '#gender': 'male' }, { patient_art_no: 'B', gender: 'female' });
        assert.equal(state['#gender'], 'female');
    });
}
