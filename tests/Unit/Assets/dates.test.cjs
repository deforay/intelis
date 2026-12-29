'use strict';

/**
 * The sample date-order checks in public/assets/js/dates.js, run with Node's
 * own test runner:
 *
 *   node --test tests/Unit/Assets/dates.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The script runs as a page runs it, with the dayjs copy the pages load and
 * the settings that settings.js.php prints. jQuery is a stand-in that holds field
 * values by id: the checks only read and write those.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const dayjs = require(path.join(root, 'public/assets/js/dayjs.min.js'));
const customParseFormat = require(path.join(root, 'public/assets/js/dayjs.customParseFormat.js'));
const moment = require(path.join(root, 'public/assets/js/moment.min.js'));
const source = fs.readFileSync(path.join(root, 'public/assets/js/dates.js'), 'utf8');
const dateEntrySource = fs.readFileSync(path.join(root, 'public/assets/js/date-entry.js'), 'utf8');

const MESSAGES = {
    hidePresets: 'Hide presets',
    showPresets: 'Show presets',
    receivedBeforeCollection: 'received before collection',
    receivedAtHubBeforeCollection: 'at hub before collection',
    testedBeforeCollection: 'tested before collection',
    bornAfterCollection: 'born after collection',
    apply: 'Appliquer',
    clear: 'Effacer',
    customRange: 'Période personnalisée',
    rangeInvalid: 'range not a date',
    rangePresets: {
        today: "Aujourd'hui",
        yesterday: 'Hier',
        last7Days: '7 derniers jours',
        thisMonth: 'Ce mois-ci',
        lastMonth: 'Le mois dernier',
        last30Days: '30 derniers jours',
        last60Days: '60 derniers jours',
        last90Days: '90 derniers jours',
        last120Days: '120 derniers jours',
        last180Days: '180 derniers jours',
        last12Months: '12 derniers mois',
        last18Months: '18 derniers mois',
        last24Months: '24 derniers mois',
        last30Months: '30 derniers mois',
        previousYear: "L'année précédente",
        currentYearToDate: "Depuis le début de l'année",
    },
};

// The parts of daterangepicker.js that initDateRangeFilter relies on: closing
// calls the page's callback when the range changed, then writes the range
// into the field unless autoUpdateInput is false.
function fakeRangePicker(fields, id, options, callback) {
    const picker = {
        options,
        // The plugin keeps its labels and format here as well.
        locale: options.locale,
        callback: callback || (() => {}),
        startDate: moment(options.startDate || undefined).startOf('day'),
        endDate: moment(options.endDate || undefined).endOf('day'),
        maxDate: options.maxDate ? moment(options.maxDate) : null,
        isShowing: false,
        leftCalendar: { month: moment('1020-01-02') },
        rightCalendar: { month: moment('1020-01-02') },
        // The handlers the plugin bound on the field, by event name.
        bound: ['keyup.daterangepicker', 'keydown.daterangepicker'],
        container: { handlers: [], on(event, fn) { this.handlers.push([event, fn]); } },
        show() {
            picker.oldStartDate = picker.startDate.clone();
            picker.oldEndDate = picker.endDate.clone();
            picker.isShowing = true;
        },
        hide() {
            if (!picker.isShowing) {
                return;
            }
            // A start day with no end day is dropped, as in the plugin.
            if (!picker.endDate) {
                picker.startDate = picker.oldStartDate.clone();
                picker.endDate = picker.oldEndDate.clone();
            }
            if (!picker.startDate.isSame(picker.oldStartDate) || !picker.endDate.isSame(picker.oldEndDate)) {
                picker.callback(picker.startDate.clone(), picker.endDate.clone(), null);
            }
            picker.updateElement();
            picker.isShowing = false;
        },
        updateElement() {
            if (options.autoUpdateInput !== false) {
                fields[id] = picker.startDate.format(options.locale.format) + options.locale.separator
                    + picker.endDate.format(options.locale.format);
            }
        },
        setStartDate(date) {
            picker.startDate = moment(date).startOf('day');
            if (picker.maxDate && picker.startDate.isAfter(picker.maxDate)) {
                picker.startDate = picker.maxDate.clone().startOf('day');
            }
        },
        setEndDate(date) {
            picker.endDate = moment(date).endOf('day');
            if (picker.maxDate && picker.endDate.isAfter(picker.maxDate)) {
                picker.endDate = picker.maxDate.clone();
            }
        },
        updateView() {},
    };
    return picker;
}

function load(values, { dayjsFormat = 'DD-MMM-YYYY', pickerDates = {}, classes = {}, rangePickers = [] } = {}) {
    const fields = { ...values };
    const alerts = [];
    // document-ready callbacks and the change handlers dates.js registers, by field id.
    const readyCallbacks = [];
    const changeHandlers = {};
    // Other handlers pages and dates.js bind with .on(), by field id and event.
    const handlers = {};
    const options = {};
    // Every value an option was set to, in order.
    const limits = [];
    const document = {};
    // Range pickers set up by initDateRangeFilter, and each field's data.
    const pickers = {};
    const data = {};
    const elements = {};
    const element = (id) => {
        if (!elements[id]) {
            const listeners = {};
            const classes = new Set();
            elements[id] = {
                id,
                title: '',
                get value() { return fields[id] ?? ''; },
                set value(text) { fields[id] = text; },
                classList: {
                    add: (name) => classes.add(name),
                    remove: (name) => classes.delete(name),
                    contains: (name) => classes.has(name),
                },
                addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
                fire(type, event = {}) { (listeners[type] || []).forEach((fn) => fn(event)); },
            };
        }
        return elements[id];
    };
    const idsOf = (selector) => {
        if (selector && typeof selector === 'object' && 'id' in selector) {
            return [selector.id];
        }
        if (typeof selector !== 'string') {
            return [];
        }
        // '#a, #b' names fields by id. Class selectors match no field here.
        return selector.split(',').map((part) => part.trim())
            .filter((part) => /^#[A-Za-z0-9_]+$/.test(part)).map((part) => part.slice(1))
            .filter((id) => id in fields || id in pickerDates);
    };
    const closest = () => ({ length: 0 });
    const $ = (selector) => {
        if (selector === document) {
            return { ready: (fn) => readyCallbacks.push(fn), on: () => {} };
        }
        const ids = idsOf(selector);
        const set = {
            length: ids.length,
            // What the calendar holds for the field, as its getDate gives it.
            datetimepicker(command, name, value) {
                if (command === 'getDate') {
                    return pickerDates[ids[0]] || null;
                }
                if (command === 'option') {
                    ids.forEach((id) => {
                        options[id] = { ...options[id], [name]: value };
                        limits.push(value);
                    });
                }
                return set;
            },
            datepicker(...args) {
                return set.datetimepicker(...args);
            },
            click: () => set,
            mask: () => set,
            filter: () => set,
            attr: () => set,
            // No field here was loaded with a value of its own.
            prop: (name, value) => (value === undefined ? undefined : set),
            trigger: () => set,
            is: () => false,
            off(event) {
                ids.forEach((id) => {
                    if (pickers[id]) {
                        pickers[id].bound = pickers[id].bound.filter((name) => name !== event);
                    }
                });
                return set;
            },
            closest,
            each(fn) {
                ids.forEach((id) => fn.call(element(id)));
                return set;
            },
            daterangepicker(pickerOptions, callback) {
                ids.forEach((id) => { pickers[id] = fakeRangePicker(fields, id, pickerOptions, callback); });
                return set;
            },
            // A page's range picker keeps itself in the field's data.
            data(key, value) {
                if (value !== undefined) {
                    ids.forEach((id) => { data[id] = { ...data[id], [key]: value }; });
                    return set;
                }
                if (key === 'daterangepicker') {
                    if (pickers[ids[0]]) {
                        return pickers[ids[0]];
                    }
                    return ids.some((id) => rangePickers.includes(id)) ? {} : undefined;
                }
                return (data[ids[0]] || {})[key];
            },
            hasClass(name) {
                return ids.some((id) => (classes[id] || []).includes(name));
            },
            on(event, fn) {
                ids.forEach((id) => {
                    changeHandlers[id] = changeHandlers[id] || [];
                    if (event === 'change') {
                        changeHandlers[id].push(fn);
                    }
                    handlers[id] = handlers[id] || {};
                    (handlers[id][event] = handlers[id][event] || []).push(fn);
                });
                return set;
            },
            // Sets a textarea's first text only: once edited, it keeps what it holds.
            text() {
                return set;
            },
            val(value) {
                if (value === undefined) {
                    return fields[ids[0]] ?? '';
                }
                ids.forEach((id) => { fields[id] = value; });
                return set;
            },
        };
        return set;
    };
    $.extend = (...objects) => Object.assign(...objects);
    $.valHooks = {};
    $.trim = (text) => String(text ?? '').trim();
    const window = {
        // What settings.js.php prints, cut to what dates.js reads.
        intelisSettings: {
            formId: '1',
            dates: {
                dayjsFormat,
                pickerFormat: 'dd-M-yy',
                mask: '99-aaa-9999',
                yearRange: '1926:2026',
                messages: MESSAGES,
            },
        },
    };
    const context = vm.createContext({
        window,
        $,
        dayjs,
        dayjs_plugin_customParseFormat: customParseFormat,
        moment,
        document,
        alert: (message) => alerts.push(message),
    });
    vm.runInContext(dateEntrySource, context);
    vm.runInContext(source, context);
    // The page has loaded: dates.js sets up the fields on the page.
    const ready = () => readyCallbacks.forEach((fn) => fn());
    // The user sets a field to a date: the calendar holds it, then change fires.
    const change = (id, text, date) => {
        fields[id] = text;
        pickerDates[id] = date;
        (changeHandlers[id] || []).forEach((fn) => fn.call({ id }));
    };
    // The user types into a range filter and leaves it, with its picker open
    // (Tab or a click outside closes it) or already closed.
    const typeRange = (id, text, { pickerOpen = true } = {}) => {
        const picker = pickers[id];
        if (pickerOpen) {
            picker.show();
        }
        fields[id] = text;
        element(id).fire('input');
        if (pickerOpen) {
            picker.hide();
        }
        element(id).fire('change');
    };
    // Apply, or a preset (it applies itself): the picker closes, then tells
    // the field.
    const apply = (id) => {
        pickers[id].hide();
        ((handlers[id] || {})['apply.daterangepicker'] || []).forEach((fn) => fn.call(element(id), {}, pickers[id]));
    };
    const clearHandlers = (id, event) => {
        if (handlers[id]) {
            delete handlers[id][event];
        }
    };
    return {
        context, fields, alerts, ready, change, options, changeHandlers, pickers, element, typeRange, apply,
        clearHandlers, $, limits,
    };
}

const checks = [
    ['checkSampleReceivedDate', 'sampleReceivedDate', MESSAGES.receivedBeforeCollection],
    ['checkSampleReceivedAtHubDate', 'sampleReceivedAtHubOn', MESSAGES.receivedAtHubBeforeCollection],
    ['checkSampleTestingDate', 'sampleTestingDateAtLab', MESSAGES.testedBeforeCollection],
];

for (const [check, field, message] of checks) {
    test(`${check}: a date before collection is refused and cleared`, () => {
        const env = load({ sampleCollectionDate: '06-Nov-2026 14:30', [field]: '05-Nov-2026 09:00' });

        env.context[check]();

        assert.deepEqual(env.alerts, [message]);
        assert.equal(env.fields[field], '');
    });

    test(`${check}: the collection day or later is kept`, () => {
        for (const later of ['06-Nov-2026 08:00', '06-Nov-2026 16:00', '07-Nov-2026 09:00', '02-Jan-2027 09:00']) {
            const env = load({ sampleCollectionDate: '06-Nov-2026 14:30', [field]: later });

            env.context[check]();

            assert.deepEqual(env.alerts, [], later);
            assert.equal(env.fields[field], later);
        }
    });

    test(`${check}: nothing to compare when either date is empty`, () => {
        for (const values of [{ [field]: '05-Nov-2026 09:00' }, { sampleCollectionDate: '06-Nov-2026 14:30' }]) {
            const env = load(values);

            env.context[check]();

            assert.deepEqual(env.alerts, []);
        }
    });
}

test('a dispatch date before collection becomes the collection date, without a message', () => {
    const env = load({ sampleCollectionDate: '06-Nov-2026 14:30', sampleDispatchedDate: '05-Nov-2026 09:00' });

    env.context.checkSampleDispatchDate();

    assert.deepEqual(env.alerts, []);
    assert.equal(env.fields.sampleDispatchedDate, '06-Nov-2026 14:30');
});

// A sample collected at its testing lab has no journey to that lab.
for (const [name, values, expected] of [
    ['is the collection date when the facility is the testing lab', {}, '06-Nov-2026 14:30'],
    ['stays empty when the facility is another one', { facilityId: '9' }, ''],
    ['stays empty while no lab and no facility is chosen', { labId: '', facilityId: '' }, ''],
    ['keeps what the user typed', { sampleDispatchedDate: '07-Nov-2026 09:00' }, '07-Nov-2026 09:00'],
]) {
    for (const last of ['labId', 'facilityId', 'sampleCollectionDate']) {
        test(`the dispatch date ${name} (${last} chosen last)`, () => {
            const fields = {
                labId: '5', facilityId: '5', sampleCollectionDate: '06-Nov-2026 14:30', sampleDispatchedDate: '', ...values,
            };
            const env = load(fields);
            env.ready();

            env.change(last, fields[last], new Date(2026, 10, 6, 14, 30));

            assert.equal(env.fields.sampleDispatchedDate, expected);
        });
    }
}

test('no page has its own copy of the shared dispatch date rule', () => {
    const pages = fs.readdirSync(path.join(root, 'app'), { recursive: true }).filter((file) => file.endsWith('.php'));
    assert.ok(pages.length > 500);
    const copies = pages.filter((file) => fs.readFileSync(path.join(root, 'app', file), 'utf8')
        .includes('function setSampleDispatchDate'));
    assert.deepEqual(copies, []);
});

test('a dispatch date on or after collection is kept', () => {
    const env = load({ sampleCollectionDate: '06-Nov-2026 14:30', sampleDispatchedDate: '07-Nov-2026 09:00' });

    env.context.checkSampleDispatchDate();

    assert.equal(env.fields.sampleDispatchedDate, '07-Nov-2026 09:00');
});

const eidForm = (values) => load({ childDob: '', childAge: '', childAgeInWeeks: '', childAgeInDays: '', ...values });
const ages = (env) => [env.fields.childAge, env.fields.childAgeInWeeks, env.fields.childAgeInDays].map(String);

test('the infant\'s age is the one on the day of collection, not today', () => {
    const cases = {
        '20-Sep-2020 10:00': ['8', '37', '263'],
        '31-Dec-2019 23:59': ['0', '0', '0'],
        '30-Jan-2020 08:00': ['0', '4', '30'],
        '31-Jan-2020 00:00': ['1', '4', '31'],
    };
    for (const [collected, expected] of Object.entries(cases)) {
        const born = collected.startsWith('20-Sep') ? '01-Jan-2020' : '31-Dec-2019';
        const env = eidForm({ childDob: born, sampleCollectionDate: collected, childAge: '99' });

        env.context.calculateAgeInMonths();

        assert.deepEqual(ages(env), expected, collected);
        assert.deepEqual(env.alerts, []);
    }
});

test('with no collection date yet, the infant\'s age is counted to today', () => {
    const born = dayjs().subtract(3, 'month').subtract(2, 'day');
    const env = eidForm({ childDob: born.format('DD-MMM-YYYY'), sampleCollectionDate: '' });

    env.context.calculateAgeInMonths();

    assert.equal(String(env.fields.childAge), '3');
});

test('an age typed with no date of birth is kept', () => {
    const env = eidForm({ childAge: '5', sampleCollectionDate: '20-Sep-2020 10:00' });

    env.context.calculateAgeInMonths();

    assert.equal(env.fields.childAge, '5');
});

test('a birth after collection is refused, and leaves no age', () => {
    const env = eidForm({ childDob: '21-Sep-2020', childAge: '2', childAgeInDays: '61', sampleCollectionDate: '20-Sep-2020 10:00' });

    env.context.calculateAgeInMonths();

    assert.deepEqual(env.alerts, [MESSAGES.bornAfterCollection]);
    assert.equal(env.fields.childDob, '');
    assert.deepEqual(ages(env), ['', '', '']);
});

test('the infant\'s age follows a new collection date, not one that was already there', () => {
    const env = eidForm({ childDob: '01-Jan-2020', childAge: '5', sampleCollectionDate: '20-Sep-2020 10:00' });
    env.context.followCollectionDate();

    env.change('sampleCollectionDate', '20-Sep-2020 10:00');
    assert.equal(env.fields.childAge, '5', 'opening the form changes nothing');

    env.change('sampleCollectionDate', '20-Sep-2020 10:30');
    assert.equal(env.fields.childAge, '5', 'nor does another time on the day');

    env.change('sampleCollectionDate', '20-Jun-2020 10:00');
    assert.deepEqual(ages(env), ['5', '24', '171']);

    env.change('sampleCollectionDate', '20-Apr-2020 10:00');
    assert.deepEqual(ages(env), ['3', '15', '110']);

    env.change('sampleCollectionDate', '20-Sep-2020 10:00');
    assert.deepEqual(ages(env), ['8', '37', '263'], 'back to the first date');
});

test('the calendar takes a collection date from the date of birth on, and forgets a refused one', () => {
    const env = eidForm({ childDob: '01-Jan-2020', sampleCollectionDate: '20-Sep-2020 10:00' });
    const earliest = () => env.options.sampleCollectionDate.minDate;

    env.context.calculateAgeInMonths();
    assert.equal(earliest().getTime(), new Date(2020, 0, 1).getTime());

    env.fields.childDob = '21-Sep-2020';
    env.context.calculateAgeInMonths();
    assert.equal(earliest(), null, 'a refused date of birth');
    assert.ok(!env.limits.some((limit) => limit > new Date(2020, 8, 20)), 'it was never the limit');

    env.context.followCollectionDate();
    delete env.options.sampleCollectionDate;
    env.fields.childDob = '01-Jan-2020';
    env.change('sampleCollectionDate', '20-Jun-2020 10:00');
    assert.equal(env.options.sampleCollectionDate, undefined, 'a new limit would close the open calendar');

    env.context.setPickedChildAge('01-Jan-2020', 1);
    assert.equal(earliest().getTime(), new Date(2020, 0, 1).getTime());
    env.context.setPickedChildAge(null, 1);
    assert.equal(earliest(), null, 'a child with no date of birth');
});

test('EID forms work the age out for a new date of birth or collection date', () => {
    const script = fs.readFileSync(path.join(root, 'public/assets/js/test-specific/eid.js.php'), 'utf8');
    assert.match(script, /^\s*followCollectionDate\(\);/m);

    const folder = path.join(root, 'app/eid/requests/forms');
    const forms = fs.readdirSync(folder);
    assert.ok(forms.length > 0);
    for (const name of forms) {
        const form = fs.readFileSync(path.join(folder, name), 'utf8');
        const dob = form.slice(form.indexOf('id="childDob"')).split('/>', 1)[0];
        assert.match(dob, /onchange="calculateAgeInMonths\(\);"/, name);
    }
});

// main.js tells the forms whether the picked child is another one.
const mainScript = fs.readFileSync(path.join(root, 'public/assets/js/main.js'), 'utf8');
const pickHelpers = ['isAnotherPatient', 'patientPick']
    .map((name) => mainScript.match(new RegExp(`^function ${name}\\([\\s\\S]*?\\n\\}`, 'm'))[0]).join('\n');

// Each EID form's own setPatientDetails(), which fills the form with a child from the patient list.
const pickers = ['requests', 'results'].flatMap((kind) => {
    const folder = path.join(root, `app/eid/${kind}/forms`);
    return fs.readdirSync(folder).flatMap((name) => {
        const form = fs.readFileSync(path.join(folder, name), 'utf8');
        const found = form.match(/^([ \t]*)function setPatientDetails\([\s\S]*?\n\1\}/m);
        return found ? [[name, found[0]]] : [];
    });
});

test('the EID forms with a patient list are found', () => {
    assert.ok(pickers.length >= 10, String(pickers.length));
});

for (const [name, picker] of pickers) {
    test(`${name}: a picked child brings their own age, and nothing of the child picked before`, () => {
        const details = {
            childName: 'First', mothersName: 'Mum', mothersDob: '01-Jan-1990',
            caretakerAddress: 'Road', caretakerPhoneNumber: '123',
        };
        const names = Object.keys(details);
        const env = eidForm({
            childId: '', sampleCollectionDate: '20-Sep-2020 10:00', ...Object.fromEntries(names.map((id) => [id, ''])),
        });
        env.context.setTimeout = () => {};
        vm.runInContext(pickHelpers, env.context);
        vm.runInContext(picker, env.context);
        const first = {
            child_id: 'A', name: 'First', dob: '01-Jan-2020', age: 2, gender: 'male', mother_id: 'M', mother_name: 'Mum',
            mother_dob: '01-Jan-1990', caretaker_no: '123', caretaker_address: 'Road',
        };

        env.context.setPatientDetails(JSON.stringify(first));
        assert.deepEqual(ages(env), ['8', '37', '263'], 'not the age of the earlier request');
        assert.equal(env.fields.childName, 'First');
        const filled = {
            cameroon: names,
            drc: ['childName', 'mothersName', 'mothersDob'],
        }[name.match(/cameroon|drc/)?.[0]] ?? ['childName', 'caretakerAddress', 'caretakerPhoneNumber'];
        assert.deepEqual(filled.map((id) => env.fields[id]), filled.map((id) => details[id]));

        const blank = Object.fromEntries(Object.keys(first).map((key) => [key, null]));
        env.context.setPatientDetails(JSON.stringify({ ...blank, child_id: 'B', name: 'Second', age: 0 }));
        assert.equal(env.fields.childName, 'Second');
        assert.equal(env.fields.childDob, '');
        assert.deepEqual(ages(env), ['0', '', '']);
        for (const id of names.slice(1)) {
            assert.equal(env.fields[id] || '', '', id);
        }
    });
}

test('the checks read the session\'s DD-MM-YYYY format', () => {
    // Read as DD-MMM-YYYY, "05-12-2026" is not a date, so nothing would be refused.
    const env = load(
        { sampleCollectionDate: '06-12-2026 14:30', sampleTestingDateAtLab: '05-12-2026 09:00' },
        { dayjsFormat: 'DD-MM-YYYY' }
    );

    env.context.checkSampleTestingDate();

    assert.deepEqual(env.alerts, [MESSAGES.testedBeforeCollection]);
});

test('the checks stay global functions that pages can call', () => {
    const env = load({});
    for (const name of ['checkSampleReceivedDate', 'checkSampleReceivedAtHubDate', 'checkSampleTestingDate',
        'checkSampleDispatchDate', 'calculateAgeInMonths', 'setPickedChildAge', 'initDatePicker', 'initDateTimePicker', 'parseDate']) {
        assert.equal(typeof env.context[name], 'function', name);
    }
    // _add-samples-from-manifest-body.php reads it.
    assert.equal(vm.runInContext('dayjsDateFormat', env.context), 'DD-MMM-YYYY');
});

test('setting an earlier date clears only the later dates it now comes after', () => {
    const env = load(
        { sampleTestingDateAtLab: '08-Nov-2026 10:00', sampleTestedDateTime: '07-Nov-2026 10:00' },
        { pickerDates: { sampleTestingDateAtLab: new Date(2026, 10, 8, 10, 0), sampleTestedDateTime: new Date(2026, 10, 7, 10, 0) } }
    );

    // The receipt date moves to 7 November at 11:00.
    env.context.clearDatesBefore(new Date(2026, 10, 7, 11, 0), ['#sampleTestingDateAtLab', '#sampleTestedDateTime']);

    assert.equal(env.fields.sampleTestingDateAtLab, '08-Nov-2026 10:00');
    assert.equal(env.fields.sampleTestedDateTime, '');
});

test('a later date at the same time, an empty one, or a missing field is left alone', () => {
    const at = new Date(2026, 10, 9, 10, 0);
    const env = load({ approvedOnDateTime: '09-Nov-2026 10:00', resultDispatchedOn: '' }, { pickerDates: { approvedOnDateTime: at } });

    env.context.clearDatesBefore(new Date(2026, 10, 9, 10, 0), ['#approvedOnDateTime', '#resultDispatchedOn', '#notOnThisForm']);

    assert.equal(env.fields.approvedOnDateTime, '09-Nov-2026 10:00');
    assert.equal(env.fields.resultDispatchedOn, '');
    assert.equal('notOnThisForm' in env.fields, false);
});

test('clearing the earlier date clears nothing', () => {
    const env = load({ resultDispatchedOn: '01-Nov-2026 10:00' }, { pickerDates: { resultDispatchedOn: new Date(2026, 10, 1, 10, 0) } });

    env.context.clearDatesBefore(null, ['#resultDispatchedOn']);

    assert.equal(env.fields.resultDispatchedOn, '01-Nov-2026 10:00');
});

test('report range filters are known by either class name', () => {
    const env = load({ a: '', b: '', c: '' }, { classes: { a: ['form-control', 'daterange'], b: ['daterangefield'], c: ['form-control', 'dateTime'] } });

    assert.equal(env.context.isRangeFilter(env.context.$('#a')), true);
    assert.equal(env.context.isRangeFilter(env.context.$('#b')), true);
    assert.equal(env.context.isRangeFilter(env.context.$('#c')), false);
});

// The fields of a results form, in order, each with the calendar's date.
function resultsForm() {
    const at = (day, hour) => new Date(2026, 10, day, hour, 0);
    const env = load(
        {
            sampleCollectionDate: '06-Nov-2026 10:00', sampleReceivedDate: '07-Nov-2026 10:00',
            sampleTestingDateAtLab: '08-Nov-2026 10:00', approvedOnDateTime: '09-Nov-2026 10:00',
            resultDispatchedOn: '10-Nov-2026 10:00',
        },
        {
            pickerDates: {
                sampleCollectionDate: at(6, 10), sampleReceivedDate: at(7, 10), sampleTestingDateAtLab: at(8, 10),
                approvedOnDateTime: at(9, 10), resultDispatchedOn: at(10, 10),
            },
        }
    );
    env.ready();
    return { env, at };
}

test('changing the receipt, testing or approval date keeps the later dates that are still in order', () => {
    const { env, at } = resultsForm();

    // Each change is checked before the next one, which would write over a
    // date the previous change wrongly cleared.
    env.change('sampleReceivedDate', '07-Nov-2026 11:00', at(7, 11));
    assert.equal(env.fields.sampleTestingDateAtLab, '08-Nov-2026 10:00');
    assert.equal(env.fields.approvedOnDateTime, '09-Nov-2026 10:00');

    env.change('sampleTestingDateAtLab', '08-Nov-2026 12:00', at(8, 12));
    assert.equal(env.fields.approvedOnDateTime, '09-Nov-2026 10:00');
    assert.equal(env.fields.resultDispatchedOn, '10-Nov-2026 10:00');

    env.change('approvedOnDateTime', '09-Nov-2026 11:00', at(9, 11));
    assert.equal(env.fields.resultDispatchedOn, '10-Nov-2026 10:00');
});

test('a date moved past a later date clears that later date', () => {
    const { env, at } = resultsForm();

    env.change('approvedOnDateTime', '11-Nov-2026 10:00', at(11, 10));
    assert.equal(env.fields.resultDispatchedOn, '');

    env.change('sampleTestingDateAtLab', '12-Nov-2026 10:00', at(12, 10));
    assert.equal(env.fields.approvedOnDateTime, '');

    env.change('sampleReceivedDate', '13-Nov-2026 10:00', at(13, 10));
    assert.equal(env.fields.sampleTestingDateAtLab, '');
});

test('the dispatch date may be up to a week ahead, even on a field the dateTime class set up first', () => {
    const env = load({ sampleDispatchedDate: '' });

    env.ready();

    assert.equal(env.options.sampleDispatchedDate.maxDate, '+7d');
});

test('the next appointment date has no last day', () => {
    const env = load({ nextAppointmentDate: '' });

    env.ready();

    assert.equal(env.options.nextAppointmentDate.maxDate, null);
});

test('a saved time with seconds survives the page load and a change to an earlier date', () => {
    const env = load(
        {
            sampleCollectionDate: '05-Nov-2026 08:00:00', sampleReceivedDate: '07-Nov-2026 09:10:20',
            sampleDispatchedDate: '06-Nov-2026 14:30:15',
        },
        {
            pickerDates: {
                sampleCollectionDate: new Date(2026, 10, 5, 8, 0), sampleReceivedDate: new Date(2026, 10, 7, 9, 10),
                sampleDispatchedDate: new Date(2026, 10, 6, 14, 30),
            },
        }
    );

    env.ready();
    assert.equal(env.fields.sampleDispatchedDate, '06-Nov-2026 14:30:15');

    env.change('sampleCollectionDate', '05-Nov-2026 09:00', new Date(2026, 10, 5, 9, 0));
    assert.equal(env.fields.sampleReceivedDate, '07-Nov-2026 09:10:20');
    assert.equal(env.fields.sampleDispatchedDate, '06-Nov-2026 14:30:15');
});

test('a range filter without a marker class is known by its range picker', () => {
    const env = load({ sampleCollectionDate: '', other: '' }, { rangePickers: ['sampleCollectionDate'] });

    assert.equal(env.context.isRangeFilter(env.context.$('#sampleCollectionDate')), true);
    assert.equal(env.context.isRangeFilter(env.context.$('#other')), false);
});

test('a range filter on the collection date gets no single-date calendar or change handler', () => {
    const env = load({ sampleCollectionDate: '01-Nov-2026 to 07-Nov-2026' }, { rangePickers: ['sampleCollectionDate'] });

    env.ready();

    assert.equal((env.changeHandlers.sampleCollectionDate || []).length, 0);
});

// Date range filters (initDateRangeFilter). "Now" is 10 December 2026, so
// the November ranges below are in the past and allowed.
const NOW = new Date(2026, 11, 10, 12, 0);

function rangeFilter(value = '', { dayjsFormat = 'DD-MMM-YYYY', options = {}, callback } = {}) {
    const env = load({ sampleCollectionDate: value }, { dayjsFormat });
    env.context.initDateRangeFilter('#sampleCollectionDate', options, callback);
    return env;
}

function readRange(env, text) {
    const range = env.context.readTypedRange(text, NOW);
    if (range.start) {
        return [range.start.format('YYYY-MM-DD'), range.end.format('YYYY-MM-DD')];
    }
    // The script's objects come from another realm; compare their fields.
    return { ...range };
}

test('a typed range of two dates is read, in numbers or in the display format', () => {
    const env = load({});
    for (const text of ['01112026 to 30112026', '1/11/26 to 30/11/26', '01-Nov-2026 to 30-Nov-2026',
        '01.11.2026  TO  30.11.2026', '01112026to30112026', '01-11-2026 to 30-11-2026']) {
        assert.deepEqual(readRange(env, text), ['2026-11-01', '2026-11-30'], text);
    }
});

test('one typed date is both the start and the end of the range', () => {
    const env = load({});

    assert.deepEqual(readRange(env, '06112026'), ['2026-11-06', '2026-11-06']);
    assert.deepEqual(readRange(env, ' 06-Nov-2026 '), ['2026-11-06', '2026-11-06']);
});

test('a range typed backwards is turned around', () => {
    const env = load({});

    assert.deepEqual(readRange(env, '30112026 to 01112026'), ['2026-11-01', '2026-11-30']);
});

test('typed text that is not a date range is refused', () => {
    const env = load({});
    for (const text of ['abc', '01112026 to abc', '31022026', '01112026 to 05112026 to 10112026', 'to 01112026']) {
        assert.deepEqual(readRange(env, text), { invalid: true }, text);
    }
    assert.deepEqual(readRange(env, '   '), { empty: true });
});

test('a month typed in full is not split on its "to"', () => {
    const env = load({});

    assert.deepEqual(readRange(env, '01 October 2026 to 31 October 2026'), ['2026-10-01', '2026-10-31']);
});

test('the range filter takes the instance\'s date format, translated labels and the standard presets', () => {
    const env = rangeFilter('', { dayjsFormat: 'DD-MM-YYYY' });
    const options = env.pickers.sampleCollectionDate.options;

    assert.equal(options.locale.format, 'DD-MM-YYYY');
    assert.equal(options.locale.separator, ' to ');
    assert.equal(options.locale.cancelLabel, 'Effacer');
    assert.equal(options.locale.applyLabel, 'Appliquer');
    assert.equal(options.locale.customRangeLabel, 'Période personnalisée');
    assert.equal(options.showDropdowns, true);
    assert.equal(options.maxDate.format('YYYY-MM-DD'), moment().format('YYYY-MM-DD'));
    assert.deepEqual(Object.keys(options.ranges), [
        "Aujourd'hui", 'Hier', '7 derniers jours', 'Ce mois-ci', 'Le mois dernier', '30 derniers jours',
        '90 derniers jours', '120 derniers jours', '180 derniers jours', '12 derniers mois',
        "L'année précédente", "Depuis le début de l'année",
    ]);
    const [start, end] = options.ranges['7 derniers jours'];
    assert.equal(start.format('YYYY-MM-DD'), moment().subtract(6, 'days').format('YYYY-MM-DD'));
    assert.equal(end.format('YYYY-MM-DD'), moment().format('YYYY-MM-DD'));
});

test('a page keeps its own options and presets, but not its own format or separator', () => {
    const start = moment().subtract(28, 'days');
    const env = rangeFilter('', {
        options: {
            startDate: start,
            autoUpdateInput: false,
            alwaysShowCalendars: true,
            maxDate: false,
            presets: ['today', 'last24Months'],
            locale: { format: 'DD-MMM-YYYY', separator: ' - ', cancelLabel: 'Fermer' },
        },
        dayjsFormat: 'DD-MM-YYYY',
    });
    const options = env.pickers.sampleCollectionDate.options;

    assert.equal(options.startDate, start);
    assert.equal(options.autoUpdateInput, false);
    assert.equal(options.alwaysShowCalendars, true);
    assert.equal(options.maxDate, false);
    assert.equal('presets' in options, false);
    assert.deepEqual(Object.keys(options.ranges), ["Aujourd'hui", '24 derniers mois']);
    assert.equal(options.locale.format, 'DD-MM-YYYY');
    assert.equal(options.locale.separator, ' to ');
    assert.equal(options.locale.cancelLabel, 'Fermer');
});

test('ranges: false leaves the range filter without presets', () => {
    const env = rangeFilter('', { options: { ranges: false } });

    assert.equal('ranges' in env.pickers.sampleCollectionDate.options, false);
});

test('two typed dates are written in the display format and picked, and the page is told', () => {
    const calls = [];
    const env = rangeFilter('', { callback: (start, end) => calls.push([start.format('YYYY-MM-DD'), end.format('YYYY-MM-DD')]) });

    env.typeRange('sampleCollectionDate', '01112026 to 30112026');

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
    assert.equal(env.pickers.sampleCollectionDate.startDate.format('YYYY-MM-DD'), '2026-11-01');
    assert.equal(env.pickers.sampleCollectionDate.endDate.format('YYYY-MM-DD'), '2026-11-30');
    assert.deepEqual(calls, [['2026-11-01', '2026-11-30']]);
    assert.equal(env.element('sampleCollectionDate').classList.contains('date-entry-invalid'), false);
});

test('a typed range is read with the picker closed too, on a DD-MM-YYYY instance', () => {
    const calls = [];
    const env = rangeFilter('', { dayjsFormat: 'DD-MM-YYYY', callback: (start, end) => calls.push(end.format('YYYY-MM-DD')) });

    env.typeRange('sampleCollectionDate', '01112026 to 30112026', { pickerOpen: false });

    assert.equal(env.fields.sampleCollectionDate, '01-11-2026 to 30-11-2026');
    assert.deepEqual(calls, ['2026-11-30']);
});

test('one typed date is written as a range of that day', () => {
    const env = rangeFilter('', { options: { autoUpdateInput: false } });

    env.typeRange('sampleCollectionDate', '06112026');

    assert.equal(env.fields.sampleCollectionDate, '06-Nov-2026 to 06-Nov-2026');
});

test('typed text that is not a date stays, is flagged, and is not read by the page', () => {
    const env = rangeFilter('01-Nov-2026 to 30-Nov-2026');
    const el = env.element('sampleCollectionDate');

    env.typeRange('sampleCollectionDate', 'abc');

    assert.equal(env.fields.sampleCollectionDate, 'abc');
    assert.equal(el.classList.contains('date-entry-invalid'), true);
    assert.equal(el.title, 'range not a date');
    // What the page sends to the server: jQuery's .val() asks this hook first.
    assert.equal(env.$.valHooks.text.get(el), '');

    // Fixing it clears the flag, and the page reads the field again.
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');
    assert.equal(el.classList.contains('date-entry-invalid'), false);
    assert.equal(el.title, '');
    assert.equal(env.$.valHooks.text.get(el), undefined);
});

test('a range copied over text that is not a date clears the flag, so the page reads it', () => {
    const env = rangeFilter('');
    const el = env.element('sampleCollectionDate');
    env.typeRange('sampleCollectionDate', 'abc');

    env.context.setRangeText(env.$('#sampleCollectionDate'), '01-Nov-2026 to 30-Nov-2026');

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
    assert.equal(el.classList.contains('date-entry-invalid'), false);
    assert.equal(env.$.valHooks.text.get(el), undefined);
});

test('a saved range is shown in the instance\'s format, whichever format it was saved in', () => {
    for (const [dayjsFormat, saved, shown] of [
        ['DD-MM-YYYY', '01-Nov-2026 to 30-Nov-2026', '01-11-2026 to 30-11-2026'],
        ['DD-MM-YYYY', '01-11-2026 to 30-11-2026', '01-11-2026 to 30-11-2026'],
        ['DD-MMM-YYYY', '01-Nov-2026 to 30-Nov-2026', '01-Nov-2026 to 30-Nov-2026'],
    ]) {
        const env = rangeFilter('', { dayjsFormat });

        env.context.showSavedRange('#sampleCollectionDate', saved);

        assert.equal(env.fields.sampleCollectionDate, shown);
        // Opening and closing the picker keeps the range.
        env.pickers.sampleCollectionDate.show();
        env.pickers.sampleCollectionDate.hide();
        assert.equal(env.fields.sampleCollectionDate, shown);
    }
});

test('a saved range that neither format reads leaves the field empty', () => {
    for (const saved of ['', 'abc', '01-Nov-2026', 'Invalid date to Invalid date', '01-Nov-2026 to abc']) {
        const env = rangeFilter('12-Nov-2026 to 10-Dec-2026', { dayjsFormat: 'DD-MM-YYYY' });

        env.context.showSavedRange('#sampleCollectionDate', saved);

        assert.equal(env.fields.sampleCollectionDate, '', saved);
    }
});

test('a range typed into the future stops at today, as the calendar does', () => {
    const env = rangeFilter('');

    env.typeRange('sampleCollectionDate', '01112026 to 31122099');

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to ' + moment().format('DD-MMM-YYYY'));
});

test('emptying the field is left to the page', () => {
    const env = rangeFilter('', { options: { autoUpdateInput: false } });

    env.typeRange('sampleCollectionDate', '');

    assert.equal(env.fields.sampleCollectionDate, '');
    assert.equal(env.element('sampleCollectionDate').classList.contains('date-entry-invalid'), false);
});

// Pages leave automatic updates on, so closing the picker writes its range
// into the field. A field the user emptied must stay empty.
test('a range emptied with the keyboard stays empty when the picker closes', () => {
    const env = rangeFilter('');
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');

    env.typeRange('sampleCollectionDate', '');

    assert.equal(env.fields.sampleCollectionDate, '');
});

// A filter that held November, emptied with the keyboard and left.
function emptiedFilter() {
    const env = rangeFilter('');
    const picker = env.pickers.sampleCollectionDate;
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');
    env.typeRange('sampleCollectionDate', '');
    const pick = (start, end) => {
        picker.setStartDate(moment(start));
        picker.setEndDate(moment(end));
    };
    return { env, picker, pick };
}

test('after emptying it, closing the picker after Custom Range or the month arrows leaves the field empty', () => {
    const { env, picker } = emptiedFilter();

    // Neither moves the range the picker holds.
    picker.show();
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '');
});

test('emptying the field and clicking in the open picker before leaving keeps it empty', () => {
    const env = rangeFilter('');
    const picker = env.pickers.sampleCollectionDate;
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');

    picker.show();
    env.fields.sampleCollectionDate = '';
    env.element('sampleCollectionDate').fire('input');
    picker.container.handlers.filter(([event]) => event === 'mousedown').forEach(([, fn]) => fn({ target: {} }));
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '');
});

test('after emptying it, a start day with no end day leaves the field empty', () => {
    const { env, picker } = emptiedFilter();

    picker.show();
    picker.setStartDate(moment('2026-09-03'));
    picker.endDate = null;
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '');
});

test('emptying the field midway through picking days keeps it empty', () => {
    const env = rangeFilter('');
    const picker = env.pickers.sampleCollectionDate;
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');

    picker.show();
    picker.setStartDate(moment('2026-09-03'));
    picker.endDate = null;
    env.fields.sampleCollectionDate = '';
    env.element('sampleCollectionDate').fire('input');
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '');
});

test('after emptying it, other days picked in the calendar are written', () => {
    const { env, picker, pick } = emptiedFilter();

    picker.show();
    pick('2026-09-01', '2026-09-30');
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '01-Sep-2026 to 30-Sep-2026');
});

for (const [what, start, end, shown] of [
    ['the start', '2026-10-15', '2026-11-30', '15-Oct-2026 to 30-Nov-2026'],
    ['the end', '2026-11-01', '2026-11-20', '01-Nov-2026 to 20-Nov-2026'],
]) {
    test(`after emptying it, days that change only ${what} are written`, () => {
        const { env, picker, pick } = emptiedFilter();

        picker.show();
        pick(start, end);
        picker.hide();

        assert.equal(env.fields.sampleCollectionDate, shown);
    });
}

test('emptying the field and picking days before leaving writes the days', () => {
    const env = rangeFilter('');
    const picker = env.pickers.sampleCollectionDate;
    env.typeRange('sampleCollectionDate', '01112026 to 30112026');

    picker.show();
    env.fields.sampleCollectionDate = '';
    env.element('sampleCollectionDate').fire('input');
    picker.setStartDate(moment('2026-09-01'));
    picker.setEndDate(moment('2026-09-30'));
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '01-Sep-2026 to 30-Sep-2026');
});

test('after emptying it, the range the field had is written when the user applies it', () => {
    const { env, picker, pick } = emptiedFilter();

    // Apply, or a preset giving those days: the user chose them.
    picker.show();
    pick('2026-11-01', '2026-11-30');
    env.apply('sampleCollectionDate');

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
});

test('after emptying it and picking other days, picking the old range again is written', () => {
    const { env, picker, pick } = emptiedFilter();

    picker.show();
    pick('2026-09-01', '2026-09-30');
    picker.hide();
    // Starting a selection clears the field, as the plugin does.
    picker.show();
    env.fields.sampleCollectionDate = '';
    pick('2026-11-01', '2026-11-30');
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
});

test('a page that sets up the picker again still writes an applied range after emptying', () => {
    const { env } = emptiedFilter();
    // Setting the picker up again removes the old picker's handlers, as the
    // plugin does with .off('.daterangepicker').
    env.clearHandlers('sampleCollectionDate', 'apply.daterangepicker');
    env.context.initDateRangeFilter('#sampleCollectionDate', {});
    const picker = env.pickers.sampleCollectionDate;
    picker.setStartDate(moment('2026-11-01'));
    picker.setEndDate(moment('2026-11-30'));
    env.typeRange('sampleCollectionDate', '');
    assert.equal(env.fields.sampleCollectionDate, '', 'the new picker keeps the emptied field empty');

    picker.show();
    env.apply('sampleCollectionDate');

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
});

test('after emptying it and another tab copying a range in, the old range picked again is written', () => {
    const { env, picker, pick } = emptiedFilter();

    env.context.setRangeText(env.$('#sampleCollectionDate'), '01-Sep-2026 to 30-Sep-2026');
    picker.show();
    // Starting a selection clears the field, as the plugin does.
    env.fields.sampleCollectionDate = '';
    pick('2026-11-01', '2026-11-30');
    picker.hide();

    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
});

test('after emptying it, a typed range is written', () => {
    const { env } = emptiedFilter();

    env.typeRange('sampleCollectionDate', '05112026 to 06112026');

    assert.equal(env.fields.sampleCollectionDate, '05-Nov-2026 to 06-Nov-2026');
});

test('a field whose picker a page sets up twice reads a typed range once, into the new picker', () => {
    const first = [];
    const second = [];
    const env = rangeFilter('', { callback: () => first.push('first') });
    env.context.initDateRangeFilter('#sampleCollectionDate', {}, () => second.push('second'));

    env.typeRange('sampleCollectionDate', '01112026 to 30112026', { pickerOpen: false });

    assert.deepEqual(first, []);
    assert.deepEqual(second, ['second']);
    assert.equal(env.fields.sampleCollectionDate, '01-Nov-2026 to 30-Nov-2026');
});

test('the picker does not read half-typed text, and shows the months of the range read', () => {
    const env = rangeFilter('');
    const picker = env.pickers.sampleCollectionDate;

    assert.deepEqual(picker.bound, ['keydown.daterangepicker']);

    env.typeRange('sampleCollectionDate', '01102026 to 31102026');

    // Left as they were, the calendars would keep the month that half-typed text
    // once showed (January 1020); updateView redraws them from the new range.
    assert.equal(picker.leftCalendar.month, null);
    assert.equal(picker.rightCalendar.month, null);
});
