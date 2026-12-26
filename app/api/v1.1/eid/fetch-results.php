<?php

use Slim\Psr7\Request;
use const COUNTRY\DRC;
use App\Services\ApiPatientReader;
use App\Services\ApiService;
use App\Services\ApiUserScope;
use App\Services\TestsService;
use App\Services\UsersService;
use App\Utilities\SavedResultGuard;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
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
$formId = (int) $general->getGlobalConfig('vl_form');

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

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

// Reading results here marks them as sent to the source, which is right for the
// app's sync and wrong for a person browsing a search screen. Search screens
// pass markAsSent: false; anything that omits it keeps the stamping default.
$markAsSent = filter_var($input['markAsSent'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

$user = null;

$primaryKey = TestsService::getPrimaryColumn('eid');
$tableName = TestsService::getTestTableName('eid');

/* For API Tracking params */
$requestUrl = $_SERVER['HTTP_HOST'];
$requestUrl .= $_SERVER['REQUEST_URI'];
$authToken = ApiService::extractBearerToken($request);
$user = $usersService->findUserByApiToken($authToken);
try {
    $transactionId = MiscUtility::generateULID();
    $mothersNameSelect = $formId != DRC ? "vl.mother_name                                       as mothersName,\n" : '';
    $childNameSelect = $formId != DRC ? "vl.child_name                                        as childName,\n" : '';
    $sQuery = "SELECT " . ApiPatientReader::MARK_COLUMN . ",
        vl.app_sample_code                                   as appSampleCode,
        vl.unique_id                                         as uniqueId,
        vl.eid_id                                            as testRequestId,
        vl.sample_code                                       as sampleCode,
        vl.remote_sample_code                                as remoteSampleCode,
        vl.vlsm_instance_id                                  as instanceId,
        vl.vlsm_country_id                                   as formId,
        vl.facility_id                                       as facilityId,
        vl.province_id                                       as provinceId,
        vl.lab_id                                            as labId,
        vl.implementing_partner                              as implementingPartner,
        vl.funding_source                                    as fundingSource,
        vl.clinician_name                                    as clinicianName,
        vl.mother_id                                         as mothersId,
        vl.caretaker_contact_consent                         as caretakerConsentForContact,
        vl.caretaker_phone_number                            as caretakerPhoneNumber,
        vl.caretaker_address                                 as caretakerAddress,
        {$mothersNameSelect}vl.mother_dob                                        as mothersDob,
        vl.mother_marital_status                             as mothersMaritalStatus,
        vl.mother_treatment                                  as motherTreatment,
        vl.mother_treatment_other                            as motherTreatmentOther,
        vl.mother_treatment_initiation_date                  as motherTreatmentInitiationDate,
        vl.child_id                                          as childId,
        {$childNameSelect}vl.child_surname                                     as childSurName,
        vl.child_dob                                         as childDob,
        vl.child_gender                                      as childGender,
        vl.health_insurance_code                             as healthInsuranceCode,
        IFNULL(vl.child_age,'')                              as childAge,
        vl.child_treatment                                   as childTreatment,
        vl.child_treatment_other                             as childTreatmentOther,
        vl.mother_cd4                                        as mothercd4,
        IFNULL(vl.mother_vl_result,'')                       as motherVlResult,
        vl.mother_hiv_status                                 as mothersHIVStatus,
        vl.pcr_test_performed_before                         as pcrTestPerformedBefore,
        vl.previous_pcr_result                               as prePcrTestResult,
        vl.last_pcr_date                                     as previousPCRTestDate,
        vl.reason_for_pcr                                    as pcrTestReason,
        vl.reason_for_repeat_pcr_other                       as reasonForRepeatPcrOther,
        vl.has_infant_stopped_breastfeeding                  as hasInfantStoppedBreastfeeding,
        vl.age_breastfeeding_stopped_in_months               as ageBreastfeedingStopped,
        vl.choice_of_feeding                                 as choiceOfFeeding,
        vl.is_cotrimoxazole_being_administered_to_the_infant as isCotrimoxazoleBeingAdministered,
        vl.specimen_type                                     as specimenType,
        vl.sample_collection_date                            as sampleCollectionDate,
        vl.location_of_sample_collection                     as locationOfSampleCollection,
        vl.sample_requestor_phone                            as sampleRequestorPhone,
        vl.sample_requestor_name                             as sampleRequestorName,
        vl.rapid_test_performed                              as rapidTestPerformed,
        vl.rapid_test_date                                   as rapidtestDate,
        vl.rapid_test_result                                 as rapidTestResult,
        vl.lab_reception_person                              as labReceptionPerson,
        vl.sample_received_at_lab_datetime                   as sampleReceivedDate,
        vl.eid_test_platform                                 as eidPlatform,
        vl.import_machine_name                               as machineName,
        vl.sample_tested_datetime                            as sampleTestedDateTime,
        vl.sample_dispatched_datetime                        as sampleDispatchedOn,
        vl.result_dispatched_datetime                        as resultDispatchedOn,
        vl.is_sample_rejected                                as isSampleRejected,
        IFNULL(vl.result,'')                                 as result,
        vl.lab_tech_comments                                 as approverComments,
        vl.result_status                                     as status,
        l_f.facility_name                                    as labName,
        f.facility_district                                  as district,
        f.facility_district_id                               as districtId,
        f.facility_name                                      as facilityName,
        vl.result_reviewed_datetime                          as resultReviewedDatetime,

        vl.revised_by                                        as revisedBy,
        r_r_b.user_name                                      as revisedByName,
        vl.revised_on                                        as revisedOn,
        vl.tested_by                                         as testedBy,
        t_b.user_name                                        as testedByName,
        vl.result_approved_by                                as approvedBy,
        a_u_d.user_name                                      as approvedByName,
        vl.result_approved_datetime                          as approvedOn,
        IFNULL(vl.result_reviewed_by,'')                     as reviewedBy,
        u_d.user_name                                        as reviewedByName,
        vl.result_reviewed_datetime                          as reviewedOn,
        lt_u_d.user_name                                     as labTechnicianName,

        vl.reason_for_sample_rejection                       as sampleRejectionReason,
        vl.reason_for_sample_rejection                       as rejectionReasonId,
        rs.rejection_reason_name                             as rejectionReason,
        vl.request_created_datetime                          as requestCreatedDatetime,
        vl.last_modified_datetime                            as lastModifiedDatetime,
        vl.rejection_on                                      as rejectionDate,
        g.geo_name                                           as provinceName,
        r_f_s.funding_source_name                            as fundingSourceName,
        r_i_p.i_partner_name                                 as implementingPartnerName,
        ts.status_name                                       as resultStatusName,
        vl.reason_for_changing                               as reasonForEidResultChanges

        FROM form_eid as vl
        LEFT JOIN geographical_divisions as g ON vl.province_id=g.geo_id
        LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        LEFT JOIN facility_details as l_f ON vl.lab_id=l_f.facility_id
        LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
        LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
        LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
        LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
        LEFT JOIN user_details as r_r_b ON r_r_b.user_id=vl.revised_by
        LEFT JOIN user_details as lt_u_d ON lt_u_d.user_id=vl.lab_technician
        LEFT JOIN user_details as t_b ON t_b.user_id=vl.tested_by
        LEFT JOIN r_eid_test_reasons as rtr ON rtr.test_reason_id=vl.reason_for_eid_test
        LEFT JOIN r_eid_sample_type as rst ON rst.sample_id=vl.specimen_type
        LEFT JOIN r_eid_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
        LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
        LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";


    $where = [];
    [$scopeSql, $scopeParams] = ApiUserScope::of($user, $facilitiesService->getStoredFacilityMap((string) ($user['user_id'] ?? '')))
        ->requestsAndResults();
    $where[] = " $scopeSql ";

    /* To check the uniqueId filter */
    $uniqueId = $input['uniqueId'] ?? [];
    if (!empty($uniqueId)) {
        $uniqueId = implode("','", array_map($db->escape(...), (array) $uniqueId));
        $where[] = " unique_id IN ('$uniqueId')";
    }

    /* To check the sample id filter */
    $sampleCode = $input['sampleCode'] ?? [];
    if (!empty($sampleCode)) {
        $sampleCode = implode("','", array_map($db->escape(...), (array) $sampleCode));
        $where[] = " (sample_code IN ('$sampleCode') OR remote_sample_code IN ('$sampleCode') )";
    }
    /* To check the facility and date range filter */
    $from = $input['sampleCollectionDate'][0] ?? null;
    $to = $input['sampleCollectionDate'][1] ?? null;
    if (!empty($from) && !empty($to)) {
        $where[] = " DATE(sample_collection_date) between '" . $db->escape($from) . "' AND '" . $db->escape($to) . "' ";
    }

    if (!empty($input['lastModifiedDateTime'])) {
        $where[] = " DATE(vl.request_created_datetime) >= '" . $db->escape(DateUtility::isoDateFormat($input['lastModifiedDateTime'])) . "'";
    }
    $facilityId = $input['facility'] ?? [];
    if (!empty($facilityId)) {
        $facilityId = $db->inIntList($facilityId);
        $where[] = " vl.facility_id IN ($facilityId) ";
    }

    // patientId is the cross-test-type filter name; childId stays for older clients
    $childId = array_merge((array) ($input['childId'] ?? []), (array) ($input['patientId'] ?? []));
    if ($childId !== []) {
        $where[] = $patientReader->withPatientId($childId, 'form_eid', $scopeSql, $scopeParams);
    }

    if ($formId != DRC && !empty($input['childName'])) {
        $where[] = " (vl.child_name like '" . $db->escape($input['childName']) . "' OR vl.child_surname like '" . $db->escape($input['childName']) . "')";
    }

    $sampleStatus = $input['sampleStatus'] ?? [];
    if (!empty($sampleStatus)) {
        $sampleStatus = $db->inIntList($sampleStatus);
        $where[] = " result_status IN ($sampleStatus) ";
    }

    $whereString = '';
    if ($where !== []) {
        $whereString = " WHERE " . implode(" AND ", $where);
    }
    $sQuery .= "$whereString ORDER BY vl.last_modified_datetime DESC LIMIT $limit OFFSET $offset";

    // One snapshot for the samples, their tests and their result versions, so a
    // result the lab saves meanwhile cannot go out under the version of another.
    $db->beginReadOnlyTransaction('REPEATABLE READ');
    $rowData = $db->rawQuery($sQuery, $scopeParams);
    $total = (int) ($db->rawQueryOne("SELECT COUNT(*) AS total FROM form_eid AS vl $whereString", $scopeParams)['total'] ?? 0);

    $now = DateUtility::getCurrentDateTime();
    $affectedSamples = array_values(array_filter(array_unique(array_column($rowData, 'testRequestId'))));

    // Each sample's result version, which a client that declares result-version
    // sends back when it posts the sample. See SavedResultGuard::resultVersion().
    if ($affectedSamples !== []) {
        $resultVersions = SavedResultGuard::resultVersions($db, 'eid', $affectedSamples);
        foreach ($rowData as &$row) {
            $row['resultVersion'] = $resultVersions[(string) ($row['testRequestId'] ?? '')] ?? null;
        }
        unset($row);
    }
    $db->commitTransaction();
    $sentSamples = ReleasedResult::sentIds($rowData, $user, 'testRequestId');
    if ($markAsSent && $sentSamples !== []) {
        // 1) result_sent_to_source / result_sent_to_source_datetime — set once
        $db->whereIn($primaryKey, $sentSamples);
        $db->whereNull('result_sent_to_source_datetime');
        $db->update($tableName, [
            'result_sent_to_source' => 'sent',
            'result_sent_to_source_datetime' => $now,
        ]);

        // 2) result_dispatched_datetime — set once
        $db->whereIn($primaryKey, $sentSamples);
        $db->whereNull('result_dispatched_datetime');
        $db->update($tableName, [
            'result_dispatched_datetime' => $now,
        ]);

        // 3) Stamp “first pulled via API” once for rows actually returned
        $db->whereIn($primaryKey, $sentSamples);
        $db->whereNull('result_pulled_via_api_datetime');
        $db->update($tableName, [
            'result_pulled_via_api_datetime' => $now,
        ]);
    }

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
} catch (Throwable $e) {
    if ($db->isTransactionActive()) {
        $db->rollbackTransaction();
    }
    $payload = [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
        'data' => []
    ];

    LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ":" . $db->getLastError());
    LoggerUtility::logError($e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'transactionId' => $transactionId,
        'requestUrl' => $requestUrl,
        'stacktrace' => $e->getTraceAsString()
    ]);
}
[$payload, $loggedPayload] = $patientReader->answerAndLog($payload);
$general->addApiTracking($transactionId, $user['user_id'], count($rowData ?? []), 'fetch-results', 'eid', $_SERVER['REQUEST_URI'], $origJson, $loggedPayload, 'json', null, null, $authToken);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
