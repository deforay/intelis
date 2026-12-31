'use strict';

/**
 * The scroll back to the filter card after Search (public/assets/js/main.js),
 * run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/filter-panel-scroll.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js/main.js'), 'utf8');
const measure = page.match(/^ {4}function menuBarBottom\(\) \{[\s\S]*?\n {4}\}/m);
const handler = page.match(/^ {4}\$\(document\)\.on\('click', '\.filter-panel \.filter-search', function\(\) \{[\s\S]*?\n {4}\}\);/m);
assert.ok(measure, 'the menu bar measurement is found');
assert.ok(handler, 'the Search handler is found');

/**
 * Click Search on a page scrolled down 1000 pixels, with the card's top at
 * cardTop in the window. Gives back where the page scrolls to, or null.
 */
function search(cardTop, bar) {
    let click;
    let scrolledTo = null;
    const document = {
        querySelector: (selector) => (bar && selector === '.main-header .navbar'
            ? { position: bar.position, getBoundingClientRect: () => ({ bottom: bar.bottom }) }
            : null),
    };
    const panel = { 0: { getBoundingClientRect: () => ({ top: cardTop }) } };
    vm.runInContext(`${measure[0]}\n${handler[0]}`, vm.createContext({
        document,
        window: {
            scrollY: 1000,
            scrollTo: ({ top }) => { scrolledTo = top; },
            getComputedStyle: (element) => ({ position: element.position }),
        },
        $: (target) => (target === document
            ? { on: (event, selector, run) => { click = run; } }
            : { closest: () => panel }),
        toggle() {},
        body: () => ({ promise: () => ({ done: (run) => run() }) }),
    }));
    click.call({});
    return scrolledTo;
}

const BAR = { position: 'fixed', bottom: 50 };

test('a card above the window scrolls to 10 pixels below the menu bar', () => {
    assert.equal(search(-300, BAR), 1000 - 300 - 60);
});

test('a card partly behind the menu bar scrolls too', () => {
    assert.equal(search(20, BAR), 1000 + 20 - 60);
});

test('a card that is already visible does not scroll', () => {
    assert.equal(search(50, BAR), null);
    assert.equal(search(200, BAR), null);
});

test('a taller menu bar is measured, not assumed', () => {
    assert.equal(search(70, { position: 'fixed', bottom: 100 }), 1000 + 70 - 110);
});

test('without a fixed menu bar, only a card above the window scrolls', () => {
    for (const bar of [null, { position: 'static', bottom: 50 }]) {
        assert.equal(search(20, bar), null);
        assert.equal(search(-300, bar), 1000 - 300 - 10);
    }
});
