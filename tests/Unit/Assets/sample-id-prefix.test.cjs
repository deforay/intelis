'use strict';

/**
 * The Sample ID format and the switches in app/global-config/edit-global-config.php:
 *
 *   node --test tests/Unit/Assets/sample-id-prefix.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../app/global-config/edit-global-config.php'), 'utf8')
    .replace(/\r\n/g, '\n');
const script = ['sampleIdExample', 'showSampleIdExample', 'bindSettings', 'switchWord'].map((name) => {
    const code = page.match(new RegExp(`\\tfunction ${name}\\([\\s\\S]*?\\n\\t\\}`));
    assert.ok(code, name);
    return code[0];
}).join('\n')
    .replace(/<\?= _jsEscape\(\(\$isSts[^;]*; \?>/, '"R"')
    .replace(/<\?= _jsEscape\(_translate\("([^"]*)"\)\); \?>/g, '"$1"');
assert.doesNotMatch(script, /<\?/);

/** An element with listeners, as far as the script uses one. */
const element = (values) => ({
    listeners: {},
    addEventListener(name, run) { (this.listeners[name] ??= []).push(run); },
    fire(name) { (this.listeners[name] ?? []).forEach((run) => run()); },
    ...values,
});

function open(format, prefix, isReadOnly = false, labCode = '') {
    const box = { value: prefix, disabled: isReadOnly };
    const code = {};
    const note = {};
    const example = { querySelector: (one) => (one === 'code' ? code : note) };
    const row = element({
        querySelector: (one) => ({ '.config-sample-prefix input': box, '.config-example': example })[one],
    });
    const list = element({ value: format, disabled: isReadOnly, closest: () => row, dataset: { labCode } });
    const saved = { value: '' };
    const word = {};
    const button = element({
        checked: false,
        parentElement: { querySelector: (one) => (one === 'input[type="hidden"]' ? saved : word) },
    });
    const document = {
        querySelectorAll: (one) => ({ '.config-sample-format': [list], '.config-switch': [button] })[one],
    };
    const context = vm.createContext({ document, showTrainingText: () => {} });
    vm.runInContext(`${script}\nbindSettings();`, context);
    return { box, code, note, example, row, list, saved, word, button, context };
}

test('the example is a Sample ID as InteLIS builds it', () => {
    const { context } = open('YY', 'VL');
    const date = new Date(2027, 0, 2);
    const expected = {
        YY: 'RVL270001',
        MMYY: 'RVL01270001',
        auto: 'R012701020001',
        auto2: 'R2701VL0001',
        numeric: 'RVL0001',
        alphanumeric: 'RVL0001',
        '': '',
    };
    for (const [format, example] of Object.entries(expected)) {
        assert.equal(context.sampleIdExample(format, 'VL', date, 'R'), example, format);
    }
    assert.equal(context.sampleIdExample('MMYY', '', date, '', ''), '01270001');
    assert.equal(context.sampleIdExample('YY', 'TB', date, '', '-NMC'), 'TB27-NMC-0001');
    assert.match(open('numeric', 'TB', false, '-NMC').code.textContent, /^RTB-NMC-0001$/);
});

test('the prefix keeps its text in every format, and is closed only where the format has none', () => {
    const settings = open('MMYY', 'OWN');
    for (const format of ['auto', 'YY', 'numeric', 'auto', 'auto2', 'alphanumeric', 'MMYY']) {
        settings.list.value = format;
        settings.list.fire('change');
        assert.equal(settings.box.value, 'OWN', format);
        assert.equal(settings.box.disabled, format === 'auto', format);
        assert.equal(settings.note.textContent !== '', format.startsWith('auto'), format);
    }
});

test('the example follows the prefix, and is hidden without a format', () => {
    const settings = open('numeric', 'OWN');
    assert.equal(settings.code.textContent, 'ROWN0001');
    settings.box.value = ' NEW ';
    settings.row.fire('input');
    assert.equal(settings.code.textContent, 'RNEW0001');
    assert.equal(settings.example.hidden, false);
    assert.equal(open('', 'OWN').example.hidden, true);
});

test('nothing opens on the page that only shows the settings', () => {
    assert.equal(open('MMYY', 'OWN', true).box.disabled, true);
});

test('a switch changes its value and its word when someone uses it', () => {
    const settings = open('YY', 'VL');
    for (const [isOn, value, word] of [[true, 'yes', 'Yes'], [false, 'no', 'No']]) {
        settings.button.checked = isOn;
        settings.button.fire('change');
        assert.equal(settings.saved.value, value);
        assert.equal(settings.word.textContent, word);
    }
});

// The request forms use 0 when no length is stored. Another number here would
// become the rule at the next save, without the admin choosing it.
test('a minimum Patient ID length that is not stored shows as 0', () => {
    const fields = page.match(/\$showNumber\('\w+_min_patient_id_length'[^;]*;/g);
    assert.equal(fields.length, 7);
    for (const field of fields) {
        assert.match(field, /'forceNumeric isNumeric isRequired', '', '0'\);$/);
    }
});

test('a prefix saved empty stays empty, and only a missing one becomes the code of the test', () => {
    assert.match(page, /\$savedConfig = \$arr;\n\$arr = MiscUtility::arrayEmptyStringsToNull\(\$arr\);/);
    assert.match(page, /\$savedConfig\["\{\$prefix\}sample_code_prefix"\] \?\? \$code/);
    const codes = { '': 'VL', eid_: 'EID', cd4_: 'CD4', tb_: 'TB', hepatitis_: 'HEP', covid19_: 'C19' };
    for (const [prefix, code] of Object.entries(codes)) {
        assert.ok(page.includes(`$showSampleId('${prefix}', '${code}'`), code);
    }
});
