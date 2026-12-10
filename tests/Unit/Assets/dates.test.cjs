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

function load(values, { dayjsFormat = 'DD-MMM-YYYY' } = {}) {
    const fields = { ...values };
    const alerts = [];
    const $ = (selector) => {
        const id = typeof selector === 'string' && selector.startsWith('#') ? selector.slice(1) : null;
        return {
            val(value) {
                if (value === undefined) {
                    return fields[id] ?? '';
                }
                fields[id] = value;
                return this;
            },
            ready() {},
            on() {},
        };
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
        document: {},
        alert: (message) => alerts.push(message),
    });
    vm.runInContext(source, context);
    return { context, fields, alerts };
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
