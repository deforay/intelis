'use strict';

/**
 * datalist-css.min.js: which text the Enter key leaves in a result field.
 * A number that the lab typed must never turn into another result.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../../public/assets/js/datalist-css.min.js'), 'utf8');
const RESULTS = ['Target Not Detected', 'Not Detected', 'Detected below limit', 'Detected', 'Anti-C', 'Anti-c', '< 20', '< 40', '< 0.5', '< 0,5', '400', 'HPV 16', 'HPV 18', 'Invalid', 'Invalid result'];

/** Types the text in a result field, presses Enter, and returns what the field holds. */
function typeAndEnter(text) {
    const options = RESULTS.map(value => ({
        value,
        textContent: value,
        style: {},
        offsetHeight: 20,
        classes: new Set(),
        get classList() {
            return { add: name => this.classes.add(name), remove: name => this.classes.delete(name) };
        },
        setAttribute() {}
    }));
    const list = {
        style: {},
        setAttribute() {},
        addEventListener() {},
        getElementsByTagName: () => options,
        querySelector: () => options.find(option => option.classes.has('selected')) || null
    };
    const on = {};
    const field = {
        value: '',
        list,
        removeAttribute() {},
        addEventListener: (type, listener) => { on[type] = listener; },
        dispatchEvent() {}
    };
    let show;
    vm.runInNewContext(source, {
        document: { body: { addEventListener: (type, listener) => { show = listener; } } },
        Event: class {},
        setTimeout,
        clearTimeout
    });

    show({ target: field });
    field.value = text;
    on.input({ target: field });
    on.keydown({ target: field, keyCode: 13, preventDefault() {} });
    return field.value;
}

test('a number stays as typed', () => {
    for (const text of ['40', '20', '1250', '< 4', '<40', '>40', ' 40', '.5', ',5']) {
        assert.equal(typeAndEnter(text), text);
    }
});

test('an empty field stays empty', () => {
    assert.equal(typeAndEnter(''), '');
});

test('the start of a word picks the result', () => {
    assert.equal(typeAndEnter('tar'), 'Target Not Detected');
    assert.equal(typeAndEnter('hpv 16'), 'HPV 16');
});

test('a result from the list stays that result', () => {
    for (const result of RESULTS) {
        assert.equal(typeAndEnter(result), result);
    }
    assert.equal(typeAndEnter('< 40'), '< 40');
});

test('a text never picks a result that only contains it', () => {
    assert.equal(typeAndEnter('Detected'), 'Detected');
    assert.equal(typeAndEnter('detected'), 'Detected');
    assert.equal(typeAndEnter('not det'), 'Not Detected');
    assert.equal(typeAndEnter('ected'), 'ected');
});

test('Enter does not guess between two results', () => {
    assert.equal(typeAndEnter('hpv 1'), 'hpv 1');
    assert.equal(typeAndEnter('inv'), 'inv');
    assert.equal(typeAndEnter('invalid'), 'Invalid');
    assert.equal(typeAndEnter('ANTI-C'), 'ANTI-C');
});

test('a text that is not in the list stays as typed', () => {
    assert.equal(typeAndEnter('Broken'), 'Broken');
});
