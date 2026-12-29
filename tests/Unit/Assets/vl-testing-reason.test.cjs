'use strict';

/**
 * The VL edit and result forms select the saved reason for testing. The database may hold
 * its name with a capital letter ("Routine"). Run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/vl-testing-reason.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const pages = {
    'requests/forms/edit-rwanda.php': ['routine', 'suspect', 'failure', 'recency'],
    'requests/forms/edit-southsudan.php': ['routine', 'failure', 'suspect'],
    'requests/forms/edit-sierraleone.php': ['routine', 'failure', 'suspect'],
    'results/forms/update-rwanda-result.php': ['routine', 'suspect', 'failure'],
    'results/forms/update-southsudan-result.php': ['routine', 'failure', 'suspect'],
    'results/forms/update-sierraleone-result.php': ['routine', 'failure', 'suspect'],
};

for (const [file, reasons] of Object.entries(pages)) {
    const page = fs.readFileSync(path.resolve(__dirname, '../../../app/vl', file), 'utf8');
    const readName = page.match(/\$testReason = [^\n]*;/)[0];
    const conditions = [...page.matchAll(/if \((\$testReason === '(\w+)')\) \{/g)];

    /** The reasons that the page selects for this saved value and this row of the reasons table. */
    const selected = (saved, rowName) => {
        const row = rowName === null ? '[]' : `[['test_reason_id' => 1, 'test_reason_name' => '${rowName}']]`;
        const checks = conditions.map(([, condition, reason]) => `if (${condition}) { echo '${reason} '; }`).join(' ');
        const code = `$vlQueryInfo = ['reason_for_vl_testing' => '${saved}']; $vlTestReasonResultRow = ${row}; ${readName} ${checks}`;
        return execFileSync('php', ['-r', code], { encoding: 'utf8' }).trim();
    };

    test(`${file} selects the saved reason whatever the capitals of its name`, () => {
        assert.deepEqual(conditions.map((match) => match[2]), reasons);
        assert.equal(selected('1', 'Routine'), 'routine');
        assert.equal(selected('1', 'routine'), 'routine');
        assert.equal(selected('3', 'Failure'), 'failure');
        assert.equal(selected('4', 'suspect'), 'suspect');
    });

    test(`${file} selects a name saved in place of an id, and no other reason`, () => {
        assert.equal(selected('routine', null), 'routine');
        assert.equal(selected('8', 'Baseline VL'), '');
        assert.equal(selected('', null), '');
    });
}
