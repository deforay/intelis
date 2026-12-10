<?php

// The session's date settings for dates.js, which holds the date pickers and
// the sample date-order checks. Kept apart so that dates.js is a plain script
// that can be tested on its own (tests/Unit/Assets/dates.test.cjs).

use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$intelisDateSettings = [
    'dayjsFormat' => $_SESSION['dayjsDateFieldFormat'] ?? 'DD-MMM-YYYY',
    'pickerFormat' => $_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy',
    'mask' => $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999',
    'yearRange' => DateUtility::getYearMinus(100) . ':' . DateUtility::getCurrentYear(),
    'formId' => (string) ($_SESSION['formId'] ?? $general->getGlobalConfig('vl_form')),
    'messages' => [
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
];
?>
<script type="text/javascript">
    window.intelisDateSettings = <?= _jsEscape($intelisDateSettings); ?>;
</script>
<script type="text/javascript" src="<?= _asset('/assets/js/dates.js') ?>"></script>
