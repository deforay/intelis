'use strict';

/**
 * Clicks and types in pop-ups, tabs, dropdowns and the other controls of
 * public/assets/js/ui-controls.js, in the text box of text-box.js, in the messages of
 * toasts.js, in the card of please-wait.js, in the calendar of date-picker.js, in image-picker.js, and in a form with the checks of _form-checks.php, on a page of its own. It needs no server and no
 * database.
 *
 *   node controls.cjs                    check ui-controls.js
 *   node controls.cjs path/to/other.js   check another script with the same markup and calls
 *
 * SMOKE_FIREFOX=<path to Firefox> runs the checks in Firefox.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('puppeteer-core');

const ASSETS = path.resolve(__dirname, '../../public/assets');
const SCRIPT = path.resolve(process.argv[2] || path.join(ASSETS, 'js/ui-controls.js'));
const CHROME = process.env.SMOKE_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const FIREFOX = process.env.SMOKE_FIREFOX;
const read = file => fs.readFileSync(path.join(ASSETS, file), 'utf8');
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

const PAGE = `
<button id="opener" data-toggle="modal" data-target="#one">Open</button> <a id="far" href="#" style="margin-left:400px">x</a>
<div class="modal fade" id="one" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-body"><input id="field"><button id="second">Second</button>
  <button id="close" data-dismiss="modal">Close</button> <input id="popUpDay"></div></div></div></div>
<div class="modal fade" id="two" tabindex="-1" data-backdrop="static" data-keyboard="false">
  <div class="modal-dialog"><div class="modal-content"><div class="modal-body"><button data-dismiss="modal">Close</button>
  </div></div></div></div>
<ul class="nav nav-tabs"><li class="active"><a id="tabA" href="#a" data-toggle="tab">A</a></li>
  <li><a id="tabB" href="#b" data-toggle="tab">B</a></li></ul>
<div class="tab-content"><div class="tab-pane active" id="a">Pane A</div><div class="tab-pane" id="b">Pane B</div></div>
<div class="dropdown" id="menu"><a id="toggle" href="#" data-toggle="dropdown">Menu</a>
  <ul class="dropdown-menu"><li><a id="item1" href="#">1</a></li><li><a id="item2" href="#">2</a></li></ul></div>
<div style="height:120px"><input id="field2"></div>
<button id="filter" data-toggle="collapse" data-target="#panel">Filter</button>
<div id="panel" class="collapse"><p style="height:80px;margin:0">Panel</p></div>
<div class="btn-group" data-toggle="buttons" id="group">
  <label class="btn btn-default active" id="left"><input type="radio" name="side" value="l" checked>L</label>
  <label class="btn btn-default" id="right"><input type="radio" name="side" value="r">R</label></div>
<div class="alert alert-info" id="alert">Text <button id="dismiss" data-dismiss="alert">x</button></div>
<div style="padding:60px 300px"><span id="tip" title="A <b>note</b>" data-placement="bottom">Hover</span>
  <input id="tipField" title="A field"></div>
<div><input id="day"> <input id="moment"> <input id="clock"></div>
<div><span id="narrow" title="A note">Narrow</span></div>
<div class="text-box" hidden><button data-command="bold">B</button><button data-command="subscript">S</button>
  <div class="text-box-text" id="noteBox" contenteditable="true"></div></div>
<textarea id="note"><p>Old <i>text</i></p><ul><li>One</li></ul></textarea>
<div><input id="code"></div>
<div><ul id="steps" style="width:200px;margin:0;padding:0;list-style:none"><li id="step-one">One</li><li id="step-two">Two</li><li id="step-three">Three</li></ul></div>
<div class="filter-panel" style="width:260px"><input id="youngest" aria-label="From"><input id="oldest" aria-label="To">
  <div class="range-slider" data-range-min="#youngest" data-range-max="#oldest" data-floor="0" data-ceiling="100"></div></div>
<div class="image-picker" id="logo"><div class="image-picker-preview thumbnail" style="width:200px;height:150px">
  <img src="data:," alt="saved"></div><span class="btn btn-default btn-file"><span class="if-empty">Select</span>
  <span class="if-chosen">Change</span><input type="file" id="logoFile"></span>
  <button type="button" class="btn btn-default if-chosen" id="logoRemove" data-image-remove>Remove</button></div>
<form id="request"><input id="sample" class="isRequired" title="Enter the sample"><input id="phone" class="isMobile">
  <input id="collected"><div id="closedPart"><input id="platform" title="Choose a platform"></div>
  <input type="password" name="password" id="pass"><input type="password" name="password" class="confirmPassword"
  title="The passwords differ"></form>`;

// The settings of _form-checks.php, without its PHP.
const FORM_CHECKS = fs.readFileSync(path.resolve(__dirname, '../../app/includes/_form-checks.php'), 'utf8')
    .match(/<script type="text\/javascript">([\s\S]*)<\/script>/)[1]
    .replace(/<\?= _jsTranslate\('(.*?)'\); \?>/g, '$1');

// Sets up a field with a calendar from 5 November to 9 December 2026, and opens it.
const openCalendar = (page, id, kind, value = '') => page.evaluate(([id, kind, value]) => {
    const field = document.getElementById(id);
    field.value = value;
    window.sent = 0;
    $(field)[kind]({ minDate: new Date(2026, 10, 5, 14, 30), maxDate: '09-Dec-2026', yearRange: '1926:2026' })
        .on('change', () => window.sent++);
    IntelisDateEntry.attach($(field), kind === 'datetimepicker');
    field.focus();
}, [id, kind, value]);

const pickDay = (page, day) => page.evaluate(text => {
    [...document.querySelectorAll('.date-picker-day')].find(e => e.textContent === text).click();
}, String(day));

const calendar = page => page.evaluate(() => {
    const box = document.querySelector('.date-picker');
    if (!box || !box.checkVisibility()) {
        return 'closed';
    }
    const [month, year] = ['month', 'year'].map(name => box.querySelector(`.date-picker-${name}`));
    const days = [...box.querySelectorAll('.date-picker-day:enabled')].map(e => e.textContent);
    return `${days[0]}-${days[days.length - 1]} ${month.selectedOptions[0].text} ${year.value}`
        + `, chosen ${box.querySelector('.chosen')?.textContent || 'none'}`;
});

const fieldValue = (page, id) => page.$eval(`#${id}`, e => e.value);

// The suggestions on the page, with the marked one in brackets.
const suggestions = page => page.$$eval('.suggestions li', all => all.filter(e => e.checkVisibility())
    .map(e => e.getAttribute('aria-selected') ? `[${e.textContent}]` : e.textContent).join(' '));

const suggestCodes = page => page.evaluate(() => {
    window.asked = [];
    window.sent = [];
    window.answer = text => ['B-1', 'B-<b>2</b>', 'C-3'].filter(code => code.includes(text));
    Suggestions.attach('#code', text => { window.asked.push(text); return window.answer(text); });
    document.getElementById('code').addEventListener('change', e => window.sent.push(e.target.value));
});

const order = page => page.$$eval('#steps li', all => all.map(e => e.id).join(' '));

const middle = (page, selector) => page.$eval(selector, e => {
    e.scrollIntoView({ block: 'center' });
    const at = e.getBoundingClientRect();
    return [at.left + at.width / 2, at.top + at.height / 2];
});

// Fills the form, then sends it. Returns the answer and the message, on the page or in an alert.
const send = (page, values) => page.evaluate(fields => {
    let message = '';
    window.alert = text => { message += `alert: ${text}`; };
    for (const [id, value] of Object.entries({ sample: 'A1', ...fields })) {
        document.getElementById(id).value = value;
    }
    const passes = deforayValidator.init({ formId: 'request' });
    const shown = [...document.querySelectorAll('.lt-message')].filter(e => e.checkVisibility());
    return [passes, message + shown.map(e => e.textContent).join(', ')];
}, values);

const RESULTS = ['Target Not Detected', 'Not Detected', 'Detected below limit', 'Detected', 'Anti-C', 'Anti-c', '< 20', '< 40', '< 0.5', '< 0,5', '.50', ',50', '400', 'HPV 16', 'HPV 18', 'Invalid', 'Invalid result'];

// Puts a result field and a list in the pop-up, and opens it.
const openResultPopUp = async page => {
    await page.addStyleTag({ content: read('css/mentat.css') + read('css/style.css') });
    await page.addScriptTag({ content: read('js/mentat.min.js') });
    await page.evaluate(results => {
        const body = document.querySelector('#one .modal-body');
        body.style.paddingBottom = '400px';  // so the lists lie over the pop-up
        body.insertAdjacentHTML('beforeend', '<input id="result" list="results"><datalist id="results"></datalist>'
            + '<select id="reason"><option value="">Choose</option><option>Clotted</option><option>Leaked</option></select>');
        document.getElementById('results').append(...results.map(text => new Option(text, text)));
        $('#result, #reason').mentat({ width: '200px' });
        window.sent = [];
        document.getElementById('result').addEventListener('change', e => window.sent.push(e.target.value));
        $('#one').modal('show');
    }, RESULTS);
    await wait(500);
};

// Whether the middle of the element is what the user sees there.
const isOnTop = (page, selector) => page.$eval(selector, e => {
    const at = e.getBoundingClientRect();
    return e.contains(document.elementFromPoint(at.left + at.width / 2, at.top + at.height / 2));
});

const checks = {
    async 'a chosen image shows in place of the saved one, and Remove empties the picker'(page) {
        const look = () => page.evaluate(() => {
            const preview = document.querySelector('#logo .image-picker-preview');
            const image = preview.querySelector('img');
            return {
                image: image && image.alt, loaded: !!image && image.naturalWidth > 0, text: preview.textContent.trim(),
                buttons: $('#logo .btn:visible').map((_, e) => e.innerText.trim()).get().join(' '),
                files: document.getElementById('logoFile').files.length,
            };
        });
        const pick = (name, type, data) => page.evaluate((fileName, fileType, content) => {
            const files = new DataTransfer();
            files.items.add(new File([Uint8Array.from(atob(content), c => c.charCodeAt(0))], fileName, { type: fileType }));
            const input = document.getElementById('logoFile');
            input.files = files.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }, name, type, data);
        const dot = 'R0lGODlhAQABAIAAAP///wAAACH5BAAAAAAALAAAAAABAAEAAAICRAEAOw==';
        assert.deepEqual(await look(), { image: 'saved', loaded: false, text: '', buttons: 'Select', files: 0 });
        const empty = { image: null, loaded: false, text: '', buttons: 'Select', files: 0 };
        await page.evaluate(() => window.clearImagePicker('#logo, #opener'));  // the second is not a picker
        assert.deepEqual(await look(), empty, 'the saved image is gone');
        assert.equal(await page.$eval('#opener', e => e.textContent), 'Open');
        await pick('dot.gif', 'image/gif', dot);
        await page.waitForFunction(() => document.querySelector('#logo img')?.naturalWidth > 0);
        assert.deepEqual(await look(), { image: 'dot.gif', loaded: true, text: '', buttons: 'Change Remove', files: 1 });
        await page.click('#logoRemove');
        assert.deepEqual(await look(), empty);
        await pick('<b>notes</b>.txt', 'text/plain', dot);
        assert.deepEqual(await look(), {
            image: null, loaded: false, text: '<b>notes</b>.txt', buttons: 'Change Remove', files: 1,
        });
        await page.evaluate(() => {
            document.getElementById('logoFile').addEventListener('click', event => {
                event.preventDefault();
                window.asked = (window.asked || 0) + 1;
            });
            window.clearImagePicker('#logo');
        });
        assert.equal((await look()).files, 0);
        await page.click('#logo .image-picker-preview');
        await page.click('#logo .btn-file');
        assert.equal(await page.evaluate(() => window.asked), 2, 'the picture and the button both ask for a file');
    },
    async 'Enter keeps a typed result, unless the text names one preset'(page) {
        await openResultPopUp(page);
        const kept = ['40', '20', '1250', '< 4', '<40', '>40', '.5', ',5', 'ected', 'hpv 1', 'inv', 'ANTI-C', 'Broken'];
        const cases = [...kept, ...RESULTS].map(text => [text, text]).concat([
            ['tar', 'Target Not Detected'], ['detected', 'Detected'], ['not det', 'Not Detected'],
            ['hpv 16', 'HPV 16'], ['invalid', 'Invalid'],
        ]);
        for (const [typed, expected] of cases) {
            await page.$eval('#result', e => { e.value = ''; e.focus(); });
            await page.keyboard.type(typed);
            await page.keyboard.press('Enter');
            await page.focus('#field');  // the browser has its own change event for a field that is left
            assert.equal(await fieldValue(page, 'result'), expected, `typed ${typed}`);
            assert.deepEqual(await page.evaluate(() => window.sent.splice(0)), [expected], `sent for ${typed}`);
        }
        await page.$eval('#result', e => { e.value = '4'; e.focus(); });
        await page.keyboard.press('Backspace');
        assert.ok(await isOnTop(page, '.mentat-row'), 'the list is open');
        await page.keyboard.press('Enter');
        assert.equal(await fieldValue(page, 'result'), '');
    },
    async 'a list opens above its pop-up'(page) {
        await openResultPopUp(page);
        await page.evaluate(() => $('#reason').mentat('open'));
        await wait(100);
        assert.ok(await isOnTop(page, '.select2-results__option:last-child'), 'dropdown');
        await page.evaluate(() => $('#reason').mentat('close'));
        await page.focus('#result');
        await page.keyboard.type('tar');
        assert.ok(await isOnTop(page, '.mentat-row:last-child'), 'editable box');
    },
    'select all ticks every row of a list with checkboxes, by mouse and by keyboard': async page => {
        await page.addStyleTag({ content: read('css/mentat.css') + read('css/style.css') });
        await page.addScriptTag({ content: read('js/mentat.min.js') });
        await page.evaluate(() => {
            document.body.innerHTML = '<select id="labs" multiple><option value="1">One</option> <option value="2">Two</option></select>';
            window.changes = 0;
            $('#labs').mentat({ width: '300px', checkboxes: true, selectAll: true }).on('change', () => { window.changes++; });
        });
        const state = () => page.evaluate(() => [$('#labs').val().join(), window.changes].join(' / '));
        const isAllTicked = () => page.$eval('.mentat-select-all', row => row.classList.contains('select2-results__option--selected'));
        await page.click('.select2-selection');
        await wait(150);
        await page.click('.mentat-select-all');
        assert.equal(await state(), '1,2 / 1');
        assert.equal(await isAllTicked(), true);
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        assert.equal(await state(), '2 / 2', 'one row off');
        assert.equal(await isAllTicked(), false);
        await page.click('.mentat-select-all');
        await page.click('.mentat-select-all');
        assert.equal(await state(), ' / 4', 'the second click clears every row');
        assert.equal(await isAllTicked(), false);
    },
    async 'a form stops at a blank required field with its own message'(page) {
        assert.deepEqual(await send(page, { sample: '' }), [false, 'Enter the sample']);
        assert.deepEqual(await send(page, { sample: '   ' }), [false, 'Enter the sample']);
        assert.deepEqual(await send(page, {}), [true, '']);
    },
    async 'a form shows all its messages, and one alert when none can be seen'(page) {
        await page.evaluate(() => {
            const original = deforayValidator.validate;
            deforayValidator.validate = function () { return original.apply(this, arguments); };
            document.getElementById('platform').classList.add('isRequired');
        });
        assert.deepEqual(await send(page, { sample: '' }), [false, 'Enter the sample, Choose a platform']);
        const under = await page.$$eval('.lt-message', all => all.map(e => e.previousElementSibling.id));
        assert.deepEqual(under, ['sample', 'platform']);
        await page.evaluate(() => { document.getElementById('closedPart').hidden = true; });
        assert.deepEqual(await send(page, { sample: '' }), [false, 'Enter the sample']);
        assert.deepEqual(await send(page, {}), [false, 'alert: Choose a platform']);
        await page.evaluate(() => {
            document.getElementById('closedPart').hidden = false;
            document.getElementById('closedPart').style.visibility = 'hidden';
        });
        assert.match((await send(page, {}))[1], /^alert: Choose a platform/);
        await page.evaluate(() => { document.getElementById('closedPart').hidden = true; });
        // A choice that starts on the screen and ends in the closed part: its message is there too.
        await page.evaluate(() => {
            document.getElementById('platform').classList.remove('isRequired');
            const radio = '<input type="radio" name="choice" class="isRequired" title="Make a choice">';
            document.getElementById('sample').insertAdjacentHTML('beforebegin', radio);
            document.getElementById('closedPart').insertAdjacentHTML('beforeend', radio);
        });
        assert.deepEqual(await send(page, {}), [false, 'alert: Make a choice']);
    },
    async 'another page opens in a pop-up, and closes itself at once'(page) {
        await page.focus('#field2');
        await page.evaluate(() => showModal('data:text/html,<p>Patients</p>', 900, 520));
        await wait(450);
        const box = await page.$eval('#dFrame', e => {
            const { width, height, left, right } = e.getBoundingClientRect();
            return [width, height, Math.round(left + right - document.documentElement.clientWidth)];
        });
        assert.deepEqual(box, [898, 518, 0]);
        const scrolling = () => page.evaluate(() => getComputedStyle(document.body).overflowY);
        assert.equal(await scrolling(), 'hidden');
        assert.equal(await page.$eval('#dFrame', e => e.title), 'Details');
        // Opened again while it fades out, it shows the new page.
        await page.keyboard.press('Escape');
        await page.evaluate(() => showModal('data:text/html,<p>Again</p>', 900, 520));
        await wait(450);
        assert.equal(await page.$eval('#dFrame', e => e.getAttribute('src')), 'data:text/html,<p>Again</p>');
        await page.keyboard.press('Escape');
        await wait(450);
        assert.notEqual(await scrolling(), 'hidden');
        assert.equal(await page.$eval('#dDiv', e => e.checkVisibility()), false);
        assert.equal(await page.$eval('#dFrame', e => e.getAttribute('src')), '');
        // The Support page takes a picture of the page right after closeModal().
        const after = await page.evaluate(() => {
            showModal('data:text/html,<p>Support</p>', 5000, 5000);
            const { width, height } = document.getElementById('dFrame').getBoundingClientRect();
            const fits = width < innerWidth && height < innerHeight;
            closeModal();
            closeModal();
            return [fits, document.getElementById('dDiv').checkVisibility(),
                document.querySelectorAll('.modal-backdrop').length,
                document.querySelectorAll('#dDiv').length, document.activeElement.id];
        });
        assert.deepEqual(after, [true, false, 0, 1, 'field2']);
    },
    async 'a toast shows text, never markup, and goes away'(page) {
        const shown = await page.evaluate(() => {
            toast.error('<img src=x onerror=alert(1)>', '<b>Title</b>', 600);
            toast.info($('<em>Note</em>'));
            toast.success(null);
            return [...document.querySelectorAll('.toast')].map(e => [
                e.className, e.querySelector('.toast-title').textContent, e.querySelector('.toast-body').innerHTML
            ]);
        });
        assert.deepEqual(shown, [
            ['toast error in', '<b>Title</b>', '&lt;img src=x onerror=alert(1)&gt;'],
            ['toast info in', 'Info', '<em>Note</em>'],
            ['toast success in', 'Success', '']
        ]);
        await page.evaluate(() => document.querySelector('.toast.info .toast-close').click());
        await wait(1100);
        assert.deepEqual(await page.$$eval('.toast', all => all.map(e => e.className)), ['toast success in']);
    },
    async 'a calendar offers the days in its limits, and a picked day closes it'(page) {
        await openCalendar(page, 'day', 'datepicker');
        assert.equal(await calendar(page), '1-9 Dec 2026, chosen none');
        await page.click('.date-picker-previous');
        assert.equal(await calendar(page), '5-30 Nov 2026, chosen none');
        assert.equal(await page.$eval('.date-picker-previous', e => e.disabled), true);
        await pickDay(page, 6);
        assert.deepEqual([await fieldValue(page, 'day'), await calendar(page)], ['06-Nov-2026', 'closed']);
        assert.equal(await page.evaluate(() => window.sent), 1);
        await page.click('#day');  // the field still has the focus
        assert.equal(await calendar(page), '5-30 Nov 2026, chosen 6');
        await page.click('#far');
        assert.equal(await calendar(page), 'closed');
    },
    async 'a date-time calendar stays open for the hour and the minute'(page) {
        await openCalendar(page, 'moment', 'datetimepicker');
        await pickDay(page, 3);
        assert.equal(await fieldValue(page, 'moment'), '03-Dec-2026 00:00');
        await page.select('.date-picker-hour', '14');
        await page.select('.date-picker-minute', '5');
        assert.equal(await fieldValue(page, 'moment'), '03-Dec-2026 14:05');
        await pickDay(page, 4);
        assert.equal(await fieldValue(page, 'moment'), '04-Dec-2026 14:05');
        assert.equal(await page.evaluate(() => window.sent), 4);
        await page.click('.date-picker-buttons button:last-child');
        assert.equal(await calendar(page), 'closed');
        const read = await page.evaluate(() => $('#moment').datetimepicker('getDate').getTime());
        assert.equal(read, await page.evaluate(() => new Date(2026, 11, 4, 14, 5).getTime()));
    },
    async 'another day keeps the hour and the minute of a time saved with seconds'(page) {
        await openCalendar(page, 'moment', 'datetimepicker', '03-Dec-2026 09:20:15');
        await pickDay(page, 4);
        assert.equal(await fieldValue(page, 'moment'), '04-Dec-2026 09:20');
        // With the minutes deleted, the day on the screen counts.
        await page.focus('#moment');
        await page.keyboard.press('End');
        await page.keyboard.press('Backspace');
        await page.keyboard.press('Backspace');
        await page.select('.date-picker-minute', '45');
        assert.equal(await fieldValue(page, 'moment'), '04-Dec-2026 09:45');
    },
    async 'the calendar follows typed numbers, and an hour keeps the typed day'(page) {
        await openCalendar(page, 'moment', 'datetimepicker', '03-Dec-2026 08:00');
        await page.$eval('#moment', e => e.select());
        await page.keyboard.type('06112026');
        assert.equal(await calendar(page), '5-30 Nov 2026, chosen 6');
        await page.select('.date-picker-hour', '14');
        assert.equal(await fieldValue(page, 'moment'), '06-Nov-2026 14:00');
        await page.click('#moment');
        await page.$eval('#moment', e => e.select());
        await page.keyboard.type('07112026 0915');
        await page.keyboard.press('Enter');
        assert.deepEqual([await fieldValue(page, 'moment'), await calendar(page)], ['07-Nov-2026 09:15', 'closed']);
    },
    async 'the keyboard moves in the calendar, and Escape closes only the calendar'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await openCalendar(page, 'popUpDay', 'datepicker', '08-Dec-2026');
        for (const key of ['ArrowDown', 'ArrowRight', 'ArrowDown', 'ArrowUp', 'PageUp']) {
            await page.keyboard.press(key);
        }
        // 8, 9, still 9 (the last day), 2, 2 November becomes 5 (the first day)
        assert.equal(await calendar(page), '5-30 Nov 2026, chosen none');
        assert.equal(await page.evaluate(() => document.activeElement.textContent), '5');
        await page.keyboard.press('Enter');
        assert.deepEqual([await fieldValue(page, 'popUpDay'), await calendar(page)], ['05-Nov-2026', 'closed']);
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Escape');
        assert.equal(await calendar(page), 'closed');
        const now = await state();
        assert.deepEqual([now.open, now.focus], [['one'], 'popUpDay']);
    },
    async 'calls from the page: limits keep the text, setDate stays in them, a time alone'(page) {
        const values = await page.evaluate(() => {
            const field = $('#moment').val('06-Nov-2026 14:30:15').datetimepicker({ maxDate: 'Today' });
            const seen = [];
            const note = () => seen.push(field.val());
            field.datetimepicker('option', 'minDate', new Date(2026, 10, 5, 9, 0));
            note();
            field.datetimepicker({ minDate: null }).datetimepicker('setDate', new Date(2026, 10, 1, 9, 0));
            note();
            field.datetimepicker('setDate', new Date(null));
            note();
            seen.push(field.datetimepicker('getDate'), $('#far').datepicker('getDate'));
            const last = offset => IntelisDatePicker.limits($('#day').datepicker({}).datepicker('option', 'maxDate', offset)[0]).max;
            const today = new Date();
            const day = (y, m, d) => new Date(today.getFullYear() + y, today.getMonth() + m, today.getDate() + d).getTime();
            seen.push(last('Today').getTime() === day(0, 0, 0), last('+7d').getTime() === day(0, 0, 7),
                last(0).getTime() === day(0, 0, 0), last('-1y').getFullYear() === today.getFullYear() - 1, last(null));
            $('#clock').timepicker().trigger('focus');
            return seen;
        });
        assert.deepEqual(values, ['06-Nov-2026 14:30:15', '05-Nov-2026 09:00', '', null, null, true, true, true, true, null]);
        await page.select('.date-picker-hour', '7');
        assert.equal(await fieldValue(page, 'clock'), '07:00');
        // Typed while the lists are open
        await page.$eval('#clock', e => { e.value = '14:30'; });
        await page.select('.date-picker-minute', '45');
        assert.equal(await fieldValue(page, 'clock'), '14:45');
        assert.equal((await page.$$('.date-picker-day')).length, 0);
    },
    async 'the calendar has the language of the page, the field has English months'(page) {
        await page.evaluate(() => { document.documentElement.lang = 'fr_FR'; });
        await openCalendar(page, 'day', 'datepicker');
        assert.equal(await calendar(page), '1-9 d\u00e9c. 2026, chosen none');
        await pickDay(page, 2);
        assert.equal(await fieldValue(page, 'day'), '02-Dec-2026');
    },
    async 'a form stops at a typed date that cannot be read'(page) {
        await page.evaluate(() => {
            window.IntelisDateEntry = { problem: field => (field.value === '99' ? 'Bad date' : '') };
        });
        assert.deepEqual(await send(page, { collected: '99' }), [false, 'Bad date']);
        assert.deepEqual(await send(page, { collected: '01' }), [true, '']);
    },
    async 'a form runs the checks that wrap deforayValidator.validate'(page) {
        await page.evaluate(() => {
            const original = deforayValidator.validate;
            deforayValidator.validate = function () {
                document.getElementById('platform').classList.add('isRequired');
                return original.apply(this, arguments);
            };
        });
        assert.deepEqual(await send(page, {}), [false, 'Choose a platform']);
        assert.deepEqual(await send(page, { platform: 'x' }), [true, '']);
    },
    async 'a new password needs its confirmation, and a phone field takes any text'(page) {
        assert.deepEqual(await send(page, { pass: 'secret' }), [false, 'The passwords differ']);
        assert.deepEqual(await send(page, { pass: '', phone: 'ask the nurse' }), [true, '']);
    },
    async 'a button opens a pop-up, and Close shuts it'(page, state) {
        await page.click('#opener');
        await wait(450);
        let now = await state();
        assert.deepEqual(now.open, ['one']);
        assert.equal(now.backdrops, 1);
        assert.equal(now.locked, true);
        assert.equal(now.focus, 'one');
        await page.click('#close');
        await wait(600);
        now = await state();
        assert.deepEqual([now.open, now.backdrops, now.locked, now.focus], [[], 0, false, 'opener']);
        assert.deepEqual(now.events, ['show one', 'shown one', 'hide one', 'hidden one']);
    },
    async 'Escape, and a click beside it, close a pop-up'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.keyboard.press('Escape');
        await wait(600);
        assert.deepEqual((await state()).open, []);
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.mouse.click(20, 500);
        await wait(600);
        assert.deepEqual((await state()).open, []);
    },
    async 'a fixed pop-up stays open'(page, state) {
        await page.evaluate(() => $('#two').modal('show'));
        await wait(450);
        await page.keyboard.press('Escape');
        await page.mouse.click(20, 500);
        await wait(600);
        assert.deepEqual((await state()).open, ['two']);
    },
    async 'selecting text out of a pop-up leaves it open'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        const box = await (await page.$('#field')).boundingBox();
        await page.mouse.move(box.x + 5, box.y + 5);
        await page.mouse.down();
        await page.mouse.move(20, 500);
        await page.mouse.up();
        await wait(600);
        assert.deepEqual((await state()).open, ['one']);
    },
    async 'the page can stop a pop-up from opening and closing'(page, state) {
        await page.evaluate(() => $('#one').one('show.bs.modal', e => e.preventDefault()).modal('show'));
        await wait(450);
        assert.deepEqual((await state()).open, []);
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.evaluate(() => $('#one').one('hide.bs.modal', e => e.preventDefault()).modal('hide'));
        await wait(600);
        assert.deepEqual((await state()).open, ['one']);
    },
    async 'the keyboard stays in the pop-up'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.evaluate(() => document.getElementById('far').focus());
        assert.equal((await state()).focus, 'one');
    },
    async 'a second pop-up opens on top, and closes first'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.evaluate(() => $('#two').modal('show'));
        await wait(450);
        assert.deepEqual((await state()).open, ['one', 'two']);
        await page.evaluate(() => $('#two').modal('hide'));
        await wait(600);
        const now = await state();
        assert.deepEqual([now.open, now.backdrops], [['one'], 1]);
    },
    async 'the pop-up opened last is on top, also when it comes first in the page'(page, state) {
        await page.evaluate(() => $('#two').modal('show'));
        await wait(450);
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.click('#close');  // a real click, so only when nothing covers it
        await wait(600);
        assert.deepEqual((await state()).open, ['two']);
        await page.click('#two button');
        await wait(600);
        const now = await state();
        assert.deepEqual([now.open, now.backdrops, now.locked], [[], 0, false]);
    },
    async 'a pop-up opened again while it closes leaves nothing behind'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.evaluate(() => $('#one').modal('hide'));
        await wait(100);
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        let now = await state();
        assert.deepEqual([now.open, now.backdrops, now.locked], [['one'], 1, true]);
        await page.click('#close');
        await wait(600);
        now = await state();
        assert.deepEqual([now.open, now.backdrops, now.locked], [[], 0, false]);
    },
    async 'one pop-up opens as another closes'(page, state) {
        await page.evaluate(() => $('#one').modal('show'));
        await wait(450);
        await page.evaluate(() => $('#one').one('hidden.bs.modal', () => $('#two').modal('show')).modal('hide'));
        await wait(1000);
        const now = await state();
        assert.deepEqual([now.open, now.backdrops, now.locked], [['two'], 1, true]);
    },
    async 'tabs'(page, state) {
        await page.click('#tabB');
        await wait(250);
        assert.deepEqual((await state()).panes, ['b']);
        await page.click('#tabB');
        await page.evaluate(() => $('#tabA').tab('show'));
        await wait(250);
        const now = await state();
        assert.deepEqual(now.panes, ['a']);
        assert.deepEqual(now.events, ['shown tabB', 'shown tabA']);
    },
    async 'a dropdown'(page, state) {
        await page.click('#toggle');
        assert.equal((await state()).menu, true);
        await page.keyboard.press('ArrowDown');
        assert.equal((await state()).focus, 'item1');
        await page.keyboard.press('ArrowDown');
        assert.equal((await state()).focus, 'item2');
        await page.keyboard.press('Escape');
        let now = await state();
        assert.deepEqual([now.menu, now.focus], [false, 'toggle']);
        assert.deepEqual(now.events, ['shown menu by toggle', 'hidden menu by toggle']);
        await page.click('#toggle');
        await page.click('#far');
        now = await state();
        assert.equal(now.menu, false);
        await page.click('#toggle');
        await page.click('#toggle');
        assert.equal((await state()).menu, false);
    },
    async 'the keyboard opens a dropdown'(page, state) {
        for (const key of ['ArrowDown', 'ArrowUp', 'Space']) {
            await page.focus('#toggle');
            await page.keyboard.press(key);
            assert.equal((await state()).menu, true, key);
            await page.keyboard.press('ArrowDown');
            assert.equal((await state()).focus, 'item1');
            await page.keyboard.press('Escape');
            assert.equal((await state()).menu, false);
        }
    },
    async 'a section opens and closes'(page, state) {
        await page.evaluate(() => $('#filter').trigger('click').trigger('click'));  // the second, while it moves, is ignored
        await wait(550);
        let now = await state();
        assert.deepEqual([now.panel, now.panelClass], [80, 'collapse in']);
        await page.click('#filter');
        await wait(550);
        now = await state();
        assert.deepEqual([now.panel, now.panelClass], [0, 'collapse']);
        assert.deepEqual(now.events, ['shown panel', 'hidden panel']);
    },
    async 'buttons that are a choice'(page, state) {
        await page.click('#right');
        const now = await state();
        assert.deepEqual([now.pressed, now.side, now.changes], [['right'], 'r', 1]);
    },
    async 'an alert closes'(page, state) {
        await page.click('#dismiss');
        assert.equal((await state()).alert, false);
    },
    async 'a text box keeps saved text, and saves what is typed'(page) {
        const saved = () => page.$eval('#note', note => note.value.replace(/\u00a0|&nbsp;/g, ' '));
        const old = '<p>Old <i>text</i></p><ul><li>One</li></ul>';
        assert.deepEqual([await saved(), await page.$eval('#noteBox', box => box.innerHTML)], [old, old]);
        await page.evaluate(() => {
            document.getElementById('noteBox').innerHTML = '<p><br></p>';
            document.getElementById('noteBox').focus();
        });
        await page.click('[data-command="bold"]');
        await page.keyboard.type('Log');
        await page.click('[data-command="bold"]');
        await page.keyboard.type(' of ');
        await page.click('[data-command="subscript"]');
        await page.keyboard.type('10');
        await page.click('[data-command="subscript"]');
        await page.keyboard.type(' is');
        await page.keyboard.press('Enter');
        await page.keyboard.type('a < b');
        assert.equal(await saved(), '<p><b>Log</b> of <sub>10</sub> is</p><p>a &lt; b</p>');
        const stopped = await page.evaluate(() => {
            const event = new Event('paste', { bubbles: true, cancelable: true });
            const content = { 'text/plain': ' pasted', 'text/html': '<h1>pasted</h1>' };
            event.clipboardData = { getData: type => content[type] };
            document.getElementById('noteBox').dispatchEvent(event);
            return event.defaultPrevented;
        });
        assert.equal(stopped, true, 'the browser must not paste it a second time');
        assert.match(await saved(), /<p>a &lt; b pasted<\/p>$/);
        await page.evaluate(() => {
            const box = document.getElementById('noteBox');
            box.innerHTML = '<p><br></p>';
            box.dispatchEvent(new Event('input'));
        });
        assert.equal(await saved(), '');
    },
    async 'suggestions come once the typing stops, and a click takes one'(page) {
        await suggestCodes(page);
        await page.type('#code', 'B-');
        assert.equal(await suggestions(page), '');
        await wait(450);
        assert.equal(await suggestions(page), 'B-1 B-<b>2</b>');
        assert.deepEqual(await page.evaluate(() => window.asked), ['B-']);
        const gap = () => page.evaluate(() => Math.round(document.querySelector('.suggestions').getBoundingClientRect().top
            - document.getElementById('code').getBoundingClientRect().bottom));
        await page.evaluate(() => window.scrollBy(0, 40));
        await wait(100);
        assert.equal(await gap(), 0);
        await page.click('.suggestions li:nth-child(2)');
        assert.equal(await fieldValue(page, 'code'), 'B-<b>2</b>');
        assert.equal(await suggestions(page), '');
        assert.deepEqual(await page.evaluate(() => [window.sent, document.activeElement.id]), [['B-<b>2</b>'], 'code']);
    },
    async 'the keyboard goes through the suggestions'(page) {
        await suggestCodes(page);
        await page.type('#code', '-');
        await page.keyboard.press('ArrowDown');
        await wait(50);
        await page.keyboard.press('ArrowDown');
        await wait(450);
        assert.equal(await suggestions(page), '[B-1] B-<b>2</b> C-3');
        assert.deepEqual(await page.evaluate(() => window.asked), ['-']);
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        assert.equal(await suggestions(page), 'B-1 [B-<b>2</b>] C-3');
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowUp');
        assert.equal(await suggestions(page), 'B-1 B-<b>2</b> [C-3]');
        await page.keyboard.type('9');
        await page.keyboard.press('Tab');
        assert.equal(await fieldValue(page, 'code'), '-9');
        await page.$eval('#code', e => { e.value = 'C'; e.focus(); });
        await page.keyboard.press('ArrowDown');
        await wait(50);
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        assert.equal(await fieldValue(page, 'code'), 'C-3');
        await page.keyboard.press('ArrowDown');
        assert.equal(await suggestions(page), 'C-3');
        await page.keyboard.press('Escape');
        assert.deepEqual([await suggestions(page), await fieldValue(page, 'code')], ['', 'C-3']);
    },
    async 'a late or failed answer opens no suggestions'(page) {
        await suggestCodes(page);
        await page.evaluate(() => {
            window.answer = text => new Promise((done, fail) => {
                setTimeout(() => (text === 'x' ? fail() : done([`for ${text}`])), text === 'a' ? 600 : 50);
            });
        });
        await page.type('#code', 'a');
        await wait(400);
        await page.type('#code', 'b');
        await wait(750);
        assert.equal(await suggestions(page), 'for ab');
        await page.$eval('#code', e => { e.value = ''; });
        await page.type('#code', 'x');
        await wait(450);
        assert.equal(await suggestions(page), '');
        await page.type('#code', 'y');
        await wait(310);
        await page.focus('#sample');
        await wait(150);
        assert.equal(await suggestions(page), '');
    },
    async 'items are dragged into another order'(page) {
        await page.evaluate(() => {
            window.orders = [];
            dragOrder(document.getElementById('steps'), ids => window.orders.push(ids.join(' ')));
            document.addEventListener('dragstart', e => { window.carried = e.dataTransfer.getData('text/plain'); });
        });
        const [x, y] = await middle(page, '#step-one');
        const height = await page.$eval('#step-one', e => e.offsetHeight);
        if (!FIREFOX) {  // a scripted drag in Firefox does not send drag events
            await page.mouse.move(x, y);
            await page.mouse.down();
            await page.mouse.move(x, y + height, { steps: 4 });
            await page.mouse.move(x, y + 2 * height + 4, { steps: 4 });
            await page.mouse.up();
            await wait(100);
            assert.equal(await order(page), 'step-two step-three step-one');
            assert.equal(await page.evaluate(() => window.carried), '-');
            assert.deepEqual(await page.evaluate(() => window.orders), ['step-two step-three step-one']);
            await page.evaluate(() => { document.getElementById('steps').prepend(document.getElementById('step-one')); window.orders = []; });
        }
        await page.focus('#step-one');
        await page.keyboard.press('ArrowDown');
        assert.equal(await order(page), 'step-one step-two step-three');
        await page.keyboard.down('Alt');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowUp');
        await page.keyboard.up('Alt');
        assert.equal(await order(page), 'step-two step-one step-three');
        assert.deepEqual(await page.evaluate(() => [window.orders.length, document.activeElement.id]), [3, 'step-one']);
    },
    async 'the age slider and its two boxes stay in step'(page) {
        await page.evaluate(() => {
            window.sent = 0;
            $('#youngest').val('20');
        });
        await page.addStyleTag({ content: read('css/clinic-reports.css') });
        await page.evaluate(slider => {
            (0, eval)(`(function ($) { ${slider} window.startSlider = initRangeSliders; })(jQuery)`);
            window.startSlider();
            window.startSlider();
            $('#youngest, #oldest').on('change', () => window.sent++);
        }, read('js/clinic-reports.js').match(/ {4}function initRangeSliders[\s\S]*?\n {4}\}\n/)[0]);
        const values = () => page.$$eval('#youngest, #oldest, .range-slider input', all => all.map(e => e.value).join(' '));
        assert.equal(await values(), '20  20 100');
        const [x, y] = await middle(page, '.range-slider');
        const width = await page.$eval('.range-slider', e => e.offsetWidth);
        await page.mouse.move(x + width / 2, y);
        await page.mouse.down();
        await page.mouse.move(x, y, { steps: 3 });
        await page.mouse.up();
        const [from, to] = [await fieldValue(page, 'youngest'), Number(await fieldValue(page, 'oldest'))];
        assert.ok(from === '20' && Math.abs(to - 50) <= 2, `${from} to ${to}`);
        assert.equal(await page.evaluate(() => window.sent), 2);
        await page.$eval('#youngest', e => { e.value = '70'; $(e).trigger('change'); });
        assert.equal(await page.$eval('.range-slider input', e => e.value), String(to));
        await page.$eval('#oldest', e => { e.value = '90'; $(e).trigger('change'); });
        assert.equal((await values()).split(' ').slice(2).join(' '), '70 90');
        assert.deepEqual(await page.$$eval('.range-slider input', all => all.map(e => e.ariaLabel)), ['From', 'To']);
        // Both handles at one end: the one that can move is on top.
        for (const [both, free] of [['0', 'To'], ['100', 'From']]) {
            await page.evaluate(value => $('#youngest, #oldest').val(value).trigger('change'), both);
            const top = await page.$eval('.range-slider', (slider, end) => {
                const at = slider.getBoundingClientRect();
                return document.elementFromPoint(end === '0' ? at.left : at.right, at.top + 3).ariaLabel;
            }, both);
            assert.equal(top, free);
        }
    },
    async 'the wait card covers the page and stops the keys until the work is done'(page) {
        await page.addScriptTag({ content: read('js/blockblock.min.js') });
        await page.addScriptTag({ content: read('js/please-wait.js') });
        await page.evaluate(() => { BlockBlock.defaults.message = 'Please wait...'; BlockBlock.defaults.slowAfter = 300; });
        const cards = () => page.$$eval('.blockblock:not(.blockblock-leaving) .blockblock-card', all => all.map(e => e.innerText.trim()));
        await page.focus('#field2');
        await page.evaluate(() => {
            window.clicks = 0;
            document.addEventListener('click', () => window.clicks++);
            $.unblockUI();
            $.blockUI();
            $.blockUI({ message: '<h3>Sending<br>S-1</h3>' });
        });
        // The page is covered at once, but a short task ends before anything shows.
        const seen = await page.evaluate(async () => {
            const most = async ms => {
                let opacity = 0;
                for (const end = performance.now() + ms; performance.now() < end;) {
                    await new Promise(requestAnimationFrame);
                    document.querySelectorAll('.blockblock').forEach(e => { opacity = Math.max(opacity, getComputedStyle(e).opacity); });
                }
                return opacity;
            };
            $.unblockUI();
            await new Promise(done => setTimeout(done, 300));
            $.blockUI();
            const covered = document.elementFromPoint(5, 5).className;
            const during = await most(60);
            $.unblockUI();
            const after = await most(300);
            $.blockUI({ message: '<h3>Sending<br>S-1</h3>' });
            return { covered, during, after };
        });
        assert.deepEqual(seen, { covered: 'blockblock', during: 0, after: 0 });
        assert.deepEqual(await cards(), ['Sending\nS-1']);
        await wait(500);
        assert.equal(await page.$eval('.blockblock:not(.blockblock-leaving)', e => getComputedStyle(e).opacity), '1');
        const [left, top, right, bottom] = await page.$eval('.blockblock-card', card => {
            const at = card.getBoundingClientRect();
            return [at.left, at.top, document.documentElement.clientWidth - at.right, innerHeight - at.bottom];
        });
        assert.ok(Math.abs(left - right) <= 1 && Math.abs(top - bottom) <= 1, `${left} ${top} ${right} ${bottom}`);
        const at = await page.evaluate(() => {
            const field = document.getElementById('field2');
            field.scrollIntoView({ block: 'start' });
            const box = field.getBoundingClientRect();
            return [box.left + 4, box.top + 4];
        });
        await page.keyboard.type('a');
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(([x, y]) => document.elementFromPoint(x, y).closest('.blockblock') !== null, at), true);
        assert.deepEqual(await page.evaluate(() => [$('#field2').val(), document.activeElement.id]), ['', 'field2']);
        assert.equal(await page.evaluate(() => { BlockBlock.defaults.slowMessage = 'Still <b>working'; $.blockUI(); return $('.blockblock-slow').length; }), 0);
        await wait(500);
        assert.deepEqual(await page.$$eval('.blockblock-slow', all => all.map(e => e.textContent)), ['Still <b>working']);
        await page.evaluate(() => { BlockBlock.defaults.slowMessage = ''; });
        // A page that ends one task and starts the next keeps the new card.
        await page.evaluate(() => { $.unblockUI(); $.blockUI(); });
        await wait(600);
        assert.deepEqual(await cards(), ['Please wait...']);
        // The text of an open card changes in place, so it does not fade in again.
        assert.equal(await page.evaluate(() => {
            const card = document.querySelector('.blockblock-card');
            $.blockUI({ message: '<h3>Second step</h3>' });
            return card.isConnected && card.innerText.trim();
        }), 'Second step');
        await page.evaluate(() => $.unblockUI());
        await page.keyboard.type('b');
        await page.mouse.click(...at);
        await wait(600);
        assert.deepEqual(await page.evaluate(() => [$('#field2').val(), window.clicks, $('.blockblock').length]), ['b', 1, 0]);
    },
    async 'tooltips'(page, state) {
        await page.evaluate(() => $('#tip, #tipField').tooltip());
        await page.hover('#tip');
        await wait(250);
        let { tip } = await state();
        assert.equal(tip.text, 'A <b>note</b>');
        assert.equal(tip.shown, true);
        assert.ok(Math.abs(tip.gap) <= 1 && Math.abs(tip.offCentre) <= 1, JSON.stringify(tip));
        await page.focus('#tipField');
        await page.mouse.move(5, 5);
        await wait(400);
        ({ tip } = await state());
        assert.equal(tip.text, 'A field');
        await page.focus('#far');
        await wait(400);
        assert.equal((await state()).tip, null);
        await page.evaluate(() => $('#narrow').tooltip());
        await page.hover('#narrow');
        await wait(250);
        ({ tip } = await state());
        // The box around both limits how wide the tooltip gets
        assert.equal(tip.after, 'narrow');
    },
    async 'hover cards'(page, state) {
        const shown = () => page.evaluate(() => $('.hover-card.in td').map((_, cell) => cell.textContent).get());
        await page.evaluate(() => {
            const card = rows => $('<span tabindex="0">S01</span>').attr('data-card', JSON.stringify({ rows }));
            $('<div style="padding:120px 300px">').append(
                card([['Batch', '<b>B-1</b>'], ['Alone']]).attr('id', 'cardOne'), ' ',
                card([['Batch', 'B-2']]).attr('id', 'cardTwo')
            ).appendTo('body');
            document.getElementById('cardOne').scrollIntoView({ block: 'center' });
        });
        await page.hover('#cardOne');
        await wait(450);
        assert.deepEqual(await shown(), ['Batch', '<b>B-1</b>', 'Alone']);
        assert.ok(Math.abs((await state()).tip.offCentre) <= 1);
        // The mouse can move onto the card and select its text, also after a click on the element
        await page.click('#cardOne');
        const value = await (await page.$('.hover-card td:not(.card-label)')).boundingBox();
        await page.mouse.move(value.x + 1, value.y + value.height / 2);
        await wait(400);
        await page.mouse.down();
        await page.mouse.move(value.x + value.width - 1, value.y + value.height / 2, { steps: 4 });
        await page.mouse.up();
        await wait(400);
        assert.equal((await shown()).length, 3);
        assert.match(await page.evaluate(() => getSelection().toString()), /B-1/);
        // A click elsewhere takes the focus from the first, and the second still opens
        await page.click('#cardOne');
        await page.click('#cardTwo');
        await wait(450);
        assert.deepEqual(await shown(), ['Batch', 'B-2']);
        await page.mouse.move(5, 5);
        await wait(450);
        assert.deepEqual(await shown(), []);
        // The keyboard opens a card at once, and Escape closes it
        await page.focus('#cardOne');
        await page.keyboard.press('Tab');
        await wait(100);
        assert.deepEqual(await shown(), ['Batch', 'B-2']);
        await page.keyboard.press('Escape');
        assert.deepEqual(await shown(), []);
        // Escape also stops a card that is about to open
        await page.mouse.move(5, 5);
        await page.hover('#cardOne');
        await page.keyboard.press('Escape');
        await wait(450);
        assert.deepEqual(await shown(), []);
        // At the top of the window there is only room below
        await page.evaluate(() => $('#cardOne').css({ position: 'fixed', top: 5, left: 300 }));
        await page.hover('#cardOne');
        await wait(450);
        assert.ok((await state()).tip.gap >= 0);
    },
    'a list searches, sorts and changes pages, and leaves no measuring boxes': async page => {
        await page.addScriptTag({ content: read('plugins/datatables/dataTables.min.js') });
        const seen = await page.evaluate(async () => {
            // The sort arrows and one sizer belong to the list. Any other empty box is a leftover.
            const boxes = () => $('div:empty').not('.dt-column-order, .dt-autosize').length;
            const before = boxes();
            const $table = $('<table id="list"><thead><tr><th>Code</th><th>Lab</th></tr></thead></table>').insertAfter('#field2');
            const rows = Array.from({ length: 25 }, (_, i) => [`S${String(i + 1).padStart(2, '0')}`, i % 2 ? 'North' : 'South']);
            // One column with a width and one without
            const list = $table.DataTable({ data: rows, columns: [{ width: '30%' }, { width: null }] });
            // DataTables sorts and searches a moment after the click or the key
            const drawn = act => new Promise(resolve => { list.one('draw', resolve); act(); });
            const first = () => $('#list tbody td').first().text();
            const steps = [first()];
            list.page('next').draw('page');
            steps.push(first());
            await drawn(() => $('#list th').first().trigger('click'));
            steps.push(first());
            await drawn(() => $('.dt-search input').val('S07').trigger('input'));
            steps.push(first(), $('#list tbody tr').length);
            return { steps, left: boxes() - before };
        });
        assert.deepEqual(seen, { steps: ['S01', 'S11', 'S25', 'S07', 1], left: 0 });
    },
    'the heading of a sideways list fits its rows once the menu has slid away': async page => {
        await page.addScriptTag({ content: read('plugins/datatables/dataTables.min.js') });
        await page.evaluate(() => {
            $('body').append('<div class="content-wrapper" style="width:700px;margin:0;transition:width .15s linear"><table id="wide" style="width:100%">'
                + '<thead><tr><th>Code</th><th>Lab</th></tr></thead></table></div>');
        });
        await page.addScriptTag({ content: read('js/page-frame.js') });
        const widths = await page.evaluate(async () => {
            const list = $('#wide').DataTable({ data: [['S01', 'North']], scrollX: true });
            const both = () => ['head', 'body'].map(part => $(`.dt-scroll-${part} table`).outerWidth());
            const steps = [both()];
            $('.content-wrapper').css('width', '900px');
            await new Promise(resolve => setTimeout(resolve, 500));
            steps.push(both());
            list.destroy();
            return steps;
        });
        assert.deepEqual(widths, [[700, 700], [900, 900]]);
    },
    'the page a QR code opens draws every page of the report': async page => {
        const source = fs.readFileSync(path.resolve(__dirname, '../../app/includes/_view-result-by-qr.php'), 'utf8');
        const html = source.slice(source.indexOf('<style>'))
            .replace(/<\?= _jsEscape\(_asset\('([^']+)'\)\);? \?>/g, '"$1"')
            .replace("<?= _jsEscape($_SESSION['csrf_token'] ?? ''); ?>", '"token"')
            .replace(/<\?= _jsTranslate\('([^']+)'\);? \?>/g, '$1');
        assert.ok(!html.includes('<?'), 'every PHP value has a stand-in');
        const square = 'q 0 0 0 rg 20 20 60 60 re f Q';
        const pdf = `%PDF-1.4
1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj
2 0 obj<</Type/Pages/Kids[3 0 R 4 0 R]/Count 2>>endobj
3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 100 100]/Contents 5 0 R>>endobj
4 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 100 200]/Contents 5 0 R>>endobj
5 0 obj<</Length ${square.length}>>stream
${square}
endstream endobj
trailer<</Root 1 0 R>>
%%EOF`;
        const posted = [];
        await page.setRequestInterception(true);
        page.on('request', request => {
            const file = new URL(request.url()).pathname;
            if (file.startsWith('/assets/')) {
                request.respond({ contentType: 'text/javascript', body: read(file.slice('/assets/'.length)) });
            } else if (request.method() === 'POST') {
                // Firefox does not give the text of a request here
                posted.push(request.url(), FIREFOX ? 'csrf_token=token' : request.postData());
                request.respond({ contentType: 'application/pdf', body: pdf });
            } else {
                request.respond({ contentType: 'text/html', body: `<!DOCTYPE html>${html}` });
            }
        });
        await page.goto('http://viewer.test/?q=code');
        await page.waitForFunction(() => document.querySelectorAll('#pages canvas').length === 2);
        await wait(300);
        const drawn = await page.evaluate(() => {
            return [...document.querySelectorAll('#pages canvas')].map(canvas => {
                const middle = canvas.getContext('2d').getImageData(75, canvas.height - 75, 1, 1).data;
                return [canvas.width, canvas.height, ...middle];
            });
        });
        assert.deepEqual(posted, ['http://viewer.test/?q=code', 'csrf_token=token']);
        assert.deepEqual(drawn, [[150, 150, 0, 0, 0, 255], [150, 300, 0, 0, 0, 255]]);
    },
};

(async () => {
    const browser = await puppeteer.launch({ browser: FIREFOX ? 'firefox' : 'chrome', executablePath: FIREFOX || CHROME, headless: true });
    let failed = 0;
    try {
        const run = async ([name, check]) => {
            const context = await browser.createBrowserContext();
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.setViewport({ width: 1100, height: 800 });
            if (!FIREFOX) {  // the checks run side by side, and each page needs the focus
                await (await page.createCDPSession()).send('Emulation.setFocusEmulationEnabled', { enabled: true });
            }
            await page.setContent(`<!DOCTYPE html><html><body>${PAGE}</body></html>`);
            await page.addStyleTag({ content: read('css/bootstrap.min.css') });
            await page.addStyleTag({ content: read('css/text-box.css') });
            await page.addStyleTag({ content: read('css/style.css') });
            for (const content of [read('js/jquery.min.js'), fs.readFileSync(SCRIPT, 'utf8')]) {
                await page.addScriptTag({ content });
            }
            await page.addScriptTag({ content: read('js/text-box.js') });
            await page.addScriptTag({ content: read('js/image-picker.js') });
            await page.addScriptTag({ content: read('js/toasts.js') });
            await page.addScriptTag({ content: read('js/dayjs.min.js') });
            await page.addScriptTag({ content: read('js/date-entry.js') });
            await page.addScriptTag({ content: read('js/date-picker.js') });
            await page.addScriptTag({ content: read('js/suggestions.js') });
            await page.addScriptTag({ content: read('js/drag-order.js') });
            await page.addScriptTag({ content: read('js/litmus.legacy.min.js') });
            await page.addScriptTag({ content: FORM_CHECKS });
            await page.evaluate(() => {
                window.log = [];
                window.changes = 0;
                $(document).on('show.bs.modal shown.bs.modal hide.bs.modal hidden.bs.modal shown.bs.tab '
                    + 'shown.bs.collapse hidden.bs.collapse', e => window.log.push(e.type + ' ' + e.target.id));
                $(document).on('shown.bs.dropdown hidden.bs.dropdown', e => window.log.push(
                    `${e.type} ${e.target.id} by ${e.relatedTarget.id}`
                ));
                $('#group input').on('change', () => window.changes++);
            });
            const state = () => page.evaluate(() => {
                const box = document.querySelector('.tooltip');
                const tip = box && (() => {
                    const target = document.querySelector(`[aria-describedby="${box.id}"]`);
                    const [a, b] = [target.getBoundingClientRect(), box.getBoundingClientRect()];
                    const margin = parseFloat(getComputedStyle(box).marginTop);
                    return {
                        text: box.textContent, after: box.previousElementSibling?.id, shown: getComputedStyle(box).opacity > 0.8, gap: b.top - margin - a.bottom,
                        offCentre: (a.left + a.right - b.left - b.right) / 2,
                    };
                })();
                return {
                    open: $('.modal:visible').map((_, e) => e.id).get(),
                    backdrops: $('.modal-backdrop').length,
                    locked: document.body.classList.contains('modal-open'),
                    focus: document.activeElement.id,
                    panes: $('.tab-pane:visible').map((_, e) => e.id).get(),
                    menu: $('#menu .dropdown-menu').is(':visible'),
                    panel: Math.round($('#panel').is(':visible') ? $('#panel').height() : 0),
                    panelClass: document.getElementById('panel').className,
                    pressed: $('#group .active').map((_, e) => e.id).get(),
                    side: $('#group input:checked').val(),
                    alert: !!document.getElementById('alert'),
                    changes: window.changes, events: window.log, tip,
                };
            });
            try {
                await page.bringToFront();
                await check(page, state);
                assert.deepEqual(errors, []);
                console.log(`ok    ${name}`);
            } catch (error) {
                failed++;
                console.log(`FAIL  ${name}\n      ${error.message.split('\n').slice(0, 12).join('\n      ')}`);
            }
            await context.close();
        };
        if (FIREFOX) {  // one at a time: only the page in front has the focus
            for (const entry of Object.entries(checks)) {
                await run(entry);
            }
        } else {
            await Promise.all(Object.entries(checks).map(run));
        }
    } finally {
        await Promise.race([browser.close(), wait(4000)]);
    }
    process.exit(failed ? 1 : 0);
})();
