'use strict';

/**
 * public/assets/js/date-entry.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/date-entry.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The script is loaded the way a page loads it: run as a plain script, with
 * jQuery and dayjs as globals, so it wraps $.fn.mask and sets
 * IntelisDateEntry. dayjs is the copy the pages load. jQuery and the calendar
 * ($.datepicker) are stand-ins that keep only what the script uses. The date
 * fields are stand-ins too. They dispatch events in the browser's order:
 * capture listeners on a field run before its other listeners, whichever was
 * added first.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const dayjs = require(path.join(root, 'public/assets/js/dayjs.min.js'));
dayjs.extend(require(path.join(root, 'public/assets/js/dayjs.customParseFormat.js')));
const source = fs.readFileSync(path.join(root, 'public/assets/js/date-entry.js'), 'utf8');

// Today, for the current year and two-digit years.
const NOW = new Date(2026, 11, 9);

class Field {
    constructor(value = '', { title = '', disabled = false, tagName = 'INPUT' } = {}) {
        this.listeners = [];
        this.tagName = tagName;
        this.value = value;
        this.defaultValue = value;
        this.title = title;
        this.disabled = disabled;
        this.attributes = {};
        const classes = new Set();
        this.classList = {
            add: (c) => classes.add(c),
            remove: (c) => classes.delete(c),
            contains: (c) => classes.has(c),
        };
    }

    get flagged() {
        return this.classList.contains('date-entry-invalid');
    }

    addEventListener(type, fn, capture = false) {
        this.listeners.push({ type, fn, capture: Boolean(capture) });
    }

    listenerCount(type) {
        return this.listeners.filter((l) => l.type === type).length;
    }

    // Node's EventTarget runs listeners on the target in the order they were
    // added. Browsers run the capture ones first, and the script relies on it.
    dispatchEvent(event) {
        let stopped = false;
        event.stopImmediatePropagation = () => { stopped = true; };
        event.preventDefault = () => { event.defaultPrevented = true; };
        const ordered = [
            ...this.listeners.filter((l) => l.capture),
            ...this.listeners.filter((l) => !l.capture),
        ];
        for (const l of ordered) {
            if (stopped) {
                break;
            }
            if (l.type === event.type) {
                l.fn.call(this, event);
            }
        }
        return !event.defaultPrevented;
    }
}

function fakeJQuery() {
    const data = new WeakMap();
    const jqHandlers = new WeakMap();
    const log = {
        keyups: 0, masks: [], hides: 0, redraws: [],
        jqChangeHandlers: (el) => (jqHandlers.get(el) || []).filter(([name]) => name === 'change').length,
    };

    function wrap(els) {
        const set = {
            length: els.length,
            each(fn) {
                for (let i = 0; i < els.length; i++) {
                    if (fn.call(els[i], i, els[i]) === false) {
                        break;
                    }
                }
                return set;
            },
            data(key, value) {
                if (value === undefined) {
                    return (data.get(els[0]) || {})[key];
                }
                for (const el of els) {
                    const d = data.get(el) || {};
                    d[key] = value;
                    data.set(el, d);
                }
                return set;
            },
            attr(key, value) {
                for (const el of els) {
                    el.attributes[key] = value;
                }
                return set;
            },
            on(event, fn) {
                for (const el of els) {
                    const list = jqHandlers.get(el) || [];
                    list.push([event, fn]);
                    jqHandlers.set(el, list);
                }
                return set;
            },
            // jQuery's own events, as the calendar sends them: the field's
            // addEventListener listeners do not see these.
            trigger(event) {
                for (const el of els) {
                    for (const [name, fn] of jqHandlers.get(el) || []) {
                        if (name === event) {
                            fn.call(el);
                        }
                    }
                }
                return set;
            },
            triggerHandler(event) {
                if (event === 'keyup') {
                    log.keyups++;
                }
                return set.trigger(event);
            },
            find() {
                return wrap(els.flatMap((el) => el.inputs || []));
            },
            mask(...args) {
                return $.fn.mask.apply(set, args);
            },
        };
        return set;
    }

    function $(x) {
        return wrap(Array.isArray(x) ? x : [x]);
    }

    // The masked-input plugin's mask, which the script wraps.
    $.fn = {
        mask(mask) {
            log.masks.push(mask);
            return this;
        },
    };

    // The parts of jQuery UI's datepicker the script reaches into.
    $.datepicker = {
        _curInst: null,
        _datepickerShowing: false,
        _getInst: (el) => el.picker,
        _get: (inst, key) => inst.settings[key],
        _updateDatepicker: (inst) => log.redraws.push(inst),
        _hideDatepicker: () => log.hides++,
        // jQuery UI gives the field's first and last day with no time, or null.
        _getMinMaxDate: (inst, which) => inst[which + 'Date'] || null,
    };

    return { $, log };
}

function picker() {
    return {
        settings: { timepicker: { timeDefined: true } },
        selectedDay: 1, currentDay: 1,
        selectedMonth: 0, currentMonth: 0, drawMonth: 0,
        selectedYear: 2020, currentYear: 2020, drawYear: 2020,
    };
}

// Load the script the way a page does: as a plain script with globals.
function load(options = { displayFormat: 'DD-MMM-YYYY', dateMask: '99-aaa-9999' }) {
    const { $, log } = fakeJQuery();
    const context = vm.createContext({ jQuery: $, $, dayjs });
    vm.runInContext(source, context);
    const api = context.IntelisDateEntry;
    assert.ok(api, 'the script sets IntelisDateEntry');
    api.configure({
        ...options,
        messages: { invalid: 'bad date', needTime: 'add the time', tooEarly: 'not before %s', tooLate: 'not after %s' },
    });
    return { api, $, log };
}

function fire(el, type, props = {}) {
    const event = { type, defaultPrevented: false, ...props };
    el.dispatchEvent(event);
    return event;
}

// Typing: the browser sets the value, then fires input.
function type(el, value) {
    el.value = value;
    fire(el, 'input');
}

// Leaving the field after typing.
function leave(el) {
    fire(el, 'change');
}

const { api } = load();
// The script's objects come from its own context, with that context's
// Object prototype, so they are copied out before a strict comparison.
const plain = (value) => JSON.parse(JSON.stringify(value));
const normalize = (raw, withTime = false, format = 'DD-MMM-YYYY') =>
    plain(api.normalize(raw, withTime, format, NOW));

test('numbers only, with or without the time', () => {
    assert.deepEqual(normalize('06112026 1430', true), { value: '06-Nov-2026 14:30' });
    assert.deepEqual(normalize('061120261430', true), { value: '06-Nov-2026 14:30' });
    assert.deepEqual(normalize('06112026'), { value: '06-Nov-2026' });
    assert.deepEqual(normalize('061126'), { value: '06-Nov-2026' });
});

test('four digits are day and month in the current year', () => {
    assert.deepEqual(normalize('0611'), { value: '06-Nov-2026' });
    assert.deepEqual(normalize('0102'), { value: '01-Feb-2026' });
});

test('separators, month names and spaces', () => {
    assert.deepEqual(normalize('6/11/26 14:30', true), { value: '06-Nov-2026 14:30' });
    assert.deepEqual(normalize('6.11.2026'), { value: '06-Nov-2026' });
    assert.deepEqual(normalize('06-Nov-2026'), { value: '06-Nov-2026' });
    assert.deepEqual(normalize('6 november 2026'), { value: '06-Nov-2026' });
    assert.deepEqual(normalize('  06112026   1430 ', true), { value: '06-Nov-2026 14:30' });
});

test('every time spelling the script lists, seconds dropped', () => {
    for (const time of ['1430', '14:30', '14.30', '14h30', '14:30:15']) {
        assert.deepEqual(normalize('06-11-2026 ' + time, true), { value: '06-Nov-2026 14:30' }, time);
    }
    assert.deepEqual(normalize('06112026 9:05', true), { value: '06-Nov-2026 09:05' });
    assert.deepEqual(normalize('06-Nov-2026T14:30', true), { value: '06-Nov-2026 14:30' });
});

test('the DD-MM-YYYY display format', () => {
    assert.deepEqual(normalize('06112026 1430', true, 'DD-MM-YYYY'), { value: '06-11-2026 14:30' });
    assert.deepEqual(normalize('06-Nov-2026', false, 'DD-MM-YYYY'), { value: '06-11-2026' });
});

test('two-digit years run up to next year, then the last century', () => {
    assert.equal(api.parse('010127', NOW).year, 2027);
    assert.equal(api.parse('010128', NOW).year, 1928);
    assert.equal(api.parse('010199', NOW).year, 1999);
    assert.equal(api.parse('010100', NOW).year, 2000);
});

test('a date that does not exist is refused', () => {
    for (const raw of ['31022026', '29022027', '00112026', '06132026', '32-01-2026', '06-Abc-2026']) {
        assert.deepEqual(normalize(raw), { error: 'invalid' }, raw);
    }
    assert.deepEqual(normalize('29022028'), { value: '29-Feb-2028' });
});

test('digit counts that are not a date are refused', () => {
    // 10 digits read the same as DDMMYYYYHH, so a run-on time after a
    // two-digit year is refused rather than guessed.
    for (const raw of ['', '   ', '6', '061', '06112', '0611202', '1011261430', '0611202614', 'abc', '06/11']) {
        assert.deepEqual(normalize(raw), { error: 'invalid' }, JSON.stringify(raw));
    }
});

test('a time that is not a time is refused', () => {
    for (const time of ['143', '2400', '1260', '25:00', '14:60', '14:3']) {
        assert.deepEqual(normalize('06112026 ' + time, true), { error: 'invalid' }, time);
    }
});

test('a date-time field needs the time, and a date field drops it', () => {
    assert.deepEqual(normalize('06112026', true), { error: 'needTime' });
    assert.deepEqual(normalize('06112026 1430', false), { value: '06-Nov-2026' });
});

// A field set up the way a page sets one up: $(el).mask(<the date mask>).
function field(env, value = '', { withTime = true, title = '' } = {}) {
    const el = new Field(value, { title });
    env.$(el).mask(withTime ? '99-aaa-9999 99:99' : '99-aaa-9999');
    return el;
}

test('leaving the field rewrites the typed value before the page sees it', () => {
    const env = load();
    const el = new Field();
    // The page's handler, added before the field is set up.
    let seenByPage = null;
    el.addEventListener('change', () => { seenByPage = el.value; });
    env.$(el).mask('99-aaa-9999 99:99');

    type(el, '06112026 1430');
    leave(el);

    assert.equal(el.value, '06-Nov-2026 14:30');
    assert.equal(seenByPage, '06-Nov-2026 14:30');
    assert.equal(el.flagged, false);
    // The calendar reads the field on keyup.
    assert.equal(env.log.keyups, 1);
});

test('a value already in the display format is left as it is', () => {
    const env = load();
    const el = field(env, '', { withTime: false });

    type(el, '06-Nov-2026');
    leave(el);

    assert.equal(el.value, '06-Nov-2026');
    assert.equal(env.log.keyups, 0);
});

test('an unreadable value is kept and flagged, and typing clears the flag', () => {
    const env = load();
    const el = field(env, '', { title: 'Sample collection date' });

    type(el, '31022026 1430');
    leave(el);

    assert.equal(el.value, '31022026 1430');
    assert.equal(el.flagged, true);
    assert.equal(el.title, 'bad date');

    type(el, '28022026 1430');

    assert.equal(el.flagged, false);
    assert.equal(el.title, 'Sample collection date');
});

test('a date-time field without the time asks for the time', () => {
    const env = load();
    const el = field(env);

    type(el, '06112026');
    leave(el);

    assert.equal(el.value, '06112026');
    assert.equal(el.title, 'add the time');
});

test('clearing the field is not an error', () => {
    const env = load();
    const el = field(env);
    type(el, '31022026 1430');
    leave(el);

    type(el, '');
    leave(el);

    assert.equal(el.flagged, false);
});

test('typing drops characters that cannot be part of a date', () => {
    const env = load();
    const el = field(env);

    type(el, '06/11#2026 14:30!');

    assert.equal(el.value, '06/112026 14:30');
});

test('Enter keeps the typed value instead of the calendar\'s day', () => {
    const env = load();
    const el = new Field();
    // The calendar's own key handler. Pages set the calendar up first.
    let calendarSawEnter = false;
    el.addEventListener('keydown', () => { calendarSawEnter = true; });
    env.$(el).mask('99-aaa-9999 99:99');

    type(el, '06112026 1430');
    const enter = fire(el, 'keydown', { key: 'Enter' });

    assert.equal(enter.defaultPrevented, true);
    assert.equal(calendarSawEnter, false);
    assert.equal(el.value, '06-Nov-2026 14:30');
    assert.equal(env.log.hides, 1);
});

test('Enter on an empty field and other keys go to the calendar', () => {
    const env = load();
    const el = field(env);
    let calendarKeys = 0;
    el.addEventListener('keydown', () => { calendarKeys++; });

    const emptyEnter = fire(el, 'keydown', { key: 'Enter' });
    type(el, '0611');
    const tab = fire(el, 'keydown', { key: 'Tab' });

    assert.equal(emptyEnter.defaultPrevented, false);
    assert.equal(tab.defaultPrevented, false);
    assert.equal(calendarKeys, 2);
    assert.equal(env.log.hides, 0);
});

test('the calendar\'s key filter never sees a key press', () => {
    // It lets through only characters of the display format, so it would
    // drop / and . on DD-MM-YYYY instances.
    const env = load();
    const el = new Field();
    let filterRan = false;
    el.addEventListener('keypress', () => { filterRan = true; });
    env.$(el).mask('99-aaa-9999 99:99');

    fire(el, 'keypress', { key: '/' });

    assert.equal(filterRan, false);
});

test('typing stops the calendar writing its old date back on close', () => {
    const env = load();
    const el = new Field();
    el.picker = picker();
    env.$(el).mask('99-aaa-9999 99:99');

    type(el, '0');

    assert.equal(el.picker.settings.timepicker.timeDefined, false);
});

test('typing moves the calendar to the typed date', () => {
    // Picking an hour writes the calendar's selected day with that hour.
    const env = load();
    const el = new Field();
    el.picker = picker();
    env.$(el).mask('99-aaa-9999 99:99');

    type(el, '06112026');

    const p = el.picker;
    assert.deepEqual(
        [p.selectedDay, p.currentDay, p.selectedMonth, p.currentMonth, p.drawMonth, p.selectedYear, p.currentYear, p.drawYear],
        [6, 6, 10, 10, 10, 2026, 2026, 2026]
    );
    // Closed, so nothing to redraw.
    assert.equal(env.log.redraws.length, 0);
});

test('an open calendar is redrawn on the typed date', () => {
    const env = load();
    const el = new Field();
    el.picker = picker();
    env.$(el).mask('99-aaa-9999 99:99');
    env.$.datepicker._curInst = el.picker;
    env.$.datepicker._datepickerShowing = true;

    type(el, '0611');
    type(el, '06');

    // Only "0611" is a date. "06" leaves the calendar where it was.
    assert.equal(env.log.redraws.length, 1);
    assert.equal(el.picker.selectedMonth, 10);
});

test('a date picked in the calendar clears a flag left from typing', () => {
    const env = load();
    const el = field(env);
    type(el, '31022026 1430');
    leave(el);

    // The calendar writes the field, then sends jQuery's change.
    el.value = '06-Nov-2026 14:00';
    env.$(el).trigger('change');

    assert.equal(el.flagged, false);
});

test('a jQuery change keeps the flag while the value is still unreadable', () => {
    const env = load();
    const el = field(env);
    type(el, '31022026 1430');
    leave(el);

    env.$(el).trigger('change');

    assert.equal(el.flagged, true);
});

test('only the session\'s date masks set up typed entry', () => {
    const env = load();
    const date = field(env, '', { withTime: false });
    const dateTime = field(env);
    const phone = new Field();
    env.$(phone).mask('999-999-9999');

    assert.equal(env.$(date).data('dateEntryWithTime'), false);
    assert.equal(env.$(dateTime).data('dateEntryWithTime'), true);
    assert.equal(env.$(date).data('dateEntry'), true);
    assert.equal(date.attributes.autocomplete, 'off');
    assert.equal(env.$(phone).data('dateEntry'), undefined);
    // The phone mask reached the masked-input plugin. The date masks did not.
    assert.deepEqual(env.log.masks, ['999-999-9999']);
});

test('a DD-MM-YYYY instance matches its own mask, not the default one', () => {
    const env = load({ displayFormat: 'DD-MM-YYYY', dateMask: '99-99-9999' });
    const el = new Field();
    env.$(el).mask('99-99-9999 99:99');
    const other = new Field();
    env.$(other).mask('99-aaa-9999');

    type(el, '6.11.2026 14:30');
    leave(el);

    assert.equal(el.value, '06-11-2026 14:30');
    assert.deepEqual(env.log.masks, ['99-aaa-9999']);
});

test('setting a field up twice adds no second set of listeners', () => {
    const env = load();
    const el = field(env);
    env.$(el).mask('99-aaa-9999 99:99');

    for (const event of ['change', 'keydown', 'keypress', 'input']) {
        assert.equal(el.listenerCount(event), 1, event);
    }
    assert.equal(env.log.jqChangeHandlers(el), 1);
});

test('only input fields are set up', () => {
    const env = load();
    const div = new Field('', { tagName: 'DIV' });
    env.$(div).mask('99-aaa-9999');

    assert.equal(env.$(div).data('dateEntry'), undefined);
});

test('the save check: a typed value that cannot be read stops the save', () => {
    const env = load();
    const el = field(env);
    type(el, '31022026 1430');

    assert.equal(env.api.problem(el), 'bad date');
    assert.equal(el.flagged, true);

    type(el, '06112026 1430');

    assert.equal(env.api.problem(el), '');
    assert.equal(el.flagged, false);
});

test('the save check reads the value now, not the flag', () => {
    const env = load();
    const el = field(env);
    type(el, '06112026 1430');
    leave(el);
    // A page script changes the value without an event.
    el.value = '06112026';

    assert.equal(env.api.problem(el), 'add the time');
});

test('the save check skips fields it must not block', () => {
    const env = load();

    // A date-only prefill in a date-time field, as some results forms send it.
    const prefilled = field(env, '06-Nov-2026');
    const empty = field(env);
    const disabled = field(env);
    type(disabled, '31022026 1430');
    leave(disabled);
    disabled.disabled = true;
    const notSetUp = new Field();
    notSetUp.value = '31022026';

    assert.equal(env.api.problem(prefilled), '');
    assert.equal(env.api.problem(empty), '');
    assert.equal(env.api.problem(disabled), '');
    assert.equal(disabled.flagged, false);
    assert.equal(env.api.problem(notSetUp), '');
});

test('the save check for a whole form names the first bad field', () => {
    const env = load();
    const good = field(env);
    const bad = field(env);
    const worse = field(env);
    type(good, '06112026 1430');
    type(bad, '06112026');
    type(worse, '31022026 1430');
    const form = { inputs: [good, bad, worse] };

    const found = env.api.firstProblem(form);

    assert.equal(found.el, bad);
    assert.equal(found.message, 'add the time');

    type(bad, '06112026 1430');
    type(worse, '28022026 1430');
    assert.equal(env.api.firstProblem(form), null);
});

// A field whose calendar offers only the days from minDate to maxDate.
function limitedField(env, { minDate = null, maxDate = null, withTime = true } = {}) {
    const el = field(env, '', { withTime });
    el.picker = { ...picker(), minDate, maxDate };
    return el;
}

test('a typed day after the calendar\'s last day is flagged with that day, and stops the save', () => {
    const env = load();
    const el = limitedField(env, { maxDate: new Date(2026, 11, 9) });

    type(el, '10122026 0900');
    leave(el);

    // Shown as read, so the user sees which day the digits gave.
    assert.equal(el.value, '10-Dec-2026 09:00');
    assert.equal(el.flagged, true);
    assert.equal(el.title, 'not after 09-Dec-2026');
    assert.equal(env.api.problem(el), 'not after 09-Dec-2026');
});

test('a typed day before the calendar\'s first day is flagged with that day', () => {
    const env = load();
    // Pages set minDate to the collection date and time.
    const el = limitedField(env, { minDate: new Date(2026, 10, 6, 14, 30) });

    type(el, '05112026 2300');
    leave(el);

    assert.equal(el.flagged, true);
    assert.equal(el.title, 'not before 06-Nov-2026');
    assert.equal(env.api.problem(el), 'not before 06-Nov-2026');
});

test('the limits are whole days, as in the calendar: the first and last day are allowed at any time', () => {
    const env = load();
    const el = limitedField(env, { minDate: new Date(2026, 10, 6, 14, 30), maxDate: new Date(2026, 11, 9) });

    for (const typed of ['06112026 0800', '09122026 2359', '20112026 1200']) {
        type(el, typed);
        leave(el);

        assert.equal(el.flagged, false, typed);
        assert.equal(env.api.problem(el), '', typed);
    }
});

test('a date field is not held to its calendar: expiry, appointment and Custom Test dates may be later', () => {
    const env = load();
    const el = limitedField(env, { maxDate: new Date(2026, 11, 9), withTime: false });

    type(el, '01012027');
    leave(el);

    assert.equal(el.value, '01-Jan-2027');
    assert.equal(el.flagged, false);
    assert.equal(env.api.problem(el), '');
});

test('a field without limits, or without a calendar, takes any date', () => {
    const env = load();
    const open = limitedField(env);
    const noCalendar = field(env);

    for (const el of [open, noCalendar]) {
        type(el, '01012040 1000');
        leave(el);

        assert.equal(el.flagged, false);
        assert.equal(env.api.problem(el), '');
    }
});

test('a day picked in range clears a flag left from typing out of range', () => {
    const env = load();
    const el = limitedField(env, { maxDate: new Date(2026, 11, 9) });
    type(el, '10122026 0900');
    leave(el);

    // The calendar writes the day, then sends a jQuery change.
    el.value = '08-Dec-2026 09:00';
    env.$(el).trigger('change');

    assert.equal(el.flagged, false);
});

test('an untouched value from the server is not held to the limits', () => {
    const env = load();
    const el = new Field('01-Jan-2030 10:00');
    env.$(el).mask('99-aaa-9999 99:99');
    el.picker = { ...picker(), maxDate: new Date(2026, 11, 9) };

    assert.equal(env.api.problem(el), '');
});

test('a range filter is never read as a single date, even when set up as one', () => {
    const env = load();
    const el = field(env);
    // The page's range picker, set up on the same field.
    env.$(el).data('daterangepicker', {});

    type(el, '01-Nov-2026 to 07-Nov-2026');
    leave(el);
    const enter = fire(el, 'keydown', { key: 'Enter' });
    const keypress = fire(el, 'keypress', { key: '1' });

    assert.equal(el.value, '01-Nov-2026 to 07-Nov-2026');
    assert.equal(el.flagged, false);
    assert.equal(env.api.problem(el), '');
    assert.equal(enter.defaultPrevented, false);
    assert.equal(keypress.defaultPrevented, false);
});
