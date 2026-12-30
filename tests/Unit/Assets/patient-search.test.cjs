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
        $, jQuery: $, getAge() {}, checkARTValue() {}, isAnotherPatient: () => true, patientPick: () => 'first', answerArtFromPick() {}, showArtSection() {}, checkPatientReceivesms() {}, console,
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

const mainScript = fs.readFileSync(path.join(root, 'public/assets/js/main.js'), 'utf8');
const pickHelpers = ['isAnotherPatient', 'patientPick', 'clearPickedPatient', 'answerArtFromPick', 'fillBlankDetails']
    .map((name) => sourceOf(mainScript, name)).join('\n');

/** A page that keeps the value and the tick of each box, by id. Named groups stand for their ids. */
function filledIn(file, saved, patient) {
    const groups = {
        'input[name="gender"]': ['#genderMale', '#genderFemale', '#genderUnreported'],
        'input[name="breastfeeding"]': ['#breastfeedingYes', '#breastfeedingNo'],
        'input[name="patientPregnant"]': ['#pregYes', '#pregNo'],
        'input[name="receiveSms"]': ['#receivesmsYes', '#receivesmsNo'],
        'input[name="hasChangedRegimen"]': ['#changedRegimenYes', '#changedRegimenNo'],
        'input[name="isPatientNew"]': ['#isPatientNewYes', '#isPatientNewNo'],
        '.viralTestData': ['#rmTestingLastVLDate', '#repeatTestingLastVLDate', '#suspendTreatmentLastVLDate'],
        'input[name="motherTreatment[]"]': ['#motherTreatment'],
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
            html: (value) => set(value),
            trigger: (event) => (state.triggered = [...(state.triggered ?? []), `${event} ${selector}`], chain),
            addClass: (name) => (ids.forEach((id) => { state[`${id} ${name}`] = true; }), chain),
            removeClass: (name) => (ids.forEach((id) => { state[`${id} ${name}`] = false; }), chain),
            is: (what) => what === ':visible' || ids.some((id) => state[id] === true),
        };
        // Any other call, such as show() or trigger(), does nothing here
        const chain = new Proxy(known, { get: (_, name) => known[name] ?? (() => chain) });
        return chain;
    };
    const context = vm.createContext({ $, getAge() {}, checkARTValue() {}, setTimeout() {}, console });
    context.checkPatientReceivesms = (answer) => { state.phoneRule = answer; };
    context.setPickedChildAge = (dob, age) => {
        state['#childDob'] = dob;
        state['#childAge'] = age;
        state['#childAgeInWeeks'] = '';
        state['#childAgeInDays'] = '';
    };
    context.hideFemaleSection = () => {
        state.femaleSection = 'hidden';
        ['#breastfeeding', '#pregnant', '#trimester'].forEach((id) => { state[id] = ''; });
    };
    vm.runInContext(pickHelpers, context);
    const page = fs.readFileSync(path.join(root, file), 'utf8');
    vm.runInContext(sourceOf(page), context);
    for (const name of ['updateAgeInfo', 'showArtSection']) {
        vm.runInContext(sourceOf(page, name) || `function ${name}() {}`, context);
    }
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

// Every VL and CD4 Add form with a patient search.
const addForms = ['vl', 'cd4']
    .flatMap((module) => phpFiles(path.join(root, 'app', module, 'requests/forms')))
    .filter((file) => path.basename(file).startsWith('add-') && sourceOf(fs.readFileSync(file, 'utf8')))
    .map((file) => path.relative(root, file));

test('the add forms are found', () => {
    assert.ok(addForms.length >= 7, `only ${addForms.length} forms found`);
});

for (const file of addForms) {
    const full = {
        patient_art_no: 'A-1', name: 'Ada First', mobile: '111', dob: '01-Jan-1990', gender: 'female',
        is_pregnant: 'yes', is_breastfeeding: 'yes', trimester: '2', consent_to_receive_sms: 'yes', is_encrypted: 'yes',
        treatment_initiated_date: '01-Jan-2020', current_regimen: 'TDF', is_patient_new: 'yes',
        sample_tested_datetime: '01-Jan-2025', result: '900',
    };
    const page = fs.readFileSync(path.join(root, file), 'utf8').replace(/<!--[\s\S]*?-->/g, '');
    const hasField = (id) => page.includes(`id="${id.slice(1)}"`);
    // What the user can type about the patient, and what belongs to the sample, clinic and lab
    const typed = {
        '#patientFirstName': 'Typed', '#patientPhoneNumber': '999', '#dob': '02-Feb-1980', '#gender': 'female',
        '#genderFemale': true, '#pregYes': true, '#dateOfArtInitiation': '03-Mar-2010', '#artRegimen': 'AZT',
        '#regimenInitiatedOn': '04-Apr-2015', '#arvAdherence': 'good',
    };
    const kept = {
        '#sampleCode': 'S-1', '#sampleCollectionDate': '01-Dec-2026', '#specimenType': '2', '#facilityId': '7',
        '#labId': '8', '#reqClinician': 'Dr', '#vlResult': '40', '#labComments': 'note',
    };

    test(`${file} keeps what the user typed on the first pick`, () => {
        const state = filledIn(file, { ...typed, ...kept }, { patient_art_no: 'B-2', name: ' ' });
        assert.equal(state['#artNo'], 'B-2');
        for (const [id, value] of Object.entries({ ...typed, ...kept })) {
            assert.equal(state[id], value, id);
        }
    });

    test(`${file} leaves only the ID of a second patient who has nothing else`, () => {
        const state = filledIn(file, { ...typed, ...kept }, [full, { patient_art_no: 'B-2', name: ' ' }]);
        assert.equal(state['#artNo'], 'B-2');
        for (const [id, value] of Object.entries(kept)) {
            assert.equal(state[id], value, id);
        }
        const helpers = /^#(artNo|selectedSample|encryptPII)$/;
        const left = Object.entries(state).filter(([id, value]) => /^#\w+$/.test(id) && hasField(id) && !helpers.test(id)
            && !(id in kept) && value !== '' && value !== false && value !== undefined);
        assert.deepEqual(left, []);
        // A pick never switches the choice to encrypt off
        assert.equal(state['#encryptPII'], 'yes');
    });

    test(`${file} changes nothing when the same record is picked again`, () => {
        const once = filledIn(file, {}, full);
        const corrected = { ...once, ...typed };
        const state = filledIn(file, corrected, full);
        for (const id of Object.keys(state).filter((key) => key.startsWith('#') && hasField(key))) {
            assert.equal(state[id], corrected[id], id);
        }
    });

    test(`${file} fills what was emptied when the same record is picked again`, () => {
        const once = filledIn(file, {}, full);
        const state = filledIn(file, { ...once, '#dob': '', '#artRegimen': '', '#dateOfArtInitiation': '03-Mar-2010' }, full);
        assert.equal(state['#dob'], full.dob);
        if (hasField('#artRegimen')) {
            assert.equal(state['#artRegimen'], 'TDF');
        }
        assert.equal(state['#dateOfArtInitiation'], '03-Mar-2010');
    });

    test(`${file} keeps the notice about earlier requests of the picked patient only`, () => {
        const once = { ...filledIn(file, {}, full), '#artNoGroup': 'notice' };
        const second = { patient_art_no: 'B-2' };
        assert.equal(filledIn(file, { ...once, '#artNo': 'B-2' }, second)['#artNoGroup'], 'notice');
        assert.equal(filledIn(file, once, second)['#artNoGroup'], '');
    });

    if (/onclick="checkPatientReceivesms/.test(page)) {
        test(`${file} applies the phone number rule of the filled SMS answer`, () => {
            assert.equal(filledIn(file, {}, full).phoneRule, 'yes');
        });
    }

    test(`${file} clears the first patient when another ID was typed over the pick`, () => {
        const state = filledIn(file, { ...filledIn(file, {}, full), '#artNo': 'C-3' }, { patient_art_no: 'A-1' });
        assert.equal(state['#artNo'], 'A-1');
        assert.equal(state['#dob'], '');
    });
}

test('the CD4 add form opens the treatment section for a patient on treatment', () => {
    const cd4Add = 'app/cd4/requests/forms/add-rwanda.php';
    const answer = (picks) => filledIn(cd4Add, {}, picks)['#isPatientInitiatedOnArt'];
    assert.equal(answer([{ patient_art_no: 'A-1' }, { patient_art_no: 'B-2', current_regimen: 'TDF' }]), 'yes');
    assert.equal(answer([{ patient_art_no: 'A-1', current_regimen: 'TDF' }, { patient_art_no: 'B-2' }]), '');
    assert.equal(filledIn(cd4Add, { '#isPatientInitiatedOnArt': 'no' }, { patient_art_no: 'A-1', current_regimen: 'TDF' })['#isPatientInitiatedOnArt'], 'no');
});

test('"No Information Provided" as regimen does not say that the patient is on ART', () => {
    for (const file of ['add', 'edit'].map((kind) => `app/cd4/requests/forms/${kind}-rwanda.php`)) {
        const answer = (record) => filledIn(file, { '#artNo': 'A-1' }, { patient_art_no: 'B-2', ...record })['#isPatientInitiatedOnArt'] || '';
        assert.equal(answer({ current_regimen: 'no_information_provided' }), '', file);
        assert.equal(answer({ current_regimen: 'no_information_provided', treatment_initiated_date: '01-Jan-2024' }), 'yes', file);
        assert.equal(answer({ current_regimen: 'TDF' }), 'yes', file);

        // The hidden treatment section asks for nothing
        const required = (record) => filledIn(file, { '#artNo': 'A-1', '#regimenInitiatedOn isRequired': true },
            { patient_art_no: 'B-2', ...record })['#regimenInitiatedOn isRequired'];
        assert.equal(required({ current_regimen: 'no_information_provided' }), false, file);
        assert.equal(required({ current_regimen: 'TDF' }), true, file);
    }
});

test('the CD4 edit form leaves no treatment answer or previous result of the earlier patient', () => {
    const cd4Edit = 'app/cd4/requests/forms/edit-rwanda.php';
    const earlier = {
        '#artNo': 'A-1', '#isPatientInitiatedOnArt': 'yes', '#arvAdherence': 'good', '#artRegimen': 'TDF', '.viralTestData': '900',
    };
    const state = filledIn(cd4Edit, earlier, { patient_art_no: 'B-2' });
    for (const id of ['#isPatientInitiatedOnArt', '#arvAdherence', '#artRegimen', '#rmTestingLastVLDate']) {
        assert.equal(state[id], '', id);
    }
    // Runs showTesting(), which fills in the previous result: see cd4-previous-result.test.cjs
    assert.ok(state.triggered.includes('click input[name="reasonForCD4Testing"]:checked'));
    // Hides the treatment section
    assert.ok(state.triggered.includes('change #isPatientInitiatedOnArt'));

    // Every previous result has the class that is cleared
    const page = fs.readFileSync(path.join(root, cd4Edit), 'utf8').replace(/<!--[\s\S]*?-->/g, '').replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
    const results = [...page.matchAll(/<(?:input|select)\b[^>]*\bname="\w+Last(?:Cd4|CrAg)\w+"[^>]*>/g)].map(([tag]) => tag);
    assert.equal(results.length, 12);
    assert.deepEqual(results.filter((tag) => !/class="[^"]*\bviralTestData\b/.test(tag)), []);

    const same = filledIn(cd4Edit, earlier, { patient_art_no: 'A-1' });
    assert.equal(same['#isPatientInitiatedOnArt'], 'yes');
    assert.equal(same['#arvAdherence'], 'good');
    assert.equal((same.triggered ?? []).some((event) => event.startsWith('click')), false);
});

test('the CD4 edit form keeps a saved "No Information Provided"', () => {
    const page = fs.readFileSync(path.join(root, 'app/cd4/requests/forms/edit-rwanda.php'), 'utf8');
    for (const [list, column] of [['arvAdherence', 'arv_adherance_percentage'], ['artRegimen', 'current_regimen']]) {
        const options = page.slice(page.indexOf(`id="${list}"`)).split('</select>', 1)[0];
        assert.match(options, new RegExp(`\\['${column}'\\] === 'no_information_provided'\\) \\{ \\?>\\s*<option value="no_information_provided" selected`), list);
    }
});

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

const burkinaAdd = 'app/vl/requests/forms/add-burkina-faso.php';
const burkinaEdit = 'app/vl/requests/forms/edit-burkina-faso.php';

test('the first pick on the form 8 add page keeps what the user typed', () => {
    const typed = { '#artNo': 'A-1', '#dob': '01-Jan-1990', '#regimenInitiatedOn': '01-Jan-2024', '#gender': 'female', '#pregYes': true };
    const state = filledIn(burkinaAdd, typed, { patient_art_no: 'A-1' });
    for (const [id, value] of Object.entries(typed)) {
        assert.equal(state[id], value, id);
    }
    // An age of the record replaces a typed date of birth: the two could disagree
    assert.equal(filledIn(burkinaAdd, typed, { patient_art_no: 'A-1', age_in_years: 30 })['#dob'], '');
});

test('a pick without a number on the form 8 add page keeps the typed number', () => {
    const typed = { '#artNo': 'T-1' };
    for (const number of ['', ' ', null, undefined]) {
        assert.equal(filledIn(burkinaAdd, typed, { patient_art_no: number, name: 'Ada' })['#artNo'], 'T-1');
    }
    assert.equal(filledIn(burkinaAdd, typed, { patient_art_no: 'A-1' })['#artNo'], 'A-1');
    // A later pick of another patient replaces it, also with nothing
    assert.equal(filledIn(burkinaAdd, typed, [{ name: 'Ada' }, { patient_art_no: 'B-2' }])['#artNo'], 'B-2');
    assert.equal(filledIn(burkinaAdd, typed, [{ name: 'Ada' }, { name: 'Bea' }])['#artNo'], '');
});

for (const file of [burkinaAdd, burkinaEdit]) {
    const first = { gender: 'female', age_in_years: 30, is_pregnant: 'yes', is_breastfeeding: 'no' };

    test(`${file} takes two records without an ID for two patients`, () => {
        const state = filledIn(file, {}, [{ ...first, patient_art_no: '' }, { patient_art_no: null }]);
        assert.deepEqual([state['#artNo'], state['#gender'], state['#ageInYears']], ['', '', '']);
        assert.deepEqual([state['#pregYes'], state['#breastfeedingNo']], [false, false]);
    });

    test(`${file} drops the answers of the record picked before`, () => {
        const state = filledIn(file, {}, [{ ...first, patient_art_no: 'A-1' }, { patient_art_no: 'A-1', gender: 'female' }]);
        assert.deepEqual([state['#pregYes'], state['#breastfeedingNo']], [false, false]);
        assert.equal(state['#ageInYears'], 30);
    });

    test(`${file} asks for the pregnancy answer of a woman only`, () => {
        const page = fs.readFileSync(path.join(root, file), 'utf8');
        assert.match(sourceOf(page), /\$\("#gender"\)\.val\(patientArray\['gender'\]\)\.trigger\('change'\)/);
        const handler = page.match(/\$\("#gender"\)\.change\((function\(\) \{[\s\S]*?\n     \})\);/)[1];
        for (const sex of ['female', 'male', 'unreported', '']) {
            const calls = [];
            const $ = (selector) => new Proxy({}, {
                get: (_, method) => (...args) => (method === 'val' ? sex : calls.push([selector, method, ...args].join(' '))),
            });
            vm.runInContext(`(${handler})()`, vm.createContext({ $ }));
            const woman = sex === 'female';
            assert.ok(calls.includes(`.femaleSection ${woman ? 'show' : 'hide'}`), sex);
            assert.ok(calls.includes(`#pregYes, #pregNo ${woman ? 'addClass' : 'removeClass'} isRequired`), sex);
        }
    });
}

// Every EID form with a search button has to take the child that is picked.
const eidForms = phpFiles(path.join(root, 'app/eid/requests/forms'))
    .filter((file) => /showPatientList/.test(fs.readFileSync(file, 'utf8')))
    .map((file) => path.relative(root, file));

test('every EID form with a child search fills in the picked child', () => {
    assert.ok(eidForms.length >= 4, `only ${eidForms.length} forms found`);
    assert.deepEqual(eidForms.filter((file) => !sourceOf(fs.readFileSync(path.join(root, file), 'utf8'))), []);
});

// The search gives an encrypted patient in readable form, so the form has to encrypt the details again.
const encryptingForms = ['vl', 'cd4', 'eid']
    .flatMap((module) => phpFiles(path.join(root, 'app', module, 'requests/forms')))
    .map((file) => [path.relative(root, file), fs.readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, '')])
    .filter(([, page]) => /showPatientList|function setPatientDetails/.test(page));

test('the forms that can pick an encrypted patient are found', () => {
    assert.ok(encryptingForms.length >= 25, `only ${encryptingForms.length} forms found`);
});

for (const [file, page] of encryptingForms) {
    test(`${file} keeps a picked encrypted patient encrypted`, () => {
        const field = page.match(/<(?:select|input)\b[^>]*\bid="encryptPII"/g) ?? [];
        assert.equal(field.length, 1, 'one field with the ID that the pick sets');
        assert.match(field[0], /\bname="encryptPII"/);
        assert.doesNotMatch(field[0], /\bdisabled\b/);
        if (field[0].startsWith('<select')) {
            const list = page.slice(page.indexOf(field[0])).split('</select>', 1)[0];
            assert.match(list, /<option value="yes"/, 'the list offers the answer that the pick sets');
        }

        const id = file.includes('/eid/') ? 'child_id' : 'patient_art_no';
        const encrypted = { [id]: 'E-1', name: 'Ada', gender: 'female', is_encrypted: 'yes' };
        const plain = { [id]: 'P-2', name: 'Bea', gender: 'female', is_encrypted: 'no' };
        const choice = (before, picks) => filledIn(file, { '#encryptPII': before }, picks)['#encryptPII'];

        assert.equal(choice('no', encrypted), 'yes');
        assert.equal(choice('no', plain), 'no');
        // A pick never switches the choice off, whether the user or an earlier pick made it
        assert.equal(choice('yes', plain), 'yes');
        assert.equal(choice('no', [encrypted, plain]), 'yes');
        // Picked again after the choice was set back to "No"
        const once = filledIn(file, { '#encryptPII': 'no' }, encrypted);
        assert.equal(filledIn(file, { ...once, '#encryptPII': 'no' }, encrypted)['#encryptPII'], 'yes');
    });
}

const pickedChild = {
    child_id: 'C-2', name: 'New Child ', gender: 'female', dob: '01-Mar-2026', age: '3', mother_id: 'M-2',
    mother_name: 'New Mother', caretaker_no: '222', caretaker_address: 'New Street',
};

for (const country of ['rwanda', 'png']) {
    const addForm = `app/eid/requests/forms/add-${country}.php`;
    const childEditForm = `app/eid/requests/forms/edit-${country}.php`;
    const page = fs.readFileSync(path.join(root, childEditForm), 'utf8').replace(/<!--[\s\S]*?-->/g, '');

    // What the form holds about the child and the mother; the rest is about the sample, the clinic or the lab.
    const aboutTheChild = [
        'childId', 'childName', 'childGender', 'childDob', 'childAge', 'mothersId', 'mothersName', 'mothersSurname',
        'caretakerPhoneNumber', 'caretakerAddress', 'previousSampleCode', 'clinicalAssessment', 'mothersHIVStatus',
        'motherArtStatus', 'motherRegimen', 'startedArtDate', 'motherMtctRisk', 'modeOfDelivery', 'modeOfDeliveryOther',
        'infantArtStatus', 'infantArtStatusOther', 'hasInfantStoppedBreastfeeding', 'ageBreastfeedingStopped',
        'rapidTestPerformed', 'rapidtestDate', 'rapidTestResult', 'pcrTestPerformedBefore', 'previousPCRTestDate',
        'pcrTestReason',
    ].filter((id) => page.includes(`id="${id}"`)).map((id) => `#${id}`);
    const earlier = {
        ...Object.fromEntries(aboutTheChild.map((id) => [id, 'old'])),
        '#childId': 'C-1', '#motherTreatment': true, '#sampleCollectionDate': '01-Jun-2026', '#encryptPII': 'yes',
    };

    for (const file of [addForm, childEditForm]) {
        test(`${file} takes the details of the picked child`, () => {
            const state = filledIn(file, {}, pickedChild);
            const expected = {
                '#childId': 'C-2', '#childName': 'New Child', '#childGender': 'female', '#childDob': '01-Mar-2026',
                '#childAge': '3', '#mothersId': 'M-2', '#caretakerPhoneNumber': '222', '#caretakerAddress': 'New Street',
                ...(country === 'png' ? { '#mothersName': 'New Mother' } : {}),
            };
            for (const [id, value] of Object.entries(expected)) {
                assert.equal(state[id], value, id);
            }
        });

        test(`${file} fills only fields that it has`, () => {
            const form = fs.readFileSync(path.join(root, file), 'utf8').replace(/<!--[\s\S]*?-->/g, '');
            const ids = sourceOf(form).match(/#[A-Za-z]\w*/g);
            assert.deepEqual(ids.filter((id) => !form.includes(`id="${id.slice(1)}"`)), []);
        });
    }

    test(`${addForm} keeps nothing of the child picked before`, () => {
        const state = filledIn(addForm, {}, [pickedChild, { child_id: 'C-3' }]);
        assert.equal(state['#childId'], 'C-3');
        for (const id of ['#childName', '#childGender', '#childDob', '#childAge', '#mothersId',
            '#caretakerPhoneNumber', '#caretakerAddress']) {
            assert.equal(state[id], '', id);
        }
    });

    test(`${childEditForm} leaves nothing of the earlier child`, () => {
        // The second time, the new ID was typed before the pick
        for (const start of [earlier, { ...earlier, '#childId': 'C-2', '#childId as loaded': 'C-1' }]) {
            const state = filledIn(childEditForm, start, { child_id: 'C-2' });
            assert.equal(state['#childId'], 'C-2');
            for (const id of aboutTheChild.filter((id) => id !== '#childId')) {
                assert.equal(state[id], '', id);
            }
            assert.equal(state['#motherTreatment'], false);
            assert.equal(state['#sampleCollectionDate'], '01-Jun-2026');
            assert.equal(state['#encryptPII'], 'yes');
        }
    });

    test(`${childEditForm} keeps what the search does not know about the same child`, () => {
        const state = filledIn(childEditForm, earlier, { child_id: 'C-1', name: 'Same Child', age: '2' });
        assert.equal(state['#childName'], 'Same Child');
        for (const id of aboutTheChild.filter((id) => !['#childId', '#childName'].includes(id))) {
            assert.equal(state[id], 'old', id);
        }
        assert.equal(state['#motherTreatment'], true);
    });
}

// Fields of an EID form that are about the sample, the clinic or the lab, or that search for a child.
const notAboutTheChild = new RegExp('^(?:'
    + 'sample\\w*|specimenType|lab(?:Id|TechCmt|TestingPoint(?:Other)?|AssignedCode)|locationOfSampleCollection'
    + '|province\\w*|district|facility\\w*|implementingPartner|fundingSource|clinicianName|reqClinician\\w*|testRequestDate|dbsCollectedBy'
    + '|artPatientNo|childIdNo|matherNo|encryptPII|eid(?:Platform|Number|SampleId)|machineName|freezer|rack|box|position|volume'
    + '|is(?:SampleRejected|SampleRecollected|RemoteSample)|rejectionDate|newRejectionReason|correctiveAction'
    + '|result(?:DispatchedOn)?|test[12]\\w+|testedBy|reviewed(?:By|On)|approved(?:By|OnDateTime)'
    + '|secondDBSRequested(?:Reason)?|reasonForChanging|formId|revised|oldStatus|status'
    + ')$');

/** The fields about the child and the mother: name => the selectors that can reach the field, and if it is ticked. */
function childFields(file) {
    const page = fs.readFileSync(path.join(root, file), 'utf8')
        .replace(/<!--[\s\S]*?-->/g, '').replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
    const tags = [...page.split('<script')[0].matchAll(/<(?:input|select|textarea)\b[^>]*>/g)].map(([tag]) => tag);
    const attribute = (tag, name) => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1] ?? '';
    const fields = new Map();
    for (const tag of tags) {
        const name = attribute(tag, 'name');
        const id = attribute(tag, 'id');
        if (name === '' || attribute(tag, 'type') === 'hidden' || notAboutTheChild.test(name)) {
            continue;
        }
        const selectors = [`input[name="${name}"]`];
        // An ID that two boxes share reaches only the first one
        if (id !== '' && tags.filter((other) => attribute(other, 'id') === id).length === 1) {
            selectors.push(`#${id}`);
        }
        selectors.ticked = /^(?:checkbox|radio)$/.test(attribute(tag, 'type'));
        fields.set(name, selectors);
    }
    return fields;
}

// What the search gives. The other fields hold answers that only the user knows.
const givenBySearch = /^(?:child(?:Id|Name|Gender|Dob|Age\w*|Weight)|mothers(?:Id|Name|Dob|MaritalStatus)|caretaker\w+|motherAgeInYears)$/;

test('the EID forms with a child search are found', () => {
    assert.ok(eidForms.length >= 14, `only ${eidForms.length} forms found`);
});

for (const file of eidForms) {
    const fields = childFields(file);
    const answered = {};
    for (const [name, selectors] of fields) {
        selectors.forEach((selector) => { answered[selector] = selectors.ticked ? true : 'old'; });
    }
    answered['#motherTreatment'] = true;
    const kept = { '#sampleCollectionDate': 'old', '#specimenType': 'old', '#labId': 'old', '#facilityId': 'old', '#result': 'old' };
    const value = (state, name) => (name === 'motherTreatment[]' ? [state['#motherTreatment']]
        : fields.get(name).map((selector) => state[selector]));
    const isEmpty = (held) => held === false || held === '' || held === undefined || held?.length === 0;
    const isAdd = file.includes('/add-');
    // On an Add page the first child comes from a pick, on an Edit page from the saved request
    const start = () => ({
        ...(isAdd ? filledIn(file, {}, { child_id: 'C-1' }) : {}), ...answered, ...kept, '#childId': 'C-1',
    });
    // Emptying the value of a tick box leaves its tick, so only false counts there
    const isCleared = (state, name) => value(state, name).some(fields.get(name).ticked ? (held) => held === false : isEmpty);
    const left = (state) => [...fields.keys()].filter((name) => name !== 'childId' && !isCleared(state, name));

    test(`${file} leaves no answer about the earlier child`, () => {
        assert.ok(fields.size >= 15, `only ${fields.size} fields found`);
        const state = filledIn(file, start(), { child_id: 'C-2' });
        assert.equal(state['#childId'], 'C-2');
        assert.deepEqual(left(state), []);
        // The form asks for a date of birth again when "Unreported" is no longer ticked
        assert.equal(state['#childDob isRequired'], fields.has('ageUnreported') ? true : undefined);
        for (const id of Object.keys(kept)) {
            assert.equal(state[id], 'old', id);
        }
    });

    test(`${file} keeps the answers when the same child is picked`, () => {
        const answers = [...fields.keys()].filter((name) => !givenBySearch.test(name));
        assert.ok(answers.length >= 9, `only ${answers.length} answers found`);
        const state = filledIn(file, start(), { child_id: 'C-1' });
        for (const name of answers) {
            assert.ok(!value(state, name).some(isEmpty), name);
        }
    });

    if (isAdd) {
        test(`${file} keeps the typed answers on the first pick`, () => {
            const state = filledIn(file, answered, { child_id: 'C-1' });
            for (const name of [...fields.keys()].filter((field) => !givenBySearch.test(field))) {
                assert.ok(!value(state, name).some(isEmpty), name);
            }
        });

        test(`${file} clears the picked child when another ID was typed over the pick`, () => {
            const state = filledIn(file, { ...start(), '#childId': 'C-9' }, { child_id: 'C-1' });
            assert.deepEqual(left(state), []);
        });
    } else {
        test(`${file} takes two records without an ID for two children`, () => {
            const first = filledIn(file, start(), { child_id: '' });
            assert.deepEqual(left(filledIn(file, { ...first, ...answered }, { child_id: null })), []);
        });
    }
}

const burkinaChildAdd = 'app/eid/requests/forms/add-burkina-faso.php';
const burkinaChildEdit = 'app/eid/requests/forms/edit-burkina-faso.php';

for (const file of [burkinaChildAdd, burkinaChildEdit]) {
    test(`${file} takes the mother's name of the picked child`, () => {
        assert.match(fs.readFileSync(path.join(root, file), 'utf8'), /id="mothersName"/);
        const state = filledIn(file, { '#childId': 'C-1', '#mothersName': 'Old Mother' }, pickedChild);
        assert.equal(state['#mothersId'], 'M-2');
        assert.equal(state['#mothersName'], 'New Mother');
    });

    test(`${file} keeps no mother's name of the child picked before`, () => {
        for (const next of [{ child_id: 'C-3', mother_name: null }, { child_id: 'C-3' }]) {
            assert.equal(filledIn(file, {}, [pickedChild, next])['#mothersName'], '');
        }
        // Two records without an ID are two children
        const withoutId = [{ ...pickedChild, child_id: '' }, { child_id: null, mother_name: null }];
        assert.equal(filledIn(file, {}, withoutId)['#mothersName'], '');
    });
}

for (const file of [burkinaChildAdd, burkinaChildEdit]) {
    const mother = (state) => ['#mothersName', '#mothersDob', '#motherAgeInYears'].map((id) => state[id]);

    test(`${file} takes the date of birth of the mother, and works out her age from it`, () => {
        const state = filledIn(file, {}, { ...pickedChild, mother_dob: '05-May-2001' });
        assert.deepEqual(mother(state).slice(0, 2), ['New Mother', '05-May-2001']);
        const page = fs.readFileSync(path.join(root, file), 'utf8');
        assert.match(page, /id="mothersDob"[^\n]*onchange="calculateAgeInYears\('mothersDob', 'motherAgeInYears'\);"/);
        assert.match(sourceOf(page), /\$\("#mothersDob"\)\.val\(motherDob\)\.trigger\('change'\)/);
    });

    test(`${file} keeps no age or date of birth of the mother of the child before`, () => {
        const earlier = { '#childId': 'C-1', '#motherAgeInYears': '36' };
        const picks = [{ ...pickedChild, child_id: 'C-1', mother_dob: '01-Jan-1990' }, { child_id: 'C-3', mother_name: 'Third' }];
        assert.deepEqual(mother(filledIn(file, earlier, picks)), ['Third', '', '']);
    });

    test(`${file} keeps the mother on the form when the record of the same child has none`, () => {
        const typed = { '#childId': 'C-1', '#mothersName': 'Awa', '#mothersDob': '01-Jan-1990', '#motherAgeInYears': '36' };
        const none = { child_id: 'C-1', mother_name: null, mother_dob: null };
        assert.deepEqual(mother(filledIn(file, typed, none)), ['Awa', '01-Jan-1990', '36']);
        assert.deepEqual(mother(filledIn(file, typed, [none, none])), ['Awa', '01-Jan-1990', '36']);
    });
}

test(`${burkinaChildEdit} keeps the saved details that the record of the same child lacks`, () => {
    const start = {
        '#childId': 'C-1', '#childName': 'Old Child', '#childGender': 'male', '#childDob': '01-Mar-2026', '#childAge': '9',
        '#mothersId': 'M-1', '#caretakerPhoneNumber': '111', '#caretakerAddress': 'Old Street',
    };
    const same = filledIn(burkinaChildEdit, start, { child_id: 'C-1', name: ' ', age: '4' });
    const another = filledIn(burkinaChildEdit, start, { child_id: 'C-2', name: ' ' });
    for (const id of Object.keys(start)) {
        assert.equal(same[id], start[id], id);
        assert.equal(another[id], id === '#childId' ? 'C-2' : '', id);
    }
    // What the record has replaces what is on the form
    const newer = filledIn(burkinaChildEdit, start, { ...pickedChild, child_id: 'C-1' });
    assert.deepEqual([newer['#childName'], newer['#childDob'], newer['#mothersId'], newer['#caretakerAddress']],
        ['New Child', '01-Mar-2026', 'M-2', 'New Street']);
});

test('the Burkina Faso EID pages escape the address of the caretaker', () => {
    for (const file of [burkinaChildEdit, 'app/eid/results/forms/update-burkina-faso-result.php']) {
        const page = fs.readFileSync(path.join(root, file), 'utf8');
        assert.match(page, /<\?= _escapeRequestValue\(\$eidInfo\['caretaker_address'\] \?\? null\); \?><\/textarea>/, file);
    }
});

test(`${burkinaChildEdit} clears the saved mother's name for another child only`, () => {
    const start = { '#childId': 'C-1', '#mothersName': 'Old Mother' };
    const pick = (from, child) => filledIn(burkinaChildEdit, from, child)['#mothersName'];
    assert.equal(pick(start, { child_id: 'C-1', mother_name: null }), 'Old Mother');
    assert.equal(pick(start, { child_id: 'C-1', mother_name: 'New Mother' }), 'New Mother');
    assert.equal(pick(start, { child_id: 'C-2', mother_name: null }), '');
    // The new ID was typed before the pick
    assert.equal(pick({ ...start, '#childId': 'C-2', '#childId as loaded': 'C-1' }, { child_id: 'C-2' }), '');
    // A pick with a name also counts as the child on the form
    assert.equal(pick(start, [pickedChild, { child_id: 'C-1', mother_name: null }]), '');
});

test('the mother search box of every EID form asks for the mother', () => {
    const boxes = phpFiles(path.join(root, 'app/eid/requests/forms')).flatMap((file) => {
        const box = fs.readFileSync(file, 'utf8').match(/id="matherNo"[\s\S]*?\/>/);
        return box ? [[path.basename(file), box[0]]] : [];
    });
    assert.ok(boxes.length >= 13, `only ${boxes.length} boxes found`);
    assert.deepEqual(boxes.filter(([, box]) => /Infant|Child|patient/i.test(box)).map(([file]) => file), []);
});

// Every page of the app with a patient search button
const searchPages = phpFiles(path.join(root, 'app'))
    .map((file) => [path.relative(root, file), fs.readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, '')])
    .filter(([, page]) => /onclick="showPatientList/.test(page));

test('Enter in a patient search box finds the button beside it, on every form', () => {
    assert.ok(searchPages.length >= 41, `only ${searchPages.length} pages found`);
    for (const [name, page] of searchPages) {
        const ids = [...page.matchAll(/id="(artPatientNo|childIdNo|matherNo)"/g)].map(([, id]) => id);
        const buttons = page.match(/onclick="showPatientList/g);
        assert.equal(ids.length, buttons.length, `${name}: a box for each button`);
        for (const id of ids) {
            // The block that holds the box holds its button, before or after it, and no other
            const at = page.indexOf(`id="${id}"`);
            const block = page.slice(page.lastIndexOf('<div', at), page.indexOf('</div', at));
            assert.equal((block.match(/<a\b[^>]*onclick="showPatientList/g) ?? []).length, 1, `${name} ${id}`);
        }
    }
});

test('Enter runs the search, and other keys and boxes without a button do nothing', () => {
    const script = fs.readFileSync(path.join(root, 'public/assets/js/main.js'), 'utf8');
    const source = script.match(/\$\(document\)\.on\('keydown', '#artPatientNo, #childIdNo, #matherNo'[\s\S]*?\n\}\);/)[0];
    const press = (key, buttons) => {
        const calls = [];
        let handler;
        const button = { length: buttons, trigger: (name) => calls.push(name) };
        const $ = (target) => (target === 'document'
            ? { on: (event, boxes, fn) => { handler = fn; } }
            : { siblings: () => ({ first: () => button }) });
        vm.runInContext(source, vm.createContext({ $, document: 'document' }));
        handler.call({}, { key, preventDefault: () => calls.push('prevented') });
        return calls;
    };
    assert.deepEqual(press('Enter', 1), ['prevented', 'click']);
    assert.deepEqual(press('a', 1), []);
    assert.deepEqual(press('Enter', 0), []);
});

test('every patient pop-up has a Select button on each row, and says what it does', () => {
    const popups = fs.readdirSync(path.join(root, 'app'))
        .map((module) => path.join(root, 'app', module, 'requests/patient-modal.php'))
        .filter((file) => fs.existsSync(file));
    assert.ok(popups.length >= 6, `only ${popups.length} pop-ups found`);
    for (const file of popups) {
        const page = fs.readFileSync(file, 'utf8');
        const name = path.relative(root, file);
        assert.doesNotMatch(page, /type="radio"/, name);
        assert.match(page, /<button type="button"[^>]*\s+data-patient='<\?= _escapeRequestValue\(\$patientDetails\); \?>'/, name);
        assert.match(page, /Click Select to fill in the form with this (child|patient)'s details\./, name);
    }
});

const covidForms = phpFiles(path.join(root, 'app/covid-19/requests/forms'))
    .filter((file) => sourceOf(fs.readFileSync(file, 'utf8')))
    .map((file) => path.relative(root, file));

test('the COVID-19 forms with a patient search are found', () => {
    assert.ok(covidForms.length >= 8, `only ${covidForms.length} forms found`);
});

for (const file of covidForms) {
    test(`${file} takes the date of birth of the picked patient`, () => {
        assert.match(fs.readFileSync(path.join(root, file), 'utf8'), /id="dob"/);
        const source = sourceOf(fs.readFileSync(path.join(root, file), 'utf8'));
        const filled = {};
        const $ = (selector) => new Proxy({}, {
            get: (_, method) => (...args) => {
                if (method === 'val' && args.length) {
                    filled[selector] = args[0];
                }
                return $(selector);
            },
        });
        const context = vm.createContext({ $, setTimeout() {}, PatientPlace: { chooseProvince() {}, pick() {} }, console });
        vm.runInContext(source, context);
        context.setPatientDetails(JSON.stringify({ patient_id: 'P-1', dob: '15-Nov-1975', age: 51 }));
        assert.equal(filled['#dob'], '15-Nov-1975');
    });
}

const provinceForms = covidForms.filter((file) => /PatientPlace\.(chooseProvince|pick)\(/.test(fs.readFileSync(path.join(root, file), 'utf8')));

test('the COVID-19 forms that fill in the province are found', () => {
    assert.ok(provinceForms.length >= 8, `only ${provinceForms.length} forms found`);
});

for (const file of provinceForms) {
    test(`${file} takes the province of the picked patient, not of the facility`, () => {
        const page = fs.readFileSync(path.join(root, file), 'utf8');
        const chosen = [];
        const $ = () => new Proxy({}, { get: () => () => $() });
        const PatientPlace = {
            chooseProvince: (province) => chosen.push([province]),
            pick: (...place) => chosen.push(place),
        };
        const context = vm.createContext({ $, setTimeout() {}, PatientPlace, console });
        vm.runInContext(sourceOf(page), context);
        context.setPatientDetails(JSON.stringify({
            geo_name: 'Facility Province', geo_code: 'F', patient_province: '7', patient_province_name: 'Home Province',
            patient_zone: 'Home Commune', patient_district: 'Home Zone',
        }));
        const drc = /-drc\.php$/.test(file);
        assert.deepEqual(chosen, [drc ? ['Home Province', 'Home Commune', 'Home Zone'] : ['Home Province']]);
        assert.match(page, /<script src="<\?= _asset\('\/assets\/js\/patient-place\.js'\) \?>"><\/script>/);
        assert.equal(/PatientPlace\.watch\(\);/.test(page), drc);
    });
}

for (const file of covidForms.filter((each) => /-(cameroon|sierraleone|southsudan)\.php$/.test(each))) {
    test(`${file} selects the picked district when its list has loaded, not after a delay`, () => {
        const page = fs.readFileSync(path.join(root, file), 'utf8');
        const chosen = [];
        const $ = () => new Proxy({}, { get: () => () => $() });
        const context = vm.createContext({
            $, setTimeout() { assert.fail('waits a fixed time'); }, console,
            PatientPlace: { chooseProvince: (...place) => chosen.push(place) },
        });
        vm.runInContext(sourceOf(page), context);
        context.setPatientDetails(JSON.stringify({ patient_province_name: 'Home Province', patient_district: 28 }));
        assert.deepEqual(chosen, [['Home Province', 28]]);
        assert.match(page, /PatientPlace\.fillDistricts\(/);
        assert.match(page, /id="patientProvince"[^\n]*(\n[^\n]*)?onchange="getPatientDistrictDetails\(this(\.value)?\);"/);
    });
}

test('the COVID-19 edit forms with a district list keep the saved district', () => {
    const forms = phpFiles(path.join(root, 'app/covid-19/requests/forms'))
        .filter((file) => /edit-/.test(file) && /function getPatientDistrictDetails/.test(fs.readFileSync(file, 'utf8')));
    assert.equal(forms.length, 4);
    for (const file of forms) {
        const page = fs.readFileSync(file, 'utf8');
        assert.match(page, /onchange="getPatientDistrictDetails\(this\.value\);"/, file);
        assert.match(page, /PatientPlace\.fillDistricts\(val, '<\?php echo _jsStringEscape\(\$covid19Info\['patient_district'\]\); \?>'/, file);
        assert.match(page, /_asset\('\/assets\/js\/patient-place\.js'\)/, file);
    }
});

// A blank province puts $province back as the options: a loop over it would leave none
test('no COVID-19 form loses its province options to a loop', () => {
    const forms = phpFiles(path.join(root, 'app/covid-19/requests/forms'));
    const lost = forms.filter((file) => /\bas\s+\$province\b/.test(fs.readFileSync(file, 'utf8')));
    assert.deepEqual(lost.map((file) => path.relative(root, file)), []);
});

// The search gives a date of birth without a time, and a date and time field refuses to save that
test('no COVID-19 form asks for the time of birth', () => {
    const asking = phpFiles(path.join(root, 'app/covid-19/requests/forms')).filter((file) => {
        const field = fs.readFileSync(file, 'utf8').match(/<input[^>]*\bid="dob"/);
        return field && /\bdateTime\b/.test(field[0]);
    });
    assert.deepEqual(asking.map((file) => path.relative(root, file)), []);
});

test('every patient pop-up is opened with the typed value encoded, so an ID with & or # is not cut short', () => {
    const calls = [...phpFiles(path.join(root, 'app')), ...phpFiles(path.join(root, 'public/assets/js'))]
        .flatMap((file) => [...fs.readFileSync(file, 'utf8').matchAll(/showModal\(('[^']*patient-modal\.php\?.*), \d+, \d+\);/g)]
            .map(([, address]) => [path.relative(root, file), address]));
    assert.ok(calls.length >= 9, `only ${calls.length} calls found`);
    for (const [name, address] of calls) {
        const typed = 'A&B#1 é';
        const url = vm.runInNewContext(address, { $: () => ({ val: () => typed }), patientCode: typed, encodeURIComponent });
        const values = [...new URL(url, 'http://localhost/').searchParams.values()];
        assert.ok(values.length > 0 && values.every((value) => value === typed), `${name}: ${url}`);
    }
});
