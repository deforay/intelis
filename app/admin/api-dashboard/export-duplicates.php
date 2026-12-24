<?php

// The Excel export of the Potential Duplicate Entries list: every row that matches the
// filters and the search of the page.

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestsService;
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

require_once __DIR__ . '/_duplicates-query.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

$testType = $_POST['testType'] ?? 'vl';
$patientId = TestsService::getPatientIdColumn($testType);
$firstName = TestsService::getPatientFirstNameColumn($testType);
$lastName = TestsService::getPatientLastNameColumn($testType);
$days = _translate('days');
['query' => $query, 'params' => $params] = _duplicatesQuery($_POST);

$levels = [
    'High' => _translate('High Risk'),
    'Medium' => _translate('Medium Risk'),
    'Low' => _translate('Low Risk'),
];
$filename = 'InteLIS-Potential-Duplicates-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';
$writer = new Writer();
$writer->openToFile(TEMP_PATH . DIRECTORY_SEPARATOR . $filename);
$writer->addRow(SpreadsheetUtility::row([
    _translate('Risk Level'),
    _translate('Patient ID'),
    _translate('Patient Name'),
    _translate('Sample IDs'),
    _translate('Collection Dates'),
    _translate('Request Sources'),
    _translate('Count'),
    _translate('Date Span'),
    _translate('Facilities'),
]));
foreach ($db->rawQueryGenerator($query, $params) as $row) {
    ExportJobUtility::tick();
    $writer->addRow(SpreadsheetUtility::row([
        $levels[$row['risk_level']] ?? $row['risk_level'],
        _plainText((string) $row[$patientId]),
        _plainText(trim($row[$firstName] . ' ' . $row[$lastName])),
        $row['sample_ids'],
        $row['collection_dates'],
        implode(', ', array_map(CommonService::sourceOfRequestLabel(...), array_unique(explode(', ', (string) $row['sources'])))),
        (int) $row['duplicate_count'],
        $row['days_span'] . ' ' . $days,
        _plainText((string) $row['facility_names']),
    ]));
}
$writer->close();

echo _downloadToken($filename);
