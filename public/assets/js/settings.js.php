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
            'hidePresets' => _translate('Hide presets'),
            'showPresets' => _translate('Show presets'),
            'receivedBeforeCollection' => _translate(
                'Sample Received at Testing Lab Date cannot be earlier than Sample Collection Date'
            ),
            'receivedAtHubBeforeCollection' => _translate(
                'Sample Received at Hub Date cannot be earlier than Sample Collection Date'
            ),
            'testedBeforeCollection' => _translate('Sample Testing Date cannot be earlier than Sample Collection Date'),
        ],
    ],
];
?>
<script type="text/javascript">
    window.intelisSettings = <?= _jsEscape($intelisSettings); ?>;
</script>
