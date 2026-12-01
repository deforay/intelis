<?php

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\ExportJobUtility;
use App\Registries\ContainerRegistry;
use App\Services\LabPerformanceIndicatorsService;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, [], countsRows: false)) {
    return;
}

ini_set('memory_limit', '512M');
// A background job has no request to time out; a direct request keeps its limit.
if (!ExportJobUtility::inBackground()) {
    set_time_limit(300);
    ini_set('max_execution_time', 300);
}

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

try {
    // AJAX requests bypass the access control layer, so the page's own
    // privilege is checked here.
    _requirePrivilege('/reports/repeated-tests.php');

    /** @var LabPerformanceIndicatorsService $indicators */
    $indicators = ContainerRegistry::get(LabPerformanceIndicatorsService::class);
    $filters = $indicators->resolveFilters($_POST);

    $outcomes = [
        'valid_after_retest' => _translate('Valid After Re-test'),
        'still_failed' => _translate('Still Failed'),
        'rejected' => _translate('Rejected'),
        'awaiting_result' => _translate('Awaiting Result'),
    ];

    // The page's column filters (lab, outcome), matched against the values as the
    // page shows them. Read raw: they are compared as text, never printed, and the
    // sanitizer would turn "A & B Lab" into "A &amp; B Lab".
    $rawFilters = _rawInput('columnFilters', []);
    $rawFilters = is_array($rawFilters) ? $rawFilters : [];
    $text = static fn(mixed $value): string => is_string($value) ? $value : '';
    $labFilter = $text($rawFilters['lab'] ?? '');
    $outcomeFilter = $text($rawFilters['outcome'] ?? '');

    $filePath = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Repeated-Tests-' . date('d-M-Y-H-i-s')
        . '-' . bin2hex(random_bytes(4)) . '.xlsx';
    $writer = new XlsxWriter();
    $writer->openToFile($filePath);
    $writer->addRow(Row::fromValues([
        _translate('Sample ID'), _translate('Testing Lab'), _translate('Facility Name'),
        _translate('First Failed On'), _translate('First Failed Result'), _translate('Runs'),
        _translate('Latest Result'), _translate('Latest Tested On'), _translate('Outcome'),
    ]));

    $sampleCode = (string) ($_POST['sampleCode'] ?? '');
    foreach ($db->rawQueryGenerator($indicators->repeatedTestsQuery($filters, $sampleCode)) as $raw) {
        $sample = LabPerformanceIndicatorsService::repeatedTestRow($raw);
        if (
            ($labFilter !== '' && $sample['lab'] !== $labFilter)
            || ($outcomeFilter !== '' && $sample['outcome'] !== $outcomeFilter)
        ) {
            continue;
        }
        ExportJobUtility::tick();
        $writer->addRow(Row::fromValues(array_map('_plainText', [
            $sample['sampleCode'],
            $sample['lab'],
            $sample['facility'],
            DateUtility::humanReadableDateFormat($sample['firstFailedOn'], true),
            $sample['firstFailedResult'],
            $sample['runs'],
            $sample['latestResult'],
            DateUtility::humanReadableDateFormat($sample['latestTestedOn'], true),
            $outcomes[$sample['outcome']] ?? $sample['outcome'],
        ])));
    }
    $writer->close();

    echo _downloadToken($filePath);
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);
    // Rethrown so the export job is marked failed straight away rather than left running.
    throw $e;
}
