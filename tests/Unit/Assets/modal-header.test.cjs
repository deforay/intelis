'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../../..');

const phpFiles = (folder) => fs.readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
    const file = path.join(folder, entry.name);
    if (entry.isDirectory()) {
        return phpFiles(file);
    }
    return entry.name.endsWith('.php') ? [file] : [];
});

// The close button floats right: after the title, it drops to the line below.
test('in every pop-up header, the close button comes before the title', () => {
    let headers = 0;
    for (const file of phpFiles(path.join(root, 'app'))) {
        const page = fs.readFileSync(file, 'utf8');
        for (const [, header] of page.matchAll(/class="modal-header"[^>]*>([\s\S]*?)class="modal-body/g)) {
            const title = header.indexOf('class="modal-title');
            const close = header.indexOf('class="close"');
            if (title >= 0 && close >= 0) {
                headers++;
                assert.ok(close < title, `${path.relative(root, file)}: put the close button before the title`);
            }
        }
    }
    assert.ok(headers >= 17, `only ${headers} headers found`);
});
