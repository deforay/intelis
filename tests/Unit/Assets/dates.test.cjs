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
const source = fs.readFileSync(path.join(root, 'public/assets/js/dates.js'), 'utf8');

const MESSAGES = {
    hidePresets: 'Hide presets',
    showPresets: 'Show presets',
    receivedBeforeCollection: 'received before collection',
    receivedAtHubBeforeCollection: 'at hub before collection',
    testedBeforeCollection: 'tested before collection',
};

function load(values, { dayjsFormat = 'DD-MMM-YYYY', pickerDates = {}, classes = {}, rangePickers = [] } = {}) {
    const fields = { ...values };
    const alerts = [];
    // document-ready callbacks and the change handlers dates.js registers, by field id.
    const readyCallbacks = [];
    const changeHandlers = {};
    const options = {};
    const document = {};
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
                        // jQuery UI writes its own reading of the field back,
                        // and the timepicker reads 14:30:15 as 00:00.
                        if (fields[id]) {
                            fields[id] = fields[id].replace(/ \d{2}:\d{2}(:\d{2})?$/, ' 00:00');
                        }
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
            each(fn) {
                ids.forEach((id) => fn.call({ id }));
                return set;
            },
            // A page's range picker keeps itself in the field's data.
            data(key) {
                return key === 'daterangepicker' && ids.some((id) => rangePickers.includes(id)) ? {} : undefined;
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
                });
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
        document,
        alert: (message) => alerts.push(message),
    });
    vm.runInContext(source, context);
    // The page has loaded: dates.js sets up the fields on the page.
    const ready = () => readyCallbacks.forEach((fn) => fn());
    // The user sets a field to a date: the calendar holds it, then change fires.
    const change = (id, text, date) => {
        fields[id] = text;
        pickerDates[id] = date;
        (changeHandlers[id] || []).forEach((fn) => fn.call({ id }));
    };
    return { context, fields, alerts, ready, change, options, changeHandlers };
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

test('a dispatch date on or after collection is kept', () => {
    const env = load({ sampleCollectionDate: '06-Nov-2026 14:30', sampleDispatchedDate: '07-Nov-2026 09:00' });

    env.context.checkSampleDispatchDate();

    assert.equal(env.fields.sampleDispatchedDate, '07-Nov-2026 09:00');
});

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
        'checkSampleDispatchDate', 'initDatePicker', 'initDateTimePicker', 'parseDate']) {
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
