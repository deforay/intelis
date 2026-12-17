'use strict';

/**
 * sameStsUrl() in app/setup/index.php, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/setup-sts-url.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The web setup shows a lab as connected only while the STS URL is the one
 * its token is for. Any other STS needs a setup key. LabConnectSameStsTest
 * runs the same cases against the server's LabConnectService::sameSts().
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.resolve(__dirname, '../../../app/setup/index.php'), 'utf8');
// The function runs as the page has it: from its line to the first closing brace at its indent.
const match = page.match(/^( *)function sameStsUrl\(a, b\) \{\n[\s\S]*?\n\1\}\n/m);
assert.ok(match, 'sameStsUrl() is in app/setup/index.php');

function load() {
    const context = { URL };
    vm.runInNewContext(match[0], context);
    return context.sameStsUrl;
}

test('the same STS matches however its address is typed', () => {
    const same = load();
    assert.equal(same('https://sts.example.org', 'https://sts.example.org'), true);
    assert.equal(same('https://sts.example.org/', 'https://sts.example.org'), true);
    assert.equal(same(' https://STS.Example.org ', 'https://sts.example.org'), true);
    assert.equal(same('HTTPS://sts.example.org', 'https://sts.example.org'), true);
    assert.equal(same('https://sts.example.org:443', 'https://sts.example.org'), true);
    assert.equal(same('https://sts.example.org/intelis', 'https://sts.example.org'), true);
});

test('another STS does not match', () => {
    const same = load();
    assert.equal(same('https://other.example.org', 'https://sts.example.org'), false);
    assert.equal(same('https://sts.example.org:8443', 'https://sts.example.org'), false);
    assert.equal(same('http://sts.example.org', 'https://sts.example.org'), false);
});

test('an empty address is no STS', () => {
    const same = load();
    assert.equal(same('', ''), false);
    assert.equal(same('', 'https://sts.example.org'), false);
});

test('an address with no scheme reads as https, as on the server', () => {
    const same = load();
    assert.equal(same('sts.example.org/', 'https://sts.example.org'), true);
    assert.equal(same('sts.example.org', 'other.example.org'), false);
    assert.equal(same('https://', 'https://'), false);
});
