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

/** A page with these lists. Each option is a value, or [value, name kept aside, text shown]. */
function page(lists) {
    const option = (each) => {
        const [value, name, text = value] = Array.isArray(each) ? each : [each, null];
        return { value, text, getAttribute: () => name };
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
                element.options = options.split(',').map((each) => {
                    const [value, text] = each.split('=');
                    return option([value, null, text]);
                });
                element.value = '';
                return chain;
            },
            on(event, handler) { element.changed.push(handler); return chain; },
            trigger() { element.changed.forEach((handler) => handler.call(element)); return chain; },
        };
        return chain;
    };
    const blocked = { now: false };
    $.blockUI = () => { blocked.now = true; };
    $.unblockUI = () => { blocked.now = false; };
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
    return { window, elements, requests, blocked, place: window.PatientPlace, value: (selector) => elements[selector].value };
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
    form.byHand = (selector, value) => {
        form.window.$(selector).val(value).trigger('change');
    };
    return form;
};
const places = (form) => ['#patientProvince', '#patientZone', '#patientDistrict'].map(form.value);

test('a picked patient keeps the commune and health zone after their lists load', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    const all = ['Home', 'Commune A', 'Zone A'];
    assert.deepEqual(places(form), all, 'a save before the lists load has them too');
    assert.deepEqual(form.requests.map((each) => ({ ...each.data })), [{ pName: 'Home' }, { zName: 'Commune A' }]);
    form.requests[0].answer(',Commune A,Commune B');
    assert.deepEqual(places(form), all);
    form.requests[1].answer(',Zone B');
    assert.deepEqual(places(form), all);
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
    form.requests[2].answer(',Commune B');
    form.requests[3].answer(',Zone B');
    form.requests[0].answer(',Commune A');
    form.requests[1].answer(',Zone A');
    assert.deepEqual(places(form), ['Other', 'Commune B', 'Zone B']);
});

test('a province changed by hand offers its communes and chooses none', () => {
    for (const province of ['Other', '']) {
        const form = drc();
        form.elements['#patientProvince'].value = 'Home';
        form.elements['#patientZone'].value = 'Old commune';
        form.elements['#patientDistrict'].value = 'Old zone';
        form.byHand('#patientProvince', province);
        assert.deepEqual(places(form), [province, '', '']);
        form.requests.forEach((each) => each.answer(',Commune B'));
        assert.deepEqual(places(form), [province, '', '']);
        assert.equal(form.requests.length, province === '' ? 0 : 1);
    }
});

test('a commune chosen while the lists load is not replaced by the one of the picked patient', () => {
    for (const list of [',Commune A,Old commune', ',Commune A']) {
        const form = drc();
        form.place.pick('Home', 'Commune A', 'Zone A');
        form.byHand('#patientZone', 'Old commune');
        assert.deepEqual(places(form), ['Home', 'Old commune', ''], 'the health zone was of the other commune');
        form.requests[0].answer(list);
        form.requests[1].answer(',Zone A');
        assert.deepEqual({ ...form.requests[2].data }, { zName: 'Old commune' });
        form.requests[2].answer(',Zone B');
        assert.deepEqual(places(form), ['Home', 'Old commune', '']);
        assert.deepEqual(form.elements['#patientDistrict'].options.map((each) => each.value), ['', 'Zone B']);
        assert.equal(form.requests.length, 3);
    }
});

test('a commune emptied while the lists load stays empty', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    form.byHand('#patientZone', '');
    form.requests[0].answer(',Commune A');
    form.requests[1].answer(',Zone A');
    assert.deepEqual(places(form), ['Home', '', '']);
});

test('a health zone chosen while the lists load is not replaced by the one of the picked patient', () => {
    const form = drc();
    form.place.pick('Home', 'Commune A', 'Zone A');
    form.byHand('#patientDistrict', 'Old zone');
    form.requests[0].answer(',Commune A');
    form.requests[1].answer(',Zone A');
    assert.deepEqual(places(form), ['Home', 'Commune A', 'Old zone']);
});

test('the DRC result page has no list handlers of its own', () => {
    const file = path.resolve(__dirname, '../../../app/covid-19/results/forms/update-drc-result.php');
    const result = fs.readFileSync(file, 'utf8');
    assert.match(result, /_asset\('\/assets\/js\/patient-place\.js'\)/);
    assert.match(result, /PatientPlace\.watch\(\);/);
    assert.doesNotMatch(result, /\$\("#patient(Province|Zone)"\)\.(change|on)\(/);
});

/** A Cameroon form: the province's change asks for its districts. saved is the district of the record. */
const cameroon = (saved = '') => {
    const form = page({ '#patientProvince': ['', 'Home', 'Other'], '#patientDistrict': [''] });
    form.window.$('#patientProvince').on('change', function () {
        form.place.fillDistricts(this.value, saved, '');
    });
    form.byHand = (province) => {
        form.elements['#patientProvince'].value = province;
        form.window.$('#patientProvince').trigger('change');
    };
    return form;
};
const HOME = 'facilities###,27=Alpha,28=Beta ###';
const OTHER = 'facilities###,31=Gamma###';
const district = (form) => form.value('#patientDistrict');

test('the district of a picked patient is selected when its list arrives, however late', () => {
    const form = cameroon();
    form.place.chooseProvince('Home', 28);
    assert.equal(form.requests[0].data.pName, 'Home');
    assert.equal(form.blocked.now, true);
    form.requests[0].answer(HOME);
    assert.equal(district(form), '28');
    assert.equal(form.blocked.now, false);
});

test('a district saved by its name selects the same district, or is kept', () => {
    const form = cameroon();
    form.place.chooseProvince('Home', 'BETA');
    form.requests[0].answer(HOME);
    assert.equal(district(form), '28');

    form.place.chooseProvince('Home', 'Elsewhere');
    form.requests[1].answer(HOME);
    assert.equal(district(form), 'Elsewhere');
});

test('a saved district stays when the record has no province', () => {
    const form = cameroon('27');
    form.byHand('');
    assert.equal(district(form), '27');

    form.byHand('Home');
    form.requests[0].answer(HOME);
    form.byHand('');
    assert.equal(district(form), '');
});

test('an id that is not in the list is not shown as a name', () => {
    const form = cameroon();
    form.place.chooseProvince('Home', 99);
    form.requests[0].answer(HOME);
    assert.equal(district(form), '');
    assert.equal(form.elements['#patientDistrict'].options.length, 3);
});

test('a picked patient without a district or a province does not keep the earlier district', () => {
    const form = cameroon('27');
    form.byHand('Home');
    form.requests[0].answer(HOME);
    assert.equal(district(form), '27');

    form.place.chooseProvince('Home', null);
    form.requests[1].answer(HOME);
    assert.equal(district(form), '');

    form.place.chooseProvince('', null);
    assert.equal(district(form), '');
    assert.equal(form.elements['#patientDistrict'].options.length, 1);
    assert.equal(form.blocked.now, false);
});

test('the district list of the last patient picked wins over an earlier one', () => {
    const form = cameroon();
    form.place.chooseProvince('Home', 28);
    form.place.chooseProvince('Other', 31);
    form.requests[1].answer(OTHER);
    form.requests[0].answer(HOME);
    assert.equal(district(form), '31');
    assert.equal(form.blocked.now, false);
});

test('a saved district is kept on opening, but does not follow a province changed by hand', () => {
    const form = cameroon('Elsewhere');
    form.byHand('Home');
    form.requests[0].answer(HOME);
    assert.equal(district(form), 'Elsewhere');

    form.byHand('Other');
    form.requests[1].answer(OTHER);
    assert.equal(district(form), '');
});

test('a district list that fails to load leaves no districts of another province', () => {
    const form = cameroon();
    form.byHand('Home');
    form.requests[0].answer(HOME);
    form.byHand('Other');
    form.requests[1].fail();
    assert.equal(form.elements['#patientDistrict'].options.length, 1);
    assert.equal(form.blocked.now, false);
});

test('a district list that fails to load does not lose the district of the patient', () => {
    const form = cameroon('27');
    form.byHand('Home');
    form.requests[0].fail();
    assert.equal(district(form), '27', 'the saved record');

    form.place.chooseProvince('Home', 28);
    form.requests[1].answer(HOME);
    form.place.chooseProvince('Home', 27);
    form.requests[2].fail();
    assert.equal(district(form), '27', 'the same province');
    assert.equal(form.elements['#patientDistrict'].options.length, 3);

    form.place.chooseProvince('Other', 31);
    form.requests[3].answer('');
    assert.equal(district(form), '31', 'another province');
    assert.equal(form.elements['#patientDistrict'].options.length, 2);
});

test('a district saved by name does not select its namesake in a province chosen by hand', () => {
    const form = cameroon('Alpha');
    form.byHand('Home');
    form.requests[0].answer(HOME);
    assert.equal(district(form), '27');

    form.byHand('Other');
    form.requests[1].answer('facilities###,41=Alpha###');
    assert.equal(district(form), '');
});
