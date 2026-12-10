/**
 * Typed date entry for date and date-time fields.
 *
 * Users type a date with numbers only, and the field rewrites it in the
 * display format when they leave it. Day always comes first, because both
 * supported display formats (DD-MM-YYYY and DD-MMM-YYYY) are day-first.
 *
 *   06112026 1430    -> 06-Nov-2026 14:30
 *   061120261430     -> 06-Nov-2026 14:30
 *   6/11/26 14:30    -> 06-Nov-2026 14:30
 *   0611             -> 06-Nov-<current year>
 *   06-Nov-2026      -> unchanged (month names still work)
 *
 * Pages call $(el).mask('99-aaa-9999 99:99') for date fields. That letter mask
 * made users type the month as "Nov". $.fn.mask is wrapped below so that any
 * call with the session's date mask sets up this typed entry instead. Masks for
 * anything other than dates (phone numbers, for example) are passed through.
 *
 * Needs jQuery, dayjs and dayjs customParseFormat. main.js.php loads this file
 * and calls IntelisDateEntry.configure() with the session's date format.
 */
(function (root) {
    'use strict';

    var MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    var settings = {
        displayFormat: 'DD-MMM-YYYY',
        dateMask: '99-aaa-9999',
        messages: {
            invalid: 'Type the date in numbers: day, month, year. For example, 06112026 is 6 November 2026.',
            needTime: 'Add the time after the date. For example, 06112026 1430 is 6 November 2026 at 14:30.'
        }
    };

    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function monthFromText(text) {
        if (/^\d{1,2}$/.test(text)) {
            return parseInt(text, 10);
        }
        var idx = MONTHS.indexOf(text.slice(0, 3).toLowerCase());
        return idx === -1 ? NaN : idx + 1;
    }

    function fullYear(text, now) {
        if (text.length === 4) {
            return parseInt(text, 10);
        }
        // Two-digit years: this century, up to next year (appointments,
        // expiry dates); anything later is read as the last century.
        var year = 2000 + parseInt(text, 10);
        return year > now.getFullYear() + 1 ? year - 100 : year;
    }

    /**
     * Read what the user typed.
     *
     * @param {string} raw    the field's value
     * @param {Date}   [now]  today, for the current year and two-digit years
     * @returns {{ok: boolean, day?: number, month?: number, year?: number,
     *            hour?: number|null, minute?: number|null}}
     */
    function parse(raw, now) {
        now = now || new Date();
        var s = String(raw || '').trim().replace(/\s+/g, ' ');
        if (s === '') {
            return { ok: false };
        }

        var day, month, year, timeText = '';
        var m;

        if ((m = s.match(/^(\d+)(?: (\d{1,2}[:.h]?\d{2}(?::\d{2})?))?$/))) {
            // Numbers only: DDMM, DDMMYY, DDMMYYYY, with the time after a
            // space, or run on as DDMMYYYYHHmm. A run-on time after a two-digit
            // year (10 digits) is refused: it reads the same as DDMMYYYYHH.
            var digits = m[1];
            timeText = m[2] || '';
            if (!timeText && digits.length === 12) {
                timeText = digits.slice(-4);
                digits = digits.slice(0, -4);
            }
            if (digits.length === 4) {
                day = parseInt(digits.slice(0, 2), 10);
                month = parseInt(digits.slice(2, 4), 10);
                year = now.getFullYear();
            } else if (digits.length === 6 || digits.length === 8) {
                day = parseInt(digits.slice(0, 2), 10);
                month = parseInt(digits.slice(2, 4), 10);
                year = fullYear(digits.slice(4), now);
            } else {
                return { ok: false };
            }
        } else if ((m = s.match(/^(\d{1,2})[-\/. ]+(\d{1,2}|[A-Za-z]{3,})[-\/. ]+(\d{4}|\d{2})(?:[ T]+(\d{1,2}[:.h]?\d{2}(?::\d{2})?))?$/))) {
            // Separated: 6/11/2026, 06-11-26, 06-Nov-2026, 6.11.2026 14:30
            day = parseInt(m[1], 10);
            month = monthFromText(m[2]);
            year = fullYear(m[3], now);
            timeText = m[4] || '';
        } else {
            return { ok: false };
        }

        var check = new Date(year, month - 1, day);
        if (isNaN(check.getTime()) || check.getFullYear() !== year ||
            check.getMonth() !== month - 1 || check.getDate() !== day) {
            return { ok: false };
        }

        var hour = null, minute = null;
        if (timeText) {
            // 1430, 14:30, 9:05, 14.30, 14h30; seconds (14:30:15) are dropped.
            // Without a separator the time needs four digits: 143 is refused,
            // not read as 01:43.
            var t = timeText.match(/^(\d{1,2})[:.h](\d{2})(?::\d{2})?$/) ||
                timeText.match(/^(\d{2})(\d{2})$/);
            if (!t) {
                return { ok: false };
            }
            hour = parseInt(t[1], 10);
            minute = parseInt(t[2], 10);
            if (hour > 23 || minute > 59) {
                return { ok: false };
            }
        }

        return { ok: true, day: day, month: month, year: year, hour: hour, minute: minute };
    }

    /**
     * Turn what the user typed into the display format.
     *
     * @returns {{value: string}|{error: string}}
     */
    function normalize(raw, withTime, displayFormat, now) {
        var p = parse(raw, now);
        if (!p.ok) {
            return { error: 'invalid' };
        }
        if (withTime && p.hour === null) {
            return { error: 'needTime' };
        }
        var d = dayjs(p.year + '-' + pad(p.month) + '-' + pad(p.day), 'YYYY-MM-DD', true);
        var out = d.format(displayFormat);
        if (withTime) {
            out += ' ' + pad(p.hour) + ':' + pad(p.minute);
        }
        return { value: out };
    }

    function markInvalid(el, errorKey) {
        el.classList.add('date-entry-invalid');
        el.title = settings.messages[errorKey];
    }

    function clearInvalid(el) {
        if (el.classList.contains('date-entry-invalid')) {
            el.classList.remove('date-entry-invalid');
            el.title = $(el).data('dateEntryTitle');
        }
    }

    // Rewrite the typed value in the display format, or flag it.
    // A value the user cannot fix (bad date) is kept so they can see and correct it.
    function tidy(el, withTime) {
        var value = el.value;
        if (value.trim() === '') {
            clearInvalid(el);
            return;
        }
        var result = normalize(value, withTime, settings.displayFormat);
        if (result.error) {
            markInvalid(el, result.error);
            return;
        }
        clearInvalid(el);
        if (result.value !== value) {
            el.value = result.value;
            // The calendar reads the field on keyup. It could not read the typed
            // digits, so getDate() would stay empty for the page's change handlers.
            $(el).triggerHandler('keyup');
        }
    }

    // When the calendar closes, the timepicker writes the date and time it
    // last knew back into the field, which would undo what the user typed.
    // It does so only while its time is "defined", so clear that on typing.
    // It is set again when the calendar is next opened or used.
    function forgetPickerTime(el) {
        if (!$.datepicker || !$.datepicker._getInst) {
            return;
        }
        var inst = $.datepicker._getInst(el);
        var tp = inst && $.datepicker._get(inst, 'timepicker');
        if (tp) {
            tp.timeDefined = false;
        }
    }

    // Keep the calendar's selected day on the date being typed. Picking an hour
    // or minute in the open calendar writes the calendar's selected day with
    // the new time, so without this, typing 06112026 and then choosing 14:00
    // would save today's date (or the old one) at 14:00.
    function syncPickerDate(el) {
        var p = parse(el.value);
        if (!p.ok || !$.datepicker || !$.datepicker._getInst) {
            return;
        }
        var inst = $.datepicker._getInst(el);
        if (!inst) {
            return;
        }
        inst.selectedDay = inst.currentDay = p.day;
        inst.selectedMonth = inst.currentMonth = inst.drawMonth = p.month - 1;
        inst.selectedYear = inst.currentYear = inst.drawYear = p.year;
        if ($.datepicker._curInst === inst && $.datepicker._datepickerShowing) {
            $.datepicker._updateDatepicker(inst);
        }
    }

    function hidePicker() {
        if ($.datepicker && $.datepicker._hideDatepicker) {
            $.datepicker._hideDatepicker();
        }
    }

    /**
     * Set up typed entry on the matched inputs. Safe to call more than once.
     */
    function attach($els, withTime) {
        return $els.each(function () {
            var el = this;
            if (el.tagName !== 'INPUT' || $(el).data('dateEntry')) {
                return;
            }
            $(el).data('dateEntry', true)
                .data('dateEntryWithTime', withTime)
                .data('dateEntryTitle', el.title || '')
                .attr('autocomplete', 'off');

            // The browser fires change only for a value the user changed, so a
            // prefilled value such as "06-Nov-2026 14:30:15" is never rewritten.
            // Capture listeners on the input run before the page's own change
            // handlers, so those handlers see the tidied value.
            el.addEventListener('change', function () {
                tidy(el, withTime);
            }, true);

            // With the calendar open, Enter would pick the calendar's highlighted
            // day and overwrite what was typed. Keep the typed value instead.
            // The browser still fires change when the user leaves the field.
            el.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || el.value.trim() === '') {
                    return;
                }
                e.preventDefault();
                e.stopImmediatePropagation();
                tidy(el, withTime);
                hidePicker();
            }, true);

            // The timepicker's key filter only lets through characters of the
            // display format, which drops / and . on DD-MM-YYYY instances.
            // The input listener below does the filtering instead.
            el.addEventListener('keypress', function (e) {
                e.stopImmediatePropagation();
            }, true);

            // The calendar announces its own writes (picking a day or a time)
            // with a jQuery change event, which the listener above never sees.
            // Its value is always readable, so drop a flag left from typing.
            $(el).on('change', function () {
                if (el.classList.contains('date-entry-invalid') &&
                    !normalize(el.value, withTime, settings.displayFormat).error) {
                    clearInvalid(el);
                }
            });

            el.addEventListener('input', function () {
                var cleaned = el.value.replace(/[^0-9A-Za-z\-\/. :]/g, '');
                if (cleaned !== el.value) {
                    el.value = cleaned;
                }
                clearInvalid(el);
                forgetPickerTime(el);
                syncPickerDate(el);
            });
        });
    }

    function isDateMask(mask) {
        return typeof mask === 'string' &&
            (mask === settings.dateMask || mask === settings.dateMask + ' 99:99');
    }

    function wrapMask($) {
        if (!$ || !$.fn || !$.fn.mask || $.fn.mask.dateEntryWrapped) {
            return;
        }
        var originalMask = $.fn.mask;
        $.fn.mask = function (mask) {
            if (isDateMask(mask)) {
                return attach(this, mask !== settings.dateMask);
            }
            return originalMask.apply(this, arguments);
        };
        $.fn.mask.dateEntryWrapped = true;
    }

    /**
     * The message for a date field whose current value cannot be saved, or ''.
     * Reads the value now rather than trusting the red flag: a page may have
     * cleared or disabled the field since. Skipped: disabled fields (not sent),
     * empty ones, and a value still as the server sent it (some forms prefill a
     * date-time field with a date only; the user did not enter that).
     */
    function problem(el) {
        if (!$(el).data('dateEntry')) {
            return '';
        }
        if (el.disabled || el.value.trim() === '' || el.value === el.defaultValue) {
            clearInvalid(el);
            return '';
        }
        var result = normalize(el.value, $(el).data('dateEntryWithTime'), settings.displayFormat);
        if (result.error) {
            markInvalid(el, result.error);
            return settings.messages[result.error];
        }
        clearInvalid(el);
        return '';
    }

    /**
     * The first date field inside container that cannot be saved, for forms
     * that do not validate through deforayValidator.
     *
     * @returns {{el: HTMLElement, message: string}|null}
     */
    function firstProblem(container) {
        var found = null;
        $(container).find('input').each(function () {
            var message = problem(this);
            if (message) {
                found = { el: this, message: message };
                return false;
            }
        });
        return found;
    }

    var api = {
        problem: problem,
        firstProblem: firstProblem,
        parse: parse,
        normalize: normalize,
        attach: attach,
        configure: function (options) {
            options = options || {};
            if (options.displayFormat) {
                settings.displayFormat = options.displayFormat;
            }
            if (options.dateMask) {
                settings.dateMask = options.dateMask;
            }
            if (options.messages) {
                for (var k in options.messages) {
                    if (Object.prototype.hasOwnProperty.call(options.messages, k)) {
                        settings.messages[k] = options.messages[k];
                    }
                }
            }
        }
    };

    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else {
        root.IntelisDateEntry = api;
        wrapMask(root.jQuery);
    }
})(this);
