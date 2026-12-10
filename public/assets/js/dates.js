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

// Change a calendar's minDate or maxDate without changing what the field
// shows. jQuery UI writes its own reading of the field back when an option
// changes, and the timepicker cannot read a time with seconds. So a saved
// 14:30:15 became 00:00 when the page loaded or another date changed, and the
// next save wrote 00:00.
function setPickerOption($fields, name, value) {
    $fields.each(function () {
        var $field = $(this);
        var shown = $field.val();
        $field.datepicker('option', name, value);
        $field.val(shown);
    });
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

function checkSampleDispatchDate() {
    var date1 = parseDate($("#sampleCollectionDate").val());
    var date2 = parseDate($("#sampleDispatchedDate").val());

    if (date1.isValid() && date2.isValid()) {
        if (date2.isBefore(date1)) {
            $('#sampleDispatchedDate').val($("#sampleCollectionDate").val());
        }
    }
}
