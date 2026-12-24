<?php
// get-duplicates-detail.php
use Psr\Http\Message\ServerRequestInterface;
use App\Services\TestsService;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

require_once __DIR__ . '/_duplicates-query.php';

try {
    $testType = $_POST['testType'] ?? 'vl';
    $patientIdColumn = TestsService::getPatientIdColumn($testType);
    $patientFirstNameColumn = TestsService::getPatientFirstNameColumn($testType);
    $patientLastNameColumn = TestsService::getPatientLastNameColumn($testType);

    // DataTables parameters
    $sOffset = $sLimit = null;
    if (isset($_POST['start']) && $_POST['length'] != '-1') {
        $sOffset = (int) $_POST['start'];
        $sLimit = (int) $_POST['length'];
    }

    // The Excel export runs the same query.
    ['query' => $duplicatesQuery, 'params' => $bindParams] = _duplicatesQuery($_POST);

    // Count total records for pagination. Same placeholders, same order, so the
    // filter bindings apply unchanged to the wrapped query. Pass null rather
    // than an empty array when no filter is active — mysqli rejects an empty
    // type string, which is the default unfiltered load.
    $bindParams = $bindParams === [] ? null : $bindParams;
    $countQuery = "SELECT COUNT(*) as total FROM ($duplicatesQuery) as cnt";
    $totalRecords = $db->rawQueryOne($countQuery, $bindParams)['total'];

    // Add pagination. Cast rather than bound: LIMIT takes no placeholders here.
    if (isset($sLimit) && isset($sOffset)) {
        $duplicatesQuery .= " LIMIT " . (int) $sOffset . ", " . (int) $sLimit;
    }

    $results = $db->rawQuery($duplicatesQuery, $bindParams);

    // Format results for DataTables
    $output = [
        "draw" => (int) ($_POST['draw'] ?? 1),
        "recordsTotal" => $totalRecords,
        "recordsFiltered" => $totalRecords,
        "data" => []
    ];

    foreach ($results as $row) {
        // Format patient info
        $patientInfo = '';
        if (!empty($row[$patientIdColumn])) {
            $idLabel = ($testType === 'vl' || $testType === 'cd4') ? 'ART' : 'ID';
            $patientInfo = '<strong>' . $idLabel . ':</strong> ' . _escapeRequestValue((string) $row[$patientIdColumn]);
        }
        if (!empty($row[$patientFirstNameColumn]) || !empty($row[$patientLastNameColumn])) {
            $name = trim(($row[$patientFirstNameColumn] ?? '') . ' ' . ($row[$patientLastNameColumn] ?? ''));
            if ($name !== '' && $name !== '0') {
                $patientInfo .= ($patientInfo === '' || $patientInfo === '0' ? '' : '<br>') . '<strong>Name:</strong> ' . _escapeRequestValue($name);
            }
        }

        // Format sources
        $sources = explode(', ', (string) $row['sources']);
        $readableSources = array_map(
            static fn(string $source): string => _escapeRequestValue(CommonService::sourceOfRequestLabel($source)),
            array_unique($sources)
        );

        // Risk level styling
        $riskClass = '';
        $riskClass = match ($row['risk_level']) {
            'High' => 'label-danger',
            'Medium' => 'label-warning',
            default => 'label-info',
        };

        $formattedRow = [
            $row['risk_sort_value'], // Hidden sort value - index 0
            '<span class="label ' . $riskClass . '">' . $row['risk_level'] . '</span>', // Visible risk level - index 1
            $patientInfo, // index 2
            '<small>' . _escapeRequestValue((string) $row['sample_ids']) . '</small>', // index 3
            '<small>' . _escapeRequestValue((string) $row['collection_dates']) . '</small>', // index 4
            implode(', ', $readableSources), // index 5
            '<span class="label label-primary">' . $row['duplicate_count'] . '</span>', // index 6
            '<span class="label ' . ($row['days_span'] <= 1 ? 'label-danger' : ($row['days_span'] <= 3 ? 'label-warning' : 'label-info')) . '">' . $row['days_span'] . ' days</span>', // index 7
            '<small>' . _escapeRequestValue((string) $row['facility_names']) . '</small>' // index 8
        ];

        $output['data'][] = $formattedRow;
    }

    // Debug logging
    LoggerUtility::logDebug("Duplicates Detail DataTable Debug", [
        'total_records' => $totalRecords,
        'results_count' => count($results),
        'test_type' => $testType,
        'filters' => $_POST,
        'query' => $duplicatesQuery
    ]);

    echo JsonUtility::encodeUtf8Json($output);
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);

    echo JsonUtility::encodeUtf8Json([
        "draw" => (int) ($_POST['draw'] ?? 1),
        "recordsTotal" => 0,
        "recordsFiltered" => 0,
        "data" => [],
        "error" => "Failed to load duplicate records"
    ]);
}
