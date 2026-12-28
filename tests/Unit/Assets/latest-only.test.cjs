'use strict';

/**
 * latestOnly() in main.js, and the reports that use it, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/latest-only.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

/** The source from a marker up to the brace that closes the first block after it. */
function blockFrom(source, marker) {
    const start = source.indexOf(marker);
    assert.notEqual(start, -1, marker);
    let depth = 0;
    for (let i = source.indexOf('{', source.indexOf(')', start)); i < source.length; i++) {
        depth += source[i] === '{' ? 1 : source[i] === '}' ? -1 : 0;
        if (depth === 0) {
            return source.slice(start, i + 1);
        }
    }
    throw new Error(marker);
}

function latestOnly() {
    const context = vm.createContext({});
    vm.runInContext(blockFrom(read('public/assets/js/main.js'), 'var latestRequests = {}'), context);
    return context.latestOnly;
}

function request() {
    return { aborted: 0, abort() { this.aborted++; } };
}

test('a new request cancels the one before it, and is given back', () => {
    const only = latestOnly();
    const first = request();
    const second = request();

    assert.equal(only('report', first), first);
    assert.equal(only('report', second), second);

    assert.equal(first.aborted, 1);
    assert.equal(second.aborted, 0);
});

test('the requests of another report go on', () => {
    const only = latestOnly();
    const map = request();
    only('map', map);
    only('table', request());

    assert.equal(map.aborted, 0);
});

const pages = {
    'app/admin/monitoring/lis-command-history.php': ['function loadHistory('],
    'app/admin/monitoring/sources-of-requests.php': ['function getSourceRequest('],
    'app/admin/monitoring/lab-sync-details.php': ['function loadData('],
    'app/cd4/management/cd4-sample-rejection-report.php': ['function searchResultData('],
    'app/covid-19/management/covid-19-sample-rejection-report.php': ['function searchResultData('],
    'app/eid/management/eid-sample-rejection-report.php': ['function searchResultData('],
    'app/generic-tests/program-management/sample-rejection-report.php': ['function searchResultData('],
    'app/hepatitis/management/hepatitis-sample-rejection-report.php': ['function searchResultData('],
    'app/tb/management/tb-sample-rejection-report.php': ['function searchResultData('],
    'app/cd4/management/cd4-clinic-report.php': ['function getSampleTestingResult('],
    'app/covid-19/management/covid-19-clinic-report.php': ['function getSampleTestingResult('],
    'app/eid/management/eid-clinic-reports.php': ['function getSampleTestingResult('],
    'app/generic-tests/program-management/generic-tests-clinic-report.php': ['function getSampleTestingResult('],
    'app/hepatitis/management/hepatitis-clinic-report.php': ['function getSampleTestingResult('],
    'app/tb/management/tb-clinic-report.php': ['function getSampleTestingResult('],
    'app/vl/program-management/vl-clinic-reports.php': ['function getSampleResult('],
    'app/eid/qa/eid-quality-monitoring.php': ['function qaLoadSummary(', 'function qaLoadBreakdown('],
    'app/reports/sample-ageing.php': ['function sfPost('],
    'app/reports/lab-performance-indicators.php': ['function lpiLoadSection(', 'function lpiLoadSummary(', 'function lpiLoadPatients('],
    'app/reports/sample-referral-network.php': ['function loadMap('],
};

for (const [page, functions] of Object.entries(pages)) {
    for (const name of functions) {
        test(`${page}: ${name}) keeps the latest search only, and is valid script`, () => {
            const source = blockFrom(read(page), name).replace(/<\?(?:php|=)[\s\S]*?\?>/g, '0');
            const names = [...source.matchAll(/latestOnly\(([^,]+), (?:\$\.|lpiPost)/g)].map((match) => match[1]);
            assert.notEqual(names.length, 0);
            assert.equal(new Set(names).size, names.length, 'each request has a name of its own');
            assert.equal(names.length, (source.match(/\$\.(?:post|get|ajax)\(|\blpiPost\(/g) || []).length, 'each is guarded');
            assert.doesNotThrow(() => new vm.Script(source));
        });
    }
}

test('the command history guards its list and its details', () => {
    const page = read('app/admin/monitoring/lis-command-history.php');
    const calls = page.match(/^.*get-lis-command-history\.php'.*$/gm);

    assert.equal(calls.length, 2);
    calls.forEach((call) => assert.match(call, /latestOnly\('(?:history|details)', \$\./));
});
