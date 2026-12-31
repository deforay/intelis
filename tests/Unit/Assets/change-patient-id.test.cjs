'use strict';

/**
 * The question about a changed Patient ID (public/assets/js/main.js), run with
 * Node's own test runner:
 *
 *   node --test tests/Unit/Assets/change-patient-id.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js'), 'utf8');
const found = page.match(/^ {4}\$\('\.patientId'\)\.on\('change', function\(\) \{[\s\S]*?\n {4}\}\);/m);
assert.ok(found, 'the Patient ID handler is found');

const ENGLISH = "Change the Patient ID from '%1$s' to '%2$s'?";
// The new ID comes first here.
const REORDERED = "Mettre '%2$s' à la place de '%1$s' ?";

/** Type a new Patient ID, and give back the questions asked and the ID in the field. */
function change(from, to, { text = ENGLISH, answer = true } = {}) {
    const asked = [];
    let value = to;
    let handler;
    const field = {
        on: (event, run) => { handler = run; },
        val: (...given) => (given.length ? (value = given[0]) : value),
        remove() {},
        parent: () => ({ append() {} }),
    };
    vm.runInContext(found[0], vm.createContext({
        $: () => field,
        existingPatientId: from,
        intelisSettings: { page: { minPatientIdLength: 0 }, texts: { changePatientId: text, patientIdLength: '' } },
        confirm: (question) => { asked.push(question); return answer; },
    }));
    handler.call({});
    return { asked, value };
}

test('the question names the old and the new Patient ID', () => {
    assert.deepEqual(change('A-1', 'B-2').asked, ["Change the Patient ID from 'A-1' to 'B-2'?"]);
});

test('a translation can name the new Patient ID first', () => {
    assert.deepEqual(change('A-1', 'B-2', { text: REORDERED }).asked, ["Mettre 'B-2' à la place de 'A-1' ?"]);
});

test('an ID with special characters appears as typed', () => {
    for (const [from, to] of [['A$&1', 'B$&2'], ["A$'1", 'B$$2'], ['A%2$s', 'B%1$s']]) {
        assert.deepEqual(change(from, to).asked, [`Change the Patient ID from '${from}' to '${to}'?`]);
        assert.deepEqual(change(from, to, { text: REORDERED }).asked, [`Mettre '${to}' à la place de '${from}' ?`]);
    }
});

test('OK keeps the new Patient ID, and Cancel brings back the old one', () => {
    assert.equal(change('A-1', 'B-2').value, 'B-2');
    assert.equal(change('A-1', 'B-2', { answer: false }).value, 'A-1');
});

test('nothing is asked for a first or an unchanged Patient ID', () => {
    assert.deepEqual(change('', 'B-2').asked, []);
    assert.deepEqual(change('A-1', 'A-1').asked, []);
});
