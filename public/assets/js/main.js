/**
 * What nearly every page uses: tables, dropdowns, messages, sync with the STS,
 * manifests, the filter panel and the sidebar.
 *
 * Texts, formats and the values of the page come from window.intelisSettings,
 * which settings.js.php prints before this file loads. Functions here stay
 * global, because pages call them.
 */

let stsURL = intelisSettings.stsURL;
window.csrf_token = intelisSettings.csrfToken;

// Texts and formats for the libraries loaded before this file
// The toast's built-in titles are English. A caller that passes no title gets these.
toast.closeLabel = intelisSettings.texts.close;
toast.defaultTitles = intelisSettings.texts.toastTitles;
showModal.closeLabel = intelisSettings.texts.close;
showModal.pageLabel = intelisSettings.texts.details;
$.extend($.fn.dualbox.texts, intelisSettings.texts.dualbox);
$.fn.mentat.texts(intelisSettings.texts.mentat);
// Date fields take numbers only (06112026 1430); see date-entry.js.
IntelisDateEntry.configure({
    displayFormat: intelisSettings.dates.dayjsFormat,
    dateMask: intelisSettings.dates.mask,
    messages: {
        invalid: intelisSettings.dates.messages.invalid,
        needTime: intelisSettings.dates.messages.needTime,
        tooEarly: intelisSettings.dates.messages.tooEarly,
        tooLate: intelisSettings.dates.messages.tooLate
    }
});
IntelisDatePicker.configure({
    displayFormat: intelisSettings.dates.dayjsFormat,
    labels: intelisSettings.dates.messages.calendar
});

if (window.Highcharts) {
    Highcharts.setOptions({
        chart: {
            style: {
                fontFamily: 'Arial', // Set global font family
                fontSize: '16px' // Set global font size
            }
        },
        exporting: {
            // Draw every download in the browser. Never send a chart to highcharts.com.
            fallbackToExportServer: false,
            buttons: {
                contextButton: {
                    menuItems: [
                        "viewFullscreen",
                        "printChart",
                        "separator",
                        "downloadPNG",
                        "downloadJPEG",
                        "downloadSVG"
                    ]
                }
            }
        }
    });
}

// A field with data-editable takes a typed value or a preset, such as a result.
// A select holds its presets. A text field gets them later, with .mentat('presets', list).
// Some fields arrive later, with the answer of a request.
function drawEditableBoxes() {
    const hint = intelisSettings.texts.typeOrSelect;
    $('input[data-editable]:not(.mentat-editable)').mentat({ presets: [], placeholder: hint });
    $('select[data-editable]').each(function() {
        // The blank option can hold a hint of its own.
        const ownHint = this.querySelector('option[value=""]')?.text.trim();
        $(this).mentat({ editable: true, placeholder: ownHint || hint });
    });
}
$(drawEditableBoxes);
$(document).on('ajaxComplete', drawEditableBoxes);

// Global DataTables defaults
$.extend(true, $.fn.dataTable.defaults, {
    // Screen readers read the pager from the same texts
    "language": { ...intelisSettings.texts.table, aria: { paginate: intelisSettings.texts.table.paginate } },
    "lengthMenu": [
        [10, 25, 50, 100, 200, 250, 500],
        [10, 25, 50, 100, 200, 250, 500]
    ],
    "pageLength": 10
});

// DataTables lines numbers and dates up to the right on its own. Our pages choose for themselves.
$.fn.dataTable.ext.type.className = {};

// A list with its own ajax: { url: ... } sends it through jQuery too, so the session check, the
// loading row and the failure row below also work there.
$.fn.dataTable.util.ajax = $.ajax;

// The search box of a table that asks the server waits until typing stops, or for
// Enter. DataTables sends a search every 400 ms while someone types, and each one can
// read every sample.
var DT_SEARCH_DELAY = 700;

// DataTables hands its settings object to every event. These read it through the public
// calls, because the names inside it change between versions.
function dtApi(settings) {
    return new $.fn.dataTable.Api(settings);
}

function dtNode(settings) {
    return dtApi(settings).table().node();
}

function dtWrapper(settings) {
    return dtApi(settings).table().container();
}

// The number of the first row on this page, from 0.
function dtFirstRow(settings) {
    return dtApi(settings).page.info().start;
}

// Most DataTables events reach the document. The start and end of loading and a new page
// size reach only the table itself, so this puts the handler on every table.
function onEveryTable(event, handler) {
    $(document).on('preInit.dt', function(e, settings) {
        $(dtNode(settings)).off(event + '.everyTable').on(event + '.everyTable', handler);
    });
}

$(document).on('init.dt', function(e, settings) {
    var api = dtApi(settings);
    if (!api.page.info().serverSide) {
        return;
    }
    var timer = null;

    function search(input) {
        clearTimeout(timer);
        if (input.value !== api.search()) {
            api.search(input.value).draw();
        }
    }

    $('.dt-search input', dtWrapper(settings)).off('.DT')
        .on('input.dtTyped', function() {
            clearTimeout(timer);
            timer = setTimeout(search, DT_SEARCH_DELAY, this);
        })
        .on('keydown.dtTyped', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                search(this);
            }
        });
});

// DataTables loading (styles in style.css). DataTables' own "Loading" box
// is hidden. A table that answers within DT_LOADING_DELAY ms looks as it
// did before, so fast tables never flash.
// - No rows yet: after the delay, five grey rows shimmer in place of the
//   empty row. On the first load the empty row is a grey line at once, so
//   its "Loading" text never shows.
// - Rows already shown (page, sort, search): after the delay, a thin bar
//   slides under the header and the rows fade.
// If the request fails, the failure row below takes the table's body.
// A table with its own loading display carries the class dt-own-loading
// and is left alone here, failures included.
var DT_LOADING_DELAY = 200;

// What each table's loading code tracks: the instance that owns its
// loading state, its latest request, its delay timer, and whether it has
// loaded once. Not kept in jQuery data: DataTables reads a table's jQuery
// data as init options and deep-copies them, and a settings object or a
// request refers back to itself.
var dtTables = new WeakMap();

function dtState(table) {
    var state = dtTables.get(table);
    if (!state) {
        state = {};
        dtTables.set(table, state);
    }
    return state;
}

function dtOwnLoading(settings) {
    return $(dtNode(settings)).hasClass('dt-own-loading');
}

function dtVisibleColumns(settings) {
    return dtApi(settings).columns(':visible').count() || 1;
}

function dtClearLoading(settings) {
    var $table = $(dtNode(settings));
    var $body = $table.children('tbody');
    clearTimeout(dtState(dtNode(settings)).timer);
    $(dtWrapper(settings)).removeClass('dt-loading dt-waiting');
    $table.attr('aria-busy', 'false');
    $body.children('tr.dt-skel').remove();
    $body.children('tr.dt-skel-hidden').removeClass('dt-skel-hidden').show();
}

function dtShowLoading(e, settings, loading) {
    if (dtOwnLoading(settings)) {
        return;
    }
    var $table = $(dtNode(settings));
    var state = dtState(dtNode(settings));
    // A table rebuilt with bDestroy keeps its <table> element. A request
    // from the old instance that ends late must not clear the new one.
    if (!loading && state.owner && state.owner !== settings) {
        return;
    }
    // DataTables' own error callback ends processing for a stale request
    // too. While the table's latest request is still out, the table is
    // still loading.
    if (!loading && state.xhr && state.xhr.readyState > 0 && state.xhr.readyState < 4) {
        return;
    }
    dtClearLoading(settings);
    if (!loading) {
        state.owner = null;
        state.loaded = true;
        return;
    }
    state.owner = settings;
    $table.attr('aria-busy', 'true');
    var $wrapper = $(dtWrapper(settings));
    var $body = $table.children('tbody');
    var $rows = $body.children('tr');
    var hasRows = $rows.length > 1 ||
        ($rows.length === 1 && $rows.find('td.dt-empty').length === 0);
    if (!hasRows && !state.loaded) {
        $wrapper.addClass('dt-waiting');
    }
    state.timer = setTimeout(function() {
        $wrapper.removeClass('dt-waiting').addClass('dt-loading');
        if (hasRows) {
            return;
        }
        var cols = dtVisibleColumns(settings);
        $body.children('tr').addClass('dt-skel-hidden').hide();
        var html = '';
        for (var r = 0; r < 5; r++) {
            html += '<tr class="dt-skel" aria-hidden="true">';
            for (var c = 0; c < cols; c++) {
                html += '<td><span class="dt-skel-line" style="width:' + (55 + ((r * 7 + c * 13) % 40)) + '%"></span></td>';
            }
            html += '</tr>';
        }
        $body.append(html);
    }, DT_LOADING_DELAY);
}
onEveryTable('processing.dt', dtShowLoading);
// The first start of loading comes before the table has that handler.
$(document).on('preInit.dt', function(e, settings) {
    dtShowLoading(e, settings, true);
});

// A table whose request fails says so in its body and offers to try
// again. Most grids send their own $.ajax from listRequest() with only a
// success handler, so the failure is caught globally. Each request is
// tied to the table that sent it: DataTables fires 'preXhr' just before
// the grid's $.ajax call, and jQuery's 'ajaxSend' for that call follows
// in the same tick. Only a table's latest request can fail it, so a stale
// request, or another table's request to the same URL, never shows the
// failure row.
var dtSending = null;

$(document).on('preXhr.dt', function(e, settings) {
    if (dtOwnLoading(settings)) {
        return;
    }
    dtSending = settings;
    setTimeout(function() {
        if (dtSending === settings) {
            dtSending = null;
        }
    }, 0);
});

// Whether an answer can fill the table. With the standard data property
// the rows must be an array. A table with its own dataSrc only needs an
// object.
function dtUsable(settings, json) {
    if (json === null || typeof json !== 'object') {
        return false;
    }
    var ajax = dtApi(settings).init().ajax;
    if (ajax && ajax.dataSrc !== undefined && ajax.dataSrc !== 'data' && ajax.dataSrc !== 'aaData') {
        return true;
    }
    return Array.isArray(json.aaData) || Array.isArray(json.data);
}

$(document).ajaxSend(function(e, xhr, options) {
    if (dtSending === null) {
        return;
    }
    var settings = dtSending;
    dtSending = null;
    xhr.dtSettings = settings;
    xhr.dtRequest = { url: options.url, data: options.data };
    dtState(dtNode(settings)).xhr = xhr;
    // An answer the table cannot use (JSON null, a bare string, an error
    // object with no rows) must not reach the grid's success code. That
    // code or DataTables would throw before the loading state ends, or
    // draw an empty table over newer rows when the answer is stale.
    // Failing the JSON conversion sends it to ajaxError instead, where
    // only the table's latest request shows the failure row.
    var toJson = options.converters && options.converters['text json'];
    if (typeof toJson === 'function') {
        options.converters['text json'] = function(text) {
            var json = toJson(text);
            if (!dtUsable(settings, json)) {
                throw new Error('The answer has no rows for the table');
            }
            return json;
        };
    }
    // A grid that asks for text and parses it itself never reaches that
    // conversion. If its answer is unusable and is still the table's
    // latest request once the grid's code has run, the table gets the
    // failure row, whether that code threw or drew an empty table.
    var filter = options.dataFilter;
    options.dataFilter = function(data, type) {
        var out = filter ? filter.call(this, data, type) : data;
        if ($.inArray('json', options.dataTypes) !== -1) {
            return out;
        }
        var parsed;
        try {
            parsed = typeof out === 'string' ? JSON.parse(out) : out;
        } catch (_) {
            return out;
        }
        if (!dtUsable(settings, parsed)) {
            setTimeout(function() {
                if (dtState(dtNode(settings)).xhr === xhr && document.body.contains(dtNode(settings))) {
                    dtShowFailure(settings, null);
                }
            }, 0);
        }
        return out;
    };
});

// A table rebuilt with bDestroy keeps its <table> element. Its old
// request is aborted, so a late answer cannot draw stale rows into the
// new table or replace its failure row.
$(document).on('destroy.dt', function(e, settings) {
    var state = dtState(dtNode(settings));
    var xhr = state.xhr;
    clearTimeout(state.timer);
    state.xhr = null;
    state.owner = null;
    if (xhr && xhr.dtSettings === settings && typeof xhr.abort === 'function') {
        xhr.abort();
    }
    // The next instance on this <table> starts with its own first load.
    // The abort above ends processing at once, which sets the flag, so
    // the reset comes after it.
    state.loaded = false;
});

// An ended session gets no failure row: the page goes to the login page.
// The complete handler in $.ajaxSetup below does that for most requests,
// but a grid that passes its own complete replaces that handler, so the
// failure handler sends the page there too.
function dtSessionExpired(xhr) {
    if (!xhr || (xhr.status !== 401 && xhr.status !== 440)) {
        return false;
    }
    try {
        var body = JSON.parse(xhr.responseText);
        return !!body && (body.error === 'session_expired' ||
            (!!body.error && body.error.code === 'session_expired'));
    } catch (_) {
        return false;
    }
}

function dtFailedRow(settings, xhr) {
    var $td = $('<td class="dt-empty">').attr('colspan', dtVisibleColumns(settings));
    if (xhr && xhr.status === 403) {
        $td.text(intelisSettings.texts.noAccess);
    } else {
        $td.text(intelisSettings.texts.notLoaded + ' ');
        $('<a href="#" class="dt-retry">').text(intelisSettings.texts.tryAgain).appendTo($td);
    }
    return $('<tr class="dt-error">').append($td);
}

function dtShowFailure(settings, xhr) {
    // Not processing(false): DataTables ignores it until the rows are drawn, and no rows come.
    dtShowLoading(null, settings, false);
    $(dtNode(settings)).children('tbody').empty().append(dtFailedRow(settings, xhr));
}

$(document).ajaxError(function(e, xhr, request, thrown) {
    var settings = xhr && xhr.dtSettings;
    // An abort is a newer request or a rebuild replacing this one.
    if (!settings || thrown === 'abort' || xhr.statusText === 'abort') {
        return;
    }
    if (dtSessionExpired(xhr)) {
        window.location.href = '/login/login.php?e=timeout';
        return;
    }
    if (dtState(dtNode(settings)).xhr !== xhr || !document.body.contains(dtNode(settings))) {
        return;
    }
    dtShowFailure(settings, xhr);
});

$(document).on('click', 'table.dataTable tr.dt-error a.dt-retry', function(e) {
    e.preventDefault();
    var api = $(this).closest('table').DataTable();
    if (api.page.info().serverSide) {
        api.draw(false);
    } else {
        api.ajax.reload(null, false);
    }
});

// The failure row above replaces DataTables' alert for a failed or
// unreadable response. Other DataTables warnings still show as before.
$.fn.dataTable.ext.errMode = function(settings, techNote, message) {
    if (techNote === 1 || techNote === 7) {
        console.warn(message);
        return;
    }
    alert(message);
};

// A text as HTML, for the places that build their HTML as a string.
function htmlText(text) {
    return $('<div>').text(text).html();
}

// What the page says while a sync runs.
function syncMessage(text) {
    return '<h3>' + htmlText(text) + '<br>' + htmlText(intelisSettings.texts.pleaseWait) + '</h3>';
}

// The "Please wait" card of $.blockUI()
BlockBlock.defaults.message = intelisSettings.texts.pleaseWait;
BlockBlock.defaults.slowMessage = intelisSettings.texts.longerThanUsual;

$.ajaxSetup({
    beforeSend: function(xhr, settings) {
        if (settings.type === 'POST' || settings.type === 'PUT' || settings.type === 'DELETE') {
            xhr.setRequestHeader('X-CSRF-Token', window.csrf_token);
        }
    },
    complete: function(xhr) {
        const redirectUrl = '/login/login.php?e=timeout';
        // Fast path: standard status codes
        if (xhr && (xhr.status === 401 || xhr.status === 440)) {
            window.location.href = redirectUrl;
            return;
        }
        // Optional fallback: if some proxy rewrites to 200 with a JSON flag
        try {
            const body = JSON.parse(xhr.responseText || '{}');
            if (body && body.error === 'session_expired') {
                window.location.href = redirectUrl;
            }
        } catch (_) {
            /* ignore non-JSON */
        }
    }
});

// ---- CSRF token hardening -------------------------------------------------
// Ensure the CSRF token reaches the server for every state-changing,
// same-origin request, regardless of how it is made: jQuery AJAX (above),
// native fetch/XMLHttpRequest, and any form submission (including forms
// submitted programmatically via the native HTMLFormElement.submit()).
(function() {
    var UNSAFE_METHOD = /^(POST|PUT|PATCH|DELETE)$/i;

    function isSameOrigin(url) {
        try {
            return new URL(url, window.location.href).origin === window.location.origin;
        } catch (e) {
            return true; // relative path -> same origin
        }
    }

    // --- Forms: add/refresh a hidden csrf_token field on non-GET forms.
    function injectCsrfIntoForm(form) {
        if (!form || form.tagName !== 'FORM') {
            return;
        }
        var method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (method === 'GET') {
            return; // GET is not CSRF-checked; avoid leaking the token in the URL
        }
        var field = form.querySelector('input[name="csrf_token"]');
        if (field) {
            field.value = window.csrf_token;
        } else {
            field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'csrf_token';
            field.value = window.csrf_token;
            form.appendChild(field);
        }
    }
    window.injectCsrfIntoForm = injectCsrfIntoForm;

    // Native programmatic submit (e.g. document.getElementById('x').submit())
    // does NOT trigger submit-event handlers, so inject before it fires.
    if (window.HTMLFormElement && HTMLFormElement.prototype.submit) {
        var originalSubmit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function() {
            injectCsrfIntoForm(this);
            return originalSubmit.apply(this, arguments);
        };
    }

    // --- Native fetch(): add the header for unsafe, same-origin requests.
    if (window.fetch) {
        var originalFetch = window.fetch.bind(window);
        window.fetch = function(input, init) {
            init = init || {};
            var url = (typeof input === 'string') ? input : (input && input.url) || '';
            var method = init.method || (typeof input === 'object' && input.method) || 'GET';
            if (UNSAFE_METHOD.test(method) && isSameOrigin(url)) {
                var headers = new Headers(init.headers || (typeof input === 'object' ? input.headers : undefined) || {});
                if (!headers.has('X-CSRF-Token')) {
                    headers.set('X-CSRF-Token', window.csrf_token);
                }
                init.headers = headers;
            }
            return originalFetch(input, init);
        };
    }

    // --- Native XMLHttpRequest: add the header on send() for unsafe,
    // same-origin requests, unless the caller (e.g. jQuery) already set it.
    var origSetRequestHeader = XMLHttpRequest.prototype.setRequestHeader;
    XMLHttpRequest.prototype.setRequestHeader = function(name, value) {
        if (String(name).toLowerCase() === 'x-csrf-token') {
            this.__csrfHeaderSet = true;
        }
        return origSetRequestHeader.apply(this, arguments);
    };
    var origOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function(method, url) {
        this.__csrfUnsafe = UNSAFE_METHOD.test(method || '') && isSameOrigin(url || '');
        return origOpen.apply(this, arguments);
    };
    var origSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function() {
        if (this.__csrfUnsafe && !this.__csrfHeaderSet) {
            try {
                this.setRequestHeader('X-CSRF-Token', window.csrf_token);
            } catch (e) {
                /* headers already sent; ignore */
            }
        }
        return origSend.apply(this, arguments);
    };
})();
// ---------------------------------------------------------------------------


function setCrossLogin() {
    StorageHelper.storeInSessionStorage('crosslogin', 'true');
}


// Manifest activation errors need to linger so labs can read the full
// reason (e.g. "registered to a different testing lab"). Success toasts stay
// at the default short timeout. The toast has a close button, so a long
// duration is safe -- it can be dismissed early. Used only by the manifest
// verify/sync flow below, which runs solely on the Add Samples pages.
const MANIFEST_ERROR_TOAST_MS = 15000;

function verifyManifest(testType) {
    let manifestCode = $("#manifestCode").val().trim();
    if (!manifestCode) {
        alert(intelisSettings.texts.enterManifestCode);
        return;
    }

    $.blockUI();
    $.post(
        "/manifests/verify.php", {
            manifestCode: manifestCode,
            testType: testType
        },
        function(data) {
            $.unblockUI();

            try {
                if (typeof data === 'string') data = data.trim();
                if (!data) {
                    toast.error(intelisSettings.texts.manifestNotVerified, '', MANIFEST_ERROR_TOAST_MS);
                    if (typeof reportError === 'function') {
                        reportError('Unable to verify manifest: ' + manifestCode + ' (empty response)', { type: 'sync_error' });
                    }
                    return;
                }

                let response = data;
                if (typeof data === 'string') {
                    try {
                        response = JSON.parse(data);
                    } catch (_) {
                        /* legacy string fallback */
                    }
                }

                // Object response with status
                if (typeof response === 'object' && response !== null) {
                    // Only a path on this site becomes a link: never javascript: or another host.
                    if (response.status === 'not-found' && response.manifestPage && /^\/(?!\/)/.test(String(response.manifestPage.url || ''))) {
                        // A manifest of another module (e.g. a TB code on the CD4 page).
                        // Built from nodes: the code, the module names and the
                        // link text are set as text, never read as markup.
                        let moduleName = String(response.manifestPage.label || '');
                        let thisModule = $('#manifestCode').data('module-label');
                        let $message = $('<span></span>').append(
                            document.createTextNode(intelisSettings.texts.manifest + ' ' + manifestCode + ' ' + intelisSettings.texts.isManifestFor + ' '),
                            $('<strong></strong>').text(moduleName),
                            document.createTextNode('. ' + (thisModule
                                ? intelisSettings.texts.pageAddsOnly.replace('%s', thisModule) + ' '
                                : '')),
                            $('<br>'),
                            $('<a></a>')
                                .attr('href', encodeURI(response.manifestPage.url))
                                .css({'pointer-events': 'auto', 'text-decoration': 'underline'})
                                .text(intelisSettings.texts.openAddSamplesFor + ' ' + moduleName)
                        );
                        toast.error($message, '', MANIFEST_ERROR_TOAST_MS);
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                        return;
                    }
                    if (response.status === 'not-found') {
                        toast.error(intelisSettings.texts.noManifestWithCode + ' ' + manifestCode, '', MANIFEST_ERROR_TOAST_MS);
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                        return;
                    }
                    if (response.status === 'wrong-lab') {
                        let otherLab = response.labName ? (' (' + response.labName + ')') : '';
                        toast.error(intelisSettings.texts.manifest + ' ' + manifestCode + ' ' + intelisSettings.texts.manifestOfOtherLab + otherLab + '.', '', MANIFEST_ERROR_TOAST_MS);
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                        return;
                    }
                    if (response.status === 'match') {
                        $('.activateSample').show();
                        toast.success(intelisSettings.texts.manifestLoaded + ' ' + manifestCode);
                        loadRequestData(); // init once or reload
                        return;
                    }
                    if (response.status === null || response.status === 'mismatch') {
                        syncManifestFromSTS(testType);
                        return;
                    }
                } else {
                    syncManifestFromSTS(testType);
                    return;
                }
            } catch (e) {
                console.error(e);
                toast.error(intelisSettings.texts.manifestError, '', MANIFEST_ERROR_TOAST_MS);
                if (typeof reportError === 'function') {
                    reportError(e, { type: 'sync_error', context: 'verifyManifest for ' + manifestCode });
                }
                $('.activateSample').hide();
                $('#sampleId').val('');
            }
        }
    ).fail(function(xhr) {
        // Without this the overlay stayed up for good on any server error.
        $.unblockUI();
        toast.error(ajaxErrorMessage(xhr, intelisSettings.texts.manifestNotVerified), '', MANIFEST_ERROR_TOAST_MS);
        $('.activateSample').hide();
        $('#sampleId').val('');
    });
}

function syncManifestFromSTS(testType) {
    let manifestCode = $("#manifestCode").val().trim();
    if (manifestCode != "") {
        $.blockUI();

        $.post("/tasks/remote/requests-receiver.php", {
                manifestCode: manifestCode,
                testType: testType
            },
            function(data) {
                $.unblockUI();
                let parsed;
                try {

                    if (!data) {
                        toast.error(intelisSettings.texts.manifestNotSynced + ' ' + manifestCode, '', MANIFEST_ERROR_TOAST_MS);
                        if (typeof reportError === 'function') {
                            reportError('Unable to sync manifest: ' + manifestCode + ' (empty response from STS)', { type: 'sync_error' });
                        }
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                        return;
                    }
                    let parsed;
                    try {
                        parsed = JSON.parse(data);
                    } catch (err) {
                        toast.error(intelisSettings.texts.manifestBadAnswer + ' ' + manifestCode, '', MANIFEST_ERROR_TOAST_MS);
                        if (typeof reportError === 'function') {
                            reportError(err, { type: 'sync_error', context: 'Invalid server response for manifest ' + manifestCode + '\nServer response: ' + String(data).substring(0, 2000) });
                        }
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                        return;
                    }
                    if (
                        parsed == null ||
                        (typeof parsed === 'object' && Object.keys(parsed).length === 0)
                    ) {
                        toast.error(intelisSettings.texts.manifestNoSamples + ' ' + manifestCode + '. ' + intelisSettings.texts.tryAgainOrSupport, '', MANIFEST_ERROR_TOAST_MS);
                        if (typeof reportError === 'function') {
                            reportError('Unable to find or sync samples from manifest: ' + manifestCode, { type: 'sync_error', context: 'Parsed value: ' + JSON.stringify(parsed) });
                        }
                        $('.activateSample').hide();
                        $('#sampleId').val('');
                    } else {
                        toast.success(intelisSettings.texts.manifestSynced + ' ' + manifestCode);
                        $('.activateSample').show();
                        $('#sampleId').val(data);
                    }
                    loadRequestData();
                } catch (e) {
                    toast.error(intelisSettings.texts.manifestError + ' ' + manifestCode, '', MANIFEST_ERROR_TOAST_MS);
                    if (typeof reportError === 'function') {
                        reportError(e, { type: 'sync_error', context: 'syncManifestFromSTS for ' + manifestCode });
                    }
                    $('.activateSample').hide();
                    $('#sampleId').val('');
                }
            })
            .fail(function(xhr) {
                // Without this the overlay stayed up for good on any server error.
                $.unblockUI();
                toast.error(xhr.status === 503
                    ? intelisSettings.texts.otherSyncRunning
                    : intelisSettings.texts.manifestNotSynced + ' ' + manifestCode, '', MANIFEST_ERROR_TOAST_MS);
                $('.activateSample').hide();
                $('#sampleId').val('');
            });
    } else {
        alert(intelisSettings.texts.enterValidManifestCode);
    }
}

// Whether this is a lab that syncs with an STS
const remoteSync = intelisSettings.remoteSync;
let globalDayjsDateFormat = intelisSettings.dates.systemFormat;
let systemTimezone = intelisSettings.timezone;

function receiveMetaData() {
    if (!navigator.onLine) {
        alert(intelisSettings.texts.connectToSync);
        return false;
    }

    if (remoteSync) {
        $.blockUI({
            message: syncMessage(intelisSettings.texts.receivingMetadata)
        });
        $.ajax({
                url: "/tasks/remote/sts-metadata-receiver.php",
            })
            .done(function(data) {
                console.log("Metadata Synced | STS -> LIS");
                $.unblockUI();
            })
            .fail(function() {
                $.unblockUI();
                alert(intelisSettings.texts.syncFailed);
            })
            .always(function() {
                sendLabMetaData();
            });
    }
}

function sendLabMetaData() {
    if (!navigator.onLine) {
        alert(intelisSettings.texts.connectToSync);
        return false;
    }

    if (remoteSync) {
        $.blockUI({
            message: syncMessage(intelisSettings.texts.sendingMetadata)
        });
        $.ajax({
                url: "/tasks/remote/lab-metadata-sender.php",
            })
            .done(function(data) {
                console.log("Lab Metadata Synced | LIS -> STS");
                $.unblockUI();
            })
            .fail(function() {
                $.unblockUI();
                alert(intelisSettings.texts.syncFailed);
            })
            .always(function() {
                sendTestResults();
            });
    }
}

function sendTestResults() {

    $.blockUI({
        message: syncMessage(intelisSettings.texts.sendingResults)
    });

    if (remoteSync) {
        $.ajax({
                url: "/tasks/remote/results-sender.php",
            })
            .done(function(data) {
                console.log("Results Synced | LIS -> STS");
                $.unblockUI();
            })
            .fail(function() {
                $.unblockUI();
                alert(intelisSettings.texts.syncFailed);
            })
            .always(function() {
                receiveTestRequests();
            });
    }
}


function receiveTestRequests() {
    $.blockUI({
        message: syncMessage(intelisSettings.texts.receivingRequests)
    });

    if (remoteSync) {
        $.ajax({
                url: "/tasks/remote/requests-receiver.php",
            })
            .done(function(data) {
                console.log("Requests Synced | STS -> LIS");
                $.unblockUI();
            })
            .fail(function(xhr) {
                $.unblockUI();
                alert(xhr.status === 503
                    ? intelisSettings.texts.otherSyncRunning
                    : intelisSettings.texts.syncFailed);
            });
    }
}

if (remoteSync) {
    (function getLastSTSSyncDateTime() {
        let currentDateTime = new Date();
        $.ajax({
            url: '/tasks/remote/get-last-sts-sync-datetime.php',
            cache: false,
            success: function(lastSyncDateString) {
                if (lastSyncDateString != null && lastSyncDateString != undefined) {
                    $('.lastSyncDateTime').text(lastSyncDateString).parent().show();
                    $('.syncHistoryDiv').show();
                }
            },
            error: function(data) {}
        });
        setTimeout(getLastSTSSyncDateTime, 15 * 60 * 1000);
    })();

    // Every 15 minutes check that the STS answers. The dot by the user name
    // says so at a glance, and the page notices say what it means. It waits for the
    // page, because the notices load after this file.
    $(function checkSTSConnection() {
        $.ajax({
            url: stsURL + '/api/version.php',
            cache: false,
            success: function(data) {
                $('.is-remote-server-reachable').fadeIn(1000)
                    .css('color', '#4dbc3c')
                    .attr('title', intelisSettings.texts.stsReachable);
                if (window.IntelisNotices) {
                    IntelisNotices.remove('sts-unreachable');
                }
            },
            error: function() {
                $('.is-remote-server-reachable').fadeIn(1000)
                    .css('color', 'red')
                    .attr('title', intelisSettings.texts.stsUnreachable);
                if (window.IntelisNotices) {
                    IntelisNotices.add({
                        id: 'sts-unreachable',
                        level: 'warning',
                        title: intelisSettings.texts.stsUnreachable,
                        text: intelisSettings.texts.syncsLater
                    });
                }
            }
        });
        setTimeout(checkSTSConnection, 15 * 60 * 1000);
    });
}



function screenshot(supportId, attached) {
    if (supportId != "" && attached == 'yes') {
        closeModal();
        html2canvas(document.querySelector("#lis-body")).then(canvas => {
            dataURL = canvas.toDataURL();
            $.blockUI();
            $.post("/support/save-screenshot.php", {
                    image: dataURL,
                    supportId: supportId
                },
                function(data) {
                    $.unblockUI();
                    alert(intelisSettings.texts.messageSent);
                });
        });
    } else {
        closeModal();
        $.blockUI();
        $.post("/support/save-screenshot.php", {
                supportId: supportId
            },
            function(data) {
                $.unblockUI();
                alert(intelisSettings.texts.messageSent);
            });
    }
}



jQuery('.daterange,#daterange,#sampleCollectionDate,#sampleTestDate,#printSampleCollectionDate,#printSampleTestDate,#vlSampleCollectionDate,#eidSampleCollectionDate,#covid19SampleCollectionDate,#recencySampleCollectionDate,#hepatitisSampleCollectionDate,#hvlSampleTestDate,#printDate,#hvlSampleTestDate')
    .on('cancel.daterangepicker', function(ev, picker) {
        $(this).val('');
    });


jQuery('.forceNumeric').on('input', function() {
    this.value = this.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1');
});

jQuery('#ageInYears').on('input', function() {
    let age = Math.round(parseFloat(this.value));
    if (Number.isNaN(age)) {
        this.value = '';
    } else if (age > 150) {
        this.value = 150;
    } else if (age < 0) {
        this.value = 0;
    } else {
        this.value = age;
    }
});


function calculateAgeInYears(calcFrom, calcTo) {
    var dateOfBirth = IntelisDate($("#" + calcFrom).val(), intelisSettings.dates.rangeFormat);
    $("#" + calcTo).val(IntelisDate().diff(dateOfBirth, 'year'));
}

// Call before the form checks. A date of birth marked requiredWithoutAge may stay blank
// when the user gives an age in its place.
function requireDobWithoutAge() {
    const noAge = $('#ageInYears, #ageInMonths').toArray().every((box) => box.value.trim() === '');
    const dob = $('#dob.requiredWithoutAge').toggleClass('isRequired', noAge);
    if (!noAge) {
        // An earlier try to save may have marked it
        dob.css('background-color', '');
    }
}

function getAge() {
    const dob = String($("#dob").val() ?? '').trim();

    if (dob && dob != "") {
        $("#ageInYears, #ageInMonths").val(""); // ✅ clears both first
        const age = Utilities.getAgeFromDob(dob, globalDayjsDateFormat);
        if (age.years && age.years >= 1) {
            $("#ageInYears").val(age.years);
        } else {
            $("#ageInMonths").val(age.months); // ✅ sets months for < 1 year
        }
    }
}

// Covers the page while the server makes a PDF, and says so.
function blockForPdf() {
    $.blockUI({
        message: '<h3><span class="fa-solid fa-spinner fa-spin" aria-hidden="true"></span> '
            + htmlText(intelisSettings.texts.preparingPdf) + '...</h3><p>'
            + htmlText(intelisSettings.texts.pdfOpensInTab) + '</p>'
    });
}

// What a list asks its page for: the page, the order and the search. DataTables names these
// draw, start and order. The pages read the names it used before 1.10.
function listFields(request) {
    var fields = [];
    function add(name, value) {
        fields.push({ name: name, value: value });
    }
    $.each(request, function(name, value) {
        // Everything else was added by a script on the page, such as countLater.
        if (['draw', 'columns', 'order', 'start', 'length', 'search'].indexOf(name) === -1) {
            add(name, value);
        }
    });
    if (!request.columns) {
        return fields;  // a list that loads all its rows at once
    }
    add('sEcho', request.draw);
    add('iColumns', request.columns.length);
    add('sColumns', request.columns.map(function(column) { return column.name; }).join(','));
    add('iDisplayStart', request.start);
    add('iDisplayLength', request.length);
    request.columns.forEach(function(column, i) {
        add('mDataProp_' + i, column.data);
        add('sSearch_' + i, column.search.value);
        add('bRegex_' + i, column.search.regex);
        add('bSearchable_' + i, column.searchable);
        add('bSortable_' + i, column.orderable);
    });
    add('sSearch', request.search.value);
    add('bRegex', request.search.regex);
    request.order.forEach(function(order, i) {
        add('iSortCol_' + i, order.column);
        add('sSortDir_' + i, order.dir);
    });
    add('iSortingCols', request.order.length);
    return fields;
}

/**
 * Keeps only the latest request of a report: a new search cancels the one before it, so an
 * older answer that comes later never replaces the newer one.
 *
 *   latestOnly('rejections', $.post(url, filters, show));
 */
var latestRequests = {};
function latestOnly(name, request) {
    var older = latestRequests[name];
    latestRequests[name] = request;
    if (older && older !== request) {
        older.abort();
    }
    return request;
}

/**
 * The "ajax" option of a list:
 *
 *   ajax: listRequest('get-samples.php', function() { return { lab: $('#lab').val() }; })
 *
 * filters: returns the filters of the page, by the names the answering page reads
 * options: more options for $.ajax()
 */
function listRequest(url, filters, options) {
    return function(request, show) {
        var fields = listFields(request);
        $.each(filters ? filters() : {}, function(name, value) {
            fields.push({ name: name, value: value });
        });
        $.ajax($.extend({ dataType: 'json', type: 'POST', url: url, data: fields, success: show }, options));
    };
}

// The total comes later: a table with the class "dt-count-later" shows its rows as soon
// as they arrive, and asks for their total in a second request (App\Utilities\ListTotal).
// Until then the pager offers one more page, and the text below the table says "counting total...".
function dtCountsLater(settings) {
    return $(dtNode(settings)).hasClass('dt-count-later');
}

// The number of the last row on this page.
function dtLastRow(settings) {
    return dtApi(settings).page.info().end;
}

// The print checks read the total from the field named in the table's data-total-field.
function dtTellTotal(settings, total) {
    $('#' + $(dtNode(settings)).data('total-field')).val(total);
}

// The same list on another page, or in another order, has the same total.
function dtListKey(request) {
    return request.url + '?' + String(request.data)
        .replace(/(^|&)(sEcho|iDisplayStart|iDisplayLength|iSortingCols|iSortCol_\d+|sSortDir_\d+|countAgain)=[^&]*/g, '');
}

function dtShowTotal(settings, total) {
    settings.totalText = null;
    // A printed row keeps its place in the page numbers. See removePrintedRows().
    $.each(settings.printedRows || {}, function(start, count) {
        total += count;
    });
    // DataTables has no public call that sets the total and leaves the rows alone.
    settings.recordsTotal = settings.recordsDisplay = total;
    var ofPage = dtApi(settings).init().drawCallback;
    settings.callbacks.draw.forEach(function(redraw) {
        // These write the text below the table and the page numbers.
        if (redraw !== ofPage) {
            redraw(settings);
        }
    });
    dtLeaveEmptyPage(settings);
}

// Next was open before the total was known, and may have led past the last page.
function dtLeaveEmptyPage(settings) {
    var page = dtApi(settings).page.info();
    if (!settings.totalText && page.recordsDisplay > 0 && page.start >= page.recordsDisplay) {
        dtApi(settings).page('last').draw(false);
    }
}

function dtShowNoTotal(settings) {
    if (!settings.totalText) {
        return;
    }
    var counting = settings.totalText === 'counting';
    var text = intelisSettings.texts.table.info;
    if (counting) {
        // "Showing 1 to 100", without the "of ... entries" after it.
        text = text.slice(0, text.indexOf('_END_') + '_END_'.length);
    }
    text = text
        .replace(/_START_/g, dtFirstRow(settings) + 1)
        .replace(/_END_/g, dtLastRow(settings))
        .replace(/_TOTAL_/g, settings.totalText);
    $('.dt-info', dtWrapper(settings)).each(function() {
        $(this).text(text);
        if (counting) {
            $(this).append('<span class="dt-counting"><span class="fa-solid fa-spinner fa-spin" aria-hidden="true"></span> '
                + htmlText(intelisSettings.texts.countingTotal) + '</span>');
        }
    });
}

function dtCount(settings, state, request, key) {
    if (state.counting && state.counting.key === key) {
        return;
    }
    var counting = state.counting = { key: key };
    var failed = function() {
        if (state.counting === counting && state.uncounted === key && settings.totalText) {
            if (dtFirstRow(settings) > 0 && dtLastRow(settings) <= dtFirstRow(settings)) {
                // An empty page past the last one: go back to the results.
                dtApi(settings).page('previous').draw(false);
                return;
            }
            settings.totalText = dtLastRow(settings) + '+';
            dtShowNoTotal(settings);
        }
    };
    $.ajax({
        url: request.url,
        type: 'POST',
        dataType: 'json',
        data: request.data + '&countOnly=1'
    }).done(function(json) {
        var total = json ? parseInt(json.iTotalDisplayRecords, 10) : NaN;
        if (isNaN(total)) {
            failed();
            return;
        }
        if (state.counting !== counting) {
            return;
        }
        state.total = { key: key, rows: total };
        if (state.uncounted === key) {
            dtTellTotal(settings, total);
            dtShowTotal(settings, total);
        }
    }).fail(failed).always(function() {
        if (state.counting === counting) {
            state.counting = null;
        }
    });
}

// Before a reload after a print: no total from before the print may show.
function dtForgetTotal(settings) {
    var state = dtState(dtNode(settings));
    settings.countAgain = true;
    state.total = state.counting = state.uncounted = null;
}

// After a print: a count that is still running may have read the printed rows.
function dtCountAgain(settings, printed) {
    var state = dtState(dtNode(settings));
    settings.countAgain = true;
    if (state.total) {
        state.total.rows -= printed;
    }
    if (state.counting) {
        var key = state.counting.key;
        state.counting = null;
        if (state.uncounted === key) {
            var request = state.xhr.dtRequest;
            dtCount(settings, state, { url: request.url, data: request.data + '&countAgain=1' }, key);
        }
    }
}

$(document).on('preXhr.dt', function(e, settings, request) {
    if (settings.countAgain) {
        settings.countAgain = false;
        request.countAgain = 1;
    }
    if (dtCountsLater(settings)) {
        request.countLater = 1;
        dtState(dtNode(settings)).request = request;
    }
}).on('xhr.dt', function(e, settings, json) {
    var state = dtState(dtNode(settings));
    // An answer to an earlier request comes late: DataTables does not show it.
    if (!json || !dtCountsLater(settings) || !state.xhr || !state.xhr.dtRequest
        || Number(json.sEcho) !== state.request.draw) {
        return;
    }
    state.uncounted = null;
    settings.totalText = null;
    dtTellTotal(settings, '');
    if (state.xhr.getResponseHeader('X-List-Total') !== 'later') {
        dtTellTotal(settings, Number(json.iTotalDisplayRecords));
        return;
    }
    var start = Number(state.request.start);
    var length = Number(state.request.length);
    var end = start + json.aaData.length;
    if ((length < 0 || json.aaData.length < length) && (json.aaData.length > 0 || start === 0)) {
        // The last page: its last row is the total.
        json.iTotalRecords = json.iTotalDisplayRecords = end;
        dtTellTotal(settings, end);
        return;
    }
    var key = dtListKey(state.xhr.dtRequest);
    var known = state.total && state.total.key === key && state.total.rows > end && json.aaData.length > 0;
    json.iTotalRecords = json.iTotalDisplayRecords = known ? state.total.rows :
        // Next led past the last page: no more pages to offer.
        (json.aaData.length > 0 ? end + 1 : end);
    settings.totalText = known ? null : 'counting';
    state.uncounted = key;
    dtCount(settings, state, state.xhr.dtRequest, key);
}).on('draw.dt', function(e, settings) {
    dtShowNoTotal(settings);
    if (dtCountsLater(settings)) {
        dtLeaveEmptyPage(settings);
    }
});

// Until the first page loads again, a removed row keeps its place in the page numbers.
$(document).on('preXhr.dt', function (e, settings, request) {
    settings.rowsLoading = true;
    if (!settings.printedRows) {
        return;
    }
    if (dtFirstRow(settings) === 0) {
        settings.printedRows = null;
        return;
    }
    // The server's list is shorter now. Without this, Next skips as many unprinted results.
    $.each(settings.printedRows, function (start, count) {
        if (Number(start) < dtFirstRow(settings)) {
            request.start -= count;
        } else if (Number(start) === dtFirstRow(settings)) {
            // Back on this page: the rows after it belong to the next page.
            request.length -= count;
        }
    });
}).on('xhr.dt', function (e, settings, json) {
    $.each((json && settings.printedRows) || {}, function (start, count) {
        json.iTotalRecords = Number(json.iTotalRecords) + count;
        json.iTotalDisplayRecords = Number(json.iTotalDisplayRecords) + count;
    });
}).on('draw.dt', function (e, settings) {
    settings.rowsLoading = false;
});
onEveryTable('length.dt', function (e, settings) {
    // The counts belong to pages of the old size.
    if (settings.printedRows) {
        dtApi(settings).page('first');
    }
});

/**
 * After a print: takes the printed rows off the "not yet printed" list. It reloads the list
 * only when the page cannot tell what is left: a printed row is on another page, the server did
 * not mark a row as printed, the list is still loading, or no row is left here.
 * The "already printed" list reloads when its tab opens. A second print changes no list.
 *
 * unprinted, printed: the two tables, null when not loaded yet or when its tab always reloads it
 * ids: the samples asked for, or none when the whole list was printed
 * marked: the samples the server has a print date for. See ResultPrintRecorder::answer().
 */
function removePrintedRows(unprinted, printed, ids, marked) {
    if (printed) {
        $('a[href="#printedData"]').off('shown.bs.tab.printed').one('shown.bs.tab.printed', function () {
            dtForgetTotal(printed.settings()[0]);
            printed.draw();
        });
    }
    if (!unprinted) {
        return;
    }
    var settings = unprinted.settings()[0];
    var boxes = $(dtNode(settings)).find('.checkRows');
    var done = boxes.filter(function () {
        return ids.indexOf(this.value) !== -1;
    });
    var notMarked = ids.some(function (id) {
        return marked.indexOf(id) === -1;
    });
    if (ids.length === 0 || notMarked || done.length < ids.length || done.length === boxes.length || settings.rowsLoading) {
        dtForgetTotal(settings);
        unprinted.draw();
        return;
    }
    // A single print of a ticked row: the click takes it out of the selection.
    done.filter(':checked').trigger('click');
    done.closest('tr').remove();
    // How many rows left each page, by the page's first row.
    var start = dtFirstRow(settings);
    settings.printedRows = settings.printedRows || {};
    settings.printedRows[start] = (settings.printedRows[start] || 0) + done.length;
    dtCountAgain(settings, done.length);
}

/**
 * After a print: opens the PDF. When results changed while it was being made, their pages show
 * the old results, so a pop-up names the samples first and its button opens the PDF. With no
 * file, every page was old, and there is no PDF to open.
 *
 * answer: what ResultPrintRecorder::answer() sent
 */
function openResultPdf(answer) {
    var open = answer.file ? function () {
        window.open('/download.php?f=' + answer.file, '_blank');
    } : null;
    if (!answer.changed.length) {
        open();
        return;
    }
    showChangedResults(
        open
            ? intelisSettings.texts.changedInPdf
            : intelisSettings.texts.pdfNotOpened,
        answer.changed,
        intelisSettings.texts.printAgain,
        open
    );
}

/** The pop-up of openResultPdf(). open: what its "Open the PDF" button does, or null for no such button. */
function showChangedResults(message, codes, advice, open) {
    var popUp = $('<div class="modal fade" tabindex="-1" role="alertdialog" aria-modal="true" data-backdrop="static">'
        + '<div class="modal-dialog"><div class="modal-content">'
        + '<div class="modal-body"><p></p><ul style="max-height:40vh;overflow-y:auto;"></ul><p></p></div>'
        + '<div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal"></button></div>'
        + '</div></div></div>');
    popUp.attr('aria-label', message);
    popUp.find('p').first().text(message).end().last().text(advice);
    codes.forEach(function (code) {
        $('<li>').text(code).appendTo(popUp.find('ul'));
    });
    popUp.find('button').text(intelisSettings.texts.close);
    if (open) {
        $('<button type="button" class="btn btn-primary" data-dismiss="modal">')
            .text(intelisSettings.texts.openPdf)
            .on('click', open)
            .appendTo(popUp.find('.modal-footer'));
    }
    popUp.on('hidden.bs.modal', function () {
        popUp.remove();
    }).appendTo(document.body).modal('show');
}

// The readable message of a failed AJAX call. The server answers an error as
// {"error":{"message":...}} (ErrorResponseGenerator); the raw body is never shown.
function ajaxErrorMessage(xhr, fallback) {
    var json = xhr && xhr.responseJSON;
    var message = json && json.error ? json.error.message : null;
    return typeof message === 'string' && message.trim() !== '' ? message : fallback;
}

function editableSelect(id, _fieldName, table, _placeholder) {
    $("#" + id).mentat({
        placeholder: _placeholder,
        minimumInputLength: 0,
        width: '100%',
        allowClear: true,
        id: function(bond) {
            return bond._id;
        },
        ajax: {
            placeholder: intelisSettings.texts.typeToSearch,
            url: "/includes/get-data-list-for-generic.php",
            dataType: 'json',
            delay: 250,
            data: function(params) {
                return {
                    fieldName: _fieldName,
                    tableName: table,
                    q: params.term, // search term
                    page: params.page
                };
            },
            processResults: function(data, params) {
                params.page = params.page || 1;
                return {
                    results: data.result,
                    pagination: {
                        more: (params.page * 30) < data.total_count
                    }
                };
            },
            //cache: true
        },
        decodeText: true
    });
}


function clearCache() {
    $.ajax({
        url: '/includes/purge-cache.php',
        cache: false,
        success: function(data) {
            toast.success(intelisSettings.texts.cacheCleared);
        },
        error: function() {
            console.error("An error occurred while clearing the cache.");
        }
    });
}

function forceMetadataSync(tbl) {
    if (tbl != "") {
        $.blockUI();
        $.post("/common/force-metadata-sync.php", {
                table: tbl
            },
            function(data) {
                $.unblockUI();
                toast.success(intelisSettings.texts.synced);
            });
    }
    $.unblockUI();
}

function checkCollectionDate(collectionDate, allowFutureDate = false) {
    if (collectionDate != "") {
        const dateC = collectionDate.split(" ");
        dt = dateC[0];
        f = dt.split("-");
        cDate = f[2] + '-' + f[1] + '-' + f[0];
        $.post("/common/date-validation.php", {
                sampleCollectionDate: collectionDate,
                allowFutureDates: allowFutureDate
            },
            function(data) {
                if (data == "1") {
                    alert(intelisSettings.texts.collectionInFuture)
                    return false;
                } else {
                    var diff = (new Date(cDate).getTime() - new Date().getTime()) / 1000;
                    diff = diff / (60 * 60 * 24 * 10 * 3);
                    var diffMonths = Math.abs(Math.round(diff));
                    if (diffMonths > 6) {
                        $('.expiredCollectionDate').html(intelisSettings.texts.collectionTooOld);
                        $('.expiredCollectionDate').show();
                    } else {
                        $('.expiredCollectionDate').hide();
                    }

                }
            });
    }

}

// Generic scheduler function to run scripts asynchronously at specified intervals
function runScheduledScripts(scriptsConfig) {
    Object.keys(scriptsConfig).forEach(scriptUrl => {
        const interval = scriptsConfig[scriptUrl];

        // Run the script immediately, then every interval milliseconds
        executeScript(scriptUrl);
        setInterval(() => executeScript(scriptUrl), interval);
    });
}

// Function to execute a script via AJAX asynchronously
function executeScript(scriptUrl) {
    $.ajax({
        url: scriptUrl,
        method: 'GET',
        cache: false,
        success: function(data) {
            console.log(`Script ${scriptUrl} executed successfully`);
        },
        error: function(xhr, status, error) {
            console.error(`Failed to execute script ${scriptUrl}: ${status} - ${error}`);
        }
    });
}


// // Define your scripts with their intervals in milliseconds
// const scriptsToRun = {
//     // "/tasks/sample-code-generator.php": 60000, // Run every 1 minute
//     //"/tasks/archive-audit-tables.php": 1800000 // Run every 30 minutes
// };

function checkARTRegimenValue() {
    var artRegimen = $("#artRegimen").val();
    if (artRegimen == 'not_reported') {
        $(".curRegimenDate .mandatory").remove();
        $("#regimenInitiatedOn").removeClass("isRequired");
    } else {
        $(".curRegimenDate").append(' <span class="mandatory">*</span>');
        $("#regimenInitiatedOn").addClass("isRequired");
        if (artRegimen == 'other') {
            $(".newArtRegimen").show();
            $("#newArtRegimen").addClass("isRequired");
            $("#newArtRegimen").focus();
        } else {

            $(".newArtRegimen").hide();
            $("#newArtRegimen").removeClass("isRequired");
            $('#newArtRegimen').val("");
        }
    }
}

function checkARTInitiationDate() {
    var dobInput = $("#dob").val();
    var artInitiationDateInput = $("#dateOfArtInitiation").val();

    if (String(dobInput ?? '').trim() !== '' && String(artInitiationDateInput ?? '').trim() !== '') {
        var dob = dayjs(dobInput, globalDayjsDateFormat);
        var artInitiationDate = dayjs(artInitiationDateInput, globalDayjsDateFormat);

        if (!dob.isValid() || !artInitiationDate.isValid()) {
            alert(intelisSettings.texts.invalidDates);
            return;
        }

        if (artInitiationDate.isBefore(dob)) {
            alert(intelisSettings.texts.artBeforeBirth);
            $("#dateOfArtInitiation").val("");
        }
    }
}

/**
 * Clears any date fields with placeholder-like values and triggers necessary events
 * @param {string} selector - jQuery selector for the elements to check
 * @returns {void}
 */
function clearDatePlaceholderValues(selector) {
    $(selector).each(function() {
        var value = $(this).val();
        // Check if the value contains placeholder characters (* or _ or --)
        if (value && (/[*_]|--/.test(value))) {
            $(this).val(''); // Clear the field
            // Trigger multiple events to ensure all handlers are notified
            $(this).trigger('change input blur');
        }
    });
}

function getfacilityProvinceDetails(obj) {
    $.blockUI();
    //check facility name`
    var cName = $("#facilityId").val();
    var pName = $("#province").val();
    if (cName != '' && provinceName && facilityName) {
        provinceName = false;
    }
    if (cName != '' && facilityName) {
        $.post("/internal/site-options", {
                cName: cName,
                testType: 'vl'
            },
            function(data) {
                if (data != "") {
                    details = data.split("###");
                    $("#province").html(details[0]);
                    $("#district").html(details[1]);
                    $("#clinicianName").val(details[2])
                }
            });
    } else if (pName == '' && cName == '') {
        provinceName = true;
        facilityName = true;
        $("#province").html(intelisSettings.page.provinces);
        $("#facilityId").html(intelisSettings.page.facilities);
    }
    $.unblockUI();
}

/*
 * Whether another record already holds a value: POST /internal/value-in-use.
 * check names one of ValueInUseService::CHECKS. excludeId is the key of the
 * record being edited, so its own value does not count. scope is sent only
 * for a check that needs one. Resolves to true or false; a refused or
 * failed check resolves to false, so the save's own check still decides.
 */
function isValueInUse(check, value, excludeId, scope) {
    value = String(value ?? '').trim();
    if (value === '') {
        return $.Deferred().resolve(false).promise();
    }
    var data = {
        check: check,
        value: value
    };
    if (excludeId !== undefined && excludeId !== null && excludeId !== '') {
        data.excludeId = excludeId;
    }
    if (scope !== undefined && scope !== null && scope !== '') {
        data.scope = scope;
    }
    return $.post('/internal/value-in-use', data, null, 'json').then(
        function(response) {
            return !!(response && response.data && response.data.inUse);
        },
        function() {
            return $.Deferred().resolve(false).promise();
        }
    );
}

/*
 * On a field's blur: when another record already holds what was typed,
 * says so and clears the field. callback, if given, runs after that.
 */
function warnIfValueInUse(check, input, excludeId, message, callback, scope) {
    var asked = String(input.value ?? '').trim();
    isValueInUse(check, asked, excludeId, scope).then(function(inUse) {
        // The field changed while the check ran: this answer is not about it
        if (!inUse || String(input.value ?? '').trim() !== asked) {
            return;
        }
        alert(message);
        input.value = '';
        if (typeof callback === 'function') {
            callback(input);
        }
    });
}

/*
 * On a patient ID field's blur: when the ID is already on a sample, opens
 * that patient so their details can be reused. query adds to the modal's
 * address, such as {testType: ...} for Custom Tests.
 */
function showPatientIfKnown(check, input, query) {
    var value = String(input.value ?? '').trim();
    isValueInUse(check, value).then(function(inUse) {
        if (inUse && String(input.value ?? '').trim() === value) {
            var params = $.extend({ artNo: value }, query || {});
            showModal('patient-modal.php?' + $.param(params), 900, 520);
        }
    });
}

/*
 * Enter in the patient search box of a request form runs the search, as the
 * button beside the box does.
 */
$(document).on('keydown', '#artPatientNo, #childIdNo, #matherNo', function(event) {
    const button = $(this).siblings('a[onclick^="showPatientList"]').first();
    if (event.key === 'Enter' && button.length) {
        event.preventDefault();
        button.trigger('click');
    }
});

/*
 * For an edit form with a patient search: whether the picked patient is another one than
 * the patient whose details the form holds. The ID box alone cannot tell: the user can
 * type the new ID first, and then pick that patient in the pop-up.
 * idBox is the form's patient ID box, such as '#childId' on the EID forms.
 */
function isAnotherPatient(pickedId, idBox = '#artNo') {
    const box = $(idBox);
    const picked = String(pickedId ?? '').trim();
    const held = String(box.data('heldPatient') ?? box.prop('defaultValue') ?? '').trim();
    box.data('heldPatient', picked);
    return picked !== held;
}

/*
 * For an Add form with a patient search: what this pick means for the details on the form.
 *   'first'    nothing was picked before: keep what the user typed
 *   'another'  the form holds another patient: clear that patient before filling
 *   'same'     another record of the patient on the form
 *   'repeated' the same record again: fill only what is blank, see fillBlankDetails()
 * Two records without an ID cannot be told apart, so they count as two patients.
 * idBox is the form's patient ID box, such as '#childId' on the EID forms.
 */
function patientPick(pDetails, pickedId, idBox = '#artNo') {
    const box = $(idBox);
    const picked = String(pickedId ?? '').trim();
    const held = box.data('heldPatient');
    const sameRecord = box.data('heldRecord') === pDetails;
    box.data('heldPatient', picked);
    box.data('heldRecord', pDetails);
    if (held === undefined) {
        return 'first';
    }
    // The user can also type another ID after the pick: the form is then about that patient
    if (picked === '' || picked !== held || String(box.val() ?? '').trim() !== picked) {
        return 'another';
    }
    return sameRecord ? 'repeated' : 'same';
}

/*
 * Clears the patient's details on a VL or CD4 Add form, and keeps the sample, clinic and
 * lab fields. Boxes that a form does not have are skipped. Each form shows or hides its
 * own pregnancy section. pickedId is the ID of the patient who comes next.
 */
function clearPickedPatient(pickedId) {
    // When the user typed the new ID before the pick, the notice is already about that patient
    const picked = String(pickedId ?? '').trim();
    if (picked === '' || String($('#artNo').val() ?? '').trim() !== picked) {
        $('#artNoGroup').html('');
    }
    $('#artNo, #patientFirstName, #patientLastName, #patientPhoneNumber, #healthInsuranceCode').val('');
    $('#dob, #ageInYears, #ageInMonths').val('');
    $('#noOfPregnancyWeeks, #noOfBreastfeedingWeeks').val('');
    $('input[name="gender"], input[name="receiveSms"]').prop('checked', false);
    $('input[name="breastfeeding"], input[name="patientPregnant"]').prop('checked', false);

    // Treatment
    $('#dateOfArtInitiation, #regimenInitiatedOn, #arvAdherence, #treatPeriod').val('');
    $('#lineOfTreatment, #lineOfTreatmentFailureAssessed, #treatmentDuration, #tbPhase').val('');
    $('#treatmentIndication, #treatmentDurationPrecise, #activeTB, #isPatientInitiatedOnArt').val('').trigger('change');
    $('#treatmentDurationPrecise1').val('');
    if ($('#artRegimen').val()) {
        $('#artRegimen').val('').trigger('change');
        // The change asks for the start date of the regimen, also when no regimen is left
        if (!$('#artRegimen').hasClass('isRequired')) {
            $('#regimenInitiatedOn').removeClass('isRequired');
            $('.curRegimenDate .mandatory').remove();
        }
    }

    // Earlier results. The click on the chosen reason fills in those of the new patient.
    $('.viralTestData, #rmTestingVlValue, #repeatTestingVlValue, #suspendTreatmentVlValue').val('');
    $('input[id*="VlCheckValue"]:checked').prop('checked', false).trigger('change');
    // A typed result switches these boxes off
    $('input[id*="VlCheckValue"]').prop('disabled', false);
    $('input[name="reasonForVLTesting"]:checked, input[name="reasonForCD4Testing"]:checked').trigger('click');
}

/*
 * The treatment fields are hidden until "Is patient initiated on ART?" is answered with yes.
 * Answers it for a picked patient whose record shows a treatment, unless the user did.
 */
function answerArtFromPick(patient) {
    const date = String(patient['treatment_initiated_date'] ?? '').trim();
    const regimen = String(patient['current_regimen'] ?? '').trim();
    const onTreatment = date !== '' || !['', 'no_information_provided'].includes(regimen);
    if (onTreatment && !$('#isPatientInitiatedOnArt').val()) {
        $('#isPatientInitiatedOnArt').val('yes').trigger('change');
    }
}

/*
 * For an Add form when the same record is picked again: fills the details that are blank
 * now, and changes nothing that the user typed.
 */
function fillBlankDetails(patient) {
    const valueOf = (key) => String(patient[key] ?? '').trim();
    const isBlank = (selector) => String($(selector).val() ?? '').trim() === '';
    const fill = (selector, value) => {
        if (value !== '' && isBlank(selector)) {
            $(selector).val(value);
            $(selector).filter('select').trigger('change');
        }
    };
    const tick = (name, value) => {
        if (value !== '' && !$(`input[name="${name}"]`).is(':checked')) {
            $(`input[name="${name}"][value="${value}"]`).prop('checked', true);
        }
    };

    fill('#patientFirstName', valueOf('name'));
    fill('#patientPhoneNumber', valueOf('mobile'));

    if (isBlank('#dob') && !$('#ageUnreported').is(':checked')) {
        const years = $('#ageInYears').val();
        const months = $('#ageInMonths').val();
        const noAge = isBlank('#ageInYears') && isBlank('#ageInMonths');
        if (valueOf('dob') !== '') {
            $('#dob').val(valueOf('dob'));
            getAge();
            // The user typed another age in place of the date of birth: keep that age
            if (!noAge && ($('#ageInYears').val() !== years || $('#ageInMonths').val() !== months)) {
                $('#dob').val('');
                $('#ageInYears').val(years);
                $('#ageInMonths').val(months);
            }
        } else if (noAge && Number(valueOf('age_in_years')) > 0) {
            $('#ageInYears').val(valueOf('age_in_years')).trigger('input');
        } else if (noAge) {
            $('#ageInMonths').val(valueOf('age_in_months'));
        }
    }

    fill('#gender', valueOf('gender'));
    if ($('#gender').val() === 'female' || $('input[name="gender"]:checked').val() === 'female') {
        fill('#breastfeeding', valueOf('is_breastfeeding'));
        fill('#pregnant', valueOf('is_pregnant'));
        if ($('#pregnant').val() === 'yes') {
            fill('#trimester', valueOf('trimester'));
        }
        tick('breastfeeding', valueOf('is_breastfeeding'));
        tick('patientPregnant', valueOf('is_pregnant'));
    }

    // Hidden treatment fields are hidden by an answer of the user
    if ($('#dateOfArtInitiation').parent().is(':visible')) {
        fill('#dateOfArtInitiation', valueOf('treatment_initiated_date'));
    }
    if ($('#artRegimen').parent().is(':visible')) {
        fill('#artRegimen', valueOf('current_regimen'));
    }
}

/*
 * Collapsible filter panel. Any page opts in with classes alone:
 *
 *   <div class="filter-panel">                 folds, gets a "Filters" header
 *     <div class="filter-panel-body">...</div>  the controls; this part folds
 *     <div class="filter-actions">              optional button bar, stays put
 *       <button class="filter-search">          collapses the panel when clicked
 *       <button class="filter-export">          stays visible while collapsed
 *       <button class="filter-keep">            same, for non-export buttons
 *
 * Collapsed, the other buttons in the bar hide (there is nothing to search
 * or reset); a click on the header opens it again. The header shows what
 * the panel is filtered to. Add "filter-panel-collapsed" to the panel to
 * start folded. A page that sets filters without a change event can call
 * FilterPanel.refresh(panel); FilterPanel.collapse(panel) folds it from code.
 */
window.FilterPanel = (function() {
    function body(panel) {
        return panel.find('.filter-panel-body').first();
    }

    function labelFor(el) {
        let label = el.attr('id') ? $('label[for="' + el.attr('id') + '"]').first() : $();
        if (!label.length) {
            label = el.closest('.form-group').find('label').first();
        }
        // Older layouts put a bold caption just before the control, or in
        // the table cell before the one holding it
        if (!label.length) {
            label = el.prevAll('strong, b, label').first();
        }
        if (!label.length) {
            const cell = el.closest('td').prev('td, th');
            label = cell.find('select, input, textarea').length ? $() : cell;
        }
        return String(label.text() ?? '').trim().replace(/\s*:$/, '');
    }

    // The placeholder option is empty, and a multi-select reports it as
    // [""], so empty values are dropped rather than read as a filter.
    function valueText(el) {
        if (el.is(':disabled')) {
            return '';
        }
        if (el.is('select')) {
            return el.find('option:selected').map(function() {
                return String($(this).val() ?? '').trim() === '' ? null : String($(this).text() ?? '').trim();
            }).get().join(', ');
        }
        return String(el.val() || '').trim();
    }

    // A control can be cleared when "nothing" is a value it can hold: a text
    // box, a multi-select, or a select with an empty placeholder option.
    // A select without one (Contact Status: All/...) has no empty state.
    function clearable(controls) {
        return controls.toArray().every(function(node) {
            const el = $(node);
            if (!el.is('select') || el.prop('multiple')) {
                return true;
            }
            return el.find('option').filter(function() {
                return String($(this).val() ?? '').trim() === '';
            }).length > 0;
        });
    }

    function clear(controls) {
        controls.each(function() {
            const el = $(this);
            el.val(el.is('select[multiple]') ? [] : '').trigger('change');
        });
    }

    // Every applied filter, defaults included, is shown as a chip; clicking
    // one opens the panel on that control. Where the panel has a Search
    // button to re-run, a clearable filter also gets an x that removes it.
    // Controls that shape the output rather than the results (export
    // options, say) carry filter-panel-ignore.
    function refresh(panel) {
        $(panel).each(function() {
            const canSearch = $(this).find('.filter-search').length > 0;
            const summary = $(this).find('.filter-panel-summary').first().empty();
            $(this).find('.filter-panel-body')
                .find('select, input[type="text"], input[type="number"], textarea')
                .not('.select2-search__field, .filter-panel-ignore, .filter-panel-ignore *')
                .each(function() {
                    const el = $(this);
                    const label = labelFor(el);
                    let value = valueText(el);
                    // A range in two boxes (.input-pair) is one filter: one
                    // chip on the first box, reading "19 to 89"
                    const pair = el.closest('.input-pair');
                    let controls = el;
                    if (pair.length) {
                        const boxes = pair.find('input, select');
                        controls = boxes;
                        if (!boxes.first().is(el)) {
                            return;
                        }
                        const sep = String(pair.find('.input-pair-sep').first().text() ?? '').trim() || '-';
                        value = boxes.map(function() {
                            return valueText($(this)) || null;
                        }).get().join(' ' + sep + ' ');
                    }
                    if (!label || !value) {
                        return;
                    }
                    const chip = $('<span class="filter-panel-chip" role="button" tabindex="0">')
                        .attr('title', label + ': ' + value)
                        .append($('<span class="filter-panel-chip-label">').text(label))
                        .append($('<span class="filter-panel-chip-value">').text(value))
                        .data('control', el)
                        .data('controls', controls)
                        .appendTo(summary);
                    if (canSearch && clearable(controls)) {
                        $('<span class="filter-panel-chip-remove" role="button" tabindex="0">&times;</span>')
                            .attr('title', intelisSettings.texts.removeFilter)
                            .appendTo(chip);
                    }
                });
            const count = summary.children().length;
            summary.toggleClass('is-visible', count > 0);
            $(this).find('.filter-panel-count').first()
                .text(count).toggleClass('is-visible', count > 0);
        });
    }

    // The chevron points down when the panel can open, up when it can close
    function showState(panel, collapsed) {
        const text = collapsed ? intelisSettings.texts.expandFilters : intelisSettings.texts.collapseFilters;
        panel.find('.filter-panel-toggle').first()
            .attr({ title: text, 'aria-label': text, 'aria-expanded': String(!collapsed) })
            .find('.filter-panel-hint').text(text).end()
            .find('em').toggleClass('fa-chevron-up', !collapsed).toggleClass('fa-chevron-down', collapsed);
    }

    function toggle(panel, collapsed) {
        panel = $(panel).first();
        if (!panel.length) {
            return;
        }
        if (typeof collapsed === 'undefined') {
            collapsed = !panel.hasClass('filter-panel-collapsed');
        }
        panel.toggleClass('filter-panel-collapsed', collapsed);
        showState(panel, collapsed);
        if (collapsed) {
            refresh(panel);
            body(panel).slideUp(150);
        } else {
            body(panel).slideDown(150);
        }
    }

    function init(panel) {
        panel = $(panel);
        if (panel.data('filter-panel')) {
            return;
        }
        panel.data('filter-panel', true);

        // Built with text() and attr() so a translation holding a quote or
        // markup character stays text
        if (!panel.children('.filter-panel-header').length) {
            const title = $('<h3 class="box-title">')
                .append('<em class="fa-solid fa-filter"></em> ')
                .append(document.createTextNode(intelisSettings.texts.filters))
                .append(' ')
                .append($('<span class="filter-panel-count">').attr('title', intelisSettings.texts.filtersApplied));
            const header = $('<div class="box-header filter-panel-header">')
                .append(title)
                .append('<span class="filter-panel-summary"></span>')
                .append('<button type="button" class="btn btn-box-tool filter-panel-toggle"><span class="filter-panel-hint"></span> <em class="fa-solid" aria-hidden="true"></em></button>')
                .prependTo(panel);
            // Header and controls share one card. The native append() moves
            // them; jQuery's would run any script inside the controls again.
            const card = $('<div class="filter-panel-card">').insertBefore(header);
            const controls = header.next('.filter-panel-body');
            card[0].append(header[0], ...controls.get());
        }
        // A bar with only Search and Reset has nothing to show while folded
        panel.find('.filter-actions').each(function() {
            $(this).toggleClass('filter-actions-fold', !$(this).find('.filter-export, .filter-keep').length);
        });
        if (panel.hasClass('filter-panel-collapsed')) {
            body(panel).hide();
        }
        showState(panel, panel.hasClass('filter-panel-collapsed'));
        // style.css hid the folded body until now; from here hide() and the
        // slides decide.
        panel.addClass('filter-panel-ready');
        panel.on('change', '.filter-panel-body', function() {
            refresh(panel);
        });
        refresh(panel);
    }

    // Removing a filter re-runs the search, so the results never disagree
    // with the chips, even when a page's own change handler on the control
    // throws. The panel stays folded.
    $(document).on('click', '.filter-panel-chip-remove', function(e) {
        e.stopPropagation();
        const chip = $(this).closest('.filter-panel-chip');
        const panel = chip.closest('.filter-panel');
        try {
            clear(chip.data('controls'));
        } finally {
            refresh(panel);
            panel.find('.filter-search').first().trigger('click');
        }
    });
    $(document).on('keydown', '.filter-panel-chip, .filter-panel-chip-remove', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            e.stopPropagation();
            $(this).trigger('click');
        }
    });
    $(document).on('click', '.filter-panel-chip', function(e) {
        e.stopPropagation();
        const control = $(this).data('control');
        toggle($(this).closest('.filter-panel'), false);
        setTimeout(function() {
            control[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
            if (control.hasClass('select2-hidden-accessible')) {
                control.mentat('open');
            } else {
                control.trigger('focus');
            }
        }, 200);
    });
    $(document).on('click', '.filter-panel-header', function() {
        toggle($(this).closest('.filter-panel'));
    });
    // How far down the window the fixed menu bar reaches; 0 without one. The
    // .main-header around the bar is not fixed: it scrolls away with the page.
    function menuBarBottom() {
        const bar = document.querySelector('.main-header .navbar');
        if (!bar || window.getComputedStyle(bar).position !== 'fixed') {
            return 0;
        }
        return Math.max(0, bar.getBoundingClientRect().bottom);
    }

    // Search sits below the controls, so the page is often scrolled down when it
    // is clicked. Once the controls fold, that same position is far down the
    // results: go back up to the panel if its top is off the screen or behind
    // the menu bar.
    $(document).on('click', '.filter-panel .filter-search', function() {
        const panel = $(this).closest('.filter-panel');
        toggle(panel, true);
        body(panel).promise().done(function() {
            const top = panel[0].getBoundingClientRect().top;
            const covered = menuBarBottom();
            if (top < covered) {
                window.scrollTo({ top: window.scrollY + top - covered - 10, behavior: 'smooth' });
            }
        });
    });

    return {
        init: init,
        refresh: refresh,
        collapse: function(panel) {
            toggle(panel, true);
        },
        expand: function(panel) {
            toggle(panel, false);
        }
    };
})();


// Request add forms show a predicted sample ID. The saved sample can get a
// different one, so say so under the ID. Every add page defines
// insertSampleCode(), and no other page does. A lab that types its own IDs
// has an editable field, which gets no note.
function showSampleCodePreviewNote() {
    if (typeof window.insertSampleCode !== 'function' || $('#sampleCodePreviewNote').length > 0) {
        return;
    }
    let $code = $('#sampleCodeInText');
    if ($code.length === 0) {
        $code = $('#sampleCode[readonly]');
    }
    if ($code.length === 0) {
        return;
    }
    const $info = $('<i class="fa-solid fa-circle-info" data-toggle="tooltip" data-placement="bottom"></i>')
        .attr('title', intelisSettings.texts.sampleIdNote)
        .css('cursor', 'help');
    const $note = $('<div id="sampleCodePreviewNote" class="help-block" style="font-size:11px;margin:2px 0 0;"></div>')
        .text(intelisSettings.texts.sampleIdCanChange + ' ')
        .append($info);
    $code.after($note);
    $info.tooltip();
}

$(document).ready(function() {

    $('.filter-panel').each(function() {
        window.FilterPanel.init(this);
    });

    showSampleCodePreviewNote();

    if ($(".pageFilters").length > 0) {
        // Initialize filter highlighter. The handle is kept so a page that
        // sets a filter without a plain change event -- copying one between
        // tabs, say -- can ask for the highlights to be recalculated.
        window.pageFilterHighlighter = Utilities.initFilterHighlighter('.pageFilters');
    }

    // Run the scheduler with the defined scripts and intervals
    //runScheduledScripts(scriptsToRun);
    existingPatientId = "";
    if ($('.patientId').val() !== "") {
        existingPatientId = $('.patientId').val();
    }

    // Automatically inject CSRF token into every non-GET form. Covers three
    // cases: (1) forms already in the DOM, (2) forms added dynamically later,
    // (3) the submit event itself (refreshes the value just before sending).
    // Native programmatic submit() is handled by the prototype patch above.
    document.querySelectorAll('form').forEach(window.injectCsrfIntoForm);

    if (window.MutationObserver) {
        new MutationObserver(function(mutations) {
            mutations.forEach(function(mutation) {
                mutation.addedNodes.forEach(function(node) {
                    if (node.nodeType !== 1) {
                        return;
                    }
                    if (node.tagName === 'FORM') {
                        window.injectCsrfIntoForm(node);
                    } else if (node.querySelectorAll) {
                        node.querySelectorAll('form').forEach(window.injectCsrfIntoForm);
                    }
                });
            });
        }).observe(document.documentElement, { childList: true, subtree: true });
    }

    $(document).on('submit', 'form', function() {
        window.injectCsrfIntoForm(this);
    });

    $(".allMenu").removeClass('active');

    let url = window.location.pathname + window.location.search;
    let currentMenuItem = $('a[href="' + url + '"]');

    // Fall back to the pathname alone so pages that carry a query string
    // (e.g. add-request.php?testType=1) still highlight their menu item.
    if (!currentMenuItem.length && window.location.search) {
        currentMenuItem = $('a[href="' + window.location.pathname + '"]');
    }

    if (!currentMenuItem.length) {
        let currentPaths = Utilities.splitPath(url).map(path => btoa(path));
        currentMenuItem = $('a[data-inner-pages]').filter(function() {
            return currentPaths.some(path => $(this).data('inner-pages').split(';').includes(path));
        });
    }

    if (currentMenuItem.length) {
        currentMenuItem.parent().addClass('active');
        currentMenuItem.parents('li.treeview').addClass('active');
    }

    // --- Collapsible sidebar sections -----------------------------------
    // AdminLTE section labels (<li class="header">) are flat siblings, not
    // real groups, so we group each header with the items that follow it
    // (up to the next header) and turn the header into a collapse toggle.
    // Open/closed state is remembered in localStorage; the section holding
    // the active page is always opened. Hiding is scoped (in CSS) to the
    // expanded sidebar so mini-collapsed mode keeps showing every icon.
    (function initSidebarSections() {
        const $menu = $('.sidebar-menu');
        if (!$menu.length) return;

        let stored = {};
        try { stored = JSON.parse(localStorage.getItem('sidebarSections') || '{}'); } catch (e) { stored = {}; }
        const save = function () {
            try { localStorage.setItem('sidebarSections', JSON.stringify(stored)); } catch (e) { /* ignore */ }
        };

        const apply = function ($header, $group, open) {
            $header.toggleClass('section-open', open).toggleClass('section-collapsed', !open)
                .attr('aria-expanded', open ? 'true' : 'false');
            $group.toggleClass('vlsm-section-hidden', !open);
        };

        // The collapsed sidebar shows one row per section, a short tag, in
        // place of every page: the test types repeat the same pages and
        // icons, so a column of icons could not say which test each was for.
        const SECTION_TAGS = {
            'vl': 'VL', 'eid': 'EID', 'covid19': 'C19', 'hepatitis': 'HEP',
            'tb': 'TB', 'cd4': 'CD4', 'generic-tests': 'OTH'
        };
        const tagFor = function ($header, label) {
            const known = SECTION_TAGS[$header.attr('data-module')];
            if (known) return known;
            // Any other section: the first letters of its first three words.
            return label.split(/[\s()]+/).filter(Boolean).slice(0, 3)
                .map(function (word) { return word.charAt(0); }).join('').toUpperCase();
        };

        $menu.children('li.header').each(function (idx) {
            const $header = $(this);
            const $group = $header.nextUntil('li.header');
            if (!$group.length) return;

            const key = $header.text().trim() || ('section-' + idx);
            $header.attr('data-section', key).addClass('vlsm-section-toggle');
            if (!$header.find('.vlsm-section-caret').length) {
                $header.contents().filter(function () { return this.nodeType === 3 && this.nodeValue.trim() !== ''; })
                    .wrapAll('<span class="vlsm-section-label"></span>');
                $header.prepend($('<span class="vlsm-section-tag" aria-hidden="true"></span>').text(tagFor($header, key)));
                $header.attr({ title: key, 'aria-label': key, role: 'button', tabindex: '0' });
                $header.append('<i class="fa fa-angle-down vlsm-section-caret"></i>');
            }
            $group.addClass('vlsm-section-item');

            const hasActive = $group.filter('.active').length > 0 || $group.find('.active').length > 0;
            $header.toggleClass('section-current', hasActive);
            // Default to open (don't collapse on first visit); stored
            // choices win; the active section is always revealed.
            let open = (key in stored) ? stored[key] : true;
            if (hasActive) open = true;
            apply($header, $group, open);

            $header.on('click', function () {
                // Collapsed: the tag opens the sidebar (for touch screens,
                // which have no hover, and for the keyboard), with this
                // section open. Phones keep the full menu, so not there.
                if ($('body').hasClass('sidebar-collapse') && window.innerWidth > 767) {
                    $(document).trigger('vlsm:sidebar-peek', [this]);
                    return;
                }
                const next = !$header.hasClass('section-open');
                apply($header, $group, next);
                stored[key] = next;
                save();
            }).on('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    $header.trigger('click');
                }
            });
        });

        // Opening the collapsed sidebar from a section's tag shows it as an
        // accordion: every heading, with only that section open, so the list
        // is short enough to keep the section under the pointer. The user's
        // own open and closed choices come back when the sidebar closes.
        let savedStates = null;
        $menu.on('vlsm:sections-focus', function (e, target) {
            savedStates = [];
            $menu.children('li.header.vlsm-section-toggle').each(function () {
                const $h = $(this);
                const $g = $h.nextUntil('li.header');
                savedStates.push([$h, $g, $h.hasClass('section-open')]);
                apply($h, $g, this === target);
            });
        });
        $menu.on('vlsm:sections-restore', function () {
            if (!savedStates) return;
            savedStates.forEach(function (state) {
                apply(state[0], state[1], state[2]);
            });
            savedStates = null;
        });

        // Toolbar row: quick search + collapse/expand-all on one line.
        // Injected into .main-sidebar (a sibling above the scrolling .sidebar)
        // so it stays pinned without overlapping the menu — like rishs.
        if (!$('.vlsm-sidebar-toolbar').length) {
            const hasSections = $menu.children('li.header').length > 1;
            const $bar = $(
                '<div class="vlsm-sidebar-toolbar">' +
                    '<a href="#" class="sidebar-spotlight-btn">' +
                        '<i class="fa-solid fa-magnifying-glass"></i><span></span><kbd>Ctrl K</kbd>' +
                    '</a>' +
                    (hasSections ? '<a href="#" class="vlsm-sidebar-allbtn"><i class="fa fa-angle-double-up"></i></a>' : '') +
                '</div>'
            );
            // Set as text, so a translation never changes the markup.
            $bar.find('.sidebar-spotlight-btn').attr('title', intelisSettings.texts.quickSearch)
                .find('span').text(intelisSettings.texts.search);
            $bar.find('.vlsm-sidebar-allbtn').attr('title', intelisSettings.texts.collapseAll);
            $('.main-sidebar').prepend($bar);

            $bar.find('.vlsm-sidebar-allbtn').on('click', function (e) {
                e.preventDefault();
                const anyOpen = $menu.children('li.header.section-open').length > 0;
                $menu.children('li.header').each(function () {
                    const $h = $(this);
                    apply($h, $h.nextUntil('li.header'), !anyOpen);
                    stored[$h.attr('data-section')] = !anyOpen;
                });
                save();
                $(this).attr('title', anyOpen ? intelisSettings.texts.expandAll : intelisSettings.texts.collapseAll)
                    .find('i')
                    .toggleClass('fa-angle-double-up', !anyOpen)
                    .toggleClass('fa-angle-double-down', anyOpen);
            });
        }
    })();

    // --- Collapsed sidebar: remember it, and open it on hover -----------
    // The collapsed or expanded choice is saved, so the next page opens the
    // same way (header.php applies it before the page paints).
    //
    // While collapsed, the sidebar opens when the pointer rests on it and
    // closes when the pointer leaves. It opens over the page (CSS:
    // body.sidebar-hover-open), so the content does not move. Opening it
    // uses the normal expanded sidebar, so the current page's section is
    // open and its item highlighted. Small delays stop it flickering when
    // the pointer only passes over it. Phones keep AdminLTE's own menu.
    (function initSidebarHover() {
        const $body = $('body');
        const OPEN_DELAY = 150;
        const CLOSE_DELAY = 300;
        let openTimer = null;
        let closeTimer = null;

        const remember = function (collapsed) {
            try { localStorage.setItem('sidebarCollapsed', collapsed ? 'yes' : 'no'); } catch (e) { /* ignore */ }
        };
        $(document).on('collapsed.pushMenu', function () {
            $body.removeClass('sidebar-hover-open');
            $('.sidebar-menu').trigger('vlsm:sections-restore');
            remember(true);
        });
        $(document).on('expanded.pushMenu', function () {
            $('.sidebar-menu').trigger('vlsm:sections-restore');
            remember(false);
        });

        // Keyboard focus inside the open sidebar keeps it open: the pointer
        // leaving must not hide the link being tabbed to. A mouse click
        // focuses without :focus-visible, so it does not hold it open.
        const keyboardFocusInside = function () {
            const sidebar = $('.main-sidebar').get(0);
            const focused = document.activeElement;
            if (!sidebar || !focused || !sidebar.contains(focused)) {
                return false;
            }
            try { return focused.matches(':focus-visible'); } catch (e) { return false; }
        };

        const close = function () {
            if (keyboardFocusInside()) {
                return;
            }
            if ($body.hasClass('sidebar-hover-open')) {
                $body.removeClass('sidebar-hover-open').addClass('sidebar-collapse');
                $('.sidebar-menu').trigger('vlsm:sections-restore');
            }
        };

        // The section tag under the pointer, if any. Opening from a tag
        // shows that section, so hovering VL while on a TB page opens VL.
        // Anywhere else on the strip, it opens at the current page.
        let pointedSection = null;
        $('.sidebar-menu').on('mouseover', '> li.header.vlsm-section-toggle', function () {
            if ($body.hasClass('sidebar-collapse')) {
                pointedSection = this;
            }
        }).on('mouseover', '> li:not(.header)', function () {
            if ($body.hasClass('sidebar-collapse')) {
                pointedSection = null;
            }
        });

        const peek = function (section) {
            // Where the tag sits now, to keep its section at that height once
            // the sidebar is open: it stays under the pointer, and the items
            // above it stay in view when there is room.
            const tagTop = section ? section.getBoundingClientRect().top : 0;
            $body.removeClass('sidebar-collapse').addClass('sidebar-hover-open');
            if (section) {
                $('.sidebar-menu').trigger('vlsm:sections-focus', [section]);
                const menuArea = $('.main-sidebar .sidebar').get(0);
                if (menuArea) {
                    menuArea.scrollTop += section.getBoundingClientRect().top - tagTop;
                }
                return;
            }
            const active = $('.sidebar-menu li.active').last().get(0);
            if (active) {
                active.scrollIntoView({ block: 'nearest' });
            }
        };
        $(document).on('vlsm:sidebar-peek', function (e, section) {
            if ($body.hasClass('sidebar-collapse') && window.innerWidth > 767) {
                clearTimeout(openTimer);
                peek(section || null);
            }
        });

        $('.main-sidebar')
            .on('mouseenter', function () {
                clearTimeout(closeTimer);
                if (!$body.hasClass('sidebar-collapse') || window.innerWidth <= 767) {
                    return;
                }
                openTimer = setTimeout(function () {
                    peek(pointedSection);
                }, OPEN_DELAY);
            })
            .on('mouseleave', function () {
                clearTimeout(openTimer);
                pointedSection = null;
                closeTimer = setTimeout(close, CLOSE_DELAY);
            })
            // Opened from the keyboard: it closes when focus leaves it,
            // unless the pointer is over it.
            .on('focusout', function () {
                const sidebar = this;
                setTimeout(function () {
                    if (!sidebar.contains(document.activeElement) && !$(sidebar).is(':hover')) {
                        close();
                    }
                }, 0);
            });
    })();

    // One-line text fields (inputs marked data-clean="single-line"): pasted
    // text can carry tabs, line breaks, non-breaking spaces and characters
    // nobody sees. Every space becomes a plain space and the invisible ones
    // go, as SingleLineText does on the server. It must happen here: the
    // request sanitizer deletes a non-breaking space, joining the words.
    (function initSingleLineFields() {
        // Listed, not \s: in JavaScript \s also matches the byte order mark
        // (U+FEFF), which is invisible and must be removed, not spaced.
        const SPACES = /[\t\n\v\f\r \u00A0\u1680\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\u0085]+/g;
        let INVISIBLE;
        try { INVISIBLE = new RegExp('\\p{C}+', 'gu'); } catch (e) { INVISIBLE = /[\u0000-\u001F\u007F-\u009F\u00AD\u200B-\u200F\u202A-\u202E\u2060-\u2064\uFEFF]+/g; }
        const clean = function (value, trimEnds) {
            const cleaned = value.replace(SPACES, ' ').replace(INVISIBLE, '').replace(/ {2,}/g, ' ');
            return trimEnds ? cleaned.trim() : cleaned;
        };
        $(document).on('input', 'input[data-clean="single-line"]', function () {
            const cleaned = clean(this.value, false);
            if (cleaned !== this.value) {
                // Keep the caret where it was, less what was removed before it.
                const before = clean(this.value.slice(0, this.selectionStart || 0), false).length;
                this.value = cleaned;
                try { this.setSelectionRange(before, before); } catch (e) { /* not a text input */ }
                // Again, so handlers that ran on the raw text see the clean
                // text. The second pass has nothing to clean.
                $(this).trigger('input');
            }
        }).on('blur', 'input[data-clean="single-line"]', function () {
            const cleaned = clean(this.value, true);
            if (cleaned !== this.value) {
                this.value = cleaned;
                $(this).trigger('input');
            }
        });
    })();

    // Sidebar quick-search opens the spotlight palette via its Ctrl+K
    // shortcut (independent of the old navbar trigger element).
    $(document).on('click', '.sidebar-spotlight-btn', function (e) {
        e.preventDefault();
        $(document).trigger($.Event('keydown', { key: 'k', ctrlKey: true }));
    });

    // --- Scroll the active item into view (desktop only, if off-screen) --
    (function scrollActiveIntoView() {
        if (window.innerWidth < 768) return; // skip the mobile slide-over
        const el = currentMenuItem && currentMenuItem[0];
        const container = document.querySelector('.sidebar'); // the scroll area
        if (!el || !container || el.offsetParent === null) return; // skip if hidden
        const elRect = el.getBoundingClientRect();
        const cRect = container.getBoundingClientRect();
        if (elRect.top < cRect.top || elRect.bottom > cRect.bottom) {
            container.scrollTop += (elRect.top - cRect.top) - (container.clientHeight / 2) + (elRect.height / 2);
        }
    })();

    // Phone number validation
    const countryCode = intelisSettings.page.countryCode;
    $('.phone-number').on('input', Utilities.debounce(function() {
        let inputElement = $(this);
        let phoneNumber = inputElement.val().trim();

        if (phoneNumber === countryCode || phoneNumber === "") {
            inputElement.val("");
            return;
        }

        phoneNumber = phoneNumber.replace(/[^0-9+]/g, ''); // Remove non-numeric and non-plus characters
        inputElement.val(phoneNumber);

        $.ajax({
            type: 'POST',
            url: '/includes/validate-phone-number.php',
            data: {
                phoneNumber: phoneNumber
            },
            success: function(response) {
                if (!response.isValid) {
                    toast.error(intelisSettings.texts.invalidPhone);
                }
            },
            error: function() {
                console.error("An error occurred while validating the phone number.");
            }
        });
    }, 700));

    $('.phone-number').on('focus', function() {
        let phoneNumber = $(this).val().trim();
        if (phoneNumber === "") {
            $(this).val(countryCode);
        }
    });

    $('.phone-number').on('blur', function() {
        let phoneNumber = $(this).val().trim();
        if (phoneNumber === countryCode || phoneNumber === "") {
            $(this).val("");
        }
    });

    $('.patientId').on('change', function() {


        var patientId = $(this).val();

        if (existingPatientId !== "" && existingPatientId != patientId) {
            // One pass with a function: an ID that contains $& or %2$s stays as typed.
            const question = intelisSettings.texts.changePatientId.replace(/%([12])\$s/g,
                (_match, number) => (number === '1' ? existingPatientId : patientId));
            if (confirm(question)) {
                $(this).val(patientId);
            } else {
                $(this).val(existingPatientId);
            }
        }


        var minLength = intelisSettings.page.minPatientIdLength;

        if (patientId.length < minLength) {
            $(".lengthErr").remove();
            var txt = intelisSettings.texts.patientIdLength + minLength;
            $(this).parent().append('<span class="lengthErr" style="color:red;">' + txt + '</span>');
        } else {
            $(".lengthErr").remove();
        }

    });
});


// (function() {
//     try {
//         const typeLabels = {
//             fs_perms: "Folder Permissions",
//             disk: "Disk Space",
//             mysql: "Database",
//             message: "System Message",
//             system: "System"
//         };

//         // Singleton guard
//         if (window._alertsES && window._alertsES.readyState !== 2) return;

//         const lastId = localStorage.getItem('sseLastId') || 0;
//         const es = new EventSource('/sse/alerts.php?last_id=' + encodeURIComponent(lastId));
//         window._alertsES = es;

//         // ---- use Utilities helpers ----
//         const allowToast = Utilities.tokenBucketDrop(8, 1); // ~8 toasts burst, refills 1/sec
//         const isDup = Utilities.dedupeKeyed(5000); // dedupe same key within 5s

//         function notify(alert) {
//             const typeLabel = typeLabels[alert.type] || alert.type || 'message';
//             const msg = `[${typeLabel}] ${alert.message}`;
//             const key = `${alert.type}|${alert.level}|${alert.message}`;

//             if (isDup(key) || !allowToast()) return;

//             if (alert.level === 'info') {
//                 toast?.success ? toast.success(msg) : console.log(msg);
//             } else if (alert.level === 'warn') {
//                 (toast?.warn ? toast.warn(msg) : toast?.error ? toast.error(msg) : console.warn(msg));
//             } else {
//                 toast?.error ? toast.error(msg) : console.error(msg);
//             }
//         }

//         const handle = (e) => {
//             try {
//                 const alert = JSON.parse(e.data);
//                 notify(alert);
//                 if (alert.id != null) localStorage.setItem('sseLastId', String(alert.id));
//             } catch (_) {
//                 /* ignore bad frames */
//             }
//         };

//         es.addEventListener('disk', handle);
//         es.addEventListener('mysql', handle);
//         es.addEventListener('fs_perms', handle);
//         es.addEventListener('message', handle);
//         es.addEventListener('system', () => {
//             /* optional */
//         });

//         // status (optional)
//         es.onopen = () => {
//             const el = document.querySelector('.sse-status');
//             if (el) {
//                 el.textContent = 'Connected';
//                 el.style.color = '#4dbc3c';
//             }
//         };
//         es.onerror = () => {
//             const el = document.querySelector('.sse-status');
//             if (el) {
//                 el.textContent = 'Reconnecting…';
//                 el.style.color = 'orange';
//             }
//         };

//         // clean up for all browsers
//         const closeES = () => {
//             try {
//                 es.close();
//             } catch (_) {}
//         };
//         window.addEventListener('beforeunload', closeES);
//         window.addEventListener('pagehide', closeES);
//     } catch (err) {
//         console.error('SSE init failed', err);
//     }
// })();

// Session heartbeat - keeps session alive while user is actively working
(function() {
    const HEARTBEAT_INTERVAL = 5 * 60 * 1000; // 5 minutes
    let lastActivity = Date.now();
    let lastHeartbeat = Date.now();

    // Track user activity
    const updateActivity = Utilities.throttle(function() {
        lastActivity = Date.now();
    }, 1000);

    ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(function(event) {
        document.addEventListener(event, updateActivity, {
            passive: true
        });
    });

    // Send heartbeat if user was active since last heartbeat
    setInterval(function() {
        if (lastActivity > lastHeartbeat) {
            lastHeartbeat = Date.now();
            $.post('/includes/session-heartbeat.php').fail(function(xhr) {
                // 429 means rate-limited but session is still alive (e.g. another tab just refreshed it) — not an error
                if (xhr.status !== 429) {
                    console.warn('Session heartbeat failed:', xhr.status);
                }
            });
        }
    }, HEARTBEAT_INTERVAL);
})();
