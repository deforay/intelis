/**
 * Date and date-time pickers, and the sample date-order checks.
 *
 * The date formats, the calendar's year range and the translated messages
 * come from window.intelisSettings, which settings.js.php prints before this
 * file loads. Functions here stay global, because pages call them
 * (initDatePicker, checkSampleTestingDate and others).
 */

var dateSettings = window.intelisSettings.dates;

// Extend dayjs with the customParseFormat plugin if available
if (dayjs.extend && typeof dayjs_plugin_customParseFormat !== 'undefined') {
    dayjs.extend(dayjs_plugin_customParseFormat);
}

const dayjsDateFormat = dateSettings.dayjsFormat; // e.g., "DD-MM-YYYY" or "DD-MMM-YYYY"

// Helper Functions
function parseDate(value) {
    return dayjs(value, dayjsDateFormat);
}

$(document).ready(function () {
    initDatePicker();
    initDateTimePicker();

    attachDateEntry($('.expDate'), false);
    $('.expDate').datepicker({
        changeMonth: true,
        changeYear: true,
        onSelect: function () {
            $(this).change();
        },
        dateFormat: dateSettings.pickerFormat,
        timeFormat: "HH:mm",
        yearRange: dateSettings.yearRange
    }).click(function () {
        $('.ui-datepicker-calendar').show();
    });

    if ($("#patientDob").length) {
        $("#patientDob").datepicker('option', {
            onSelect: function (dateText, inst) {
                setPickerOption($("#sampleCollectionDate"), 'minDate', $("#patientDob").datepicker("getDate"));
                $(this).change();
            }
        });
    }

    if ($("#childDob").length) {
        $("#childDob").datepicker('option', {
            minDate: "-48m",
            onSelect: function (dateText, inst) {
                setPickerOption($("#sampleCollectionDate"), 'minDate', $("#childDob").datepicker("getDate"));
                $(this).change();
            }
        });
    }

    if ($("#mothersDob").length) {
        attachDateEntry($("#mothersDob"), false);
        $("#mothersDob").datepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            maxDate: "Today",
            yearRange: dateSettings.yearRange,
            onSelect: function (dateText, inst) {
                $(this).change();
            }
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
    }

    if ($("#nextAppointmentDate").length) {
        attachDateEntry($("#nextAppointmentDate"), false);
        $('#nextAppointmentDate').datepicker({
            changeMonth: true,
            changeYear: true,
            onSelect: function () {
                $(this).change();
            },
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
        // An appointment is in the future. A field with the date class already
        // has initDatePicker's calendar, which ends today, and the call above
        // does not replace it.
        setPickerOption($('#nextAppointmentDate'), 'maxDate', null);
    }

    if ($('#sampleCollectionDate').length && !isRangeFilter($('#sampleCollectionDate'))) {
        attachDateEntry($('#sampleCollectionDate'), true);
        $('#sampleCollectionDate').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });

        $('#sampleCollectionDate').on('change', function () {
            var selectedDate = $(this).datetimepicker('getDate');
            clearDatesBefore(selectedDate, ['#sampleReceivedAtHubOn', '#sampleReceivedDate', '#sampleDispatchedDate']);

            setPickerOption($('#sampleReceivedAtHubOn'), 'minDate', selectedDate);
            setPickerOption($('#sampleReceivedDate'), 'minDate', selectedDate);
            setPickerOption($('#sampleDispatchedDate'), 'minDate', selectedDate);
            setPickerOption($('#sampleDispatchedDate'), 'maxDate', "+7d");
            if (window.intelisSettings.formId != 2) {
                checkSampleDispatchDate();
            }
        });
    }

    if ($('#sampleDispatchedDate').length && !isRangeFilter($('#sampleDispatchedDate'))) {
        attachDateEntry($('#sampleDispatchedDate'), true);
        $('#sampleDispatchedDate').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "+7d",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
        // Dispatch may be up to a week ahead. A field with the dateTime class
        // already has initDateTimePicker's calendar, which ends today, and the
        // call above does not replace it.
        setPickerOption($('#sampleDispatchedDate'), 'maxDate', '+7d');
        $('#sampleDispatchedDate').on('change', function () {
            checkSampleDispatchDate();
        });
        $('#labId, #facilityId, #sampleCollectionDate').on('change', setSampleDispatchDate);
    }

    if ($('#sampleReceivedDate').length && !isRangeFilter($('#sampleReceivedDate'))) {
        attachDateEntry($('#sampleReceivedDate'), true);
        $('#sampleReceivedDate').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });

        $('#sampleReceivedDate').on('change', function () {
            var selectedDate = $(this).datetimepicker('getDate');
            clearDatesBefore(selectedDate, ['#sampleTestingDateAtLab', '#sampleTestedDateTime']);
            setPickerOption($('#sampleTestedDateTime, #sampleTestingDateAtLab'), 'minDate', selectedDate);
        });
    }

    if ($('#sampleTestedDateTime, #sampleTestingDateAtLab').length && !isRangeFilter($('#sampleTestedDateTime, #sampleTestingDateAtLab'))) {
        attachDateEntry($('#sampleTestedDateTime, #sampleTestingDateAtLab'), true);
        $('#sampleTestedDateTime, #sampleTestingDateAtLab').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });

        $('#sampleTestedDateTime, #sampleTestingDateAtLab').on('change', function () {
            var selectedDate = $(this).datetimepicker('getDate');
            clearDatesBefore(selectedDate, ['#resultDispatchedOn', '#approvedOnDateTime']);

            setPickerOption($('#approvedOnDateTime'), 'minDate', selectedDate);
            setPickerOption($('#resultDispatchedOn'), 'minDate', selectedDate);
        });
    }

    if ($('#approvedOnDateTime').length && !isRangeFilter($('#approvedOnDateTime'))) {
        attachDateEntry($('#approvedOnDateTime'), true);
        $('#approvedOnDateTime').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
        $('#approvedOnDateTime').on('change', function () {
            var selectedDate = $(this).datetimepicker('getDate');
            clearDatesBefore(selectedDate, ['#resultDispatchedOn']);
            setPickerOption($('#resultDispatchedOn'), 'minDate', selectedDate);
        });
    }

    let dateFormatMask = dateSettings.mask;
    $('.date').mask(dateFormatMask);
    $('.dateTime, .date-time').mask(dateFormatMask + ' 99:99');
});

// Collapsible presets panel for every daterangepicker. The toggle is
// injected on first open; the collapsed state is remembered per browser.
(function () {
    var collapseTitle = dateSettings.messages.hidePresets;
    var expandTitle = dateSettings.messages.showPresets;

    function applyRangesState($container, collapsed) {
        $container.toggleClass('drp-ranges-collapsed', collapsed);
        $container.find('.drp-ranges-toggle')
            .attr('title', collapsed ? expandTitle : collapseTitle)
            .find('em').attr('class', collapsed ? 'fa-solid fa-angles-right' : 'fa-solid fa-angles-left');
    }

    function savedRangesCollapsed() {
        try {
            return localStorage.getItem('drpRangesCollapsed') === 'yes';
        } catch (e) {
            return false;
        }
    }

    $(document).on('show.daterangepicker', function (ev, picker) {
        if (!picker || !picker.container) {
            return;
        }
        var $container = picker.container;
        var $ranges = $container.find('.ranges');
        if ($ranges.length === 0) {
            return;
        }
        if ($ranges.find('.drp-ranges-toggle').length === 0) {
            var $toggle = $('<div class="drp-ranges-toggle" role="button" tabindex="0"><em class="fa-solid fa-angles-left"></em></div>');
            $ranges.prepend($toggle);
            $toggle.on('click', function () {
                var collapsed = !$container.hasClass('drp-ranges-collapsed');
                applyRangesState($container, collapsed);
                try {
                    localStorage.setItem('drpRangesCollapsed', collapsed ? 'yes' : 'no');
                } catch (e) {}
            });
        }
        applyRangesState($container, savedRangesCollapsed());
    });
})();

// Date range filters -------------------------------------------------------
//
// Every range filter ("01-Nov-2026 to 30-Nov-2026") is set up by
// initDateRangeFilter(). The page passes only what is its own: the start and
// end date, autoUpdateInput, presets it adds or drops, and its callback.

// The presets a page can choose from, by name. The labels come translated
// from settings.js.php.
var DATE_RANGE_PRESETS = {
    today: function () { return [moment(), moment()]; },
    yesterday: function () { return [moment().subtract(1, 'days'), moment().subtract(1, 'days')]; },
    last7Days: function () { return [moment().subtract(6, 'days'), moment()]; },
    thisMonth: function () { return [moment().startOf('month'), moment().endOf('month')]; },
    lastMonth: function () { return [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]; },
    last30Days: function () { return [moment().subtract(29, 'days'), moment()]; },
    last60Days: function () { return [moment().subtract(59, 'days'), moment()]; },
    last90Days: function () { return [moment().subtract(89, 'days'), moment()]; },
    last120Days: function () { return [moment().subtract(119, 'days'), moment()]; },
    last180Days: function () { return [moment().subtract(179, 'days'), moment()]; },
    last12Months: function () { return [moment().subtract(12, 'month').startOf('month'), moment().endOf('month')]; },
    last18Months: function () { return [moment().subtract(18, 'month').startOf('month'), moment().endOf('month')]; },
    last24Months: function () { return [moment().subtract(24, 'month').startOf('month'), moment().endOf('month')]; },
    last30Months: function () { return [moment().subtract(30, 'month').startOf('month'), moment().endOf('month')]; },
    previousYear: function () { return [moment().subtract(1, 'year').startOf('year'), moment().subtract(1, 'year').endOf('year')]; },
    currentYearToDate: function () { return [moment().startOf('year'), moment()]; }
};

var DEFAULT_DATE_RANGE_PRESETS = [
    'today', 'yesterday', 'last7Days', 'thisMonth', 'lastMonth', 'last30Days', 'last90Days',
    'last120Days', 'last180Days', 'last12Months', 'previousYear', 'currentYearToDate'
];

/**
 * The presets for a range picker's ranges option, with translated labels.
 *
 * @param {string[]} [names] preset names from DATE_RANGE_PRESETS, in the order
 *                           to show; the standard twelve when left out
 * @returns {Object} label => [start, end]
 */
function dateRangePresets(names) {
    var labels = dateSettings.messages.rangePresets || {};
    var ranges = {};
    (names || DEFAULT_DATE_RANGE_PRESETS).forEach(function (name) {
        if (DATE_RANGE_PRESETS[name]) {
            ranges[labels[name] || name] = DATE_RANGE_PRESETS[name]();
        }
    });
    return ranges;
}

// The server splits a range on "to" (DateUtility::convertDateRange).
var DATE_RANGE_SEPARATOR = ' to ';

function formatDateRange(start, end) {
    return start.format(dayjsDateFormat) + DATE_RANGE_SEPARATOR + end.format(dayjsDateFormat);
}

/**
 * Read a range the user typed. Each side is read as a single date field reads
 * it (IntelisDateEntry.parse), so "01112026 to 30112026", "1/11/26 to 30/11/26"
 * and "01-Nov-2026 to 30-Nov-2026" all work. One date is both start and end.
 * A range typed backwards is turned around.
 *
 * @returns {{empty: true}|{invalid: true}|{start: moment, end: moment}}
 */
function readTypedRange(text, now) {
    var s = String(text || '').trim();
    if (s === '') {
        return { empty: true };
    }
    // "to" between spaces, or run on between digits (01112026to30112026). Not
    // any "to": a month typed in full, such as October, has one.
    var parts = s.split(/\s+to\s+|(?<=\d)to(?=\d)/i);
    if (parts.length > 2 || typeof IntelisDateEntry === 'undefined') {
        return { invalid: true };
    }
    var days = [];
    for (var i = 0; i < parts.length; i++) {
        var p = IntelisDateEntry.parse(parts[i], now);
        if (!p.ok) {
            return { invalid: true };
        }
        days.push(moment([p.year, p.month - 1, p.day]));
    }
    var start = days[0];
    var end = days.length === 2 ? days[1] : days[0].clone();
    if (end.isBefore(start)) {
        return { start: end, end: start };
    }
    return { start: start, end: end };
}

// What initDateRangeFilter keeps on a range field. It is kept on the element,
// not in jQuery data: a page that sets up the same field's picker again
// removes the field's jQuery data with the old picker.
function rangeState(el) {
    if (!el.intelisRange) {
        el.intelisRange = { typed: false, emptied: null, title: '', listening: false };
    }
    return el.intelisRange;
}

// The user emptied the field. Remember the range its picker held then: the
// picker writes that range back when it closes, and a field the user emptied
// must stay empty until they choose a range: a different one, or any range
// they apply (Apply or a preset).
function markRangeEmptied(el) {
    var picker = $(el).data('daterangepicker');
    if (!picker) {
        rangeState(el).emptied = null;
        return;
    }
    // Midway through picking days the picker has a start day only. Closing
    // then puts back the range it held when it opened, so remember that one.
    var start = picker.endDate ? picker.startDate : picker.oldStartDate;
    var end = picker.endDate ? picker.endDate : picker.oldEndDate;
    rangeState(el).emptied = start && end ? { start: start.clone(), end: end.clone() } : null;
}

// The picker still holds the range it held when the user emptied the field,
// and it closes without Apply: nothing was chosen, only shown (Custom Range,
// the month arrows) or started and dropped (a start day with no end day).
function keepsEmptiedRange(el, picker) {
    var emptied = rangeState(el).emptied;
    return Boolean(emptied) && el.value.trim() === ''
        && Boolean(picker.startDate) && Boolean(picker.endDate)
        && picker.startDate.isSame(emptied.start) && picker.endDate.isSame(emptied.end);
}

function markRangeInvalid(el) {
    if (!el.classList.contains('date-entry-invalid')) {
        rangeState(el).title = el.title || '';
    }
    el.classList.add('date-entry-invalid');
    el.title = dateSettings.messages.rangeInvalid || '';
}

function clearRangeInvalid(el) {
    if (el.classList.contains('date-entry-invalid')) {
        el.classList.remove('date-entry-invalid');
        el.title = rangeState(el).title;
    }
}

// Write a range over what the fields hold, such as one copied from another
// tab. It replaces any text flagged as not a date, so the flag goes too: with
// it, .val() would give '' for the range the field now shows.
function setRangeText($fields, text) {
    $fields.each(function () {
        clearRangeInvalid(this);
        // A range written in: no longer the field the user emptied.
        if (String(text || '').trim() !== '') {
            rangeState(this).emptied = null;
        }
    });
    return $fields.val(text);
}

// Show a range a page saved earlier, such as in a cookie, in range filters
// that initDateRangeFilter has set up. It is read in the instance's format,
// then in DD-MMM-YYYY, which every range was saved in before the filters used
// the instance's format. The picker moves to it too: left on its default
// dates, it would write those over the field when it closes. A range that
// neither format reads leaves the field empty.
function showSavedRange(selector, text) {
    var formats = [dayjsDateFormat, 'DD-MMM-YYYY'];
    var days = String(text || '').trim().split(DATE_RANGE_SEPARATOR).map(function (part) {
        return moment(part, formats, true);
    });
    var readable = days.length === 2 && days[0].isValid() && days[1].isValid();
    $(selector).each(function () {
        var $field = $(this);
        var picker = $field.data('daterangepicker');
        if (!readable || !picker) {
            setRangeText($field, '');
            return;
        }
        picker.setStartDate(days[0]);
        picker.setEndDate(days[1]);
        setRangeText($field, formatDateRange(picker.startDate, picker.endDate));
    });
}

function isUnreadRange(elem) {
    return Boolean(elem.intelisRange) && elem.classList.contains('date-entry-invalid');
}

// A range the user typed that is not a date stays in the field, so they can
// see and fix it, but must not filter the list. Pages read the field with
// .val() when they ask the server for rows, so .val() gives '' for it.
function hideUnreadRangesFromVal() {
    if (!$.valHooks || ($.valHooks.text && $.valHooks.text.intelisRange)) {
        return;
    }
    var previous = $.valHooks.text;
    var hook = {
        intelisRange: true,
        get: function (elem) {
            if (isUnreadRange(elem)) {
                return '';
            }
            return previous && previous.get ? previous.get.apply(this, arguments) : undefined;
        }
    };
    // jQuery calls set whenever the hook has one, so add it only if there was one.
    if (previous && previous.set) {
        hook.set = previous.set;
    }
    $.valHooks.text = hook;
}

// Read what the user typed into a range filter: write it again in the display
// format and move the field's picker to it, or flag it. Returns true when the
// picker moved.
function readTypedIntoPicker(el) {
    var state = rangeState(el);
    var picker = $(el).data('daterangepicker');
    if (!state.typed || !picker) {
        return false;
    }
    state.typed = false;
    var range = readTypedRange(el.value);
    if (range.empty) {
        clearRangeInvalid(el);
        // Typing recorded the range the picker held before. Days picked since
        // have moved the picker, so do not record over it.
        if (!state.emptied) {
            markRangeEmptied(el);
        }
        return false;
    }
    if (range.invalid) {
        markRangeInvalid(el);
        return false;
    }
    clearRangeInvalid(el);
    // Show the months of the new range: the picker keeps the months it shows
    // when both dates fall in one of them, even months the field never held.
    picker.leftCalendar.month = null;
    picker.rightCalendar.month = null;
    picker.setStartDate(range.start);
    picker.setEndDate(range.end);
    picker.updateView();
    // The picker keeps to its first and last day (maxDate is today), so show
    // the range it holds.
    el.value = formatDateRange(picker.startDate, picker.endDate);
    return true;
}

// With the picker closed, nothing else tells the page the range changed.
function readTypedWhileClosed(el) {
    var picker = $(el).data('daterangepicker');
    if (picker && !picker.isShowing && readTypedIntoPicker(el)) {
        picker.callback(picker.startDate.clone(), picker.endDate.clone(), null);
    }
}

// Read what the user types into a range filter when they leave it. Safe to
// call again after a page sets up the field's picker again.
function watchTypedRange(el) {
    var picker = $(el).data('daterangepicker');
    if (!picker || picker.intelisTyped) {
        return;
    }
    picker.intelisTyped = true;
    // The picker reads the field on every key, so half-typed text such as
    // "01102026 to 3" set dates the user never meant, and the page's callback
    // got them when the picker closed. The text is read once, on leaving.
    $(el).off('keyup.daterangepicker').attr('autocomplete', 'off');
    var state = rangeState(el);

    // Tab, Enter and a click outside close the picker. Read the typed text
    // first: closing writes the picker's own range into the field, and calls
    // the page's callback when that range changed.
    var hide = picker.hide;
    picker.hide = function () {
        readTypedIntoPicker(el);
        return hide.apply(this, arguments);
    };
    // Keep a range that is not a date in the field instead of writing the
    // picker's range over it.
    var updateElement = picker.updateElement;
    picker.updateElement = function () {
        if (el.classList.contains('date-entry-invalid')) {
            return;
        }
        if (keepsEmptiedRange(el, this)) {
            return;
        }
        // A range is written: the field is no longer the one the user emptied.
        state.emptied = null;
        return updateElement.apply(this, arguments);
    };
    // Picking in the picker (a preset, a day, Clear) replaces what was typed.
    // Apply keeps it.
    picker.container.on('mousedown', function (e) {
        if (!$(e.target).closest('.applyBtn').length) {
            state.typed = false;
            clearRangeInvalid(el);
        }
    });

    // Apply, and a preset, which applies itself, choose the range the picker
    // shows, even the one the field held before. The picker closes first, so
    // write it now. Bound with each picker: setting one up again removes the
    // old picker's .daterangepicker handlers from the field.
    $(el).on('apply.daterangepicker', function () {
        if (state.emptied) {
            state.emptied = null;
            picker.updateElement();
        }
    });

    if (state.listening) {
        return;
    }
    state.listening = true;
    el.addEventListener('input', function () {
        state.typed = true;
        clearRangeInvalid(el);
        // Recorded now, not on leaving: clicking in the picker before leaving
        // drops the typed text unread.
        if (el.value.trim() === '') {
            markRangeEmptied(el);
        } else {
            state.emptied = null;
        }
    });
    el.addEventListener('change', function () {
        readTypedWhileClosed(el);
    }, true);
    el.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            readTypedWhileClosed(el);
        }
    }, true);
}

/**
 * Set up range filters with the options all pages share: the instance's date
 * format, " to " between the dates, translated buttons and presets, month and
 * year dropdowns, no day after today, and typed ranges.
 *
 * @param {string|jQuery} selector
 * @param {Object} [options] what this page does differently, as daterangepicker
 *     options. Also: presets, a list of preset names (see DATE_RANGE_PRESETS)
 *     in place of the standard twelve; ranges: false for no presets;
 *     maxDate: false for days after today.
 * @param {Function} [callback] called with the start and end when the range changes
 * @returns {jQuery} the fields
 */
function initDateRangeFilter(selector, options, callback) {
    var messages = dateSettings.messages;
    var pageOptions = $.extend({}, options);
    var presets = pageOptions.presets;
    delete pageOptions.presets;

    var settings = $.extend({
        showDropdowns: true,
        maxDate: moment(),
        ranges: dateRangePresets(presets)
    }, pageOptions);
    if (settings.ranges === false) {
        delete settings.ranges;
    }
    settings.locale = $.extend({
        applyLabel: messages.apply,
        cancelLabel: messages.clear,
        customRangeLabel: messages.customRange
    }, pageOptions.locale, {
        format: dayjsDateFormat,
        separator: DATE_RANGE_SEPARATOR
    });

    hideUnreadRangesFromVal();
    var $fields = $(selector);
    $fields.daterangepicker(settings, callback);
    $fields.each(function () {
        watchTypedRange(this);
    });
    return $fields;
}

// Typed entry (date-entry.js) for fields set up here, so rows a page adds
// later and then passes through initDatePicker/initDateTimePicker get it
// too. The .mask() calls on page load reach the same code; attaching twice
// does nothing.
function attachDateEntry($el, withTime) {
    $el = $el.filter(function () {
        return !isRangeFilter($(this));
    });
    if (window.IntelisDateEntry) {
        IntelisDateEntry.attach($el, withTime);
    }
}

// Report filters pick a range of days with their own picker, and must not
// also get a single-date calendar or typed entry. Most have no marker class,
// so the range picker itself is the sign: pages set it up before this file's
// ready handler runs.
function isRangeFilter($el) {
    if ($el.hasClass('daterangefield') || $el.hasClass('daterange')) {
        return true;
    }
    var hasRangePicker = false;
    $el.each(function () {
        if ($(this).data('daterangepicker')) {
            hasRangePicker = true;
        }
    });
    return hasRangePicker;
}

// When an earlier date is set, clear each later date that now falls before
// it. A later date still on or after it is kept. Before, the receipt date
// emptied the testing date, the testing date emptied the approval date, and
// the approval date emptied the dispatch date, even when they were in order.
function clearDatesBefore(selectedDate, laterSelectors) {
    if (!selectedDate) {
        return;
    }
    laterSelectors.forEach(function (selector) {
        var $later = $(selector);
        if (!$later.length) {
            return;
        }
        var laterDate = $later.datetimepicker('getDate');
        if (laterDate && laterDate < selectedDate) {
            $later.val('');
        }
    });
}

// Change a calendar's minDate or maxDate.
function setPickerOption($fields, name, value) {
    $fields.datepicker('option', name, value);
}

function initDatePicker() {
    $('.date:not(.hasDatePicker)').each(function () {
        attachDateEntry($(this), false);
        $(this).addClass('hasDatePicker').datepicker({
            changeMonth: true,
            changeYear: true,
            onSelect: function () {
                $(this).change();
            },
            dateFormat: dateSettings.pickerFormat,
            maxDate: "Today",
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
    });
}

function initDateTimePicker() {
    $('.dateTime:not(.hasDateTimePicker), .date-time:not(.hasDateTimePicker)').each(function () {
        attachDateEntry($(this), true);
        $(this).addClass('hasDateTimePicker').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: dateSettings.pickerFormat,
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            yearRange: dateSettings.yearRange
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
    });
}

// The infant's age on an EID form, from the date of birth to the day the sample
// was collected. Until that date is entered, to today. An age typed with no
// date of birth stays as typed.
function fillChildAge() {
    var born = parseDate($("#childDob").val());
    if (!born.isValid()) {
        return;
    }
    var collected = parseDate($("#sampleCollectionDate").val());
    var on = collected.isValid() ? collected : dayjs();
    if (born.isAfter(on)) {
        alert(dateSettings.messages.bornAfterCollection);
        $("#childDob").val("");
        $("#childAge").val("");
        $("#childAgeInWeeks").val("");
        $("#childAgeInDays").val("");
        // The refused date of birth no longer limits the collection date.
        setPickerOption($("#sampleCollectionDate"), 'minDate', null);
        return;
    }
    $("#childAge").val(on.diff(born, 'month'));
    $("#childAgeInWeeks").val(on.diff(born, 'week'));
    $("#childAgeInDays").val(on.diff(born, 'day'));
}

// The date of birth changed: it gives the age, then limits the collection date.
// Only here, because a new limit closes the calendar the user is picking from.
// A refused one never becomes the limit: the calendar would move the collection
// date to it for a moment, and other fields copy that date.
function calculateAgeInMonths() {
    fillChildAge();
    var born = parseDate($("#childDob").val());
    setPickerOption($("#sampleCollectionDate"), 'minDate', born.isValid() ? born.toDate() : null);
}

// Keeps the age in step with the collection date. Some forms fire that field's
// change event as they open. A day that is still the same changes no age, so
// opening an old request, or correcting the time, leaves it as recorded.
function followCollectionDate() {
    var day = function () {
        var collected = parseDate($("#sampleCollectionDate").val());
        return collected.isValid() ? collected.format('YYYY-MM-DD') : '';
    };
    var known = day();
    $("#sampleCollectionDate").on('change', function () {
        var now = day();
        if (now !== known) {
            known = now;
            fillChildAge();
        }
    });
}

// A child picked from the patient list. The age listed is the one on their earlier
// request, so it stays only when there is no date of birth to work it out from.
function setPickedChildAge(dob, age) {
    $("#childDob").val(dob || "");
    $("#childAge").val(age ?? "");
    $("#childAgeInWeeks").val("");
    $("#childAgeInDays").val("");
    calculateAgeInMonths();
}

function checkSampleReceivedDate() {
    var date1 = parseDate($("#sampleCollectionDate").val());
    var date2 = parseDate($("#sampleReceivedDate").val());

    if (date1.isValid() && date2.isValid()) {
        if (date2.isBefore(date1)) {
            alert(dateSettings.messages.receivedBeforeCollection);
            $("#sampleReceivedDate").val("");
        }
    }
}

function checkSampleReceivedAtHubDate() {
    var date1 = parseDate($("#sampleCollectionDate").val());
    var date2 = parseDate($("#sampleReceivedAtHubOn").val());

    if (date1.isValid() && date2.isValid()) {
        if (date2.isBefore(date1)) {
            alert(dateSettings.messages.receivedAtHubBeforeCollection);
            $("#sampleReceivedAtHubOn").val("");
        }
    }
}

function checkSampleTestingDate() {
    var date1 = parseDate($("#sampleCollectionDate").val());
    var date2 = parseDate($("#sampleTestingDateAtLab").val());

    if (date1.isValid() && date2.isValid()) {
        if (date2.isBefore(date1)) {
            alert(dateSettings.messages.testedBeforeCollection);
            $("#sampleTestingDateAtLab").val("");
        }
    }
}

// A sample collected at its testing lab has no journey: it is dispatched when it is
// collected. Only an empty date is filled in, so the user can change it.
function setSampleDispatchDate() {
    var lab = $('#labId').val();
    if (lab && lab === $('#facilityId').val() && $('#sampleDispatchedDate').val() === '') {
        $('#sampleDispatchedDate').val($('#sampleCollectionDate').val());
    }
}

function checkSampleDispatchDate() {
    var date1 = parseDate($("#sampleCollectionDate").val());
    var date2 = parseDate($("#sampleDispatchedDate").val());

    if (date1.isValid() && date2.isValid()) {
        if (date2.isBefore(date1)) {
            $('#sampleDispatchedDate').val($("#sampleCollectionDate").val());
        }
    }
}
