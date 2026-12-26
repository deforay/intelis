<?php

use Slim\Psr7\Request;
use App\Utilities\CollectionArea;
use App\Services\ApiPatientReader;
use App\Services\ApiService;
use App\Services\ApiUserScope;
use App\Services\UsersService;
use App\Utilities\JsonUtility;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\GenericTestsService;
use App\Utilities\OutputEscapeUtility;
use App\Utilities\ReleasedResult;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 20000);

/** @var Request $request */
$request = AppRegistry::get('request');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiPatientReader $patientReader */
$patientReader = ContainerRegistry::get(ApiPatientReader::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var GenericTestsService $genericService */
$genericService = ContainerRegistry::get(GenericTestsService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);


$origJson = $apiService->getJsonFromRequest($request);
if (JsonUtility::isJSON($origJson) === false) {
    throw new SystemException("Invalid JSON Payload", 400);
}
$input = JsonUtility::decodeJson($origJson, true);

// Page size and offset. The default of 100 is what every deployed app expects;
// a client that wants more pages through with limit and offset and reads total.
$limit = min(max((int) ($input['limit'] ?? 100), 1), 500);
$offset = max((int) ($input['offset'] ?? 0), 0);

$transactionId = MiscUtility::generateULID();

$user = null;
/* For API Tracking params */
$requestUrl = $_SERVER['HTTP_HOST'];
$requestUrl .= $_SERVER['REQUEST_URI'];
$authToken = ApiService::extractBearerToken($request);
$user = $usersService->findUserByApiToken($authToken);
try {
    // Never a plain "*": the answer goes to other systems, and the staff and facility tables
    // hold password hashes, API tokens and STS tokens. Clients read these column names. Where
    // two tables share one, the later table's value is sent, so keep the order.
    $facilityColumns = static fn(string $alias): string => implode(', ', array_map(
        static fn(string $column): string => "$alias.$column",
        [
            'facility_id', 'facility_name', 'facility_code', 'vlsm_instance_id', 'other_id', 'facility_emails',
            'report_email', 'contact_person', 'facility_mobile_numbers', 'address', 'country', 'facility_state_id',
            'facility_district_id', 'facility_state', 'facility_district', 'facility_hub_name', 'latitude',
            'longitude', 'facility_type', 'testing_points', 'facility_logo', 'header_text', 'status',
            'updated_datetime', 'data_sync', 'test_type', 'report_format',
        ]
    ));
    $sQuery = "SELECT vl.*, " . $facilityColumns('f') . ", " . $facilityColumns('l_f') . ",
            gdd.*, gdp.*, ts.*, b.*, t_b.user_id, t_b.user_name, rst.*, rs.*, r_f_s.*, r_i_p.*
        FROM form_generic as vl
        LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        LEFT JOIN facility_details as l_f ON vl.lab_id=l_f.facility_id
        LEFT JOIN geographical_divisions as gdd ON gdd.geo_id = " . CollectionArea::districtId() . "
        LEFT JOIN geographical_divisions as gdp ON vl.province_id=gdp.geo_id
        LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
        LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
        LEFT JOIN user_details as t_b ON t_b.user_id=vl.tested_by
        LEFT JOIN r_generic_sample_types as rst ON rst.sample_type_id=vl.specimen_type
        LEFT JOIN r_generic_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
        LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
        LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";


    $where = [];
    [$scopeSql, $scopeParams] = ApiUserScope::of($user, $facilitiesService->getStoredFacilityMap((string) ($user['user_id'] ?? '')))
        ->requestsAndResults();
    $where[] = " $scopeSql ";
    /* To check the sample id filter */
    if (!empty($input['sampleCode'])) {
        $sampleCode = $input['sampleCode'];
        if (!empty($sampleCode)) {
            $sampleCode = implode("','", array_map($db->escape(...), (array) $sampleCode));
            $where[] = " (sample_code IN ('$sampleCode') OR remote_sample_code IN ('$sampleCode') )";
        }
    }

    /* To check the facility and date range filter */
    if (!empty($input['sampleCollectionDate'])) {
        $from = $input['sampleCollectionDate'][0] ?? null;
        $to = $input['sampleCollectionDate'][1] ?? null;
        if (!empty($from) && !empty($to)) {
            $where[] = " DATE(sample_collection_date) between '" . $db->escape($from) . "' AND '" . $db->escape($to) . "' ";
        }
    }

    if (!empty($input['facility'])) {
        $facilityId = $db->inIntList($input['facility']);
        $where[] = " vl.facility_id IN ($facilityId) ";
    }

    // Same filters as fetch-results, so a client can use one request shape for both.
    $uniqueId = (array) ($input['uniqueId'] ?? []);
    if ($uniqueId !== []) {
        $uniqueId = implode("','", array_map($db->escape(...), $uniqueId));
        $where[] = " vl.unique_id IN ('$uniqueId')";
    }

    if (!empty($input['lastModifiedDateTime'])) {
        $where[] = " DATE(vl.request_created_datetime) >= '" . $db->escape(DateUtility::isoDateFormat($input['lastModifiedDateTime'])) . "'";
    }

    $patientId = (array) ($input['patientId'] ?? []);
    if ($patientId !== []) {
        $where[] = $patientReader->withPatientId($patientId, 'form_generic', $scopeSql, $scopeParams);
    }

    if (!empty($input['patientName'])) {
        $where[] = " CONCAT(COALESCE(vl.patient_first_name,''), COALESCE(vl.patient_last_name,'')) like '%" . $db->escape($input['patientName']) . "%'";
    }

    $sampleStatus = $input['sampleStatus'] ?? [];
    if (!empty($sampleStatus)) {
        $sampleStatus = $db->inIntList($sampleStatus);
        $where[] = " vl.result_status IN ($sampleStatus) ";
    }
    $where[] = " vl.app_sample_code is not null";
    $whereStr = "";
    if ($where !== []) {
        $whereStr = " WHERE " . implode(" AND ", $where);
    }
    $sQuery .= $whereStr . " ORDER BY vl.last_modified_datetime DESC LIMIT $limit OFFSET $offset";
    // One snapshot for the samples and their tests, so that new tests cannot go out
    // under the approval of the earlier ones.
    $db->beginReadOnlyTransaction('REPEATABLE READ');
    $rowData = $db->rawQuery($sQuery, $scopeParams);
    $total = (int) ($db->rawQueryOne("SELECT COUNT(*) AS total FROM form_generic AS vl $whereStr", $scopeParams)['total'] ?? 0);

    if (!empty($rowData)) {

        foreach ($rowData as $key => $row) {
            $rowData[$key]['genericTests'] = $genericService->getTestsByGenericSampleIds($row['sample_id']);
        }
    }

    $db->commitTransaction();

    http_response_code(200);
    $payload = [
        'status' => 'success',
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'data' => OutputEscapeUtility::plainTextDeep(ReleasedResult::forUser($rowData ?? [], $user)),
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset
    ];
} catch (Throwable $exc) {
    $db->rollbackTransaction();
    // http_response_code(500);
    $payload = [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
        'data' => []
    ];

    LoggerUtility::logError($exc->getMessage(), [
        'file' => $exc->getFile(),
        'line' => $exc->getLine(),
        'transactionId' => $transactionId,
        'requestUrl' => $requestUrl,
        'stacktrace' => $exc->getTraceAsString()
    ]);
}
[$payload, $loggedPayload] = $patientReader->answerAndLog($payload);
$general->addApiTracking($transactionId, $user['user_id'], count($rowData ?? []), 'get-request', 'generic-tests', $_SERVER['REQUEST_URI'], $origJson, $loggedPayload, 'json', null, null, $authToken);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
