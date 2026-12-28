'use strict';

/**
 * public/assets/js/reserve-sample.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/reserve-sample.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/reserve-sample.js'), 'utf8');

/** An opened add page. Each answer is the text of a reply, or a number: the status of a failure. */
function page(answers) {
    const log = { alerts: [], posted: [], submitted: 0, previews: 0, blocked: true };
    const button = { disabled: true, hidden: true, onclick: null, attribute: 'validateNow();return false;' };
    Object.assign(button, {
        getAttribute: () => button.attribute,
        setAttribute(name, value) { button[name] = value; },
        removeAttribute() { button.disabled = false; },
    });
    const row = { value: '' };
    const saveNext = { value: 'next' };
    const $ = (selector) => ({
        each(run) { if (selector === '.btn-disabled') { run.call(button); } },
        // One form hides its Save buttons before it saves.
        show() { if (selector === '.submitButton') { button.hidden = false; } },
        val(value) { if (selector === '#saveNext') { saveNext.value = value; } },
    });
    $.unblockUI = () => { log.blocked = false; };
    $.post = (url, data, done) => {
        const answer = answers.shift();
        log.posted.push(new URLSearchParams(data));
        if (typeof answer === 'string') { done(answer); }
        return { fail(run) { if (typeof answer === 'number') { run({ status: answer }); } } };
    };
    const window = {
        $, crypto: { getRandomValues: (bytes) => globalThis.crypto.getRandomValues(bytes) },
        alert: (text) => log.alerts.push(text),
        ajaxErrorMessage: (xhr, fallback) => (xhr.status === 403 ? 'Not your lab' : fallback),
        intelisSettings: { texts: { connectionLost: 'Connection lost' } },
        generateSampleCode() { log.previews++; },
        document: { getElementById: (id) => (id === 'rowId' ? row : { submit() { log.submitted++; } }) },
    };
    vm.runInNewContext(script, { window });
    return {
        log, button, row, saveNext,
        save: (more) => window.SampleReservation.save({
            url: '/insert', data: 'a=1', formId: 'form', idField: 'rowId', message: 'Try again', ...more,
        }),
    };
}

test('a lost answer brings the buttons back, and the next try sends the same key', () => {
    const { log, button, row, saveNext, save } = page([0, '42']);
    save();
    assert.deepEqual(log.alerts, ['Connection lost'], 'the form has no fault');
    assert.equal(log.blocked, false);
    assert.equal(button.disabled, false);
    assert.equal(button.hidden, false);
    assert.equal(button.onclick, 'validateNow();return false;');
    assert.equal(saveNext.value, '', 'the next click may be Save');
    assert.equal(log.previews, 0, 'nothing is asked of a server that did not answer');

    save();
    assert.equal(row.value, '42');
    assert.equal(log.submitted, 1);
    const keys = log.posted.map((data) => data.get('reservationKey'));
    assert.match(keys[0], /^[0-9a-f]{32}$/);
    assert.equal(keys[0], keys[1]);
});

test('an error that the server reports is not called a lost connection', () => {
    for (const [status, message] of [[403, 'Not your lab'], [500, 'Try again'], [503, 'Try again']]) {
        const { log, button, save } = page([status]);
        save();
        assert.deepEqual(log.alerts, [message]);
        assert.equal(button.disabled, false);
    }
});

test('two opened pages send different keys', () => {
    const [first, second] = [page(['1']), page(['2'])];
    first.save();
    second.save();
    assert.notEqual(first.log.posted[0].get('reservationKey'), second.log.posted[0].get('reservationKey'));
});

test('a saved form leaves the buttons off', () => {
    const { log, button, save } = page(['42']);
    save();
    assert.equal(button.disabled, true);
    assert.equal(button.onclick, null);
    assert.deepEqual(log.alerts, []);
});

test('an answer with no row brings the buttons back and previews the Sample ID again', () => {
    const { log, button, save } = page(['0']);
    save();
    assert.equal(log.submitted, 0);
    assert.equal(log.previews, 1);
    assert.deepEqual(log.alerts, ['Try again']);
    assert.equal(button.disabled, false);
    assert.equal(button.hidden, false);
});

test('a page can handle that answer itself', () => {
    const { log, button, save } = page(['The place is too long.\n']);
    const refused = [];
    save({ refused: (answer) => refused.push(answer) });
    assert.deepEqual(refused, ['The place is too long.']);
    assert.deepEqual(log.alerts, []);
    assert.equal(button.disabled, false);
    assert.equal(button.hidden, false);
});

test('an ended session says nothing: the login page is opening', () => {
    for (const status of [401, 440]) {
        const { log, save } = page([status]);
        save();
        assert.deepEqual(log.alerts, []);
    }
});

// Each request add page: its folder, its file, and the field that takes the row's id.
for (const [folder, file, field] of [
    ['vl', 'add-vl-request.php', 'vlSampleId'],
    ['cd4', 'cd4-add-request.php', 'cd4SampleId'],
    ['eid', 'eid-add-request.php', 'eidSampleId'],
    ['tb', 'tb-add-request.php', 'tbSampleId'],
    ['covid-19', 'covid-19-add-request.php', 'covid19SampleId'],
    ['covid-19', 'covid-19-quick-add.php', 'covid19SampleId'],
    ['hepatitis', 'hepatitis-add-request.php', 'hepatitisSampleId'],
    ['generic-tests', 'add-request.php', 'requestSampleId'],
]) {
    test(`${folder}/${file} saves through this script`, () => {
        const source = fs.readFileSync(path.join(root, 'app', folder, 'requests', file), 'utf8');
        assert.match(source, /_asset\('\/assets\/js\/reserve-sample\.js'\)/);
        const call = source.match(/SampleReservation\.save\(\{([\s\S]*?)\}\);/);
        assert.ok(call, 'the page calls SampleReservation.save');
        assert.ok(call[1].includes(`url: '/${folder}/requests/insert-sample.php'`));
        assert.ok(call[1].includes(`idField: '${field}'`));
        assert.doesNotMatch(source, /\$\.post\([^)]*insert-sample/);
    });
}
