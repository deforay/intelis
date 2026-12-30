<?php

use Slim\Psr7\Request;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use JsonMachine\Items;
use App\Services\ApiService;
use App\Services\ApiUserScope;
use App\Services\UsersService;
use App\Utilities\ReleasedResult;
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
use App\Services\GenericTestsService;
use App\Services\TestRequestsService;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\Exception\PathNotFoundException;

session_unset(); // no need of session in json response


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var GenericTestsService $genericService */
$genericService = ContainerRegistry::get(GenericTestsService::class);

/** @var TestRequestsService $testRequestsService */
$testRequestsService = ContainerRegistry::get(TestRequestsService::class);

// Read after the try block, also when a refused request stops it early.
$transactionId = null;
$user = null;
$authToken = null;
$dataCounter = 0;

try {

    $db->beginTransaction();
    ini_set('memory_limit', -1);
    set_time_limit(0);
    ini_set('max_execution_time', 20000);

    /** @var Request $request */
    $request = AppRegistry::get('request');
    $noOfFailedRecords = 0;

    $origJson = $apiService->getJsonFromRequest($request);
    if (JsonUtility::isJSON($origJson) === false) {
        throw new SystemException("Invalid JSON Payload", 400);
    }

    // A client that declares result-version has each post checked against the
    // result it last pulled. See SavedResultGuard::isStale().
    $declaresResultVersion = SavedResultGuard::declaresResultVersion(ApiService::payloadCapabilities($origJson));
    $appVersion = null;
    try {
        $appVersion = Items::fromString($origJson, [
            'pointer' => '/appVersion',
            'decoder' => new ExtJsonDecoder(true)
        ]);


        $appVersion = _getIteratorKey($appVersion, 'appVersion');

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

    $tableName = "form_generic";
    $tableName1 = "activity_log";
    $testTableName = 'generic_test_results';

    /* For API Tracking params */
    $requestUrl = $_SERVER['HTTP_HOST'];
    $requestUrl .= $_SERVER['REQUEST_URI'];
    $authToken = ApiService::extractBearerToken($request);
    $user = $usersService->findUserByApiToken($authToken);
    // The client's own lab, to hold the signers it names to: see withSignersInScope().
    $apiUserFacilityMap = ContainerRegistry::get(\App\Services\FacilitiesService::class)->getStoredFacilityMap((string) $user['user_id']);
    $apiUsersLab = ApiUserScope::of($user, $apiUserFacilityMap)->signerLab();
    $roleUser = $usersService->getUserRole($user['user_id']);
    $recordsRequestsOnly = SavedResultGuard::recordsRequestsOnly($user);
    $responseData = [];
    $uniqueIdsForSampleCodeGeneration = [];

    $instanceId = $general->getInstanceId();
    $formId = (int) $general->getGlobalConfig('vl_form');

    /* Update form attributes */
    $transactionId = MiscUtility::generateULID();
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
    // record inside the loop, built by concatenating appSampleCode into the SQL.
    $existingSamples = $testRequestsService->mapSamplesByAppSampleCode(
        'form_generic',
        [
            'sample_id', 'unique_id', 'sample_code', 'sample_code_format', 'sample_code_key',
            'remote_sample_code', 'remote_sample_code_format', 'remote_sample_code_key',
            'result_status', 'locked', 'facility_id',
        ],
        $dataItems
    );

    if ($dataItems !== []) {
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
                'sampleTestedDateTime',
                'sampleDispatchedOn',
                'sampleReceivedDate',
            ];

            if ($formId == PNG) {
                $mandatoryFields[] = 'provinceId';
            }

            $data = MiscUtility::arrayEmptyStringsToNull($data);
            if ($recordsRequestsOnly) {
                $data = SavedResultGuard::withoutResults($data);
            }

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

            // The clinic or the lab must be the user's own (see ApiUserScope), and so must a
            // sample that is saved already under this lab and code.
            $isInScope = $general->checkApiSampleAllowed(
                $data['facilityId'] ?? null,
                $data['labId'] ?? null,
                $existingSamples[($data['labId'] ?? '') . '|' . ($data['appSampleCode'] ?? '')] ?? null,
                $apiUserFacilityMap,
                $user,
                'api/generic-tests/save-request'
            );
            if (!$isInScope && $general->isApiFacilityScopeEnforced()) {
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
            if (isset($data['implementingPartner']) && !is_numeric($data['implementingPartner'])) {
                $data['implementingPartner'] = $general->getValueByName($data['implementingPartner'], 'i_partner_name', 'r_implementation_partners', 'i_partner_id');
            }
            if (isset($data['fundingSource']) && !is_numeric($data['fundingSource'])) {
                $data['fundingSource'] = $general->getValueByName($data['fundingSource'], 'funding_source_name', 'r_funding_sources', 'funding_source_id');
            }

            $data['api'] = "yes";
            $provinceCode = (empty($data['provinceCode'])) ? null : $data['provinceCode'];
            $provinceId = (empty($data['provinceId'])) ? null : $data['provinceId'];

            $data['sampleCollectionDate'] = DateUtility::isoDateFormat($data['sampleCollectionDate'] ?? '', true);
            $data['sampleReceivedDate'] = DateUtility::isoDateFormat($data['sampleReceivedDate'] ?? '', true);
            $data['sampleReceivedHubDate'] = DateUtility::isoDateFormat($data['sampleReceivedHubDate'] ?? '', true);
            $data['sampleTestedDateTime'] = DateUtility::isoDateFormat($data['sampleTestedDateTime'] ?? '', true);
            $data['arrivalDateTime'] = DateUtility::isoDateFormat($data['arrivalDateTime'] ?? '', true);
            $data['revisedOn'] = DateUtility::isoDateFormat($data['revisedOn'] ?? '', true);
            $data['resultDispatchedOn'] = DateUtility::isoDateFormat($data['resultDispatchedOn'] ?? '', true);
            $data['sampleDispatchedOn'] = DateUtility::isoDateFormat($data['sampleDispatchedOn'] ?? '', true);
            $data['sampleDispatchedDate'] = DateUtility::isoDateFormat($data['sampleDispatchedDate'] ?? '', true);
            $data['arrivalDateTime'] = DateUtility::isoDateFormat($data['arrivalDateTime'] ?? '', true);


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
                $data['genericSampleId'] = $rowData['sample_id'];
                $currentSampleData['sampleCode'] = $rowData['sample_code'] ?? null;
                $currentSampleData['remoteSampleCode'] = $rowData['remote_sample_code'] ?? null;
                $currentSampleData['uniqueId'] = $rowData['unique_id'] ?? null;
                $currentSampleData['action'] = 'updated';

                // An earlier payload can leave a sample whose code has not been minted
                // yet -- the queue drains in batches -- and an update reads its code
                // straight off the row, so without this the response answers
                // sampleCode: null on every update until a cron happens to catch up.
                // Sending it through the same post-commit pass as this payload's
                // inserts mints it now.
                if (empty($currentSampleData['sampleCode']) && empty($currentSampleData['remoteSampleCode']) && !empty($uniqueId)) {
                    $uniqueIdsForSampleCodeGeneration[] = $uniqueId;
                }
            } else {
                $params['appSampleCode'] = $data['appSampleCode'] ?? null;
                $params['provinceCode'] = $provinceCode;
                $params['provinceId'] = $provinceId;
                $params['uniqueId'] = $uniqueId;
                $params['sampleCollectionDate'] = $data['sampleCollectionDate'];
                $params['userId'] = $user['user_id'];
                $params['accessType'] = $user['access_type'];
                $params['instanceType'] = $general->getInstanceType();
                $params['facilityId'] = $data['facilityId'] ?? null;
                $params['labId'] = $data['labId'] ?? null;

                $params['insertOperation'] = true;
                $currentSampleData = $genericService->insertSample($params, returnSampleData: true);
                $uniqueIdsForSampleCodeGeneration[] = $currentSampleData['uniqueId'] = $uniqueId;
                $currentSampleData['action'] = 'inserted';
                $data['genericSampleId'] = (int) $currentSampleData['id'];
                if ($data['genericSampleId'] == 0) {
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
                        'sample_id'          => $data['genericSampleId'],
                        'unique_id'          => $uniqueId,
                        'sample_code'        => null,
                        'remote_sample_code' => null,
                        'result_status'      => null,
                        'locked'             => 'no',
                        'facility_id'        => $data['facilityId'] ?? null,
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
            } elseif ((isset($data['isSampleRejected']) && $data['isSampleRejected'] == "no") && (!empty($data['result']))) {
                $status = PENDING_APPROVAL;
            }
            $formAttributes = [
                'applicationVersion' => $version,
                'apiTransactionId' => $transactionId,
                'mobileAppVersion' => $appVersion,
                'deviceId' => $userAttributes['deviceId'] ?? null
            ];
            $formAttributes = JsonUtility::jsonToSetString(json_encode($formAttributes), 'form_attributes');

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

            // A record without testTypeForm leaves the saved dynamic fields alone.
            $hasTestTypeForm = array_key_exists('testTypeForm', $data);
            $testTypeForm = $hasTestTypeForm
                ? JsonUtility::jsonToSetString(json_encode($data['testTypeForm']), 'test_type_form')
                : null;

            $genericData = [
                'vlsm_instance_id' => $instanceId,
                'vlsm_country_id' => $formId,
                'unique_id' => $uniqueId,
                'test_type' => empty($data['testType']) ? null : $data['testType'],
                'test_type_form' => $testTypeForm === null || $testTypeForm === '' || $testTypeForm === '0' ? null : $db->func($testTypeForm),
                'external_sample_code' => $data['externalSampleCode'] ?? $data['appSampleCode'] ?? null,
                'app_sample_code' => $data['appSampleCode'] ?? $data['externalSampleCode'] ?? null,
                'lab_assigned_code' => $data['labSampleCode'] ?? null,
                'sample_reordered' => MiscUtility::yesOrNo($data['sampleReordered'] ?? null),
                'facility_id' => empty($data['facilityId']) ? null : $data['facilityId'],
                'province_id' => empty($data['provinceId']) ? null : $data['provinceId'],
                'lab_id' => empty($data['labId']) ? null : $data['labId'],
                'implementing_partner' => empty($data['implementingPartner']) ? null : $data['implementingPartner'],
                'funding_source' => empty($data['fundingSource']) ? null : $data['fundingSource'],
                'patient_id' => empty($data['patientId']) ? null : $data['patientId'],
                'patient_first_name' => empty($data['firstName']) ? null : $data['firstName'],
                'patient_middle_name' => empty($data['middleName']) ? null : $data['middleName'],
                'patient_last_name' => empty($data['lastName']) ? null : $data['lastName'],
                'patient_dob' => empty($data['dob']) ? null : DateUtility::isoDateFormat($data['dob']),
                'patient_gender' => empty($data['patientGender']) ? null : $data['patientGender'],
                'patient_age_in_years' => empty($data['patientAge']) ? null : $data['patientAge'],
                'patient_address' => empty($data['patientAddress']) ? null : $data['patientAddress'],
                // The web form saves the plain reason id; an array keeps the older JSON shape.
                'reason_for_testing' => empty($data['reasonForTest'])
                    ? null
                    : (is_array($data['reasonForTest']) ? json_encode($data['reasonForTest']) : $data['reasonForTest']),
                'test_urgency' => empty($data['testUrgency']) ? null : $data['testUrgency'],
                'specimen_type' => empty($data['specimenType']) ? null : $data['specimenType'],
                'sample_collection_date' => $data['sampleCollectionDate'],
                'sample_dispatched_datetime' => $data['sampleDispatchedOn'],
                'result_dispatched_datetime' => $data['resultDispatchedOn'],
                'sample_tested_datetime' => $data['sampleTestedDateTime'] ?? null,
                'sample_received_at_hub_datetime' => empty($data['sampleReceivedHubDate']) ? null : $data['sampleReceivedHubDate'],
                'sample_received_at_lab_datetime' => empty($data['sampleReceivedDate']) ? null : $data['sampleReceivedDate'],
                'lab_technician' => (!empty($data['labTechnician']) && $data['labTechnician'] != '') ? $data['labTechnician'] : $user['user_id'],
                'is_sample_rejected' => empty($data['isSampleRejected']) ? null : $data['isSampleRejected'],
                'result' => empty($data['result']) ? null : $data['result'],
                'tested_by' => empty($data['testedBy']) ? null : $data['testedBy'],
                'result_reviewed_by' => empty($data['reviewedBy']) ? null : $data['reviewedBy'],
                'result_reviewed_datetime' => empty($data['reviewedOn']) ? null : DateUtility::isoDateFormat($data['reviewedOn'], true),
                'result_approved_by' => empty($data['approvedBy']) ? null : $data['approvedBy'],
                'result_approved_datetime' => empty($data['approvedOn']) ? null : DateUtility::isoDateFormat($data['approvedOn'], true),
                'lab_tech_comments' => empty($data['approverComments']) ? null : $data['approverComments'],
                'revised_by' => (isset($data['revisedBy']) && $data['revisedBy'] != "") ? $data['revisedBy'] : "",
                'revised_on' => (isset($data['revisedOn']) && $data['revisedOn'] != "") ? $data['revisedOn'] : null,
                'reason_for_test_result_changes' => $reasonForChanges ?? null,
                'rejection_on' => (!empty($data['rejectionDate']) && $data['isSampleRejected'] == 'yes') ? DateUtility::isoDateFormat($data['rejectionDate']) : null,
                'result_status' => $status,
                'data_sync' => 0,
                'reason_for_sample_rejection' => (isset($data['sampleRejectionReason']) && $data['isSampleRejected'] == 'yes') ? $data['sampleRejectionReason'] : null,
                'source_of_request' => $data['sourceOfRequest'] ?? "API",
                'form_attributes' => $formAttributes === null || $formAttributes === '' || $formAttributes === '0' ? null : $db->func($formAttributes)
            ];
            if (!$hasTestTypeForm) {
                unset($genericData['test_type_form']);
            }
            if (!empty($rowData)) {
                $genericData['last_modified_datetime'] = (empty($data['updatedOn'])) ? DateUtility::getCurrentDateTime() : DateUtility::isoDateFormat($data['updatedOn'], true);
                $genericData['last_modified_by'] = $user['user_id'];
            } else {
                $genericData['request_created_datetime'] = DateUtility::isoDateFormat($data['createdOn'] ?? date('Y-m-d'), true);
                $genericData['request_created_by'] = $user['user_id'];
            }
            // Read and locked before the tests: a post the lab's saved decision outranks
            // changes neither. See SavedResultGuard::isStalePost().
            $storedSample = empty($data['genericSampleId'])
                ? []
                : SavedResultGuard::lockedSample($db, 'form_generic', 'sample_id', $data['genericSampleId']);
            $storedTests = $storedSample === [] ? [] : SavedResultGuard::testRows($db, 'generic-tests', $data['genericSampleId']);
            $staleResult = SavedResultGuard::isStalePost(
                $declaresResultVersion,
                $storedSample,
                $data['resultVersion'] ?? null,
                $storedTests,
                'generic-tests'
            );

            // A client re-posts its whole dataset, so a test the sample already has,
            // with every field as sent, is not added again. A test that differs in any
            // field is added: that is the client's correction.
            $savedTests = empty($data['genericSampleId']) ? [] : ($db->rawQuery(
                "SELECT * FROM $testTableName WHERE generic_id = ?",
                [$data['genericSampleId']]
            ) ?: []);
            $sameValue = static function (string $column, mixed $posted, mixed $saved, bool $byDay): bool {
                if (str_ends_with($column, '_datetime') || str_ends_with($column, '_date')) {
                    $posted = (string) DateUtility::isoDateFormat((string) $posted, true);
                    $saved = (string) DateUtility::isoDateFormat((string) $saved, true);
                    $hasNoTime = str_ends_with($posted, ' 00:00:00') || str_ends_with($saved, ' 00:00:00');
                    // To the minute: the web form saves test times without seconds.
                    $length = $byDay && $hasNoTime ? 10 : 16;
                    return substr($posted, 0, $length) === substr($saved, 0, $length);
                }
                return trim((string) $posted) === trim((string) $saved);
            };
            $findSavedTest = static function (array $testData, bool $byDay) use ($sameValue, &$savedTests): ?int {
                foreach ($savedTests as $key => $savedTest) {
                    foreach ($testData as $column => $value) {
                        if (!$sameValue($column, $value, $savedTest[$column] ?? null, $byDay)) {
                            continue 2;
                        }
                    }
                    return $key;
                }
                return null;
            };
            $insertTest = static function (array $testData) use ($db, $testTableName, $findSavedTest, &$savedTests): void {
                if ($findSavedTest($testData, false) !== null) {
                    return;
                }
                // Test times used to be saved as midnight, and a client may send only the
                // day: the same day is the same test when either side has no time.
                $key = $findSavedTest($testData, true);
                if ($key === null) {
                    $testData['test_id'] = $db->insert($testTableName, $testData);
                    $savedTests[] = $testData;
                    return;
                }
                // The saved test gets the time it lacks, and never loses the one it has.
                $testedOn = (string) $testData['sample_tested_datetime'];
                if (!str_ends_with($testedOn, ' 00:00:00') && !empty($savedTests[$key]['test_id'])) {
                    $db->whereEq('test_id', $savedTests[$key]['test_id']);
                    $db->update($testTableName, [
                        'sample_tested_datetime' => $testedOn,
                        'updated_datetime' => DateUtility::getCurrentDateTime(),
                    ]);
                    $savedTests[$key]['sample_tested_datetime'] = $testedOn;
                }
            };

            $isRejected = ($data['isSampleRejected'] ?? '') === 'yes';
            if (!empty($data['genericSampleId']) && !$isRejected && !$staleResult) {
                if (!empty($data['testName'])) {
                    $finalResult = "";
                    $postedTests = [];
                    if (isset($data['subTestResult']) && !empty($data['subTestResult'])) {
                        foreach ($data['testName'] as $subTestName => $subTests) {
                            foreach ($subTests as $testKey => $testKitName) {
                                if (!empty($testKitName)) {
                                    $testData = ['generic_id' => $data['genericSampleId'], 'sub_test_name' => $subTestName, 'result_type' => $data['resultType'][$subTestName], 'test_name' => ($testKitName == 'other') ? $data['testNameOther'][$subTestName][$testKey] : $testKitName, 'facility_id' => $data['labId'] ?? null, 'sample_tested_datetime' => DateUtility::isoDateFormat($data['testDate'][$subTestName][$testKey] ?? '', true), 'testing_platform' => $data['testingPlatform'][$subTestName][$testKey] ?? null, 'kit_lot_no' => (str_contains((string) $testKitName, 'RDT')) ? $data['lotNo'][$subTestName][$testKey] : null, 'kit_expiry_date' => (str_contains((string) $testKitName, 'RDT')) ? DateUtility::isoDateFormat($data['expDate'][$subTestName][$testKey]) : null, 'result_unit' => $data['testResultUnit'][$subTestName][$testKey], 'result' => $data['testResult'][$subTestName][$testKey], 'final_result' => $data['finalResult'][$subTestName], 'final_result_unit' => $data['finalTestResultUnit'][$subTestName], 'final_result_interpretation' => $data['resultInterpretation'][$subTestName]];
                                    $postedTests[] = $testData;
                                    if (isset($data['finalResult'][$subTestName]) && !empty($data['finalResult'][$subTestName])) {
                                        $finalResult = $data['finalResult'][$subTestName];
                                    }
                                }
                            }
                        }
                    } else {
                        foreach ($data['testName'] as $testKey => $testKitName) {
                            if (!empty($data['testName'][$testKey][0])) {
                                $testData = ['generic_id' => $data['genericSampleId'] ?? null, 'sub_test_name' => null, 'result_type' => $data['resultType'][$testKey][0] ?? null, 'test_name' => ($data['testName'][$testKey][0] == 'other') ? $data['testNameOther'][$testKey][0] : $data['testName'][$testKey][0], 'facility_id' => $data['labId'] ?? null, 'sample_tested_datetime' => (isset($data['testDate'][$testKey][0]) && !empty($data['testDate'][$testKey][0])) ? DateUtility::isoDateFormat($data['testDate'][$testKey][0], true) : null, 'testing_platform' => $data['testingPlatform'][$testKey][0] ?? null, 'kit_lot_no' => (str_contains((string) $data['testName'][$testKey][0], 'RDT')) ? $data['lotNo'][$testKey][0] : null, 'kit_expiry_date' => (str_contains((string) $data['testName'][$testKey][0], 'RDT')) ? DateUtility::isoDateFormat($data['expDate'][$testKey][0]) : null, 'result_unit' => $data['testResultUnit'][$testKey][0] ?? null, 'result' => $data['testResult'][$testKey][0] ?? null];
                                foreach ($data['finalResult'] as $key => $value) {
                                    if (isset($value) && !empty($value)) {
                                        $testData['final_result'] = $value;
                                    }
                                    if (isset($data['finalTestResultUnit'][$key]) && !empty($data['finalTestResultUnit'][$key])) {
                                        $testData['final_result_unit'] = $data['finalTestResultUnit'][$key];
                                    }
                                    if (isset($data['resultInterpretation'][$key]) && !empty($data['resultInterpretation'][$key])) {
                                        $testData['final_result_interpretation'] = $data['resultInterpretation'][$key];
                                    }
                                }
                                $postedTests[] = $testData;
                                if (isset($testData['final_result']) && !empty($testData['final_result'])) {
                                    $finalResult = $testData['final_result'];
                                }
                            }
                        }
                    }
                    // Posted on the current version with the result the lab saved: the
                    // client's copy of the lab's tests, not a correction to them.
                    if (
                        !SavedResultGuard::keepsLabFields(
                            $declaresResultVersion,
                            $storedSample,
                            $finalResult,
                            $data['isSampleRejected'] ?? null
                        )
                    ) {
                        foreach ($postedTests as $testData) {
                            $insertTest($testData);
                        }
                    }
                    $genericData['result'] = $finalResult;
                    // The result came with the tests, not in "result": the status has to
                    // follow it, or the sample stays received with a result on it.
                    if ($finalResult !== '') {
                        $genericData['result_status'] = PENDING_APPROVAL;
                    }
                }
            } elseif (
                !empty($data['genericSampleId']) && $isRejected && !$staleResult
                && !SavedResultGuard::keepsLabFields($declaresResultVersion, $storedSample, $data['result'] ?? null, 'yes')
            ) {
                // A rejected sample has no tests, as on the result page.
                $db->whereEq('generic_id', $data['genericSampleId']);
                $db->delete($testTableName);
                $genericData['sample_tested_datetime'] = null;
            }
            // Never let a payload that omits the lab assigned code blank out the one
            // the testing lab already entered. A client re-posting its whole dataset
            // sends the key as null, and this is an update-only payload, so that null
            // would overwrite the lab's own code. Same rule as the STS request sync --
            // see preserveLocallyOwnedFields() in app/tasks/remote/requests-receiver.php.
            if (trim((string) ($data['labSampleCode'] ?? '')) === '') {
                unset($genericData['lab_assigned_code']);
            }

            $id = false;
            $genericData = MiscUtility::arrayEmptyStringsToNull($genericData);
            if (!empty($data['genericSampleId'])) {
                // A re-post does not undo what the lab decided. See SavedResultGuard.
                if ($recordsRequestsOnly) {
                    $genericData = SavedResultGuard::requestOnly($genericData, $storedSample, 'generic-tests');
                }
                [$genericData, $staleResult] = SavedResultGuard::guard(
                    $genericData,
                    $storedSample,
                    'generic-tests',
                    $transactionId ?? null,
                    $declaresResultVersion,
                    $data['resultVersion'] ?? null,
                    $storedTests
                );
                // A signer outside the client's lab is not saved: see withSignersInScope().
                $genericData = $usersService->withSignersInScope($genericData, 'form_generic', 'sample_id', $data['genericSampleId'], $apiUsersLab);
                // A patient saved encrypted stays encrypted.
                $genericData = $general->keepPatientEncrypted($genericData, $storedSample, 'form_generic');
                $db->whereEq('sample_id', $data['genericSampleId']);
                $id = $db->update($tableName, $genericData);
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

                // The version the client holds from now on, and whether its result was
                // set aside for the lab's newer one, which it should pull again.
                if ($declaresResultVersion) {
                    $sampleResponse += ReleasedResult::savedVersion($db, $user, 'generic-tests', $data['genericSampleId'], $staleResult);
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

    $payload = [
        'status' => $payloadStatus,
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'data' => array_values($responseData ?? [])
    ];

    // Tells a client that declared result-version that this server checked it.
    if ($declaresResultVersion) {
        $payload['capabilities'] = ['supports' => [SavedResultGuard::RESULT_VERSION]];
    }
    http_response_code(200);
    $db->commitTransaction();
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
$general->addApiTracking($transactionId, $user['user_id'] ?? null, $dataCounter, 'save-request', 'generic-tests', $_SERVER['REQUEST_URI'], $origJson, $payload, 'json', null, null, $authToken);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
