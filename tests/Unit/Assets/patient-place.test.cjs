'use strict';

/**
 * patient-place.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/patient-place.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/patient-place.js'), 'utf8');

/** A page with these lists. Each option is a value, or [value, name kept aside]. */
function page(lists) {
    const option = (each) => {
        const [value, name] = Array.isArray(each) ? each : [each, null];
        return { value, getAttribute: () => name };
    };
    const elements = {};
    for (const [selector, options] of Object.entries(lists)) {
        elements[selector] = {
            options: options.map(option), value: '', changed: [],
            add(added) { this.options.push(added); },
        };
    }
    const requests = [];
    const $ = (target) => {
        const element = typeof target === 'string' ? elements[target] : target;
        const chain = {
            val(value) {
                if (value === undefined) {
                    return element.value;
                }
                element.value = element.options.some((each) => each.value === value) ? value : null;
                return chain;
            },
            html(options) {
                element.options = options.split(',').map(option);
                element.value = '';
                return chain;
            },
            on(event, handler) { element.changed.push(handler); return chain; },
            trigger() { element.changed.forEach((handler) => handler.call(element)); return chain; },
        };
        return chain;
    };
    $.post = (url, data, done) => {
        const request = { url, data, after: [] };
        request.answer = (options) => { done(options); request.after.forEach((each) => each()); };
        request.fail = () => request.after.forEach((each) => each());
        requests.push(request);
        return { always: (each) => request.after.push(each) };
    };
    const window = {
        $, document: { querySelector: (selector) => elements[selector] },
        Option: function Option(text, value) { return option(value); },
    };
    vm.runInContext(source, vm.createContext({ window }));
    return { window, elements, requests, place: window.PatientPlace, value: (selector) => elements[selector].value };
}

test('a province is found by its name, also where the list holds its id', () => {
    const add = page({ '#patientProvince': [['', null], ['1##F', 'Facility'], ['2##H', 'Home ']] });
    add.place.chooseProvince('Home');
    assert.equal(add.value('#patientProvince'), '2##H');

    const edit = page({ '#patientProvince': ['', 'Facility', 'Home'] });
    edit.place.chooseProvince(' Home ');
    assert.equal(edit.value('#patientProvince'), 'Home');
    assert.equal(edit.elements['#patientProvince'].options.length, 3);
});

test('a province the user has no facility in is added and chosen', () => {
    const add = page({ '#patientProvince': [['', null], ['1##F', 'Facility']] });
    add.place.chooseProvince('Elsewhere');
    assert.equal(add.value('#patientProvince'), 'Elsewhere');
});

test('a patient without a province gets none', () => {
    for (const none of [null, undefined, '']) {
        const add = page({ '#patientProvince': [['', null], ['1##F', 'Facility']] });
        add.elements['#patientProvince'].value = '1##F';
        add.place.chooseProvince(none);
        assert.equal(add.value('#patientProvince'), '');
        assert.equal(add.elements['#patientProvince'].options.length, 2);
    }
});

const drc = () => {
    const form = page({
        '#patientProvince': ['', 'Home', 'Other'], '#patientZone': ['', 'Old commune'],
        '#patientDistrict': ['', 'Old zone'],
    });
    form.place.watch();
    return form;
};
const places = (form) => ['#patientProvince', '#patientZone', '#patientDistrict'].map(form.value);

test('a picked patient keeps the commune and health zone after their lists load', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    assert.deepEqual({ ...form.requests[0].data }, { pName: 'Home' });
    form.requests[0].answer(',Commune A,Commune B');
    assert.deepEqual({ ...form.requests[1].data }, { zName: 'Commune A' });
    form.requests[1].answer(',Zone B');
    assert.deepEqual(places(form), ['Home', 'Commune A', 'Zone A']);
});

test('a place missing from its list, or a list that fails to load, loses nothing', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    form.requests[0].fail();
    form.requests[1].fail();
    assert.deepEqual(places(form), ['Home', 'Commune A', 'Zone A']);
});

test('a picked patient without a commune or a province does not keep the earlier one', () => {
    const form = drc();
    form.elements['#patientZone'].value = 'Old commune';
    form.place.pick('Home', null, 'Zone A');
    form.requests[0].answer(',Commune A');
    assert.deepEqual(places(form), ['Home', '', 'Zone A']);

    form.place.pick('', null, null);
    assert.deepEqual(places(form), ['', '', '']);
});

test('the last patient picked wins when an earlier list arrives late', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    form.place.pick('Other', 'Commune B', 'Zone B');
    form.requests[1].answer(',Commune B');
    form.requests[2].answer(',Zone B');
    form.requests[0].answer(',Commune A');
    assert.deepEqual(places(form), ['Other', 'Commune B', 'Zone B']);
});

test('a province changed by hand offers its communes and chooses none', () => {
    const form = drc();
    form.elements['#patientProvince'].value = 'Other';
    form.window.$('#patientProvince').trigger('change');
    form.requests[0].answer(',Commune B');
    assert.deepEqual(places(form), ['Other', '', '']);
    assert.equal(form.requests.length, 1);
});
