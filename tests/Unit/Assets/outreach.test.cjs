'use strict';

/**
 * public/assets/js/outreach.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/outreach.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/outreach.js'), 'utf8');

/** A page with the form's fields, and a stand-in jQuery that records what each one holds. */
function page({ ticked = false, box = true, district = '12', allows = ['1'], test = '1' } = {}) {
    const items = {};
    const document = {};
    const item = (selector) => {
        items[selector] ??= { value: '', visible: true, disabled: false, required: true, handlers: {} };
        const state = items[selector];
        const self = {
            length: selector === '#outreach' && !box ? 0 : 1,
            toggle(on) { state.visible = on; return self; },
            hide() { state.visible = false; return self; },
            prop(name, on) { state[name] = on; return self; },
            toggleClass(name, on) { state.required = on; return self; },
            is: () => state.checked === true,
            on(event, handler) { state.handlers[event] = handler; return self; },
            trigger: () => self,
            html(value) {
                if (value === undefined) { return state.html; }
                state.html = value;
                state.value = '';
                return self;
            },
            filter(keep) {
                state.options = (state.options ?? []).map((value) => ({ value, drop: keep.call({ value }) }));
                return { remove() { state.options = state.options.filter((o) => !o.drop).map((o) => o.value); } };
            },
            find: () => ({ data: () => (allows.includes(items['#testType'].value) ? 'yes' : 'no') }),
            val(value) {
                if (value === undefined) { return state.value; }
                state.value = value;
                return self;
            },
        };
        return self;
    };
    const page = { ready: (run) => run(), ajaxComplete(run) { document.loaded = run; } };
    const $ = (selector) => (selector === document ? page : item(selector));
    for (const selector of ['#facilityId', '#facilityCode', '#outreachPlace', '#district', '#outreach', '#testType',
        '#province', '#district option[data-retired]']) {
        item(selector);
    }
    items['#outreach'].checked = ticked;
    items['#facilityId'].value = '11';
    items['#facilityCode'].value = 'C11';
    items['#outreachPlace'].value = 'Market';
    items['#district'].value = district;
    items['#testType'].value = test;
    items['#province'].html = 'every province';
    items['#province'].value = '1##N';

    const context = vm.createContext({ $, document });
    vm.runInContext('let provinceName = false; let loads = 0; function getFacilities() { loads++; }', context);
    vm.runInContext(source, context);
    return {
        items,
        read: (name) => vm.runInContext(name, context),
        choose(id) {
            items['#testType'].value = id;
            items['#testType'].handlers.change();
        },
        loaded: () => document.loaded(),
        tick(on) {
            items['#outreach'].checked = on;
            items['#outreach'].handlers.change();
        },
    };
}

test('a new form asks for the clinic and hides the place', () => {
    const { items } = page();
    assert.equal(items['#facilityId'].disabled, false);
    assert.equal(items['#facilityId'].required, true);
    assert.equal(items['.outreachClinic'].visible, true);
    assert.equal(items['.outreachPlace'].visible, false);
});

test('ticking drops the clinic, shows the place and lets the districts load', () => {
    const form = page();
    form.tick(true);
    assert.equal(form.items['#facilityId'].disabled, true);
    assert.equal(form.items['#facilityId'].required, false);
    assert.equal(form.items['#facilityId'].value, '');
    assert.equal(form.items['#facilityCode'].value, '');
    assert.equal(form.items['.outreachClinic'].visible, false);
    assert.equal(form.items['.outreachPlace'].visible, true);
    assert.equal(form.items['#district'].value, '12');
    assert.equal(form.read('provinceName'), true);
});

test('ticking offers every province again after a clinic narrowed the list', () => {
    const form = page();
    form.items['#province'].html = 'provinces of my clinics';
    form.items['#province'].value = '2##S';
    form.tick(true);
    assert.equal(form.items['#province'].html, 'every province');
    assert.equal(form.items['#province'].value, '2##S');
});

test('a district no longer in use is taken out for Outreach only', () => {
    const form = page();
    const retired = form.items['#district option[data-retired]'];
    retired.options = ['12', '14'];
    form.loaded();
    assert.deepEqual(retired.options, ['12', '14']);
    form.tick(true);
    // Also the district of the clinic that was chosen.
    assert.deepEqual(retired.options, []);
    retired.options = ['14'];
    form.loaded();
    assert.deepEqual(retired.options, []);
});

test('a saved Outreach sample can keep a district no longer in use', () => {
    const form = page({ ticked: true });
    const retired = form.items['#district option[data-retired]'];
    retired.options = ['12', '14'];
    form.loaded();
    assert.deepEqual(retired.options, ['12']);
});

test('unticking asks for a clinic of the chosen district again', () => {
    const form = page({ ticked: true });
    form.tick(false);
    assert.equal(form.items['#facilityId'].disabled, false);
    assert.equal(form.items['#facilityId'].required, true);
    assert.equal(form.items['#outreachPlace'].value, '');
    assert.equal(form.read('loads'), 1);
});

test('a saved Outreach sample opens with its place kept', () => {
    const { items } = page({ ticked: true });
    assert.equal(items['#facilityId'].disabled, true);
    assert.equal(items['.outreachPlace'].visible, true);
    assert.equal(items['#outreachPlace'].value, 'Market');
});

test('a form without the tick box is left alone', () => {
    const { items } = page({ box: false });
    assert.equal(items['#facilityId'].required, true);
    assert.equal(items['.outreachClinic'], undefined);
});

test('the box shows only for a test that allows Outreach', () => {
    const form = page({ test: '2' });
    assert.equal(form.items['.outreachChoice'].visible, false);
    form.choose('1');
    assert.equal(form.items['.outreachChoice'].visible, true);
});

test('choosing a test that does not allow Outreach unticks the box', () => {
    const form = page();
    form.tick(true);
    form.choose('2');
    assert.equal(form.items['#outreach'].checked, false);
    assert.equal(form.items['.outreachChoice'].visible, false);
    assert.equal(form.items['#facilityId'].required, true);
});

test('a saved Outreach sample keeps its box after its test stops allowing it', () => {
    const { items } = page({ ticked: true, allows: [] });
    assert.equal(items['.outreachChoice'].visible, true);
    assert.equal(items['#outreach'].checked, true);
});
