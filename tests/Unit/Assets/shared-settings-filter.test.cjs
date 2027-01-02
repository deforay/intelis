'use strict';

/**
 * The filter for shared settings in app/global-config/edit-global-config.php:
 *
 *   node --test tests/Unit/Assets/shared-settings-filter.test.cjs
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

/** One element of the page: its classes, and what is in it. */
class Box {
    constructor(name, classes, children = []) {
        this.name = name;
        this.parentElement = null;
        this.classes = new Set(classes.split(' ').filter(Boolean));
        this.classList = { toggle: (one, on) => (on ? this.classes.add(one) : this.classes.delete(one)) };
        this.children = children;
        children.forEach((child) => { child.parentElement = this; });
    }

    all() {
        return this.children.flatMap((child) => [child, ...child.all()]);
    }

    /** Each element here is a div. A selector has classes, "div", spaces and ">". */
    matches(selector) {
        return selector.split(',').some((one) => {
            const fits = (box, parts) => {
                const part = parts.at(-1);
                if (!(part === 'div' || box.classes.has(part.slice(1)))) {
                    return false;
                }
                const isChild = parts.at(-2) === '>';
                const rest = parts.slice(0, isChild ? -2 : -1);
                if (rest.length === 0) {
                    return true;
                }
                for (let up = box.parentElement; up; up = isChild ? null : up.parentElement) {
                    if (fits(up, rest)) {
                        return true;
                    }
                }
                return false;
            };
            return fits(this, one.trim().split(/\s+/));
        });
    }

    closest(selector) {
        return this.matches(selector) ? this : this.parentElement?.closest(selector) ?? null;
    }

    querySelectorAll(selector) {
        return this.all().filter((box) => box.matches(selector));
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }
}

const note = () => new Box('note', 'config-shared');
const setting = (name, isShared) => new Box(name, 'config-row', isShared ? [note()] : []);
const row = (...settings) => new Box('row', '', settings);

test('the filter hides each setting, group, section and part without a shared setting', () => {
    const body = new Box('body', '', [
        new Box('General', 'config-part', [
            new Box('Samples', 'panel', [row(setting('sent', true), setting('local', false))]),
            new Box('Users', 'panel', [row(setting('profile', false))]),
            new Box('Printing', 'panel', [
                // The templates: one setting, with a table of its own.
                new Box('templates', 'config-wide', [new Box('title', '', [note()]), new Box('table', '')]),
            ]),
            new Box('Connections', 'panel', [
                new Box('STS', 'config-group', [row(setting('commands', true))]),
                new Box('API', 'config-group', [row(setting('tokens', false))]),
            ]),
        ]),
        new Box('Tests', 'config-part', [new Box('EID', 'panel', [row(setting('length', false))])]),
    ]);

    const code = page.match(/\tfunction markSettingsOfThisServer\(\) \{[\s\S]*?\n\t\}/)[0];
    vm.runInNewContext(`${code}\nmarkSettingsOfThisServer();`, { document: body });

    assert.deepEqual(
        body.querySelectorAll('.config-not-shared').map((box) => box.name),
        ['local', 'Users', 'profile', 'API', 'tokens', 'Tests', 'EID', 'length']
    );
});

test('the page marks the settings after their notes are there, and the box turns the filter on and off', () => {
    assert.match(page, /\t\tmarkSharedSettings\(\);[\s\S]{0,80}\t\tmarkSettingsOfThisServer\(\);/);
    assert.match(page, /\.config-only-shared \.config-not-shared \{\s+display: none !important;/);
    assert.match(page, /const onlyShared = \$\('#onlySharedSettings'\)\.is\(':checked'\);\s+\$\('#editGlobalConfigForm'\)\.toggleClass\('config-only-shared', onlyShared\);/);
    assert.match(page, /\$\('#onlySharedSettings'\)\.on\('change', function \(\) \{\s+runSearch\(\);/);
});

test('the list marks the section at the top, and the last one at the end of the page', () => {
    const code = page.match(/\tfunction sectionAt\([\s\S]*?\n\t\}/)[0];
    const sectionAt = vm.runInNewContext(`${code}\nsectionAt;`);
    assert.equal(sectionAt([200, 600, 900], 130, false), 0);
    assert.equal(sectionAt([-400, 130, 900], 130, false), 1);
    assert.equal(sectionAt([-900, -300, 250], 130, false), 1);
    assert.equal(sectionAt([-900, -300, 250], 130, true), 2);
});
