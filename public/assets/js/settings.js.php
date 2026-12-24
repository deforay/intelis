<?php

// The session's settings for the browser scripts, as one object:
// window.intelisSettings. main.js.php prints it before any script that reads
// it, so plain .js files (dates.js, date-entry.js) take their date formats and
// messages from here instead of being PHP templates.

use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\SystemService;
use App\Registries\ContainerRegistry;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var SystemService $systemService */
$systemService = ContainerRegistry::get(SystemService::class);

$intelisSettings = [
    'csrfToken' => $_SESSION['csrf_token'] ?? '',
    'stsURL' => (string) $general->getRemoteURL(),
    'timezone' => $_SESSION['APP_TIMEZONE'] ?? 'UTC',
    'formId' => (string) ($_SESSION['formId'] ?? $general->getGlobalConfig('vl_form')),
    'dates' => [
        // The instance's date format for dayjs, from the system settings.
        'systemFormat' => $systemService->getDateFormat('dayjs'),
        // The formats and mask of the date fields, from the session.
        'dayjsFormat' => $_SESSION['dayjsDateFieldFormat'] ?? 'DD-MMM-YYYY',
        'pickerFormat' => $_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy',
        'mask' => $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999',
        'yearRange' => DateUtility::getYearMinus(100) . ':' . DateUtility::getCurrentYear(),
        'messages' => [
            'invalid' => _translate(
                'Type the date in numbers: day, month, year. For example, 06112026 is 6 November 2026.'
            ),
            'needTime' => _translate(
                'Add the time after the date. For example, 06112026 1430 is 6 November 2026 at 14:30.'
            ),
            // %s is the first or last day the field's calendar allows.
            'tooEarly' => _translate('The date cannot be earlier than %s.'),
            'tooLate' => _translate('The date cannot be later than %s.'),
            // The calendar of a date field (date-picker.js)
            'calendar' => [
                'now' => _translate('Now'),
                'done' => _translate('Done'),
                'time' => _translate('Time'),
                'previous' => _translate('Previous month'),
                'next' => _translate('Next month'),
            ],
            // Date range filters: their buttons, presets and typed-range message
            // (initDateRangeFilter in dates.js).
            'apply' => _translate('Apply'),
            'clear' => _translate('Clear'),
            'customRange' => _translate('Custom Range'),
            'rangeInvalid' => _translate(
                'Type the dates in numbers, day first. For example, 01112026 to 30112026 is 1 to 30 November 2026.'
            ),
            'rangePresets' => [
                'today' => _translate('Today'),
                'yesterday' => _translate('Yesterday'),
                'last7Days' => _translate('Last 7 Days'),
                'thisMonth' => _translate('This Month'),
                'lastMonth' => _translate('Last Month'),
                'last30Days' => _translate('Last 30 Days'),
                'last60Days' => _translate('Last 60 Days'),
                'last90Days' => _translate('Last 90 Days'),
                'last120Days' => _translate('Last 120 Days'),
                'last180Days' => _translate('Last 180 Days'),
                'last12Months' => _translate('Last 12 Months'),
                'last18Months' => _translate('Last 18 Months'),
                'last24Months' => _translate('Last 24 Months'),
                'last30Months' => _translate('Last 30 Months'),
                'previousYear' => _translate('Previous Year'),
                'currentYearToDate' => _translate('Current Year To Date'),
            ],
            'hidePresets' => _translate('Hide presets'),
            'showPresets' => _translate('Show presets'),
            'receivedBeforeCollection' => _translate(
                'Sample Received at Testing Lab Date cannot be earlier than Sample Collection Date'
            ),
            'receivedAtHubBeforeCollection' => _translate(
                'Sample Received at Hub Date cannot be earlier than Sample Collection Date'
            ),
            'bornAfterCollection' => _translate('Date of birth cannot be later than Sample Collection Date'),
            'testedBeforeCollection' => _translate('Sample Testing Date cannot be earlier than Sample Collection Date'),
        ],
    ],
];
?>
<script type="text/javascript">
    window.intelisSettings = <?= _jsEscape($intelisSettings); ?>;
</script>
