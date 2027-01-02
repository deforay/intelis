'use strict';

/**
 * The Sample ID format choices in app/global-config/edit-global-config.php,
 * run with Node's own test runner:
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
const { execFileSync } = require('node:child_process');

const page = fs.readFileSync(path.resolve(__dirname, '../../../app/global-config/edit-global-config.php'), 'utf8')
    .replace(/\r\n/g, '\n');
const script = page.match(/\tfunction (?:makeReadonly|keepPrefixBox)\([\s\S]*?\n\t\}/g).join('\n') + '\n'
    + page.match(/\t\$\("input:radio\[name=\w*sample_code\]"\)\.click\([\s\S]*?\n\t\}\);/g).join('\n');
// The input tags, with each PHP block taken out first: it can hold a ">".
const inputs = [...page.replace(/<\?(?:php|=)[\s\S]*?\?>/g, '').matchAll(/<input\b[^>]*>/g)].map(([tag]) =>
    Object.fromEntries([...tag.matchAll(/([\w-]+)="([^"]*)"/g)].map(([, name, value]) => [name, value])));

const inputsWithPhp = page.match(/<input\b(?:<\?[\s\S]*?\?>|[^>])*>/g);

const tests = { VL: '', EID: 'eid_', 'COVID-19': 'covid19_', Hepatitis: 'hepatitis_', TB: 'tb_', CD4: 'cd4_' };

// In the order of the page.
const codes = { '': 'VL', eid_: 'EID', cd4_: 'CD4', tb_: 'TB', hepatitis_: 'HEP', covid19_: 'C19' };
const formats = ['YY', 'MMYY', 'auto', 'auto2', 'numeric', 'alphanumeric'];

/**
 * How the page opens each test's boxes: its own PHP, run for each format and stored
 * prefix. An empty prefix means none; null means that nothing is stored.
 */
const opened = (() => {
    const root = path.resolve(__dirname, '../../..');
    const load = page.match(/\$savedConfig = \$arr;\n\$arr = [^\n]*\n/)[0];
    const opening = page.match(/\$storedPrefix = [\s\S]*?(?=\?>)/g);
    assert.equal(opening.length, 6);
    let php = `use App\\Utilities\\MiscUtility; require '${root}/vendor/autoload.php'; $out = [];`;
    Object.keys(codes).forEach((prefix, index) => {
        assert.match(opening[index], new RegExp(`'${prefix}sample_code_prefix'`));
        for (const format of formats) {
            for (const stored of ['OWN', '', null]) {
                php += `$arr = ['${prefix}sample_code' => '${format}', '${prefix}sample_code_prefix' => ${stored === null ? 'null' : `'${stored}'`}];`
                    + load + opening[index]
                    + `$out['${prefix}|${format}|${stored}'] = ['stored' => $storedPrefix,`
                    + `'YY' => [$sPrefixYY, $sPrefixYYDisplay !== ''], 'MMYY' => [$sPrefixMMYY, $sPrefixMMYYDisplay !== '']];`;
            }
        }
    });
    return JSON.parse(execFileSync('php', ['-r', `${php} echo json_encode($out);`], { encoding: 'utf8' }));
})();

// The page's script runs once. It works on the boxes of the page that is in use.
let current = [];
const clicks = {};
const $ = (selector) => {
    const found = current.filter((box) => selector === `#${box.id}`
        || (selector.startsWith('.') && box.classes.has(selector.slice(1))));
    const each = (change) => { found.forEach(change); return list; };
    const list = {
        val: (value) => (value === undefined ? found[0].value : each((box) => { box.value = value; })),
        prop: (name) => found[0][name],
        attr: (name, value) => (value === undefined ? found[0][name] : each((box) => { box[name] = Boolean(value); })),
        hasClass: (name) => found[0].classes.has(name),
        addClass: (name) => each((box) => box.classes.add(name)),
        removeClass: (name) => each((box) => box.classes.delete(name)),
        show: () => list,
        hide: () => list,
        click: (handler) => { clicks[selector.match(/name=(\w+)/)[1]] = handler; return list; },
    };
    return list;
};
const context = vm.createContext({ $ });
vm.runInContext(script, context);

/** The settings page, with every test saved with this format and prefix. */
function openPage(format = 'MMYY', stored = 'OWN') {
    const boxes = inputs.filter((input) => /sample_code_prefix$/.test(input.name)).map((input) => {
        const [, prefix, own] = input.id.match(/^(\w*?)prefix(YY|MMYY)$/);
        const state = opened[`${prefix}|${format}|${stored}`];
        return {
            id: input.id,
            name: input.name,
            classes: new Set(input.class.split(/\s+/)),
            value: state[own][0],
            disabled: state[own][1],
            // The tag must carry it; its value is the PHP that was taken out above.
            'data-stored-prefix': 'data-stored-prefix' in input ? state.stored : undefined,
        };
    });
    return {
        /** As a browser does: the onclick attribute first, then the click handler. */
        select(prefix, format) {
            current = boxes;
            const radio = inputs.find((input) => input.name === `${prefix}sample_code` && input.value === format);
            const [, call, args] = (radio.onclick || '').match(/^(\w+)\((.*)\)$/) || [];
            if (call) {
                context[call](...args.split(',').map((arg) => arg.trim().slice(1, -1)));
            }
            clicks[radio.name]?.call(radio);
        },
        type(id, value) {
            boxes.find((box) => box.id === id).value = value;
        },
        /** What the form sends: a disabled box is left out. */
        sent: () => boxes.filter((box) => !box.disabled).map((box) => [box.name, box.value]),
        /** The boxes of one test, or of every other test. */
        boxes: (prefix, own = true) => boxes
            .filter((box) => (box.name === `${prefix}sample_code_prefix`) === own)
            .map((box) => ({
                id: box.id, value: box.value, disabled: box.disabled, required: box.classes.has('isRequired'),
            })),
    };
}

test('the page has two prefix boxes for each test', () => {
    for (const [name, prefix] of Object.entries(tests)) {
        assert.deepEqual(
            openPage().boxes(prefix).map((box) => box.id),
            [`${prefix}prefixYY`, `${prefix}prefixMMYY`],
            name
        );
    }
});

for (const [name, prefix] of Object.entries(tests)) {
    test(`${name}: YY and MMYY each open their own box, and change no other test`, () => {
        const settings = openPage();
        const others = settings.boxes(prefix, false);

        for (const [format, other] of [['YY', 'MMYY'], ['MMYY', 'YY']]) {
            settings.select(prefix, format);
            const own = Object.fromEntries(settings.boxes(prefix).map(({ id, ...box }) => [id, box]));
            assert.deepEqual(own[`${prefix}prefix${format}`], { value: '', disabled: false, required: true });
            assert.deepEqual(own[`${prefix}prefix${other}`], { value: '', disabled: true, required: false });
            assert.deepEqual(settings.boxes(prefix, false), others);

            settings.type(`${prefix}prefix${format}`, 'NEW');
            assert.deepEqual(
                settings.sent().filter(([field]) => field === `${prefix}sample_code_prefix`),
                [[`${prefix}sample_code_prefix`, 'NEW']]
            );
        }
    });

    test(`${name}: Auto closes both boxes, and changes no other test`, () => {
        const settings = openPage();
        const others = settings.boxes(prefix, false);
        settings.select(prefix, 'auto');
        for (const box of settings.boxes(prefix)) {
            assert.deepEqual([box.value, box.disabled, box.required], ['', true, false], box.id);
        }
        assert.deepEqual(settings.boxes(prefix, false), others);
    });

    test(`${name}: a format without its own box keeps the prefix open, and changes no other test`, () => {
        const field = `${prefix}sample_code_prefix`;
        const sent = (settings) => settings.sent().filter(([box]) => box === field);

        for (const format of ['auto2', 'numeric', 'alphanumeric']) {
            const settings = openPage();
            const others = settings.boxes(prefix, false);
            settings.select(prefix, format);
            assert.deepEqual(sent(settings), [[field, 'OWN']], `${format} from MMYY`);

            settings.select(prefix, 'YY');
            settings.type(`${prefix}prefixYY`, 'NEW');
            settings.select(prefix, format);
            assert.deepEqual(sent(settings), [[field, 'NEW']], `${format} from YY`);

            settings.select(prefix, 'auto');
            settings.select(prefix, format);
            assert.deepEqual(sent(settings), [[field, 'OWN']], `${format} from Auto`);

            // The admin can also save it empty.
            settings.type(`${prefix}prefixMMYY`, '');
            settings.select(prefix, format);
            assert.deepEqual(sent(settings), [[field, '']], `${format} emptied`);
            assert.ok(settings.boxes(prefix).every((box) => !box.required), format);
            assert.deepEqual(settings.boxes(prefix, false), others);
        }
    });
}

test('the page opens with the stored prefix in the box that the format uses', () => {
    for (const [prefix, code] of Object.entries(codes)) {
        for (const format of formats) {
            for (const [stored, shown] of [['OWN', 'OWN'], ['', ''], [null, code]]) {
                assert.deepEqual(opened[`${prefix}|${format}|${stored}`], {
                    stored: shown,
                    YY: format === 'YY' ? [shown, false] : ['', true],
                    MMYY: format === 'YY' ? ['', true] : [shown, format === 'auto'],
                }, `${prefix}${format} ${stored}`);
            }
        }
    }
});

// Auto sends no prefix, so the stored one stays. A required empty box stops the save.
test('clicking through the formats never replaces the stored prefix by itself', () => {
    const steps = ['YY', 'MMYY', 'auto', 'numeric'];
    const paths = [[]];
    for (const clicks of paths) {
        if (clicks.length < 3) {
            paths.push(...steps.map((step) => [...clicks, step]));
        }
    }
    for (const [prefix, code] of Object.entries(codes)) {
        for (const format of steps) {
            for (const stored of ['OWN', '', null]) {
                for (const clicks of paths) {
                    const settings = openPage(format, stored);
                    clicks.forEach((step) => settings.select(prefix, step));
                    const open = settings.boxes(prefix).filter((box) => !box.disabled);
                    const where = `${prefix}${format} ${stored}: ${clicks.join(', ')}`;
                    assert.equal(open.length, (clicks.at(-1) ?? format) === 'auto' ? 0 : 1, where);
                    for (const box of open) {
                        if (!(box.required && box.value === '')) {
                            assert.equal(box.value, stored ?? code, where);
                        }
                    }
                }
            }
        }
    }
});

// The request forms use 0 when no length is stored. Another number here would
// become the rule at the next save, without the admin choosing it.
test('a minimum Patient ID length that is not stored shows as 0', () => {
    const fields = inputsWithPhp.filter((tag) => /name="\w+_min_patient_id_length"/.test(tag));
    assert.equal(fields.length, 7);
    for (const tag of fields) {
        const name = tag.match(/name="(\w+)"/)[1];
        assert.ok(tag.includes(`value="<?= (int) ($arr['${name}'] ?? 0) ?>"`), name);
    }
});
