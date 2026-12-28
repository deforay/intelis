/**
 * How the request add pages save. The page first asks the server for a row
 * (insert-sample.php), then submits the form, which fills in that row.
 *
 * The server can make the row while its answer never arrives, because the
 * connection dropped. So every try from one opened page sends the same key. The
 * server answers a key it knows with the row it made before. Without the key,
 * saving again made a second sample and left the first one incomplete.
 *
 * After any failure the Save buttons work again, so nothing has to be typed twice.
 */
(function (root) {
    'use strict';

    var key = '';

    /** This page's key. Not crypto.randomUUID(): browsers offer that over HTTPS only. */
    function pageKey() {
        if (key === '') {
            var bytes = root.crypto.getRandomValues(new Uint8Array(16));
            for (var i = 0; i < bytes.length; i++) {
                key += ('0' + bytes[i].toString(16)).slice(-2);
            }
        }
        return key;
    }

    /** The forms clear the buttons' click handlers. Setting the attribute again brings each one back. */
    function buttonsOn() {
        root.$('.btn-disabled').each(function () {
            var click = this.getAttribute('onclick');
            this.removeAttribute('disabled');
            if (click !== null) {
                this.setAttribute('onclick', click);
            }
        });
        root.$('.submitButton').show();
        // Set by Save and Next. The next click may be Save.
        root.$('#saveNext').val('');
    }

    /**
     * @param {Object} options
     * @param {string} options.url       the test's insert-sample.php
     * @param {string} options.data      the serialized form
     * @param {string} options.formId    the form to submit once there is a row
     * @param {string} options.idField   the field that takes the row's id
     * @param {string} options.message   what to say when the save failed
     * @param {function(string)=} options.refused  replaces what happens when the server answers without a row
     */
    function save(options) {
        root.$.post(options.url, options.data + '&reservationKey=' + pageKey(), function (data) {
            root.$.unblockUI();
            if (data > 0) {
                root.document.getElementById(options.idField).value = data;
                root.document.getElementById(options.formId).submit();
                return;
            }
            buttonsOn();
            if (options.refused) {
                options.refused(String(data).trim());
                return;
            }
            root.generateSampleCode();
            root.alert(options.message);
        }).fail(function (xhr) {
            // The session ended: main.js is opening the login page.
            if (xhr && (xhr.status === 401 || xhr.status === 440)) {
                return;
            }
            root.$.unblockUI();
            buttonsOn();
            // Status 0: no answer came, so the form itself has no fault.
            var lost = xhr && xhr.status === 0;
            root.alert(lost ? root.intelisSettings.texts.connectionLost : root.ajaxErrorMessage(xhr, options.message));
        });
    }

    root.SampleReservation = { save: save };
})(typeof window !== 'undefined' ? window : globalThis);
