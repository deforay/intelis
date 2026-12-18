<?php

// The Excel export of a Testing Target Report. Included by each test's export
// script after it has queued itself, with $testType, $reportPage and
// $reportTitle set, and $targetKind for a target other than tests. It writes
// the rows the page shows for the same filters.

use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;
use App\Services\TestingTargetReportService;

require_once __DIR__ . '/_testing-target-common.php';

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

_requirePrivilege($reportPage);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$targetKind ??= TestingTargetReportService::KIND_TESTS;
/** @var TestingTargetReportService $targets */
$targets = ContainerRegistry::get(TestingTargetReportService::class)->withKind($targetKind);

$filters = _testingTargetFilters($_POST, $general);
$rows = $targets->rows(
    $testType,
    $filters['from'],
    $filters['to'],
    $filters['labIds'],
    $filters['targetType'],
    $filters['scope'],
    $filters['fill']
);

// The kind and a random part keep two exports in the same second, by one user
// or two, from writing over each other in TEMP_PATH.
$reportName = $targetKind === TestingTargetReportService::KIND_SUPPRESSED ? 'Suppression' : 'Testing';
$filename = 'InteLIS-' . strtoupper($testType) . '-' . $reportName . '-Target-Report-'
    . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';

$writer = new Writer();
$writer->openToFile(TEMP_PATH . DIRECTORY_SEPARATOR . $filename);
$writer->addRow(SpreadsheetUtility::row([$reportTitle]));
$writer->addRow(SpreadsheetUtility::row([
    _translate('Date Range') . ': ' . date('d-M-Y', strtotime($filters['from']))
        . ' - ' . date('d-M-Y', strtotime($filters['to'])),
]));
$writer->addRow(SpreadsheetUtility::row(['']));
$writer->addRow(SpreadsheetUtility::row(array_column(_testingTargetColumns($targetKind), 0)));
$yes = _translate('Yes');
$no = _translate('No');
foreach ($rows as $row) {
    ExportJobUtility::tick();
    $cells = _testingTargetCells($row, $targetKind, $yes, $no);
    $cells[0] = html_entity_decode((string) $cells[0], ENT_QUOTES, 'UTF-8');
    $cells[1] = _testingTargetMonth((string) $cells[1]);
    $writer->addRow(SpreadsheetUtility::row($cells));
}
$writer->close();

echo _downloadToken($filename);
