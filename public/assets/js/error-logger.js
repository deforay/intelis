/**
 * Client-side error logger
 * Captures JavaScript errors and unhandled promise rejections,
 * then reports them to the server for logging.
 */
(function () {
    'use strict';

    var endpoint = '/system/log-client-error.php';
    var recentErrors = [];
    var maxRecentErrors = 10;
    // The server refuses more than 10 a minute; stop before sending, so a page
    // stuck in an error loop does not send a request for every error.
    var maxPerMinute = 10;
    var sentTimes = [];

    function errorKeyOf(errorData) {
        return errorData.message + '|' + errorData.source + '|' + errorData.line;
    }

    /** Was this error among the last ones sent? (deduplication) */
    function wasRecentlySent(errorKey) {
        return recentErrors.indexOf(errorKey) !== -1;
    }

    /**
     * Remember an error only once it is sent: an error dropped by the
     * per-minute limit must still be reported when it happens again later.
     */
    function rememberSent(errorKey) {
        recentErrors.push(errorKey);
        if (recentErrors.length > maxRecentErrors) {
            recentErrors.shift();
        }
    }

    /**
     * Parse the first meaningful frame from a stack trace string.
     * Returns { source, line, column } or nulls if unparseable.
     */
    function parseStack(stack) {
        if (!stack) return { source: '', line: 0, column: 0 };

        // Match patterns like:
        //   at functionName (http://host/path/file.js:10:5)
        //   at http://host/path/file.js:10:5
        //   http://host/path/file.js:10:5  (Firefox)
        var lines = stack.split('\n');
        for (var i = 0; i < lines.length; i++) {
            var line = lines[i].trim();
            // Skip the error message line itself
            if (line.indexOf('Error') === 0 && line.indexOf('at ') === -1) continue;
            // Skip this file's own frames: reportError("...") makes its Error
            // here, and the place to report is the code that called it.
            if (/\/error-logger(\.min)?\.js[?:]/.test(line)) continue;

            var match = line.match(/(?:at\s+.*?\(|at\s+|@)?(https?:\/\/[^\s]+?|\/[^\s]+?):(\d+):(\d+)/);
            if (match) {
                return {
                    source: match[1],
                    line: parseInt(match[2], 10),
                    column: parseInt(match[3], 10)
                };
            }
        }

        return { source: '', line: 0, column: 0 };
    }

    // The lengths log-client-error.php keeps. Cutting here as well keeps every
    // report far below the 64 KB that a keepalive fetch accepts.
    var fieldLimits = { message: 1000, source: 500, stack: 5000, url: 500, userAgent: 500, type: 50 };

    function trimFields(errorData) {
        var trimmed = {};
        for (var key in errorData) {
            if (Object.prototype.hasOwnProperty.call(errorData, key)) {
                var value = errorData[key];
                trimmed[key] = (typeof value === 'string' && fieldLimits[key]) ? value.slice(0, fieldLimits[key]) : value;
            }
        }
        return trimmed;
    }

    /** The page's CSRF token, which every POST must carry once enforcement is on. */
    function csrfToken() {
        return typeof window.csrf_token === 'string' ? window.csrf_token : '';
    }

    function sendByXhr(body) {
        try {
            var xhr = new XMLHttpRequest();
            xhr.open('POST', endpoint, true);
            xhr.setRequestHeader('Content-Type', 'application/json');
            if (csrfToken()) {
                xhr.setRequestHeader('X-CSRF-Token', csrfToken());
            }
            xhr.send(body);
        } catch (e) {
            // Fail silently - don't cause more errors
        }
    }

    function overMinuteLimit() {
        var now = Date.now();
        sentTimes = sentTimes.filter(function (t) { return now - t < 60000; });
        if (sentTimes.length >= maxPerMinute) {
            return true;
        }
        sentTimes.push(now);
        return false;
    }

    /**
     * Send error data to the server.
     * Internal function — use reportError() for the public API.
     *
     * fetch with keepalive first: unlike a plain XHR, it still arrives when the
     * error happens just before the user leaves the page. Not sendBeacon: a
     * beacon cannot carry the CSRF header. If fetch is missing or fails, XHR.
     */
    function sendError(errorData) {
        var errorKey = errorKeyOf(errorData);
        if (wasRecentlySent(errorKey)) {
            return;
        }
        if (overMinuteLimit()) {
            return;
        }
        rememberSent(errorKey);

        var body = JSON.stringify(trimFields(errorData));
        if (!window.fetch) {
            sendByXhr(body);
            return;
        }
        var headers = { 'Content-Type': 'application/json' };
        if (csrfToken()) {
            headers['X-CSRF-Token'] = csrfToken();
        }
        try {
            window.fetch(endpoint, {
                method: 'POST',
                headers: headers,
                body: body,
                credentials: 'same-origin',
                keepalive: true
            }).catch(function () {
                sendByXhr(body);
            });
        } catch (e) {
            sendByXhr(body);
        }
    }

    /**
     * Report an error to the server for logging.
     *
     * Accepts either:
     *   1. A string message:
     *        reportError("Something went wrong")
     *
     *   2. A string message + extra context object:
     *        reportError("Sync failed for manifest", {
     *            type: 'sync_error',
     *            context: 'Server response: ' + data
     *        })
     *
     *   3. An Error object (or any caught error):
     *        reportError(err)
     *
     *   4. An Error object + extra context:
     *        reportError(err, { context: 'raw response: ' + data })
     *
     *   5. Full object (legacy/advanced):
     *        reportError({ message: '...', source: '...', ... })
     *
     * Line number, column, source file, stack trace, URL, and userAgent
     * are auto-captured when not explicitly provided.
     */
    function reportError(messageOrData, extra) {
        var errorData;

        if (typeof messageOrData === 'string') {
            // String message — create an Error to capture the call site stack
            var callSiteError = new Error(messageOrData);
            var parsed = parseStack(callSiteError.stack);
            errorData = {
                message: messageOrData,
                source: parsed.source,
                line: parsed.line,
                column: parsed.column,
                stack: callSiteError.stack || '',
                url: window.location.href,
                userAgent: navigator.userAgent,
                type: (extra && extra.type) || 'error'
            };
            if (extra && extra.context) {
                errorData.stack += '\n--- Context ---\n' + extra.context;
            }
        } else if (messageOrData instanceof Error) {
            // Error object
            var parsed2 = parseStack(messageOrData.stack);
            errorData = {
                message: messageOrData.message || String(messageOrData),
                source: parsed2.source,
                line: parsed2.line,
                column: parsed2.column,
                stack: messageOrData.stack || '',
                url: window.location.href,
                userAgent: navigator.userAgent,
                type: (extra && extra.type) || 'error'
            };
            if (extra && extra.context) {
                errorData.stack += '\n--- Context ---\n' + extra.context;
            }
        } else if (messageOrData && typeof messageOrData === 'object') {
            // Legacy full object — fill in missing fields
            errorData = messageOrData;
            if (!errorData.url) errorData.url = window.location.href;
            if (!errorData.userAgent) errorData.userAgent = navigator.userAgent;
            if (!errorData.type) errorData.type = 'error';

            // If line/source are missing and we have a stack, try to parse them
            if ((!errorData.line || !errorData.source) && errorData.stack) {
                var parsed3 = parseStack(errorData.stack);
                if (!errorData.source) errorData.source = parsed3.source;
                if (!errorData.line) errorData.line = parsed3.line;
                if (!errorData.column) errorData.column = parsed3.column;
            }
        } else {
            return; // Nothing useful to report
        }

        sendError(errorData);
    }

    /**
     * Runtime errors, and scripts or stylesheets that fail to load.
     *
     * A failed load does not reach window.onerror; it is seen only by a
     * listener in the capture phase. A missing script is often the real cause
     * behind later errors such as "$ is not defined". Images are left out:
     * a missing logo or photo does not break a page.
     *
     * addEventListener, not window.onerror, so another script that sets
     * window.onerror cannot switch this off.
     */
    window.addEventListener('error', function (event) {
        var target = event.target;
        if (target && target !== window) {
            var tag = (target.tagName || '').toLowerCase();
            var file = target.src || target.href || '';
            if ((tag === 'script' || tag === 'link') && file) {
                sendError({
                    message: 'Failed to load ' + tag + ': ' + file,
                    source: file,
                    line: 0,
                    column: 0,
                    stack: '',
                    url: window.location.href,
                    userAgent: navigator.userAgent,
                    type: 'resource'
                });
            }
            return;
        }
        var error = event.error;
        sendError({
            message: event.message || (error && error.message) || 'Unknown error',
            source: event.filename || '',
            line: event.lineno || 0,
            column: event.colno || 0,
            stack: error && error.stack ? error.stack : '',
            url: window.location.href,
            userAgent: navigator.userAgent,
            type: 'error'
        });
    }, true);

    /**
     * The message for a rejected promise nobody handled. A failed $.ajax or
     * $.post rejects with jQuery's request object, which has no message, and
     * String() of it is "[object Object]". Report its status instead.
     */
    function describeRejection(reason) {
        if (reason === undefined || reason === null || reason === '') {
            return 'Unhandled promise rejection';
        }
        if (typeof reason !== 'object') {
            return String(reason);
        }
        if (reason.message) {
            return reason.message;
        }
        if (typeof reason.status === 'number' && 'readyState' in reason) {
            // status 0: no response (network down, request cancelled, timed out).
            return 'Request failed: ' + (reason.status ? reason.status + ' ' : '') + (reason.statusText || 'no response');
        }
        var text = String(reason);
        return text === '[object Object]' ? 'Unhandled promise rejection' : text;
    }

    /**
     * Handler for unhandled promise rejections
     */
    window.addEventListener('unhandledrejection', function (event) {
        var reason = event.reason || {};
        var message = describeRejection(event.reason);
        var stack = reason.stack || '';

        sendError({
            message: message,
            source: '',
            line: 0,
            column: 0,
            stack: stack,
            url: window.location.href,
            userAgent: navigator.userAgent,
            type: 'unhandledrejection'
        });
    });

    // Expose reportError globally for explicit error logging from application code
    window.reportError = reportError;

})();
