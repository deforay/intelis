<?php

// api/v1.1/vl/save-request.php
use Slim\Psr7\Request;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\REJECTED;
use JsonMachine\Items;
use App\Services\VlService;
use App\Services\ApiService;
use App\Services\UsersService;
use App\Utilities\SavedResultGuard;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\HeldBackPatient;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use App\Services\TestAttemptService;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\Exception\PathNotFoundException;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 20000);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Configuration flag for duplicate detection (from global config)
$enableDuplicateDetection = $general->getGlobalConfig('enable_duplicate_detection') === 'yes';

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

/** @var TestRequestsService $testRequestsService */
$testRequestsService = ContainerRegistry::get(TestRequestsService::class);

// Read after the try block, also when a refused request stops it early.
$transactionId = null;
$user = null;
$authToken = null;
$dataCounter = 0;
$updatedLabs = [];

try {

    $db->beginTransaction();

    /** @var Request $request */
    $request = AppRegistry::get('request');
    $noOfFailedRecords = 0;
    $duplicateBlockedRecords = 0;
    $duplicateWarningRecords = 0;

    $origJson = $apiService->getJsonFromRequest($request);

    if (JsonUtility::isJSON($origJson) === false) {
        throw new SystemException("Invalid JSON Payload", 400);
    }

    // Attempt to extract appVersion
    try {
        $appVersion = Items::fromString($origJson, [
            'pointer' => '/appVersion',
            'decoder' => new ExtJsonDecoder(true)
        ]);
        $appVersion = _getIteratorKey($appVersion, 'appVersion');
    } catch (PathNotFoundException | Throwable $e) {
        $appVersion = null;
    }

    // A client that declares result-version has each post checked against the
    // result it last pulled. See SavedResultGuard::isStale().
    $capabilities = ApiService::payloadCapabilities($origJson);
    $declaresResultVersion = SavedResultGuard::declaresResultVersion($capabilities);
    // Country request form fields are written only for a client that asks. See ApiService::REQUEST_FORM_FIELDS.
    $declaresFormFields = ApiService::declares($capabilities, ApiService::REQUEST_FORM_FIELDS);

    try {
        $input = Items::fromString($origJson, [
            'pointer' => '/data',
            'decoder' => new ExtJsonDecoder(true)
        ]);
        if (empty($input)) {
            throw new PathNotFoundException();
        }
    } catch (PathNotFoundException $e) {
        throw new SystemException("Invalid request", 400, $e);
    }

    $transactionId = MiscUtility::generateULID();

    $authToken = ApiService::extractBearerToken($request);
    $user = $usersService->findUserByApiToken($authToken);
    // The client's own lab, to hold the signers it names to: see withSignersInScope().
    $apiUsersLab = empty($user['testing_lab_id']) ? null : (int) $user['testing_lab_id'];
    $apiUserFacilityMap = ContainerRegistry::get(\App\Services\FacilitiesService::class)->getStoredFacilityMap((string) $user['user_id']);
    $roleUser = $usersService->getUserRole($user['user_id']);
    $responseData = [];
    $duplicateInfo = []; // Track duplicate detection results
    $uniqueIdsForSampleCodeGeneration = [];
    $instanceId = $general->getInstanceId();
    $formId = (int) $general->getGlobalConfig('vl_form');
    $version = $general->getAppVersion();

    /* To save the user attributes from API */
    $userAttributes = [];
    foreach (['deviceId', 'osVersion', 'ipAddress'] as $header) {
        $userAttributes[$header] = $apiService->getHeader($request, $header);
    }
    $userAttributes = JsonUtility::jsonToSetString(json_encode($userAttributes), 'user_attributes');
    $usersService->saveUserAttributes($userAttributes, $user['user_id']);

    // Collect all items from the streaming parser into an array
    // so we can sort by sortOrder if provided
    $dataItems = [];
    try {
        foreach ($input as $key => $item) {
            $dataItems[$key] = $item;
        }
    } catch (Throwable $e) {
        // The parser reads the body only here, so a body it cannot read fails here.
        throw new SystemException("Invalid request", 400, $e);
    }

    // Sort by sortOrder if any items have it
    $hasSortOrder = array_filter($dataItems, fn($item) => isset($item['sortOrder']));
    if ($hasSortOrder !== []) {
        uasort($dataItems, function ($a, $b) {
            $sortA = $a['sortOrder'] ?? PHP_INT_MAX;
            $sortB = $b['sortOrder'] ?? PHP_INT_MAX;
            return $sortA <=> $sortB;
        });
    }

    // Resolve every sample in the payload up front. This used to be one query per
    // record inside the loop, which a lab pushing 1472 samples paid 1472 times.
    // Whole rows, so that an unchanged record can be recognised without reading it again.
    $existingSamples = $testRequestsService->mapSamplesByAppSampleCode('form_vl', [], $dataItems);

    // Off unless switched on: 'shadow' measures how many records are unchanged without
    // acting on it, 'yes' skips their writes. Read as an allow-list rather than as
    // "anything that is not 'no'", so that a key left empty, misspelt or holding some
    // future value falls back to the behaviour this endpoint already had.
    $skipUnchangedMode = (string) ($general->getGlobalConfig('api_skip_unchanged_updates') ?? '');
    if (!in_array($skipUnchangedMode, ['shadow', 'yes'], true)) {
        $skipUnchangedMode = 'no';
    }
    $unchangedRecords = 0;
    $changedColumnTally = [];

    // Columns the API rewrites on every save with something that is not the record's
    // data, so a difference in one of them is not a reason to write:
    //  - the modification stamps, which are this request rather than the sample;
    //  - form_attributes, a db->func() expression that cannot be compared;
    //  - request_created_datetime, which defaults to today when the payload omits
    //    createdOn, and so differs from the stored creation date on every re-post;
    //  - result_sent_to_source, pinned to 'pending' on every save, which would
    //    otherwise mark every already-delivered sample as changed.
    $ignoreWhenComparing = [
        'last_modified_datetime',
        'last_modified_by',
        'request_created_datetime',
        'request_created_by',
        'form_attributes',
        'result_sent_to_source',
    ];

    foreach ($dataItems as $rootKey => $data) {
        $dataCounter++;

        $mandatoryFields = [
            'sampleCollectionDate',
            'facilityId',
            'appSampleCode',
            'labId'
        ];
        $cantBeFutureDates = [
            'sampleCollectionDate',
            'dob',
            'requestDate',
            'sampleTestingDateAtLab',
            'sampleDispatchedOn',
            'sampleReceivedDate',
        ];

        if ($formId == PNG) {
            $mandatoryFields[] = 'provinceId';
        }

        $data = MiscUtility::arrayEmptyStringsToNull($data);

        // Basic validation checks
        if (MiscUtility::hasEmpty(array_intersect_key($data, array_flip($mandatoryFields)))) {
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'appSampleCode' => $data['appSampleCode'] ?? null,
                'status' => 'failed',
                'action' => 'skipped',
                'message' => _translate("Missing required fields")
            ];
            continue;
        } elseif (DateUtility::hasFutureDates(array_intersect_key($data, array_flip($cantBeFutureDates)))) {
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'appSampleCode' => $data['appSampleCode'] ?? null,
                'status' => 'failed',
                'action' => 'skipped',
                'message' => _translate("Invalid Dates. Cannot be in the future")
            ];
            continue;
        }

        // STS-as-LIS hardening: posted facilityId must be in the API
        // user's facilityMap. Observe-only by default (global_config
        // 'api_facility_scope_enforce'='no' -> log and proceed). Flip
        // the flag to 'yes' to reject out-of-scope items.
        if (!$general->checkApiFacilityAllowed((int) ($data['facilityId'] ?? 0), $apiUserFacilityMap, $user, 'api/vl/save-request')
            && $general->isApiFacilityScopeEnforced()) {
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'appSampleCode' => $data['appSampleCode'] ?? null,
                'status' => 'failed',
                'action' => 'skipped',
                'message' => _translate("Facility not in your scope")
            ];
            continue;
        }

        // Process province data
        if (!empty($data['provinceId']) && !is_numeric($data['provinceId'])) {
            $province = explode("##", (string) $data['provinceId']);
            if ($province !== []) {
                $data['provinceId'] = $province[0];
            }
            $data['provinceId'] = $general->getValueByName($data['provinceId'], 'geo_name', 'geographical_divisions', 'geo_id');
        }

        $data['api'] = "yes";
        $provinceCode = $data['provinceCode'] ?? null;
        $provinceId = $data['provinceId'] ?? null;
        $sampleCollectionDate = $data['sampleCollectionDate'] = DateUtility::isoDateFormat($data['sampleCollectionDate'], true);

        // Check for existing sample
        $update = "no";
        $rowData = null;
        $uniqueId = null;
        if (!empty($data['labId']) && !empty($data['appSampleCode'])) {
            $rowData = $existingSamples[$data['labId'] . '|' . $data['appSampleCode']] ?? null;
            if (!empty($rowData)) {
                if ($rowData['result_status'] == 7 || $rowData['locked'] == 'yes') {
                    $noOfFailedRecords++;
                    $responseData[$rootKey] = [
                        'transactionId' => $transactionId,
                        'appSampleCode' => $data['appSampleCode'] ?? null,
                        'status' => 'failed',
                        'action' => 'skipped',
                        'error' => _translate("Sample Locked or Finalized")
                    ];
                    continue;
                }
                $update = "yes";
                $uniqueId = $rowData['unique_id'];
            } else {
                $uniqueId = MiscUtility::generateULID();
            }
        }

        // Process sample insertion/update setup
        $currentSampleData = [];
        if (!empty($rowData)) {
            $data['vlSampleId'] = $rowData['vl_sample_id'];
            $currentSampleData['sampleCode'] = $rowData['sample_code'] ?? null;
            $currentSampleData['remoteSampleCode'] = $rowData['remote_sample_code'] ?? null;
            $currentSampleData['uniqueId'] = $rowData['unique_id'] ?? null;
            $currentSampleData['action'] = 'updated';

            // An earlier payload can leave a sample whose code has not been minted yet
            // -- the queue drains in batches -- and an update reads its code straight
            // off the row, so without this the response answers sampleCode: null on
            // every update until a cron happens to catch up. Sending it through the
            // same post-commit pass as this payload's inserts mints it now.
            if (empty($currentSampleData['sampleCode']) && empty($currentSampleData['remoteSampleCode']) && !empty($uniqueId)) {
                $uniqueIdsForSampleCodeGeneration[] = $uniqueId;
            }
        } else {
            $params['appSampleCode'] = $data['appSampleCode'] ?? null;
            $params['provinceCode'] = $provinceCode;
            $params['provinceId'] = $provinceId;
            $params['uniqueId'] = $uniqueId;
            $params['sampleCollectionDate'] = $sampleCollectionDate;
            $params['userId'] = $user['user_id'];
            $params['accessType'] = $roleUser['access_type'] ?? $user['access_type'];
            $params['instanceType'] = $general->getInstanceType();
            $params['facilityId'] = $data['facilityId'] ?? null;
            $params['labId'] = $data['labId'] ?? null;
            $params['insertOperation'] = true;

            $currentSampleData['id'] = $vlService->insertSample($params);
            $uniqueIdsForSampleCodeGeneration[] = $currentSampleData['uniqueId'] = $uniqueId;
            $currentSampleData['action'] = 'inserted';
            $data['vlSampleId'] = (int) $currentSampleData['id'];
            if ($data['vlSampleId'] == 0) {
                $noOfFailedRecords++;
                $responseData[$rootKey] = [
                    'transactionId' => $transactionId,
                    'appSampleCode' => $data['appSampleCode'] ?? null,
                    'status' => 'failed',
                    'action' => 'skipped',
                    'error' => _translate("Failed to insert sample")
                ];
                continue;
            }

            // A payload may carry the same sample twice. The per-record lookup this
            // replaced would have found the row the first pass inserted; a map built
            // before the loop cannot, and the second pass would insert a duplicate.
            // Recording the insert keeps the second pass an update, as it was.
            if (!empty($data['labId']) && !empty($data['appSampleCode'])) {
                $existingSamples[$data['labId'] . '|' . $data['appSampleCode']] = [
                    'vl_sample_id'       => $data['vlSampleId'],
                    'unique_id'          => $uniqueId,
                    'sample_code'        => null,
                    'remote_sample_code' => null,
                    'result_status'      => null,
                    'locked'             => 'no',
                    'lab_id'             => $data['labId'],
                    'app_sample_code'    => $data['appSampleCode'],
                ];
            }
        }

        // Process result status and data
        $status = RECEIVED_AT_TESTING_LAB;
        if ($roleUser['access_type'] != 'testing-lab') {
            $status = RECEIVED_AT_CLINIC;
        }

        $data['sampleDispatchedOn'] = (isset($data['dateDispatchedFromClinicToLab']) && !empty($data['dateDispatchedFromClinicToLab'])) ? $data['dateDispatchedFromClinicToLab'] : ($data['sampleDispatchedOn'] ?? null);

        if (isset($data['patientGender']) && trim((string) $data['patientGender']) === 'male') {
            $data['patientPregnant'] = null;
            $data['breastfeeding'] = null;
        }

        if (isset($data['tnd']) && $data['tnd'] == 'yes' && $data['isSampleRejected'] == 'no') {
            $data['vlResult'] = 'Target Not Detected';
        }
        if (isset($data['bdl']) && $data['bdl'] == 'bdl' && $data['isSampleRejected'] == 'no') {
            $data['vlResult'] = 'Below Detection Level';
        }

        // Process viral load results
        $processedResults = $vlService->processViralLoadResultFromForm($data);
        $isRejected = $processedResults['isRejected'];
        $finalResult = $processedResults['finalResult'];
        $absDecimalVal = $processedResults['absDecimalVal'];
        $absVal = $processedResults['absVal'];
        $logVal = $processedResults['logVal'];
        $txtVal = $processedResults['txtVal'];
        $hivDetection = $processedResults['hivDetection'];
        $status = $processedResults['resultStatus'] ?? $status;

        // Prepare form attributes
        $formAttributes = [
            'applicationVersion' => $version,
            'apiTransactionId' => $transactionId,
            'mobileAppVersion' => $appVersion,
            'deviceId' => $userAttributes['deviceId'] ?? null
        ];

        /* Reason for VL Result changes */
        $reasonForChanges = null;
        $allChange = [];
        if (isset($data['reasonForResultChanges']) && !empty($data['reasonForResultChanges'])) {
            foreach ($data['reasonForResultChanges'] as $row) {
                $allChange[] = [
                    'usr' => $row['changed_by'],
                    'msg' => $row['reason'],
                    'dtime' => $row['change_datetime']
                ];
            }
        }
        if ($allChange !== []) {
            $reasonForChanges = json_encode($allChange);
        }

        /* Field missing corrections */
        $data['dob'] ??= $data['patientDob'] ?? null;
        $data['sampleTestingDateAtLab'] ??= $data['sampleTestedDateTime'] ?? null;

        // BUILD THE COMPLETE DATA ARRAY FIRST
        $vlFulldata = [
            'vlsm_instance_id' => $instanceId,
            'sample_collection_date' => $sampleCollectionDate,
            'external_sample_code' => $data['externalSampleCode'] ?? $data['appSampleCode'] ?? null,
            'app_sample_code' => $data['appSampleCode'] ?? $data['externalSampleCode'] ?? null,
            'lab_assigned_code' => $data['labSampleCode'] ?? null,
            'sample_reordered' => $data['sampleReordered'] ?? 'no',
            'facility_id' => $data['facilityId'] ?? null,
            'patient_gender' => $data['patientGender'] ?? null,
            'health_insurance_code' => $data['healthInsuranceCode'] ?? null,
            'patient_dob' => DateUtility::isoDateFormat($data['dob']),
            'patient_age_in_years' => $data['ageInYears'] ?? null,
            'patient_age_in_months' => $data['ageInMonths'] ?? null,
            'is_patient_pregnant' => $data['patientPregnant'] ?? null,
            'is_patient_breastfeeding' => $data['breastfeeding'] ?? null,
            'no_of_breastfeeding_weeks' => $data['noOfBreastfeedingWeeks'] ?? null,
            'pregnancy_trimester' => $data['trimester'] ?? null,
            'patient_art_no' => $data['patientArtNo'] ?? null,
            'treatment_initiated_date' => DateUtility::isoDateFormat($data['dateOfArtInitiation'] ?? ''),
            'reason_for_regimen_change' => $data['reasonForArvRegimenChange'] ?? null,
            'regimen_change_date' => DateUtility::isoDateFormat($data['dateOfArvRegimenChange'] ?? ''),
            // Resolved rather than stored verbatim: a caller with its own regimen
            // vocabulary would otherwise write a value the request form cannot render,
            // leaving the dropdown blank and the value exposed to the next blank save.
            // Registers the string when it matches nothing, so a request is never
            // failed over reference data. See VlService::resolveArtRegimen().
            'current_regimen' => $vlService->resolveArtRegimen($data['artRegimen'] ?? null),
            'date_of_initiation_of_current_regimen' => DateUtility::isoDateFormat($data['regimenInitiatedOn'] ?? '', true),
            'patient_mobile_number' => $data['patientPhoneNumber'] ?? null,
            'consent_to_receive_sms' => $data['receiveSms'] ?? 'no',
            'specimen_type' => $data['specimenType'] ?? null,
            'arv_adherance_percentage' => $data['arvAdherence'] ?? null,
            'reason_for_vl_testing' => $data['reasonForVLTesting'] ?? $data['vlTestReason'] ?? null,
            'community_sample' => $data['communitySample'] ?? null,
            'last_vl_date_routine' => DateUtility::isoDateFormat($data['rmTestingLastVLDate'] ?? ''),
            'last_vl_result_routine' => $data['rmTestingVlValue'] ?? null,
            'last_vl_date_failure_ac' => DateUtility::isoDateFormat($data['repeatTestingLastVLDate'] ?? ''),
            'last_vl_result_failure_ac' => $data['repeatTestingVlValue'] ?? null,
            'line_of_treatment' => $data['lineOfTreatment'] ?? null,
            'last_vl_date_failure' => DateUtility::isoDateFormat($data['suspendTreatmentLastVLDate'] ?? ''),
            'last_vl_result_failure' => $data['suspendTreatmentVlValue'] ?? null,
            'request_clinician_name' => $data['reqClinician'] ?? null,
            'request_clinician_phone_number' => $data['reqClinicianPhoneNumber'] ?? null,
            'test_requested_on' => DateUtility::isoDateFormat($data['requestDate'] ?? ''),
            'vl_focal_person' => $data['vlFocalPerson'] ?? null,
            'vl_focal_person_phone_number' => $data['vlFocalPersonPhoneNumber'] ?? null,
            'lab_id' => $data['labId'] ?? null,
            'vl_test_platform' => $data['testingPlatform'] ?? null,
            'sample_received_at_hub_datetime' => DateUtility::isoDateFormat($data['sampleReceivedAtHubOn'] ?? '', true),
            'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($data['sampleReceivedDate'] ?? '', true),
            'sample_tested_datetime' => DateUtility::isoDateFormat($data['sampleTestingDateAtLab'], true),
            'sample_dispatched_datetime' => DateUtility::isoDateFormat($data['sampleDispatchedOn'] ?? '', true),
            'result_dispatched_datetime' => DateUtility::isoDateFormat($data['resultDispatchedOn'] ?? '', true),
            'result_value_hiv_detection' => $hivDetection,
            'reason_for_failure' => $data['reasonForFailure'] ?? null,
            'is_sample_rejected' => $data['isSampleRejected'] ?? null,
            'reason_for_sample_rejection' => $data['rejectionReason'] ?? null,
            'rejection_on' => DateUtility::isoDateFormat($data['rejectionDate'] ?? ''),
            'result_value_absolute' => $absVal ?? null,
            'result_value_absolute_decimal' => $absDecimalVal ?? null,
            'result_value_text' => $txtVal ?? null,
            'result' => $finalResult ?? null,
            'result_value_log' => $logVal ?? null,
            'tested_by' => $data['testedBy'] ?? null,
            'result_approved_by' => $data['approvedBy'] ?? null,
            'result_approved_datetime' => DateUtility::isoDateFormat($data['approvedOnDateTime'] ?? '', true),
            'revised_by' => $data['revisedBy'] ?? null,
            'revised_on' => DateUtility::isoDateFormat($data['revisedOn'] ?? '', true),
            'lab_tech_comments' => $data['labComments'] ?? null,
            'reason_for_result_changes' => $reasonForChanges ?? null,
            'result_status' => $status,
            'funding_source' => $data['fundingSource'] ?? null,
            'implementing_partner' => $data['implementingPartner'] ?? null,
            'request_created_datetime' => DateUtility::isoDateFormat($data['createdOn'] ?? date('Y-m-d'), true),
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'manual_result_entry' => 'yes',
            'is_patient_new' => $data['isPatientNew'] ?? null,
            'has_patient_changed_regimen' => $data['hasChangedRegimen'] ?? null,
            'vl_test_number' => $data['viralLoadNo'] ?? null,
            'last_viral_load_result' => $data['lastViralLoadResult'] ?? null,
            'last_viral_load_date' => DateUtility::isoDateFormat($data['lastViralLoadTestDate'] ?? ''),
            'facility_support_partner' => $data['implementingPartner'] ?? null,
            'date_test_ordered_by_physician' => DateUtility::isoDateFormat($data['dateOfDemand'] ?? ''),
            'result_reviewed_by' => $data['reviewedBy'] ?? null,
            'result_reviewed_datetime' => DateUtility::isoDateFormat($data['reviewedOn'] ?? '', true),
            'source_of_request' => $data['sourceOfRequest'] ?? "API",
            'result_sent_to_source' => 'pending'
        ];

        // Process patient names - combining into single field 
        $vlFulldata['patient_first_name'] = $data['patientFirstName'] ?? '';
        $vlFulldata['patient_middle_name'] = $data['patientMiddleName'] ?? '';
        $vlFulldata['patient_last_name'] = $data['patientLastName'] ?? '';

        $patientFullName = [];
        if (!in_array(trim((string) $vlFulldata['patient_first_name']), ['', '0'], true)) {
            $patientFullName[] = trim((string) $vlFulldata['patient_first_name']);
        }
        if (!in_array(trim((string) $vlFulldata['patient_middle_name']), ['', '0'], true)) {
            $patientFullName[] = trim((string) $vlFulldata['patient_middle_name']);
        }
        if (!in_array(trim((string) $vlFulldata['patient_last_name']), ['', '0'], true)) {
            $patientFullName[] = trim((string) $vlFulldata['patient_last_name']);
        }

        $patientFullName = $patientFullName === [] ? '' : implode(" ", $patientFullName);
        $vlFulldata['patient_first_name'] = $patientFullName;
        $vlFulldata['patient_middle_name'] = null;
        $vlFulldata['patient_last_name'] = null;

        // Set user and timestamps
        if (!empty($rowData)) {
            $vlFulldata['last_modified_datetime'] = (empty($data['updatedOn'])) ? DateUtility::getCurrentDateTime() : DateUtility::isoDateFormat($data['updatedOn'], true);
            $vlFulldata['last_modified_by'] = $user['user_id'];
        } else {
            $vlFulldata['request_created_datetime'] = DateUtility::isoDateFormat($data['createdOn'] ?? date('Y-m-d'), true);
            $vlFulldata['request_created_by'] = $user['user_id'];
        }

        $vlFulldata['last_modified_by'] = $user['user_id'];

        // Fields of the country request forms this endpoint took on later, for a client
        // that declared REQUEST_FORM_FIELDS: written only when the record carries the key.
        // Not the lab's result entry (instrument, corrective action): SavedResultGuard
        // does not cover those columns, so a stale re-post would undo them.
        $vlFulldata = array_merge($vlFulldata, !$declaresFormFields ? [] : ApiService::postedColumns($data, [
            'noOfPregnancyWeeks' => ['no_of_pregnancy_weeks', 'int'],
            'activeTB' => ['patient_has_active_tb'],
            'tbPhase' => ['patient_active_tb_phase'],
            'treatmentDuration' => ['treatment_duration'],
            'treatmentDurationPrecise' => ['treatment_duration_precise'],
            'treatmentIndication' => ['treatment_indication'],
            'cd4Result' => ['last_cd4_result'],
            'cd4Percentage' => ['last_cd4_percentage'],
            'cd4Date' => ['last_cd4_date', 'date'],
            'cd8Result' => ['last_cd8_result'],
            'cd8Date' => ['last_cd8_date', 'date'],
            'lineOfTreatmentFailureAssessed' => ['line_of_treatment_failure_assessed'],
            'locationOfSampleCollection' => ['location_of_sample_collection'],
            'conservationTemperature' => ['plasma_conservation_temperature', 'float'],
            'durationOfConservation' => ['plasma_conservation_duration'],
            'reasonForVLTestingOther' => ['reason_for_vl_testing_other'],
            'rmLastVLTestSampleType' => ['last_vl_sample_type_routine', 'int'],
            'repeatLastVLTestSampleType' => ['last_vl_sample_type_failure_ac', 'int'],
            'suspendLastVLTestSampleType' => ['last_vl_sample_type_failure', 'int'],
            'confirmRecencyTestingLastVLDate' => ['last_vl_date_recency', 'date'],
            'confirmRecencyTestingVlValue' => ['last_vl_result_recency'],
            'testRequestDate' => ['test_request_date', 'datetime'],
            'cvNumber' => ['cv_number'],
        ]));

        // A client leaves out a location it cleared. A sample corrected to "not a community
        // sample" cannot stay collected in the community, so that saved answer goes too.
        if (
            $declaresFormFields
            && ($data['communitySample'] ?? null) === 'no'
            && !array_key_exists('locationOfSampleCollection', $data)
            && ($rowData['location_of_sample_collection'] ?? null) === 'community'
        ) {
            $vlFulldata['location_of_sample_collection'] = null;
        }

        // Process result category
        $vlFulldata['vl_result_category'] = $vlService->getVLResultCategory($vlFulldata['result_status'], $vlFulldata['result']);
        if ($vlFulldata['vl_result_category'] == 'failed' || $vlFulldata['vl_result_category'] == 'invalid') {
            $vlFulldata['result_status'] = TEST_FAILED;
        } elseif ($vlFulldata['vl_result_category'] == 'rejected') {
            $vlFulldata['result_status'] = REJECTED;
        }

        // ========================================
        // UNCHANGED RECORDS
        // ========================================
        // A client that re-posts its whole dataset every sync sends mostly records that
        // are already stored exactly as posted. Recognising them here, before the
        // duplicate check, skips that query, the result archive, the full-row UPDATE and
        // the audit row it fires -- the entire remaining cost of the record.
        //
        // Deliberately before the duplicate check: asking whether a sample already in the
        // table under this appSampleCode is a duplicate registration is a question this
        // record has already answered.
        if ($skipUnchangedMode !== 'no' && !empty($rowData)) {
            $changedColumns = $testRequestsService->changedColumnsAgainstStored(
                $vlFulldata,
                $rowData,
                'form_vl',
                $ignoreWhenComparing
            );

            if ($changedColumns === []) {
                $unchangedRecords++;

                if ($skipUnchangedMode === 'yes') {
                    // The same answer the write path would have produced. The sample code
                    // was already resolved above, including the re-queue when the code has
                    // not been minted yet, so the client sees no difference.
                    $responseData[$rootKey] = [
                        'status' => 'success',
                        'action' => $currentSampleData['action'] ?? null,
                        'sampleCode' => ($currentSampleData['remoteSampleCode'] ?? null) ?: ($currentSampleData['sampleCode'] ?? null),
                        'transactionId' => $transactionId,
                        'uniqueId' => $uniqueId ?? $currentSampleData['uniqueId'] ?? null,
                        'appSampleCode' => $data['appSampleCode'] ?? null,
                    ];
                    if ($declaresResultVersion) {
                        $responseData[$rootKey]['resultVersion'] = SavedResultGuard::currentVersion($db, 'vl', $rowData['vl_sample_id']);
                    }
                    continue;
                }
            } else {
                // Shadow mode earns its keep here: which columns keep records out of the
                // unchanged set is what says whether the ignore list above is right.
                foreach ($changedColumns as $changedColumn) {
                    $changedColumnTally[$changedColumn] = ($changedColumnTally[$changedColumn] ?? 0) + 1;
                }
            }
        }

        // ========================================
        // DUPLICATE DETECTION
        // ========================================
        $duplicateWarning = null;

        if ($enableDuplicateDetection) {
            $duplicateResult = $testRequestsService->handleDuplicateDetection(
                sampleData: $vlFulldata,
                testType: 'vl',
                excludeSampleId: !empty($rowData) ? $rowData['vl_sample_id'] : null,
                transactionId: $transactionId,
                appSampleCode: $data['appSampleCode'] ?? ''
            );

            if ($duplicateResult['shouldBlock']) {
                $noOfFailedRecords++;
                $duplicateBlockedRecords++;
                $responseData[$rootKey] = $duplicateResult['blockedResponse'];
                continue;
            }

            $duplicateWarning = $duplicateResult['duplicateWarning'];
            $duplicateWarningRecords += $duplicateResult['counters']['warning'];

            if ($duplicateResult['duplicateInfo']) {
                $duplicateInfo[$rootKey] = $duplicateResult['duplicateInfo'];
            }
        }

        // Add duplicate detection info to form attributes (only for allowed samples)
        if ($duplicateWarning !== null && $duplicateWarning !== []) {
            $formAttributes['duplicateWarning'] = $duplicateWarning;
        }
        if (isset($duplicateInfo[$rootKey]) && !isset($duplicateInfo[$rootKey]['error'])) {
            // Without the name and ID it searched for: the attributes are synced and are no place for them.
            $formAttributes['duplicateDetection'] = array_diff_key($duplicateInfo[$rootKey], ['searchCriteria' => true]);
        }

        // Finalize form attributes
        $formAttributes = JsonUtility::jsonToSetString(json_encode($formAttributes), 'form_attributes');
        $vlFulldata['form_attributes'] = $formAttributes === null || $formAttributes === '' || $formAttributes === '0' ? null : $db->func($formAttributes);

        // Clean up data and perform database update
        $vlFulldata = MiscUtility::arrayEmptyStringsToNull($vlFulldata);

        // Never let a payload that omits the lab assigned code blank out the one
        // the testing lab already entered. A client re-posting its whole dataset
        // sends the key as null, and this is an update-only payload, so that null
        // would overwrite the lab's own code. Same rule as the STS request sync --
        // see LabRequestSyncService::preserveLocallyOwnedFields().
        if (trim((string) ($data['labSampleCode'] ?? '')) === '') {
            unset($vlFulldata['lab_assigned_code']);
        }
        // The CV number is the testing lab's code, and the sample's own always wins, as
        // in the STS request sync (preserveLocallyOwnedFields()): a post only fills it in.
        if (trim((string) ($data['cvNumber'] ?? '')) === '' || trim((string) ($rowData['cv_number'] ?? '')) !== '') {
            unset($vlFulldata['cv_number']);
        }

        $id = false;
        $storedSample = [];
        $staleResult = false;

        if (!empty($data['vlSampleId'])) {
            // A re-post does not undo what the lab decided. See SavedResultGuard.
            $storedSample = SavedResultGuard::lockedSample($db, 'form_vl', 'vl_sample_id', $data['vlSampleId']);
            [$vlFulldata, $staleResult] = SavedResultGuard::guard(
                $vlFulldata,
                $storedSample,
                'vl',
                $transactionId ?? null,
                $declaresResultVersion,
                $data['resultVersion'] ?? null
            );

            // Retain the outgoing result before a post that still replaces it, and only
            // then: a re-post the guard kept the result through replaces nothing.
            if (SavedResultGuard::replacesResult($vlFulldata, $storedSample)) {
                /** @var TestAttemptService $attempts */
                $attempts = ContainerRegistry::get(TestAttemptService::class);
                $attempts->archive(
                    'vl',
                    (int) $data['vlSampleId'],
                    TestAttemptService::BY_API,
                    incomingTestedAt: $vlFulldata['sample_tested_datetime'] ?? null
                );
            }
            // A signer outside the client's lab is not saved: see withSignersInScope().
            $vlFulldata = $usersService->withSignersInScope($vlFulldata, 'form_vl', 'vl_sample_id', $data['vlSampleId'], $apiUsersLab);
            // A patient saved encrypted stays encrypted.
            $vlFulldata = $general->keepPatientEncrypted($vlFulldata, $storedSample, 'form_vl');
            // The STS stores no name or ID the lab withholds, as when it is edited there.
            if ($general->isSTSInstance() && HeldBackPatient::isWithheldFromSts($storedSample, 'vl', $formId)) {
                $vlFulldata = HeldBackPatient::withoutStsEntry($vlFulldata);
            }
            $db->whereEq('vl_sample_id', $data['vlSampleId']);
            $id = $db->update('form_vl', $vlFulldata);
        }

        // Build response
        if ($id === true) {
            $sampleResponse = [
                'status' => 'success',
                'action' => $currentSampleData['action'] ?? null,
                'sampleCode' => ($currentSampleData['remoteSampleCode'] ?? null) ?: ($currentSampleData['sampleCode'] ?? null),
                'transactionId' => $transactionId,
                'uniqueId' => $uniqueId ?? $currentSampleData['uniqueId'] ?? null,
                'appSampleCode' => $data['appSampleCode'] ?? null,
            ];

            // Add duplicate warning information if present
            if ($duplicateWarning !== null && $duplicateWarning !== []) {
                $sampleResponse['warning'] = $duplicateWarning['message'];
                $sampleResponse['duplicateWarning'] = $duplicateWarning;
            }

            // Add duplicate detection info if available
            if (isset($duplicateInfo[$rootKey]) && !isset($duplicateInfo[$rootKey]['error'])) {
                $sampleResponse['duplicateInfo'] = $duplicateInfo[$rootKey];
            }

            // The version the client holds from now on, and whether its result was
            // set aside for the lab's newer one, which it should pull again.
            if ($declaresResultVersion) {
                $sampleResponse['resultVersion'] = SavedResultGuard::currentVersion($db, 'vl', $data['vlSampleId']);
                if ($staleResult) {
                    $sampleResponse['resultKept'] = true;
                }
            }

            $responseData[$rootKey] = $sampleResponse;
        } else {
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'status' => 'failed',
                'action' => 'skipped',
                'appSampleCode' => $data['appSampleCode'] ?? null,
                'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
            ];
        }
    }

    // Commit transaction after processing all records
    $db->commitTransaction();

    // For inserted samples, generate sample code
    if ($uniqueIdsForSampleCodeGeneration !== []) {
        $sampleCodeData = $testRequestsService->processSampleCodeQueue(uniqueIds: $uniqueIdsForSampleCodeGeneration, parallelProcess: true);
        if (!empty($sampleCodeData)) {
            foreach ($responseData as $rootKey => $currentSampleData) {
                $uniqueId = $currentSampleData['uniqueId'] ?? null;
                if ($uniqueId && isset($sampleCodeData[$uniqueId])) {
                    $responseData[$rootKey]['sampleCode'] = $sampleCodeData[$uniqueId]['remote_sample_code'] ?? $sampleCodeData[$uniqueId]['sample_code'] ?? null;
                }
            }
        }
    }

    // Determine overall payload status
    if ($noOfFailedRecords > 0 && $noOfFailedRecords == $dataCounter) {
        $payloadStatus = 'failed';
    } elseif ($noOfFailedRecords > 0) {
        $payloadStatus = 'partial';
    } else {
        $payloadStatus = 'success';
    }

    if (!empty($data['lab_id'])) {
        $updatedLabs[] = $data['lab_id'];
    }

    // Payload with summary
    $payload = [
        'status' => $payloadStatus,
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'data' => array_values($responseData ?? []),
        'summary' => [
            'isDuplicateCheckEnabled' => $enableDuplicateDetection ? 'yes' : 'no',
            'totalRecords' => $dataCounter,
            'successfulRecords' => $dataCounter - $noOfFailedRecords,
            'failedRecords' => $noOfFailedRecords,
        ]
    ];

    // Tells a client which of the capabilities it declared this server honoured.
    $honoured = array_keys(array_filter([
        SavedResultGuard::RESULT_VERSION => $declaresResultVersion,
        ApiService::REQUEST_FORM_FIELDS => $declaresFormFields,
    ]));
    if ($honoured !== []) {
        $payload['capabilities'] = ['supports' => $honoured];
    }

    // Additive, and only once the feature is switched on, so a client parsing this
    // response strictly sees exactly the summary it saw before.
    if ($skipUnchangedMode !== 'no') {
        $payload['summary']['unchangedRecords'] = $unchangedRecords;
    }

    // In shadow mode nothing was skipped, so the counts only reach the operator if they
    // are written down. The column tally is the actionable half: it names what keeps
    // records out of the unchanged set, which is what decides whether the ignore list
    // is right before any write is skipped on the strength of it.
    if ($skipUnchangedMode === 'shadow') {
        arsort($changedColumnTally);
        LoggerUtility::logInfo('save-request unchanged-record shadow pass', [
            'transactionId' => $transactionId,
            'testType' => 'vl',
            'totalRecords' => $dataCounter,
            'unchangedRecords' => $unchangedRecords,
            'topChangedColumns' => array_slice($changedColumnTally, 0, 15, true),
        ]);
    }

    // Add detailed duplicate information only if duplicates were detected
    if ($enableDuplicateDetection && $duplicateInfo !== []) {
        $payload['duplicateDetails'] = $duplicateInfo;
        $payload['summary']['duplicateRecords'] = [
            'blockedRecords' => $duplicateBlockedRecords,
            'warningRecords' => $duplicateWarningRecords,
            'totalDuplicatesDetected' => count($duplicateInfo),
            'duplicates' => [
                'highRisk' => $duplicateBlockedRecords,
                'mediumRisk' => $duplicateWarningRecords - array_sum(array_map(fn($info): int => isset($info['riskLevel']) && $info['riskLevel'] === 'low' ? 1 : 0, $duplicateInfo)),
                'lowRisk' => array_sum(array_map(fn($info): int => isset($info['riskLevel']) && $info['riskLevel'] === 'low' ? 1 : 0, $duplicateInfo))
            ]
        ];
    }

    http_response_code(200);
} catch (Throwable $e) {
    $db->rollbackTransaction();
    // 400 when the request body could not be read, 500 for any other failure.
    http_response_code($e instanceof SystemException && $e->getCode() === 400 ? 400 : 500);
    $payload = [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
        'data' => []
    ];
    LoggerUtility::logError($e->getMessage(), [
        'transactionId' => $transactionId,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
        'last_db_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError()
    ]);
}

$payload = JsonUtility::encodeUtf8Json($payload);

$general->addApiTracking($transactionId, $user['user_id'] ?? null, $dataCounter, 'save-request', 'vl', $_SERVER['REQUEST_URI'], $origJson, $payload, 'json', null, null, $authToken);

$general->updateResultSyncDateTime('vl', null, $updatedLabs);

echo ApiService::generateJsonResponse($payload, $request);
