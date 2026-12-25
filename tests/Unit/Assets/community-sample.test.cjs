'use strict';

/**
 * updateLocationOfSample() in public/assets/js/test-specific/vl.js.php, run with Node's own
 * test runner:
 *
 *   node --test tests/Unit/Assets/community-sample.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const script = fs.readFileSync(`${root}/public/assets/js/test-specific/vl.js.php`, 'utf8');
const source = script.match(/function updateLocationOfSample[\s\S]*?\n    \}/)[0];

/** The two lists after the user picks a value in one of them. */
function pick(id, value, community = '', location = '') {
    const lists = {
        communitySample: { id: 'communitySample', value: community, disabled: false },
        locationOfSampleCollection: { id: 'locationOfSampleCollection', value: location, disabled: false },
    };
    const $ = (selector) => {
        const list = lists[selector.slice(1)];
        return {
            val(next) { if (next === undefined) { return list.value; } list.value = next; return this; },
            prop(name, on) { list[name] = on; return this; },
        };
    };
    const context = vm.createContext({ $ });
    vm.runInContext(source, context);
    lists[id].value = value;
    context.updateLocationOfSample(lists[id]);
    // As a browser does: a disabled list is not sent.
    return Object.values(lists).map((list) => (list.disabled ? 'not sent' : list.value));
}

test('each list sets the other for a community sample, and both are sent', () => {
    assert.deepEqual(pick('communitySample', 'yes'), ['yes', 'community']);
    assert.deepEqual(pick('locationOfSampleCollection', 'community'), ['yes', 'community']);
    assert.deepEqual(pick('communitySample', 'yes', '', 'facility'), ['yes', 'community']);
});

test('a correction clears only the answer that no longer fits', () => {
    assert.deepEqual(pick('communitySample', 'no', 'yes', 'community'), ['no', '']);
    assert.deepEqual(pick('locationOfSampleCollection', 'facility', 'yes', 'community'), ['', 'facility']);
});

test('other answers change nothing else', () => {
    assert.deepEqual(pick('communitySample', 'no', '', 'facility'), ['no', 'facility']);
    assert.deepEqual(pick('locationOfSampleCollection', 'unreported', 'no', ''), ['no', 'unreported']);
});

test('the add and the edit form both call it when a list changes', () => {
    for (const form of ['add', 'edit']) {
        const page = fs.readFileSync(`${root}/app/vl/requests/forms/${form}-southsudan.php`, 'utf8');
        assert.equal(page.split('onchange="updateLocationOfSample(this);"').length - 1, 2, form);
    }
});
