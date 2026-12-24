'use strict';

/**
 * public/assets/js/error-logger.js, run with Node's own test runner:
 *
 *   node --test tests/Unit/Assets/error-logger.test.cjs
 *
 * BrowserScriptsTest.php runs this file as part of the PHPUnit suite.
 *
 * The script runs as a page runs it, against a stand-in window whose fetch
 * and XMLHttpRequest record what is sent, and a clock the tests move.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const read = (name) => fs.readFileSync(path.resolve(__dirname, '../../../public/assets/js', name), 'utf8');
const PAGE = 'https://lab.example/vl/requests/add.php';

function load({ withFetch = true, fetchFails = false, token = 'tok', file = 'error-logger.js' } = {}) {
    const sent = [];
    const listeners = {};
    let now = 1_000_000;

    class XMLHttpRequest {
        constructor() {
            this.headers = {};
        }
        open(method, url) {
            this.url = url;
        }
        setRequestHeader(name, value) {
            this.headers[name] = value;
        }
        send(body) {
            sent.push({ by: 'xhr', url: this.url, headers: this.headers, data: JSON.parse(body) });
        }
    }

    const window = {
        location: { href: PAGE },
        csrf_token: token,
        addEventListener: (type, fn) => { listeners[type] = fn; },
    };
    if (withFetch) {
        window.fetch = (url, options) => {
            if (fetchFails) {
                return Promise.reject(new TypeError('Failed to fetch'));
            }
            sent.push({ by: 'fetch', url, headers: options.headers, options, data: JSON.parse(options.body) });
            return Promise.resolve();
        };
    }

    const context = vm.createContext({
        window,
        navigator: { userAgent: 'TestBrowser' },
        XMLHttpRequest,
        Date: { now: () => now },
    });
    vm.runInContext(read(file), context, { filename: `https://lab.example/assets/js/${file}?v=5` });
    context.reportError = window.reportError;

    return {
        sent,
        listeners,
        tick: (ms) => { now += ms; },
        // Run page code, so its stack frames name the page.
        page: (code) => vm.runInContext(code, context, { filename: PAGE }),
        report: (...args) => window.reportError(...args),
    };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

// A page loads the small copy, except on a developer's machine.
for (const file of ['error-logger.js', 'error-logger.min.js']) test(`a message reported from page code names the page line that reported it (${file})`, () => {
    const env = load({ file });

    env.page('\n\nfunction save() {\n    reportError("Sync failed");\n}\nsave();');

    assert.equal(env.sent.length, 1);
    const data = env.sent[0].data;
    assert.equal(data.message, 'Sync failed');
    assert.equal(data.source, PAGE);
    assert.equal(data.line, 4);
    assert.equal(data.url, PAGE);
    assert.equal(data.type, 'error');
});

test('a caught error is reported with where it was thrown, and its context', () => {
    const env = load();
    // Made in the page's context, as page code makes it.
    const error = env.page('new Error("Bad JSON")');
    error.stack = 'Error: Bad JSON\n    at parse (https://lab.example/assets/js/utils.js:42:7)';

    env.report(error, { context: 'raw response: <html>', type: 'sync_error' });

    const data = env.sent[0].data;
    assert.equal(data.source, 'https://lab.example/assets/js/utils.js');
    assert.equal(data.line, 42);
    assert.equal(data.type, 'sync_error');
    assert.match(data.stack, /--- Context ---\nraw response: <html>$/);
});

test('the report goes by fetch with keepalive and the CSRF token', () => {
    const env = load();

    env.report('Boom');

    const { by, url, headers, options } = env.sent[0];
    assert.equal(by, 'fetch');
    assert.equal(url, '/system/log-client-error.php');
    assert.equal(options.method, 'POST');
    assert.equal(options.keepalive, true);
    assert.equal(headers['X-CSRF-Token'], 'tok');
});

test('without fetch, or when fetch fails, the report goes by XHR', async () => {
    const noFetch = load({ withFetch: false });
    noFetch.report('Boom');
    assert.equal(noFetch.sent[0].by, 'xhr');
    assert.equal(noFetch.sent[0].headers['X-CSRF-Token'], 'tok');

    const failing = load({ fetchFails: true });
    failing.report('Boom');
    await settle();
    assert.deepEqual(failing.sent.map((s) => s.by), ['xhr']);
});

test('the same error is sent once until ten others have been sent', () => {
    const env = load();
    const error = { message: 'Same', source: 'a.js', line: 1, stack: '' };

    env.report({ ...error });
    env.report({ ...error });
    assert.equal(env.sent.length, 1);

    for (let i = 0; i < 10; i++) {
        env.tick(60_000);
        env.report({ ...error, message: 'Other ' + i });
    }
    env.report({ ...error });

    assert.equal(env.sent.filter((s) => s.data.message === 'Same').length, 2);
});

test('at most ten reports a minute, and a dropped error is sent when it recurs', () => {
    const env = load();
    for (let i = 0; i < 10; i++) {
        env.report({ message: 'Error ' + i, source: 'a.js', line: i, stack: '' });
    }

    env.report({ message: 'Dropped', source: 'a.js', line: 99, stack: '' });
    assert.equal(env.sent.length, 10);

    env.tick(60_000);
    env.report({ message: 'Dropped', source: 'a.js', line: 99, stack: '' });
    assert.equal(env.sent.length, 11);
    assert.equal(env.sent[10].data.message, 'Dropped');
});

test('long fields are cut to the lengths the server keeps', () => {
    const env = load();

    env.report({ message: 'm'.repeat(5000), source: 'a.js', line: 1, stack: 's'.repeat(9000) });

    const data = env.sent[0].data;
    assert.equal(data.message.length, 1000);
    assert.equal(data.stack.length, 5000);
    assert.equal(data.line, 1);
});

test('a script that fails to load is reported, a missing image is not', () => {
    const env = load();
    const onError = env.listeners.error;

    onError({ target: { tagName: 'SCRIPT', src: 'https://lab.example/assets/js/missing.js' } });
    onError({ target: { tagName: 'IMG', src: 'https://lab.example/logo.png' } });

    assert.equal(env.sent.length, 1);
    assert.equal(env.sent[0].data.type, 'resource');
    assert.equal(env.sent[0].data.message, 'Failed to load script: https://lab.example/assets/js/missing.js');
});

test('a failed request nobody handled is reported with its status', () => {
    const env = load();
    const onRejection = env.listeners.unhandledrejection;
    // What $.ajax rejects with: jQuery's request object, which has no message.
    const request = (status, statusText) => ({ readyState: 4, status, statusText, responseText: '<html>' });

    onRejection({ reason: request(500, 'Internal Server Error') });
    onRejection({ reason: { ...request(0, 'error'), readyState: 0 } });

    assert.deepEqual(env.sent.map((s) => s.data.message), [
        'Request failed: 500 Internal Server Error',
        'Request failed: error',
    ]);
    assert.equal(env.sent[0].data.type, 'unhandledrejection');
});

test('other rejections keep their message, and an empty one says what it is', () => {
    const env = load();
    const onRejection = env.listeners.unhandledrejection;

    onRejection({ reason: env.page('new Error("Parse failed")') });
    onRejection({ reason: 'Timed out' });
    onRejection({ reason: undefined });
    // Same message as the empty one, so it is not sent again.
    onRejection({ reason: { code: 7 } });

    assert.deepEqual(env.sent.map((s) => s.data.message), [
        'Parse failed',
        'Timed out',
        'Unhandled promise rejection',
    ]);
});
