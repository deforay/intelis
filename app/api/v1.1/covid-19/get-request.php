<?php

use Slim\Psr7\Request;
use App\Services\ApiPatientReader;
use App\Services\ApiService;
use App\Services\ApiUserScope;
use App\Services\UsersService;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Utilities\JsonUtility;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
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

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);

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
    $sQuery = "SELECT " . ApiPatientReader::MARK_COLUMN . ",
        vl.app_sample_code                as appSampleCode,
        vl.unique_id                            as uniqueId,
        vl.covid19_id                           as covid19Id,
        vl.sample_code                          as sampleCode,
        vl.remote_sample_code                   as remoteSampleCode,
        vl.external_sample_code                 as externalSampleCode,
        vl.facility_id                          as facilityId,
        f.facility_name                         as facilityName,
        vl.investigator_name                    as investigatorName,
        vl.investigator_phone                   as investigatorPhone,
        vl.investigator_email                   as investigatorEmail,
        vl.clinician_name                       as clinicianName,
        vl.clinician_phone                      as clinicianPhone,
        vl.clinician_email                      as clinicianEmail,
        vl.test_number                          as testNumber,
        vl.lab_id                               as labId,
        vl.testing_point                        as testingPoint,
        vl.source_of_alert                      as sourceOfAlertPOE,
        vl.source_of_alert_other                as sourceOfAlertOtherPOE,
        vl.patient_id                           as patientId,
        vl.patient_name                         as firstName,
        vl.patient_surname                      as lastName,
        vl.patient_dob                          as patientDob,
        vl.patient_gender                       as patientGender,
        vl.health_insurance_code                as healthInsuranceCode,
        vl.patient_email                        as patientEmail,
        vl.is_patient_pregnant                  as isPatientPregnant,
        vl.patient_age                          as patientAge,
        vl.patient_phone_number                 as patientPhoneNumber,
        vl.patient_address                      as patientAddress,
        vl.patient_city                         as patientCity,
        vl.patient_zone                         as patientZone,
        vl.patient_occupation                   as patientOccupation,
        vl.does_patient_smoke                   as doesPatientSmoke,
        vl.patient_nationality                  as patientNationality,
        vl.patient_passport_number              as patientPassportNumber,
        vl.flight_airline                       as airline,
        vl.flight_seat_no                       as seatNo,
        vl.flight_arrival_datetime              as arrivalDateTime,
        vl.flight_airport_of_departure          as airportOfDeparture,
        vl.flight_transit                       as transit,
        vl.reason_of_visit                      as reasonOfVisit,
        vl.is_sample_collected                  as isSampleCollected,
        vl.reason_for_covid19_test              as reasonForCovid19Test,
        vl.type_of_test_requested               as testTypeRequested,
        vl.specimen_type                        as specimenType,
        vl.sample_collection_date               as sampleCollectionDate,
        vl.health_outcome                       as healthOutcome,
        vl.health_outcome_date                  as outcomeDate,
        vl.is_sample_post_mortem                as isSamplePostMortem,
        vl.priority_status                      as priorityStatus,
        vl.number_of_days_sick                  as numberOfDaysSick,
        vl.suspected_case                       as suspectedCase,
        vl.date_of_symptom_onset                as dateOfSymptomOnset,
        vl.date_of_initial_consultation         as dateOfInitialConsultation,
        vl.fever_temp                           as feverTemp,
        vl.medical_history                      as medicalHistory,
        vl.recent_hospitalization               as recentHospitalization,
        vl.patient_lives_with_children          as patientLivesWithChildren,
        vl.patient_cares_for_children           as patientCaresForChildren,
        vl.temperature_measurement_method       as temperatureMeasurementMethod,
        vl.respiratory_rate                     as respiratoryRate,
        vl.oxygen_saturation                    as oxygenSaturation,
        vl.close_contacts                       as closeContacts,
        vl.contact_with_confirmed_case          as contactWithConfirmedCase,
        vl.has_recent_travel_history            as hasRecentTravelHistory,
        vl.travel_country_names                 as countryName,
        vl.travel_return_date                   as returnDate,
        vl.sample_received_at_lab_datetime      as sampleReceivedDate,
        vl.sample_condition                     as sampleCondition,
        vl.asymptomatic                         as asymptomatic,
        vl.is_sample_rejected                   as isSampleRejected,
        vl.result                               as result,
        vl.result                               as testResult,
        vl.if_have_other_diseases               as ifOtherDiseases,
        vl.other_diseases                       as otherDiseases,
        vl.is_result_authorised                 as isResultAuthorized,
        vl.authorized_by                        as authorizedBy,
        vl.authorized_on                        as authorizedOn,
        vl.rejection_on                         as rejectionDate,
        vl.result_status                        as resultStatus,
        vl.sample_tested_datetime               as sampleTestedDate,
        vl.sample_dispatched_datetime           as sampleDispatchedOn,
        vl.result_dispatched_datetime           as resultDispatchedOn,
        l_f.facility_name                       as labName,
        vl.result,
        vl.sample_received_at_lab_datetime      as sampleReceivedDate,
        vl.is_sample_rejected                   as sampleRejected,
        vl.is_result_authorised                 as isAuthorised,
        vl.lab_tech_comments                    as approverComments,
        vl.request_created_datetime             as requestedDate,
        vl.result_printed_datetime              as resultPrintedDate,
        vl.testing_point                        as testingPoint,
        vl.request_created_datetime             as createdOn,
        vl.last_modified_datetime               as updatedOn,
        vl.lab_technician                       as labTechnician,
        rs.rejection_reason_name                as rejectionReason,
        vl.reason_for_sample_rejection          as rejectionReasonId,
        vl.rejection_on                         as rejectionDate,
        vl.funding_source                       as fundingSource,
        r_f_s.funding_source_name               as fundingSourceName,
        vl.implementing_partner                 as implementingPartner,
        r_i_p.i_partner_name                    as implementingPartnerName,
        gdp.geo_name                            as provinceName,
        gdp.geo_id                              as provinceId,
        gdd.geo_name                            as district,
        gdd.geo_id                              as districtId,
        gdpp.geo_name                           as patientProvinceName,
        gdpp.geo_id                             as patientProvinceId,
        gdpd.geo_name                           as patientDistrict,
        gdpd.geo_id                             as patientDistrictId,
        ts.status_name                          as resultStatusName,
        vl.authorized_by                        as authorisedBy,
        vl.authorized_on                        as authorisedOn,
        vl.revised_by                           as revisedBy,
        r_r_b.user_name                         as revisedByName,
        vl.revised_on                           as revisedOn,
        vl.tested_by                            as testedBy,
        t_b.user_name                           as testedByName,
        vl.result_approved_by                   as approvedBy,
        a_u_d.user_name                         as approvedByName,
        vl.result_approved_datetime             as approvedOn,
        IFNULL(vl.result_reviewed_by,'')        as reviewedBy,
        u_d.user_name                           as reviewedByName,
        vl.result_reviewed_datetime             as reviewedOn,
        lt_u_d.user_name                        as labTechnicianName,
        vl.patient_nationality                  as patientNationality,
        CONCAT_WS('',c.iso_name, ' (', c.iso3,')') as patientNationalityName,
        vl.reason_for_changing                  as reasonForCovid19ResultChanges

        FROM form_covid19 as vl

        LEFT JOIN r_countries as c ON vl.patient_nationality=c.id
        LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        LEFT JOIN facility_details as l_f ON vl.lab_id=l_f.facility_id
        LEFT JOIN geographical_divisions as gdd ON f.facility_district_id=gdd.geo_id
        LEFT JOIN geographical_divisions as gdp ON vl.province_id=gdp.geo_id
        LEFT JOIN geographical_divisions as gdpp ON vl.patient_province=gdpp.geo_name
        LEFT JOIN geographical_divisions as gdpd ON vl.patient_district=gdpd.geo_name
        LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
        LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
        LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
        LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
        LEFT JOIN user_details as r_r_b ON r_r_b.user_id=vl.revised_by
        LEFT JOIN user_details as lt_u_d ON lt_u_d.user_id=vl.lab_technician
        LEFT JOIN user_details as t_b ON t_b.user_id=vl.tested_by
        LEFT JOIN r_covid19_test_reasons as rtr ON rtr.test_reason_id=vl.reason_for_covid19_test
        LEFT JOIN r_covid19_sample_type as rst ON rst.sample_id=vl.specimen_type
        LEFT JOIN r_covid19_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
        LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
        LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";


    $where = [];
    [$scopeSql, $scopeParams] = ApiUserScope::of($user, $facilitiesService->getStoredFacilityMap((string) ($user['user_id'] ?? '')))
        ->requestsAndResults();
    $where[] = " $scopeSql ";
    /* To check the sample id filter */
    if (!empty($input['sampleCode'])) {
        $sampleCode = $input['sampleCode'] ?? [];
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
        $where[] = $patientReader->withPatientId($patientId, 'form_covid19', $scopeSql, $scopeParams);
    }

    if (!empty($input['patientName'])) {
        $where[] = " CONCAT(COALESCE(vl.patient_name,''), COALESCE(vl.patient_surname,'')) like '%" . $db->escape($input['patientName']) . "%'";
    }

    $sampleStatus = $input['sampleStatus'] ?? [];
    if (!empty($sampleStatus)) {
        $sampleStatus = $db->inIntList($sampleStatus);
        $where[] = " vl.result_status IN ($sampleStatus) ";
    }
    $where[] = " vl.app_sample_code is not null";
    $whereString = '';
    if ($where !== []) {
        $whereString = " WHERE " . implode(" AND ", $where);
    }
    $sQuery .= "$whereString ORDER BY vl.last_modified_datetime DESC LIMIT $limit OFFSET $offset";

    // One snapshot for the samples and their tests, so that new tests cannot go out
    // under the approval of the earlier ones.
    $db->beginReadOnlyTransaction('REPEATABLE READ');
    $rowData = $db->rawQuery($sQuery, $scopeParams);
    $total = (int) ($db->rawQueryOne("SELECT COUNT(*) AS total FROM form_covid19 AS vl $whereString", $scopeParams)['total'] ?? 0);

    if (!empty($rowData)) {
        foreach ($rowData as $key => $row) {
            $rowData[$key]['c19Tests'] = $covid19Service->getCovid19TestsByC19Id($row['covid19Id']);
            $rowData[$key]['c19Symptoms'] = $covid19Service->getCovid19SymptomsByFormId($row['covid19Id'], false, true);
            $rowData[$key]['c19Comorbidities'] = $covid19Service->getCovid19ComorbiditiesByFormId($row['covid19Id'], false, true);
            $rowData[$key]['c19ReasonForTesting'] = $covid19Service->getCovid19ReasonsForTestingByFormId($row['covid19Id'], false, true);
            $rowData[$key]['c19ReasonDetails'] = $covid19Service->getCovid19ReasonsDetailsForTestingByFormId($row['covid19Id'], true);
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
    http_response_code(500);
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
$general->addApiTracking($transactionId, $user['user_id'], count($rowData ?? []), 'get-request', 'covid19', $_SERVER['REQUEST_URI'], $origJson, $loggedPayload, 'json', null, null, $authToken);
http_response_code(200);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
