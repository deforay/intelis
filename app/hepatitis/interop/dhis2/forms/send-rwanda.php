<?php

// this file is included in /hepatitis/interop/dhis2/hepatitis-send.php
use GuzzleHttp\Psr7\Response;
use App\Interop\Dhis2;
use App\Services\DatabaseService;
use App\Services\HepatitisService;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;

use const SAMPLE_STATUS\ACCEPTED;

$dhis2 = new Dhis2(DHIS2_URL, DHIS2_USER, DHIS2_PASSWORD);

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);


$syncType = 'DHIS2-Hepatitis-Send';

$query = "SELECT hep.*, fd.facility_name, fd.other_id
          FROM form_hepatitis as hep
          LEFT JOIN facility_details as fd ON hep.facility_id = fd.facility_id
          WHERE (hep.source_of_request LIKE 'dhis2' OR hep.unique_id like 'dhis2%')
          AND (hep.result_sent_to_source is null or hep.result_sent_to_source NOT LIKE 'sent')
          AND hep.result_status = " . ACCEPTED . "
          ORDER BY IFNULL(hep.result_sent_to_source, '') = 'failed',
              IF(IFNULL(hep.result_sent_to_source, '') = 'failed', RAND(), 0),
              hep.hepatitis_id
          LIMIT 100";
// Results DHIS2 has not yet refused go first. Refused ones follow in random
// order, so a batch of results DHIS2 keeps refusing cannot hold up the rest.
$formResults = $db->rawQuery($query);
$counter = 0;
$response = null;
$payload = [];

$transactionId = MiscUtility::generateULID();
$url = "/api/events";

$processingErrors = [];

// A result that could not be sent stays in the queue as 'failed' and is
// retried after the results not yet tried.
$markFailed = function (array $row, string $reason) use ($db, &$processingErrors): void {
    $processingErrors[] = "{$row['sample_code']}: $reason";
    $db->whereEq('hepatitis_id', (int) $row['hepatitis_id']);
    $db->update('form_hepatitis', ['result_sent_to_source' => 'failed']);
};

if (!$dhis2->isAuthenticated()) {
  // post() refuses to send without a login; nothing can be confirmed, so nothing is marked as sent.
    $processingErrors[] = 'Could not log in to DHIS2';
    $formResults = [];
}

$urlData = [];
$receivedCounter = 0;
foreach ($formResults as $row) {
    $receivedCounter++;
    $uniqueIdArray = explode("::", (string) $row['unique_id']);
    $trackedEntityInstance = $uniqueIdArray[1] ?? '';
    if ($trackedEntityInstance === '') {
        $markFailed($row, "no DHIS2 tracked entity in unique id");
        continue;
    }

    $programID = 'LEhPhsbgfFB';
    $orgUnit = 'HsbgfFB';
    $programStages = [
    'Screening' => 'ZBWBirHgmE6',
    'Lab Tests Request' => 'ODgOyrbLkvv',
    'Initial HBV VL' => 'KPBuhvFV5bK',
    'Initial HCV VL' => 'KPBuhvFV5bK',
    'Follow up HBV VL' => 'WAyPhFAJLdv',
    'SVR12 HCV VL' => 'qiqz1esOFKV',
    'SVR12 HCV VL - Second Line' => 'PE0MBFfqSSF',
    ];

    if (empty($row['facility_id'])) {
        $markFailed($row, 'no facility');
        continue;
    }
    $orgUnitId = $row['other_id'];

    if (!empty($row['reason_for_vl_test']) && !isset($programStages[$row['reason_for_vl_test']])) {
        $markFailed($row, "unknown reason for test '{$row['reason_for_vl_test']}'");
        continue;
    }
    $pStage = empty($row['reason_for_vl_test']) ? 'KPBuhvFV5bK' : $programStages[$row['reason_for_vl_test']];

    $urlData = [];
    $urlData[] = "trackedEntityInstance=$trackedEntityInstance";
    $urlData[] = "programStage=" . $pStage;
    $urlData[] = "paging=false";

    $existingEvents = Dhis2::eventsFromLookup($dhis2->get($url, $urlData));
    if ($existingEvents === null) {
      // A failed lookup is not "no event yet": creating one now could duplicate it.
        $markFailed($row, "DHIS2 event lookup failed");
        continue;
    }

    $eventId = null;
    $eventPayload = [];
    $eventDate = date("Y-m-d");
    $payload = [];


    $programStagesVariables = [
    'hbvResultInterpretaion' => 'rEWik190gIO',
    'hcvResultInterpretaion' => 'V3kCLddinTF',
    'sampleCollectionDate' => 'q0s6zXe4sI4',
    'sampleTestedDate' => 'GteriydwIC1',
    'labResultHcvVlCount' => 'Oem0BXNDPWL',
    'labResultHbvVlCount' => 'Di17rUJDIWZ',
    'followUpHbvVlCount' => 'LblBnouUMJE',
    'finalConfirmationHcvVlCount' => 'wVmsNyyPWT0',
    'dateHcvResultsAvailable' => 'GGLsByl8p0L',
    'dateHbvResultsAvailable' => 'AzuU2zVke8N',
    'hbvSampleId' => 'mVNtr2M5Nw3',
    'hcvSampleId' => 'z6L8rdc77DL',
    '2LsampleTestedDate' => 'V7j7aBS4Kju',
    '2LhcvResultInterpretaion' => 'RaBRk1Dw3fu',
    '2LlabResultHcvVlCount' => 'YxcAk32kPRJ'
    ];


    $dataValues = [];

    $row['sample_code'] .= empty($row['remote_sample_code']) ? '' : '/' . $row['remote_sample_code'];

    if ($row['reason_for_vl_test'] == 'Initial HBV VL') {
        if (
            !empty($row['hbv_vl_count']) &&
            in_array(strtolower((string) $row['hbv_vl_count']), $hepatitisService->suppressedArray)
        ) {
            $row['hbv_vl_count'] = 10;
        }

        $interpretaion = $hepatitisService->interpretVlCount($row['hbv_vl_count']);
        $dataValues[$programStagesVariables['labResultHbvVlCount']] = $row['hbv_vl_count'];
        $dataValues[$programStagesVariables['dateHbvResultsAvailable']] = $row['sample_tested_datetime'];
        $dataValues[$programStagesVariables['hbvSampleId']] = $row['sample_code'];
        $dataValues[$programStagesVariables['hbvResultInterpretaion']] = $interpretaion;
    } elseif ($row['reason_for_vl_test'] == 'Initial HCV VL') {
        if (
            !empty($row['hcv_vl_count']) &&
            in_array(strtolower((string) $row['hcv_vl_count']), $hepatitisService->suppressedArray)
        ) {
            $row['hcv_vl_count'] = 10;
        }

        $interpretaion = $hepatitisService->interpretVlCount($row['hcv_vl_count']);
        $dataValues[$programStagesVariables['labResultHcvVlCount']] = $row['hcv_vl_count'];
        $dataValues[$programStagesVariables['dateHcvResultsAvailable']] = $row['sample_tested_datetime'];
        $dataValues[$programStagesVariables['hcvSampleId']] = $row['sample_code'];
        $dataValues[$programStagesVariables['hcvResultInterpretaion']] = $interpretaion;
    } elseif ($row['reason_for_vl_test'] == 'Follow up HBV VL') {
        if (
            !empty($row['hbv_vl_count']) &&
            in_array(strtolower((string) $row['hbv_vl_count']), $hepatitisService->suppressedArray)
        ) {
            $row['hbv_vl_count'] = 10;
        }

        $interpretaion = $hepatitisService->interpretVlCount($row['hbv_vl_count']);

        $dataValues[$programStagesVariables['followUpHbvVlCount']] = $row['hbv_vl_count'];
        $dataValues[$programStagesVariables['dateHbvResultsAvailable']] = $row['sample_tested_datetime'];
        $dataValues[$programStagesVariables['hbvSampleId']] = $row['sample_code'];
        $dataValues[$programStagesVariables['hbvResultInterpretaion']] = $interpretaion;
    } elseif ($row['reason_for_vl_test'] == 'SVR12 HCV VL') {
        $interpretaion = "";
        if (
            !empty($row['hcv_vl_count']) &&
            in_array(strtolower((string) $row['hcv_vl_count']), $hepatitisService->suppressedArray)
        ) {
            $row['hcv_vl_count'] = 10;
        }

        $interpretaion = $hepatitisService->interpretVlCount($row['hcv_vl_count']);
        $dataValues[$programStagesVariables['finalConfirmationHcvVlCount']] = $row['hcv_vl_count'];
        $dataValues[$programStagesVariables['hcvResultInterpretaion']] = $interpretaion;
        $dataValues[$programStagesVariables['sampleCollectionDate']] = $row['sample_collection_date'];
        $dataValues[$programStagesVariables['sampleTestedDate']] = $row['sample_tested_datetime'];
        $dataValues[$programStagesVariables['dateHcvResultsAvailable']] = $row['sample_tested_datetime'];
        $dataValues[$programStagesVariables['hcvSampleId']] = $row['sample_code'];
    } elseif ($row['reason_for_vl_test'] == 'SVR12 HCV VL - Second Line') {
        $interpretaion = "";
        $programID = 'LQUdgfzYQCt';
        if (
            !empty($row['hcv_vl_count']) &&
            in_array(strtolower((string) $row['hcv_vl_count']), $hepatitisService->suppressedArray)
        ) {
            $row['hcv_vl_count'] = 10;
        }

        $interpretaion = $hepatitisService->interpretVlCount($row['hcv_vl_count']);
        $dataValues[$programStagesVariables['2LlabResultHcvVlCount']] = $row['hcv_vl_count'];
        $dataValues[$programStagesVariables['2LhcvResultInterpretaion']] = $interpretaion;
        $dataValues[$programStagesVariables['2LsampleTestedDate']] = $row['sample_tested_datetime'];
    }

    if ($dataValues === []) {
      // Nothing to send, so nothing DHIS2 could confirm.
        $markFailed($row, "no result values to send");
        continue;
    }

  // The row is marked as sent only when DHIS2 confirms every event it was sent.
    $accepted = true;
    if ($existingEvents === []) {
        $idGeneratorApi = $dhis2->get("/api/system/id?limit=1");
        $idGeneratorApi = !$idGeneratorApi instanceof Response ? "" : (string) $idGeneratorApi->getBody();
        $idResponse = json_decode($idGeneratorApi, true);
        $eventId = $idResponse['codes'][0] ?? null;

        $eventPayload = [
        "eventDate" => $eventDate,
        "program" => $programID,
        "orgUnit" => $orgUnitId,
        "programStage" => $pStage,
        "status" => "COMPLETED",
        "trackedEntityInstance" => $trackedEntityInstance,
        "dataValues" => []
        ];
        if (!empty($eventId)) {
          // Without a reserved id DHIS2 assigns one itself.
            $eventPayload = ["event" => $eventId] + $eventPayload;
        }
        $payload = $dhis2->addDataValuesToEventPayload($eventPayload, $dataValues);
        $postResponse = $dhis2->post("/api/33/events/", $payload);
        $accepted = Dhis2::eventImportSucceeded($postResponse);
        $response = !$postResponse instanceof Response ? null : (string) $postResponse->getBody();
    } else {
        $urlParams = [
        "mergeMode=REPLACE",
        "strategy=UPDATE",
        "importStrategy=CREATE_AND_UPDATE",
        ];
        foreach ($existingEvents as $eventPayload) {
            $payload = $dhis2->addDataValuesToEventPayload($eventPayload, $dataValues);
            $postResponse = $dhis2->post("/api/33/events/", $payload, $urlParams);
            $accepted = Dhis2::eventImportSucceeded($postResponse) && $accepted;
            $response = !$postResponse instanceof Response ? null : (string) $postResponse->getBody();
        }
    }

    if (!$accepted) {
        $markFailed($row, "DHIS2 did not accept the result");
        continue;
    }

    $updateData = [
    'result_sent_to_source' => 'sent',
    'result_dispatched_datetime' => DateUtility::getCurrentDateTime(),
    'result_sent_to_source_datetime' => DateUtility::getCurrentDateTime()
    ];
    $db->whereEq('hepatitis_id', (int) $row['hepatitis_id']);
    $db->update('form_hepatitis', $updateData);
    $counter++;

    if ($db->getLastErrno() > 0) {
        $processingErrors[] = $db->getLastError();
    }
}


$general->addApiTracking(
    $transactionId,
    'intelis-system',
    $counter,
    $syncType,
    'hepatitis',
    $dhis2->getCurrentRequestUrl(),
    $payload,
    $response,
    'json'
);

echo json_encode([
  'transactionId' => $transactionId,
  'tried' => $receivedCounter,
  'processed' => $counter,
  'errors' => $processingErrors
]);
