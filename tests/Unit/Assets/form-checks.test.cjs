'use strict';

/**
 * The settings of app/includes/_form-checks.php on the copy of Litmus the pages
 * load. tests/Smoke/controls.cjs checks whole forms, in a browser.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scripts = path.resolve(__dirname, '../../../public/assets/js');
const page = fs.readFileSync(path.resolve(__dirname, '../../../app/includes/_form-checks.php'), 'utf8');
const settings = page.match(/<script type="text\/javascript">([\s\S]*)<\/script>/)[1]
    .replace(/<\?= _jsTranslate\('(.*?)'\); \?>/g, '$1');

const window = { document: { readyState: 'complete', querySelectorAll: () => [], addEventListener() {} } };
window.window = window;
vm.createContext(window);
vm.runInContext(fs.readFileSync(path.join(scripts, 'litmus.legacy.min.js'), 'utf8'), window);
vm.runInContext(settings, window);

test('the settings load, and old pages find deforayValidator', () => {
    assert.ok(window.Litmus.plugins.has('intelis'));
    assert.equal(typeof window.deforayValidator.init, 'function');
});

test('a blank confirmation is compared with the password', () => {
    const match = window.Litmus.rules.get('match');
    const password = { name: 'password', value: 'secret' };
    const confirmation = { name: 'password', value: '' };
    const root = { querySelectorAll: () => [password, confirmation] };

    assert.equal(match.skipEmpty, false);
    assert.equal(match.validate('', [], { el: confirmation, root }), false);
    password.value = '';
    assert.equal(match.validate('', [], { el: confirmation, root }), true);
});

test('an email address with misplaced dots or spaces fails', () => {
    const { validate } = window.Litmus.rules.get('email');
    for (const good of ['a@b.org', 'first.last@lab.example.org', 'lab+results@example.org']) {
        assert.equal(validate(good), true, good);
    }
    for (const bad of ['a..b@example.com', '.a@example.com', 'a.@example.com', ' a@b.org', 'a@b.org ', 'a@b', 'a b@c.org']) {
        assert.equal(validate(bad), false, bad);
    }
});
