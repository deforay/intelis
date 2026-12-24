<?php

// The Excel export of the Missing Sample Receipts list: every row that matches the
// filters and the search of the page.

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Utilities\ExportJobUtility;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use Psr\Http\Message\ServerRequestInterface;

// Checked first, so nobody queues an export that they may not open.
_requirePrivilege('/admin/api-dashboard/api-dashboard.php');

// The page asks for a background export, so the user can go on while it runs.
if (ExportJobUtility::queueRequested(__FILE__)) {
    return;
}

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

require_once __DIR__ . '/_missing-samples-query.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

['query' => $query, 'params' => $params] = _missingSamplesQuery($_POST);

$levels = [
    'High' => _translate('High Priority'),
    'Medium' => _translate('Medium Priority'),
    'Low' => _translate('Low Priority'),
];
$filename = 'InteLIS-Missing-Samples-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';
$writer = new Writer();
$writer->openToFile(TEMP_PATH . DIRECTORY_SEPARATOR . $filename);
$writer->addRow(SpreadsheetUtility::row([
    _translate('Priority'),
    _translate('Sample ID'),
    _translate('Remote Sample ID'),
    _translate('Patient ID'),
    _translate('Patient Name'),
    _translate('Facility'),
    _translate('Request Date'),
    _translate('Days Pending'),
    _translate('Source'),
]));
foreach ($db->rawQueryGenerator($query, $params) as $row) {
    ExportJobUtility::tick();
    $writer->addRow(SpreadsheetUtility::row([
        $levels[$row['priority']] ?? $row['priority'],
        $row['sample_code'],
        $row['remote_sample_code'],
        _plainText((string) $row['patient_id']),
        _plainText((string) $row['patient_name']),
        _plainText((string) $row['facility_name']),
        DateUtility::humanReadableDateFormat($row['request_created_datetime'], true),
        (int) $row['days_pending'],
        CommonService::sourceOfRequestLabel((string) $row['source_of_request']),
    ]));
}
$writer->close();

echo _downloadToken($filename);
