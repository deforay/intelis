<?php

// The session's settings for the browser scripts, as one object:
// window.intelisSettings. main.js.php prints it before any script that reads
// it, so plain .js files (main.js, dates.js, date-entry.js) take their date formats and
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
    // Whether this is a lab that syncs with an STS
    'remoteSync' => !empty($general->getRemoteURL()) && $general->isLISInstance(),
    'timezone' => $_SESSION['APP_TIMEZONE'] ?? 'UTC',
    'formId' => (string) ($_SESSION['formId'] ?? $general->getGlobalConfig('vl_form')),
    'dates' => [
        // The instance's date format for dayjs, from the system settings.
        'systemFormat' => $systemService->getDateFormat('dayjs'),
        // The formats and mask of the date fields, from the session.
        'dayjsFormat' => $_SESSION['dayjsDateFieldFormat'] ?? 'DD-MMM-YYYY',
        'pickerFormat' => $_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy',
        'rangeFormat' => $_SESSION['jsDateRangeFormat'] ?? 'DD-MMM-YYYY',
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
    // What the page itself set before it included the footer
    'page' => [
        'provinces' => is_string($province ?? null) ? $province : '',
        'facilities' => is_string($facility ?? null) ? $facility : '',
        'countryCode' => (string) ($countryCode ?? ''),
        'minPatientIdLength' => (int) ($minPatientIdLength ?? 0),
    ],
    // The texts of main.js and of the libraries it starts
    'texts' => [
        // The title of a toast that names none (toasts.js)
        'toastTitles' => [
            'success' => _translate('Success'),
            'error' => _translate('Error'),
            'warning' => _translate('Warning'),
            'info' => _translate('Info'),
        ],
        // The two-list picker (dualbox.js)
        'dualbox' => [
            'available' => _translate('Available'),
            'selected' => _translate('Selected'),
            'search' => _translate('Search'),
            'rightSelected' => _translate('Add'),
            'rightAll' => _translate('Add all'),
            'leftSelected' => _translate('Remove'),
            'leftAll' => _translate('Remove all'),
            'undo' => _translate('Undo'),
            'redo' => _translate('Redo'),
            'availableCount' => _translate('%s available'),
            'selectedCount' => _translate('%s selected'),
        ],
        // The dropdowns (mentat.js)
        'mentat' => [
            'noResults' => _translate('No results found'),
            'searching' => _translate('Searching...'),
            'loadingMore' => _translate('Loading more results...'),
            'errorLoading' => _translate('The results could not be loaded'),
            'inputTooShort' => _translate('Type one or more characters to search'),
            'search' => _translate('Search'),
            'removeItem' => _translate('Remove'),
            'removeAllItems' => _translate('Clear'),
            'useTyped' => _translate('Use %s'),
            'orSelect' => _translate('Or select'),
            'selected' => _translate('%s selected'),
            'selectAll' => _translate('Select all'),
        ],
        // Every table (DataTables)
        'table' => [
            'lengthMenu' => '_MENU_ ' . _translate('records per page'),
            'zeroRecords' => _translate('No records found'),
            'emptyTable' => _translate('No data available in table'),
            'info' => _translate('Showing _START_ to _END_ of _TOTAL_ entries'),
            'infoEmpty' => _translate('Showing 0 to 0 of 0 entries'),
            'infoFiltered' => '(' . _translate('filtered from _MAX_ total entries') . ')',
            'search' => _translate('Search') . ':',
            'paginate' => [
                'first' => _translate('First'),
                'last' => _translate('Last'),
                'next' => _translate('Next'),
                'previous' => _translate('Previous'),
            ],
            'processing' => _translate('Loading Table Data...'),
            'loadingRecords' => _translate('Loading...'),
        ],
        'notLoaded' => _translate('Could not load the data.'),
        'sampleIdCanChange' => _translate('This Sample ID can change when you save.'),
        'typeOrSelect' => _translate('Type or select'),
        'noAccess' => _translate('You do not have access to this data.'),
        'tryAgain' => _translate('Try again'),
        'pleaseWait' => _translate('Please wait...'),
        'longerThanUsual' => _translate('This takes longer than usual. The work continues.'),
        'enterManifestCode' => _translate('Please enter the Sample Manifest Code'),
        'manifestNotVerified' => _translate('Unable to verify manifest'),
        // No answer to a save on a request add page (reserve-sample.js)
        'connectionLost' => _translate('The connection to the server was lost. Your entries are still on this page. Check your connection, then click Save again.'),
        'manifest' => _translate('Manifest'),
        'isManifestFor' => _translate('is a manifest for'),
        'pageAddsOnly' => _translate('This page only adds samples from %s manifests.'),
        'openAddSamplesFor' => _translate('Open Add Samples from Manifest for'),
        'noManifestWithCode' => _translate('No manifest found with code'),
        'manifestOfOtherLab' => _translate('is registered to a different testing lab and cannot be activated here'),
        'manifestLoaded' => _translate('Samples loaded successfully for manifest'),
        'manifestError' => _translate('Some error occurred while processing the manifest'),
        'manifestNotSynced' => _translate('Unable to sync manifest'),
        'manifestBadAnswer' => _translate('Invalid server response while processing manifest'),
        'manifestNoSamples' => _translate('Could not retrieve samples for manifest'),
        'tryAgainOrSupport' => _translate('Please try again or contact support'),
        'manifestSynced' => _translate('Samples synced successfully from STS for manifest'),
        'otherSyncRunning' => _translate('Another sync with the STS is running. Try again in a minute.'),
        'enterValidManifestCode' => _translate('Please enter a valid Sample Manifest Code'),
        'connectToSync' => _translate('Please connect to internet to sync with STS'),
        'receivingMetadata' => _translate('Receiving Metadata from STS'),
        'syncFailed' => _translate('Unable to do STS Sync. Please contact technical team for assistance.'),
        'sendingMetadata' => _translate('Sending Lab Metadata'),
        'sendingResults' => _translate('Sending Test Results'),
        'receivingRequests' => _translate('Receiving Test Requests'),
        'stsReachable' => _translate('STS server is reachable'),
        'stsUnreachable' => _translate('STS server is unreachable'),
        'syncsLater' => _translate('Samples and results will sync when the connection comes back.'),
        'messageSent' => _translate('Thank you.Your message has been submitted.'),
        'preparingPdf' => _translate('Preparing the PDF'),
        'pdfOpensInTab' => _translate('It opens in a new tab when it is ready.'),
        'countingTotal' => _translate('counting total...'),
        'changedInPdf' => _translate(
            'These results changed while the PDF was being made. Do not use their pages in the PDF, because they show the old results.'
        ),
        'pdfNotOpened' => _translate(
            'The PDF was not opened, because these results changed while it was being made.'
        ),
        'printAgain' => _translate(
            'Please print them again. A result that is not on the list may be waiting for approval.'
        ),
        'close' => _translate('Close'),
        'details' => _translate('Details'),
        'openPdf' => _translate('Open the PDF'),
        'typeToSearch' => _translate('Type one or more characters to search'),
        'cacheCleared' => _translate('Cache cleared successfully'),
        'synced' => _translate('Synced successfully'),
        'collectionInFuture' => _translate('Sample Collection date cannot be in the future'),
        'collectionTooOld' => _translate('Sample Collection Date is over 6 months old'),
        'invalidDates' => _translate('Invalid date format. Please check the input dates.'),
        'artBeforeBirth' => _translate('ART Initiation Date cannot be earlier than Patient Date of Birth'),
        'removeFilter' => _translate('Remove filter'),
        'filters' => _translate('Filters'),
        'filtersApplied' => _translate('Filters applied'),
        'expandFilters' => _translate('Show Filters'),
        'collapseFilters' => _translate('Hide Filters'),
        'sampleIdNote' => _translate(
            'The form shows the next free Sample ID. If another sample is saved first, this sample gets the next ID after it. Use the Sample ID shown after saving.'
        ),
        'quickSearch' => _translate('Quick Search (Ctrl+K)'),
        'search' => _translate('Search'),
        'collapseAll' => _translate('Collapse all'),
        'expandAll' => _translate('Expand all'),
        'invalidPhone' => _translate(
            'Invalid phone number. Please enter full phone number with the proper country code'
        ),
        // %1$s is the old Patient ID, %2$s the new one. A translation can put them in any order.
        'changePatientId' => _translate(
            "Are you sure you want to change the Patient ID from '%1\$s' to '%2\$s'? This can lead to data mismatch or data loss."
        ),
        'patientIdLength' => _translate('Please enter minimum length for Patient Id : '),
    ],
];
?>
<script type="text/javascript">
    window.intelisSettings = <?= _jsEscape($intelisSettings); ?>;
</script>
