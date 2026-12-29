'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const page = fs.readFileSync(path.resolve(__dirname, '../../../app/manifests/move.php'), 'utf8');

test('the labs to move to are copied before the dropdown marks them', () => {
    // A copy made later carries the mark of an option that is no longer in the list,
    // and a click on it selects nothing.
    const copied = page.indexOf("destinations = $('#assignLab option').clone()");
    const started = page.search(/\$\('[^']*#assignLab'\)\.mentat\(/);

    assert.notEqual(copied, -1);
    assert.notEqual(started, -1);
    assert.ok(copied < started);
});
