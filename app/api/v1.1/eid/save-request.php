<?php

use Slim\Psr7\Request;
use const COUNTRY\PNG;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use JsonMachine\Items;
use App\Services\ApiService;
use App\Services\EidService;
use App\Services\VlService;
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
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\Exception\PathNotFoundException;

session_unset(); // no need of session in json response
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

/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);

/** @var VlService $vlService EID shares the ART regimen list with VL */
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
    $duplicateInfo = [];

    $uniqueIdsForSampleCodeGeneration = [];

    $origJson = $apiService->getJsonFromRequest($request);
    if (JsonUtility::isJSON($origJson) === false) {
        throw new SystemException("Invalid JSON Payload", 400);
    }

    // A client that declares result-version has each post checked against the
    // result it last pulled. See SavedResultGuard::isStale().
    $capabilities = ApiService::payloadCapabilities($origJson);
    $declaresResultVersion = SavedResultGuard::declaresResultVersion($capabilities);
    // Country request form fields are written only for a client that asks. See ApiService::REQUEST_FORM_FIELDS.
    $declaresFormFields = ApiService::declares($capabilities, ApiService::REQUEST_FORM_FIELDS);
    // Attempt to extract appVersion
    try {
        $appVersion = Items::fromString($origJson, [
            'pointer' => '/appVersion',
            'decoder' => new ExtJsonDecoder(true)
        ]);

        $appVersion = _getIteratorKey($appVersion, 'appVersion');
    } catch (PathNotFoundException | Throwable) {
        // If the pointer is not found, appVersion remains null
        $appVersion = null;
    }
    try {
        $input = Items::fromString($origJson, [
            'pointer' => '/data',
            'decoder' => new ExtJsonDecoder(true)
        ]);
        if (empty($input)) {
            throw new PathNotFoundException();
        }
    } catch (PathNotFoundException | Throwable $e) {
        throw new SystemException("Invalid request", 400, $e);
    }

    $transactionId = MiscUtility::generateULID();
    $globalConfig = $general->getGlobalConfig();

    if (empty($input)) {
        throw new SystemException("Invalid request");
    }

    /* For API Tracking params */
    $requestUrl = $_SERVER['HTTP_HOST'];
    $requestUrl .= $_SERVER['REQUEST_URI'];
    $authToken = ApiService::extractBearerToken($request);
    $user = $usersService->findUserByApiToken($authToken);
    // The client's own lab, to hold the signers it names to: see withSignersInScope().
    $apiUsersLab = empty($user['testing_lab_id']) ? null : (int) $user['testing_lab_id'];
    $apiUserFacilityMap = ContainerRegistry::get(\App\Services\FacilitiesService::class)->getStoredFacilityMap((string) $user['user_id']);
    $roleUser = $usersService->getUserRole($user['user_id']);

    $instanceId = $general->getInstanceId();
    $formId = (int) $general->getGlobalConfig('vl_form');
    $childNameWidth = null;

    /* Update form attributes */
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

    $responseData = [];
    // Resolve every sample in the payload up front. This used to be one query per
    // record inside the loop, built by concatenating appSampleCode into the SQL.
    $existingSamples = $testRequestsService->mapSamplesByAppSampleCode(
        'form_eid',
        [
            'eid_id', 'unique_id', 'sample_code', 'sample_code_format', 'sample_code_key',
            'remote_sample_code', 'remote_sample_code_format', 'remote_sample_code_key',
            'result_status', 'locked',
        ],
        $dataItems
    );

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
            'childDob',
            'sampleTestedDateTime',
            'sampleDispatchedOn',
            'sampleReceivedDate',
        ];

        if ($formId == PNG) {
            $mandatoryFields[] = 'provinceId';
        }

        $data = MiscUtility::arrayEmptyStringsToNull($data);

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
        if (!$general->checkApiFacilityAllowed((int) ($data['facilityId'] ?? 0), $apiUserFacilityMap, $user, 'api/eid/save-request')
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

        if (!empty($data['provinceId']) && !is_numeric($data['provinceId'])) {
            $province = explode("##", (string) $data['provinceId']);
            if ($province !== []) {
                $data['provinceId'] = $province[0];
            }
            $data['provinceId'] = $general->getValueByName($data['provinceId'], 'geo_name', 'geographical_divisions', 'geo_id');
        }
        if (!empty($data['implementingPartner']) && !is_numeric($data['implementingPartner'])) {
            $data['implementingPartner'] = $general->getValueByName($data['implementingPartner'], 'i_partner_name', 'r_implementation_partners', 'i_partner_id');
        }
        if (!empty($data['fundingSource']) && !is_numeric($data['fundingSource'])) {
            $data['fundingSource'] = $general->getValueByName($data['fundingSource'], 'funding_source_name', 'r_funding_sources', 'funding_source_id');
        }

        $data['api'] = "yes";

        $provinceCode = (empty($data['provinceCode'])) ? null : $data['provinceCode'];
        $provinceId = (empty($data['provinceId'])) ? null : $data['provinceId'];
        $sampleCollectionDate = $data['sampleCollectionDate'] = DateUtility::isoDateFormat($data['sampleCollectionDate'], true);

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
                $uniqueId = $data['uniqueId'] = $rowData['unique_id'];
            } else {
                $uniqueId = MiscUtility::generateULID();
            }
        }
        $currentSampleData = [];
        if (!empty($rowData)) {
            $data['eidSampleId'] = $rowData['eid_id'];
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
            $params['accessType'] = $user['access_type'];
            $params['instanceType'] = $general->getInstanceType();
            $params['facilityId'] = $data['facilityId'] ?? null;
            $params['labId'] = $data['labId'] ?? null;

            $params['insertOperation'] = true;
            $currentSampleData = $eidService->insertSample($params, returnSampleData: true);
            $uniqueIdsForSampleCodeGeneration[] = $currentSampleData['uniqueId'] = $uniqueId;
            $currentSampleData['action'] = 'inserted';
            $data['eidSampleId'] = (int) $currentSampleData['id'];
            if ($data['eidSampleId'] == 0) {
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
            if (!empty($data['labId']) && !empty($data['appSampleCode'])) {
                $existingSamples[$data['labId'] . '|' . $data['appSampleCode']] = [
                    'eid_id'             => $data['eidSampleId'],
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

        $status = RECEIVED_AT_TESTING_LAB;
        if ($roleUser['access_type'] != 'testing-lab') {
            $status = RECEIVED_AT_CLINIC;
        }

        if (isset($data['isSampleRejected']) && $data['isSampleRejected'] == "yes") {
            $data['result'] = null;
            $status = REJECTED;
        } elseif (
            isset($globalConfig['eid_auto_approve_api_results']) &&
            $globalConfig['eid_auto_approve_api_results'] == "yes" &&
            (isset($data['isSampleRejected']) && $data['isSampleRejected'] == "no") &&
            (!empty($data['result']))
        ) {
            $status = ACCEPTED;
        } elseif ((isset($data['isSampleRejected']) && $data['isSampleRejected'] == "no") && (!empty($data['result']))) {
            $status = PENDING_APPROVAL;
        }

        if (isset($data['approvedOn']) && trim((string) $data['approvedOn']) !== "") {
            $data['approvedOn'] = DateUtility::isoDateFormat($data['approvedOn'], true);
        } else {
            $data['approvedOn'] = null;
        }

        //Set sample received date
        if (!empty($data['sampleReceivedDate']) && trim((string) $data['sampleReceivedDate']) !== "") {
            $data['sampleReceivedDate'] = DateUtility::isoDateFormat($data['sampleReceivedDate'], true);
        } else {
            $data['sampleReceivedDate'] = null;
        }
        if (!empty($data['sampleTestedDateTime']) && trim((string) $data['sampleTestedDateTime']) !== "") {
            $data['sampleTestedDateTime'] = DateUtility::isoDateFormat($data['sampleTestedDateTime'], true);
        } else {
            $data['sampleTestedDateTime'] = null;
        }

        if (isset($data['rapidtestDate']) && trim((string) $data['rapidtestDate']) !== "") {
            $data['rapidtestDate'] = DateUtility::isoDateFormat($data['rapidtestDate']);
        } else {
            $data['rapidtestDate'] = null;
        }

        if (isset($data['childDob']) && trim((string) $data['childDob']) !== "") {
            $data['childDob'] = DateUtility::isoDateFormat($data['childDob']);
        } else {
            $data['childDob'] = null;
        }

        if (isset($data['mothersDob']) && trim((string) $data['mothersDob']) !== "") {
            $data['mothersDob'] = DateUtility::isoDateFormat($data['mothersDob']);
        } else {
            $data['mothersDob'] = null;
        }

        if (isset($data['motherTreatmentInitiationDate']) && trim((string) $data['motherTreatmentInitiationDate']) !== "") {
            $data['motherTreatmentInitiationDate'] = DateUtility::isoDateFormat($data['motherTreatmentInitiationDate']);
        } else {
            $data['motherTreatmentInitiationDate'] = null;
        }

        if (isset($data['previousPCRTestDate']) && trim((string) $data['previousPCRTestDate']) !== "") {
            $data['previousPCRTestDate'] = DateUtility::isoDateFormat($data['previousPCRTestDate']);
        } else {
            $data['previousPCRTestDate'] = null;
        }

        if (isset($data['motherViralLoadCopiesPerMl']) && $data['motherViralLoadCopiesPerMl'] != "") {
            $motherVlResult = $data['motherViralLoadCopiesPerMl'];
        } elseif (isset($data['motherViralLoadText']) && $data['motherViralLoadText'] != "") {
            $motherVlResult = $data['motherViralLoadText'];
        } else {
            $motherVlResult = null;
        }
        if (isset($data['reviewedOn']) && trim((string) $data['reviewedOn']) !== "") {
            $data['reviewedOn'] = DateUtility::isoDateFormat($data['reviewedOn']);
        } else {
            $data['reviewedOn'] = null;
        }

        if (isset($data['resultDispatchedOn']) && trim((string) $data['resultDispatchedOn']) !== "") {
            $data['resultDispatchedOn'] = DateUtility::isoDateFormat($data['resultDispatchedOn'], true);
        } else {
            $data['resultDispatchedOn'] = null;
        }

        if (isset($data['sampleDispatchedOn']) && trim((string) $data['sampleDispatchedOn']) !== "") {
            $data['sampleDispatchedOn'] = DateUtility::isoDateFormat($data['sampleDispatchedOn'], true);
        } else {
            $data['sampleDispatchedOn'] = null;
        }

        if (!empty($data['revisedOn']) && trim((string) $data['revisedOn']) !== "") {
            $data['revisedOn'] = DateUtility::isoDateFormat($data['revisedOn'], true);
        } else {
            $data['revisedOn'] = null;
        }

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
                $allChange[] = ['usr' => $row['changed_by'], 'msg' => $row['reason'], 'dtime' => $row['change_datetime']];
            }
        }
        if ($allChange !== []) {
            $reasonForChanges = json_encode($allChange);
        }

        /* New API changes start */
        foreach (["motherTreatment", "childTreatment", "childTreatmentOther"] as $key) {
            if (!isset($data[$key])) {
                continue;
            }
            if (is_array($data[$key])) {
                $data[$key] = implode(",", $data[$key]);
            } elseif (str_contains((string) $data[$key], '##')) {
                $data[$key] = str_replace("##", ",", $data[$key]);
            }
        }
        /* New API changes end */
        $eidData = [
            'vlsm_instance_id' => $instanceId,
            'external_sample_code' => $data['externalSampleCode'] ?? $data['appSampleCode'] ?? null,
            'app_sample_code' => $data['appSampleCode'] ?? $data['externalSampleCode'] ?? null,
            'lab_assigned_code' => $data['labSampleCode'] ?? null,
            'facility_id' => $data['facilityId'] ?? null,
            'province_id' => $data['provinceId'] ?? null,
            'lab_id' => $data['labId'] ?? null,
            'implementing_partner' => $data['implementingPartner'] ?? null,
            'funding_source' => $data['fundingSource'] ?? null,
            'mother_id' => $data['mothersId'] ?? null,
            'caretaker_contact_consent' => $data['caretakerConsentForContact'] ?? null,
            'caretaker_phone_number' => $data['caretakerPhoneNumber'] ?? null,
            'caretaker_address' => $data['caretakerAddress'] ?? null,
            'mother_name' => (!empty($data['mothersName']) && $data['mothersName'] != 'undefined') ? $data['mothersName'] : null,
            'mother_dob' => $data['mothersDob'] ?? null,
            'mother_marital_status' => $data['mothersMaritalStatus'] ?? null,
            'mother_treatment' => $data['motherTreatment'] ?? null,
            'mother_treatment_other' => $data['motherTreatmentOther'] ?? null,
            'mother_treatment_initiation_date' => $data['motherTreatmentInitiationDate'] ?? null,
            'child_id' => $data['childId'] ?? null,
            'child_name' => $data['childName'] ?? null,
            'child_surname' => $data['childSurName'] ?? null,
            'child_dob' => $data['childDob'] ?? null,
            'child_gender' => $data['childGender'] ?? null,
            'health_insurance_code' => $data['healthInsuranceCode'] ?? null,
            'child_age' => $data['childAge'] ?? null,
            'child_age_in_weeks' => $data['childAgeInWeeks'] ?? null,
            'child_treatment' => $data['childTreatment'] ?? null,
            'child_treatment_other' => $data['childTreatmentOther'] ?? null,
            'mother_cd4' => $data['mothercd4'] ?? null,
            'mother_vl_result' => $motherVlResult,
            'mother_hiv_status' => $data['mothersHIVStatus'] ?? null,
            'pcr_test_performed_before' => $data['pcrTestPerformedBefore'] ?? null,
            'previous_pcr_result' => $data['prePcrTestResult'] ?? null,
            'last_pcr_date' => $data['previousPCRTestDate'] ?? null,
            'reason_for_pcr' => $data['pcrTestReason'] ?? null,
            'has_infant_stopped_breastfeeding' => $data['hasInfantStoppedBreastfeeding'] ?? null,
            'age_breastfeeding_stopped_in_months' => $data['ageBreastfeedingStopped'] ?? null,
            'choice_of_feeding' => $data['choiceOfFeeding'] ?? null,
            'is_cotrimoxazole_being_administered_to_the_infant' => $data['isCotrimoxazoleBeingAdministered'] ?? null,
            'specimen_type' => $data['specimenType'] ?? null,
            'sample_collection_date' => $sampleCollectionDate,
            'sample_dispatched_datetime' => $data['sampleDispatchedOn'],
            'result_dispatched_datetime' => $data['resultDispatchedOn'],
            'sample_requestor_phone' => $data['sampleRequestorPhone'] ?? null,
            'sample_requestor_name' => $data['sampleRequestorName'] ?? null,
            'rapid_test_performed' => $data['rapidTestPerformed'] ?? null,
            'rapid_test_date' => $data['rapidtestDate'] ?? null,
            'rapid_test_result' => $data['rapidTestResult'] ?? null,
            'lab_reception_person' => $data['labReceptionPerson'] ?? null,
            'sample_received_at_lab_datetime' => $data['sampleReceivedDate'] ?? null,
            'eid_test_platform' => $data['eidPlatform'] ?? null,
            'import_machine_name' => $data['machineName'] ?? null,
            'sample_tested_datetime' => $data['sampleTestedDateTime'] ?? null,
            'is_sample_rejected' => $data['isSampleRejected'] ?? null,
            'result' => $data['result'] ?? null,
            'tested_by' => (isset($data['testedBy']) && $data['testedBy'] != '') ? $data['testedBy'] : $user['user_id'],
            'result_approved_by' => (isset($data['approvedBy']) && $data['approvedBy'] != '') ? $data['approvedBy'] : null,
            'result_approved_datetime' => (isset($data['approvedOn']) && $data['approvedOn'] != '') ? $data['approvedOn'] : null,
            'lab_tech_comments' => empty($data['approverComments']) ? null : $data['approverComments'],
            'result_reviewed_by' => (isset($data['reviewedBy']) && $data['reviewedBy'] != "") ? $data['reviewedBy'] : null,
            'result_reviewed_datetime' => (isset($data['reviewedOn']) && $data['reviewedOn'] != "") ? $data['reviewedOn'] : null,
            'revised_by' => (isset($data['revisedBy']) && $data['revisedBy'] != "") ? $data['revisedBy'] : "",
            'revised_on' => (isset($data['revisedOn']) && $data['revisedOn'] != "") ? $data['revisedOn'] : "",
            'reason_for_changing' => $reasonForChanges ?? null,
            // 'reason_for_changing' => (!empty($data['reasonForEidResultChanges'])) ? $data['reasonForEidResultChanges'] : null,
            'result_status' => $status,
            'data_sync' => 0,
            'reason_for_sample_rejection' => $data['sampleRejectionReason'] ?? null,
            'rejection_on' => (isset($data['rejectionDate']) && $data['isSampleRejected'] == 'yes') ? DateUtility::isoDateFormat($data['rejectionDate']) : null,
            'source_of_request' => $data['sourceOfRequest'] ?? "API"
        ];

        // South Sudan's form holds the child's whole name in one field, and the app
        // posts it in two. A surname kept apart is one the form never shows, so it
        // joins the name, as VL joins a patient's names.
        // A name longer than the column stays in its parts rather than being cut short:
        // installs upgraded from before 5.2.2 hold child_name as VARCHAR(100).
        if ($formId == SOUTH_SUDAN) {
            $childNameWidth ??= (int) ($db->rawQueryOne(
                "SELECT CHARACTER_MAXIMUM_LENGTH AS width FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'form_eid' AND COLUMN_NAME = 'child_name'"
            )['width'] ?? 0);
            $childNames = array_filter(
                [trim((string) ($eidData['child_name'] ?? '')), trim((string) ($eidData['child_surname'] ?? ''))],
                static fn(string $part): bool => !in_array($part, ['', '0'], true)
            );
            $childName = implode(' ', $childNames);
            if (mb_strlen($childName) <= $childNameWidth) {
                $eidData['child_name'] = $childName === '' ? null : $childName;
                $eidData['child_surname'] = null;
            }
        }

        // Fields of the country request forms this endpoint took on later, for a client
        // that declared REQUEST_FORM_FIELDS: written only when the record carries the key.
        // Not the lab's result entry (instrument, corrective action, the test blocks):
        // SavedResultGuard does not cover those columns, so a stale re-post would undo them.
        $eidData = array_merge($eidData, !$declaresFormFields ? [] : ApiService::postedColumns($data, [
            'labTestingPoint' => ['lab_testing_point'],
            'labTestingPointOther' => ['lab_testing_point_other'],
            'previousSampleCode' => ['previous_sample_code'],
            'clinicalAssessment' => ['clinical_assessment'],
            'clinicianName' => ['clinician_name'],
            'reqClinicianPhoneNumber' => ['request_clinician_phone_number'],
            'isMotherAlive' => ['is_mother_alive'],
            'motherAgeInYears' => ['mother_age_in_years'],
            'mothersSurname' => ['mother_surname'],
            'motherRegimen' => ['mother_regimen'],
            'motherArvProtocol' => ['mother_arv_protocol'],
            'motherHivTestDate' => ['mother_hiv_test_date', 'date'],
            'motherArtStatus' => ['mother_art_status'],
            'motherMtctRisk' => ['mother_mtct_risk'],
            'startedArtDate' => ['started_art_date', 'date'],
            'modeOfDelivery' => ['mode_of_delivery'],
            'modeOfDeliveryOther' => ['mode_of_delivery_other'],
            'nextAppointmentDate' => ['next_appointment_date', 'date'],
            'noOfExposedChildren' => ['no_of_exposed_children', 'int'],
            'noOfInfectedChildren' => ['no_of_infected_children', 'int'],
            'childWeight' => ['child_weight', 'float'],
            'childAgeInDays' => ['child_age_in_days', 'int'],
            'childProphylacticArv' => ['child_prophylactic_arv'],
            'childProphylacticArvOther' => ['child_prophylactic_arv_other'],
            'childTreatmentInitiationDate' => ['child_treatment_initiation_date', 'date'],
            'isChildSymptomatic' => ['is_child_symptomatic'],
            'wasChildBreastfed' => ['was_child_breastfed'],
            'dateOfWeaning' => ['date_of_weaning', 'date'],
            'isChildOnCotrim' => ['is_child_on_cotrim'],
            'childStartedCotrimDate' => ['child_started_cotrim_date', 'date'],
            'childStartedArtDate' => ['child_started_art_date', 'date'],
            'infantEmail' => ['infant_email'],
            'infantPhone' => ['infant_phone'],
            'isInfantReceivingTreatment' => ['is_infant_receiving_treatment'],
            'specificInfantTreatment' => ['specific_infant_treatment'],
            'infantArtStatus' => ['infant_art_status'],
            'infantArtStatusOther' => ['infant_art_status_other'],
            'infantOnPMTCTProphylaxis' => ['infant_on_pmtct_prophylaxis'],
            'infantOnCTXProphylaxis' => ['infant_on_ctx_prophylaxis'],
            'testRequestDate' => ['test_request_date', 'date'],
            'eidNumber' => ['eid_number'],
            'sampleCollectionReason' => ['sample_collection_reason'],
            'isSampleRecollected' => ['is_sample_recollected'],
            'locationOfSampleCollection' => ['location_of_sample_collection'],
            'sampleDispatcherName' => ['sample_dispatcher_name'],
            'sampleDispatcherPhone' => ['sample_dispatcher_phone'],
            'pcrTestNumber' => ['pcr_test_number', 'int'],
            'reasonForRepeatPcrOther' => ['reason_for_repeat_pcr_other'],
            'pcr1TestDate' => ['pcr_1_test_date', 'date'],
            'pcr1TestResult' => ['pcr_1_test_result'],
            'pcr2TestDate' => ['pcr_2_test_date', 'date'],
            'pcr2TestResult' => ['pcr_2_test_result'],
            'pcr3TestDate' => ['pcr_3_test_date', 'date'],
            'pcr3TestResult' => ['pcr_3_test_result'],
            'serologicalTest' => ['serological_test'],
        ]));

        // Resolved like the web form's, so a regimen the dropdown does not know is
        // registered rather than stored as a value the form cannot show.
        if (!empty($eidData['mother_regimen'])) {
            $eidData['mother_regimen'] = $vlService->resolveArtRegimen($eidData['mother_regimen']);
        }

        if (!empty($rowData)) {
            $eidData['last_modified_datetime'] = (empty($data['updatedOn'])) ? DateUtility::getCurrentDateTime() : DateUtility::isoDateFormat($data['updatedOn'], true);
            $eidData['last_modified_by'] = $user['user_id'];
        } else {
            $eidData['request_created_datetime'] = DateUtility::isoDateFormat($data['createdOn'] ?? date('Y-m-d'), true);
            $eidData['request_created_by'] = $user['user_id'];
        }

        // ========================================
        // DUPLICATE DETECTION
        // ========================================
        $duplicateWarning = null;

        if ($enableDuplicateDetection) {
            $duplicateResult = $testRequestsService->handleDuplicateDetection(
                sampleData: $eidData,
                testType: 'eid',
                excludeSampleId: !empty($rowData) ? $rowData['eid_id'] : null,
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

        // Add duplicate detection info to form attributes
        if ($duplicateWarning !== null && $duplicateWarning !== []) {
            $formAttributes['duplicateWarning'] = $duplicateWarning;
        }
        if (isset($duplicateInfo[$rootKey]) && !isset($duplicateInfo[$rootKey]['error'])) {
            // Without the name and ID it searched for: the attributes are synced and are no place for them.
            $formAttributes['duplicateDetection'] = array_diff_key($duplicateInfo[$rootKey], ['searchCriteria' => true]);
        }

        // Finalize form attributes
        $formAttributesStr = JsonUtility::jsonToSetString(json_encode($formAttributes), 'form_attributes');
        $eidData['form_attributes'] = $formAttributesStr === null || $formAttributesStr === '' || $formAttributesStr === '0' ? null : $db->func($formAttributesStr);

        // Never let a payload that omits the lab assigned code blank out the one
        // the testing lab already entered. A client re-posting its whole dataset
        // sends the key as null, and this is an update-only payload, so that null
        // would overwrite the lab's own code. Same rule as the STS request sync --
        // see LabRequestSyncService::preserveLocallyOwnedFields().
        if (trim((string) ($data['labSampleCode'] ?? '')) === '') {
            unset($eidData['lab_assigned_code']);
        }

        $id = false;
        $storedSample = [];
        $staleResult = false;
        $eidData = MiscUtility::arrayEmptyStringsToNull($eidData);
        if (!empty($data['eidSampleId'])) {
            // A re-post does not undo what the lab decided. See SavedResultGuard.
            $storedSample = SavedResultGuard::lockedSample($db, 'form_eid', 'eid_id', $data['eidSampleId']);
            [$eidData, $staleResult] = SavedResultGuard::guard(
                $eidData,
                $storedSample,
                'eid',
                $transactionId ?? null,
                $declaresResultVersion,
                $data['resultVersion'] ?? null
            );
            // A signer outside the client's lab is not saved: see withSignersInScope().
            $eidData = $usersService->withSignersInScope($eidData, 'form_eid', 'eid_id', $data['eidSampleId'], $apiUsersLab);
            // A patient saved encrypted stays encrypted.
            $eidData = $general->keepPatientEncrypted($eidData, $storedSample, 'form_eid');
            $db->whereEq('eid_id', $data['eidSampleId']);
            $id = $db->update('form_eid', $eidData);
        }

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
                $sampleResponse['warning'] = $duplicateWarning['message'] ?? null;
                $sampleResponse['duplicateWarning'] = $duplicateWarning;
            }

            // Add duplicate detection info if available
            if (isset($duplicateInfo[$rootKey]) && !isset($duplicateInfo[$rootKey]['error'])) {
                $sampleResponse['duplicateInfo'] = $duplicateInfo[$rootKey];
            }

            // The version the client holds from now on, and whether its result was
            // set aside for the lab's newer one, which it should pull again.
            if ($declaresResultVersion) {
                $sampleResponse['resultVersion'] = SavedResultGuard::currentVersion($db, 'eid', $data['eidSampleId']);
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
    // we are doing this before generating sample codes as that is a separate process in itself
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

    // Add detailed duplicate information only if duplicates were detected
    if ($enableDuplicateDetection && $duplicateInfo !== []) {
        $payload['duplicateDetails'] = $duplicateInfo;
        $payload['summary']['duplicateRecords'] = [
            'blockedRecords' => $duplicateBlockedRecords,
            'warningRecords' => $duplicateWarningRecords,
            'totalDuplicatesDetected' => count($duplicateInfo)
        ];
    }
} catch (Throwable $exc) {
    $db->rollbackTransaction();
    // 400 when the request body could not be read, 500 for any other failure.
    http_response_code($exc instanceof SystemException && $exc->getCode() === 400 ? 400 : 500);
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
        'trace' => $exc->getTraceAsString()
    ]);
}
$payload = JsonUtility::encodeUtf8Json($payload);
$general->addApiTracking($transactionId, $user['user_id'] ?? null, $dataCounter, 'save-request', 'eid', $_SERVER['REQUEST_URI'], $origJson, $payload, 'json', null, null, $authToken);

$general->updateResultSyncDateTime('eid', null, $updatedLabs);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
