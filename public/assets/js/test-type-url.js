/**
 * The Custom Test chosen on the add-request page, kept in the page address so a
 * refresh keeps it. The address names the test by its short code (?test=HPV),
 * which is the same on every instance. The older ?testType=<id> still opens the
 * right test, so saved links keep working. A test with no short code falls back
 * to its id.
 *
 * Plain functions over plain data: the page passes the dropdown's options as
 * [{ value: '<test type id>', short: '<short code>' }].
 */
(function (root) {
    'use strict';

    /** The option value the address names, or '' when it names no listed test. */
    function pick(options, search) {
        var params = new URLSearchParams(search || '');
        var code = String(params.get('test') || '').trim().toUpperCase();
        var id = String(params.get('testType') || '').trim();
        for (var i = 0; i < options.length; i++) {
            var value = String(options[i].value || '');
            if (value === '') {
                continue;
            }
            var matches = code !== ''
                ? String(options[i].short || '').toUpperCase() === code
                : value === id;
            if (matches) {
                return value;
            }
        }
        return '';
    }

    /** The page address with the chosen test in it, or with no test when value is empty. */
    function update(href, value, short) {
        var url = new URL(href);
        url.searchParams.delete('test');
        url.searchParams.delete('testType');
        value = String(value || '');
        short = String(short || '').trim();
        if (value !== '' && short !== '') {
            url.searchParams.set('test', short);
        } else if (value !== '') {
            url.searchParams.set('testType', value);
        }
        return url.toString();
    }

    root.TestTypeUrl = { pick: pick, update: update };
})(typeof window !== 'undefined' ? window : globalThis);
