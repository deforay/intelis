<?php
// get-missing-samples-detail.php
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

require_once __DIR__ . '/_missing-samples-query.php';

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

try {

    $testType = $_POST['testType'] ?? 'vl';
    $sOffset = $sLimit = null;
    if (isset($_POST['start']) && $_POST['length'] != '-1') {
        $sOffset = (int) $_POST['start'];
        $sLimit = (int) $_POST['length'];
    }

    // The Excel export runs the same query.
    ['query' => $sQuery, 'countQuery' => $countQuery, 'params' => $params] = _missingSamplesQuery($_POST);
    $totalRecords = $db->rawQueryOne($countQuery, $params)['total'] ?? 0;

    if (isset($sLimit) && isset($sOffset)) {
        $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
    }

    $rResult = $db->rawQuery($sQuery, $params);

    $output = [
        "draw" => (int) ($_POST['draw'] ?? 1),
        "recordsTotal" => $totalRecords,
        "recordsFiltered" => $totalRecords,
        "data" => []
    ];

    foreach ($rResult as $aRow) {
        $row = [
            'priority' => $aRow['priority'],
            'sample_code' => ($aRow['sample_code'] ?: $aRow['remote_sample_code']) ?: 'N/A',
            'remote_sample_code' => $aRow['remote_sample_code'] ?: 'N/A',
            'patient_info' => _plainText(trim((string) $aRow['patient_info'])) ?: 'Unknown Patient',
            'facility_name' => _plainText((string) $aRow['facility_name']) ?: 'Unknown Facility',
            'request_date' => DateUtility::humanReadableDateFormat($aRow['request_created_datetime'], true),
            'days_pending' => $aRow['days_pending'],
            'source_of_request' => CommonService::sourceOfRequestLabel((string) $aRow['source_of_request']),
            // Follow Up opens VL Edit; empty hides the button
            'follow_up_url' => ($testType === 'vl' && !empty($aRow['vl_sample_id']))
                ? $sampleAccess->url('/vl/requests/edit-vl-request.php', (int) $aRow['vl_sample_id'])
                : '',
        ];

        $output['data'][] = $row;
    }

    echo JsonUtility::encodeUtf8Json($output);
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);
    echo JsonUtility::encodeUtf8Json(['error' => 'Failed to load missing samples detail']);
}
