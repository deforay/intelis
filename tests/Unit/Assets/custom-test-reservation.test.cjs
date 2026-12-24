'use strict';

/**
 * The reservation script of app/generic-tests/requests/add-request.php, run with
 * Node's own test runner:
 *
 *   node --test tests/Unit/Assets/custom-test-reservation.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = path.resolve(__dirname, '../../../app/generic-tests/requests/add-request.php');
// As the server writes it when Sample IDs are automatic.
const source = fs.readFileSync(file, 'utf8')
    .replace(/<\?php } else { \?>[\s\S]*?<\?php } \?>/g, '')
    .replace(/<\?php if [\s\S]*?\?>/g, '')
    .replace(/<\?(php|=)[\s\S]*?\?>/g, 'Please try again');
const reserve = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/reserve-sample.js'), 'utf8');

/** One function of the page, up to the closing brace at its own indent. */
function cut(name) {
    const found = source.match(new RegExp(`^     function ${name}\\([\\s\\S]*?^     }`, 'm'));
    assert.ok(found, name);
    return found[0];
}

/** The page with its two Save buttons, and a server that gives the answers in turn. Null is no answer. */
function page(answers) {
    const log = { alerts: [], posted: [], submitted: [], blocked: false };
    const fields = { '#sampleCode': '', '#saveNext': '', '#sampleCollectionDate': '25-Sep-2026' };
    // A browser compiles the onclick attribute into a handler each time it is set.
    const buttons = ['validateNow()', "validateSaveNow('next')"].map((call) => {
        const button = { disabled: false };
        button.getAttribute = () => call;
        button.setAttribute = (name, code) => { button.onclick = () => vm.runInContext(code, context); };
        button.removeAttribute = () => { button.disabled = false; };
        button.setAttribute('onclick', call);
        return button;
    });
    const $ = (selector) => ({
        each(run) { if (selector === '.btn-disabled') { buttons.forEach((button) => run.call(button)); } },
        attr(name) {
            if (selector === '.btn-disabled') { buttons.forEach((button) => { button.disabled = true; }); }
            return $(selector);
        },
        prop() { buttons.forEach((button) => { button.onclick = null; }); },
        show() {},
        serialize: () => 'testType=7',
        find: () => ({ data: () => 'MAL', attr: () => '1' }),
        val(value) {
            if (value === undefined) { return fields[selector]; }
            fields[selector] = value;
            return undefined;
        },
    });
    Object.assign($, {
        blockUI() { log.blocked = true; }, unblockUI() { log.blocked = false; }, trim: (text) => String(text).trim(),
        post(url, data, done) {
            const answer = answers.shift();
            log.posted.push(data);
            if (answer !== null) { done(answer); }
            return { fail(run) { if (answer === null) { run(); } } };
        },
    });
    const form = { submit() { log.submitted.push(fields['#saveNext']); } };
    const context = vm.createContext({
        $, crypto: globalThis.crypto, ajaxErrorMessage: (xhr, fallback) => fallback,
        alert: (text) => log.alerts.push(text), generateSampleCode() {}, flag: false,
        deforayValidator: { init: () => true }, document: { getElementById: () => form },
    });
    context.window = context;
    vm.runInContext(reserve, context);
    vm.runInContext(['saveButtonsOff', 'insertSampleCode', 'validateNow', 'validateSaveNow'].map(cut).join('\n'), context);
    return {
        log, fields,
        /** Clicks a button as a browser does: nothing happens when it has no handler. */
        click(button) { buttons[button].onclick?.(); },
        working: () => buttons.map((button) => !log.blocked && button.onclick !== null && !button.disabled),
    };
}

const SAVE = 0;
const SAVE_AND_NEXT = 1;

for (const button of [SAVE, SAVE_AND_NEXT]) {
    test(`button ${button} saves after the user corrects what the server refused`, () => {
        const { log, fields, click, working } = page(['The place is too long.\n', '42']);
        click(button);
        assert.deepEqual(log.alerts, ['The place is too long.']);
        assert.equal(fields['#sampleCollectionDate'], '25-Sep-2026');
        assert.deepEqual(working(), [true, true]);

        click(button);
        assert.deepEqual(log.submitted, [button === SAVE ? '' : 'next']);
        assert.deepEqual(working(), [false, false]);
        click(button);
        assert.equal(log.posted.length, 2, 'a second click saves nothing');
    });
}

test('Save after a refused Save and Next goes back to the list', () => {
    const { log, click } = page(['The place is too long.', '42']);
    click(SAVE_AND_NEXT);
    click(SAVE);
    assert.deepEqual(log.submitted, ['']);
});

// The server's own failure asks for the date again; without an answer the form stays as it is.
for (const [answer, date] of [['0', ''], [null, '25-Sep-2026']]) {
    test(`the answer ${answer} asks to try again, with the buttons working`, () => {
        const { log, fields, click, working } = page([answer]);
        click(SAVE);
        assert.deepEqual(log.alerts, ['Please try again']);
        assert.equal(fields['#sampleCollectionDate'], date);
        assert.deepEqual(working(), [true, true]);
    });
}

test('the test keeps its id, and its short code goes as the prefix', () => {
    const { log, click } = page(['42']);
    click(SAVE);
    const posted = new URLSearchParams(log.posted[0]);
    assert.deepEqual(posted.getAll('testType'), ['7']);
    assert.equal(posted.get('prefix'), 'MAL');
});
