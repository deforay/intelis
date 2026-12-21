<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\SecurityService;
use App\Services\TestAttemptService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$formId = (int) $general->getGlobalConfig('vl_form');

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

$tableName = "form_vl";
$tableName2 = "log_result_updates";
$vl_result_category = null;
$vlResult = null;
$logVal = null;
$absDecimalVal = null;
$absVal = null;
$txtVal = null;
$finalResult = null;
try {
    // Acting as a LIS: a result can only be recorded for this install's own lab.
    // A sample already saved against another lab (referred in) keeps that lab, so
    // this never reassigns someone else's sample. No-op on STS and standalone.
    $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'vl_sample_id', $_POST['vlSampleId'] ?? null);


    // The sample id is posted, so the save checks it again: the user's
    // facilities and, in cloud-LIS, the user's lab, as when the page opened it.
    $sampleAccess->assertCanEdit('vl', (int) ($_POST['vlSampleId'] ?? 0));

    $instanceId = $general->getInstanceId();

    $testingPlatform = null;
    $instrumentId = null;
    if (isset($_POST['testingPlatform']) && trim((string) $_POST['testingPlatform']) !== '') {
        $platForm = explode("##", (string) $_POST['testingPlatform']);
        $testingPlatform = $platForm[0];
        $instrumentId = $platForm[3];
    }

    $_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true);
    $_POST['sampleReceivedAtHubOn'] = DateUtility::isoDateFormat($_POST['sampleReceivedAtHubOn'] ?? '', true);
// Which of these the form actually sent, recorded before the lines below can add
// a key -- the approved-on normalisation uses ?? '' and would create an absent
// one. A result form that does not render a field must not blank it: the PNG
// forms carry no approver, and writing NULL there erases what the request edit
// recorded. Keyed on what was posted, not on a country list.
$resultColumnsOwnedByTheForm = [
    'result_approved_by'       => 'approvedBy',
    'result_approved_datetime' => 'approvedOnDateTime',
    'lab_tech_comments'        => 'labComments',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_key_exists($postKey, (array) $_POST)) {
        $resultColumnsPosted[] = $column;
    }
}
    // The result itself is guarded the same way, but as a group: result, log, absolute and
    // category are all derived from one entry. Rejecting the sample still clears it.
    $keepSavedResult = VlService::mustKeepSavedResult((array) $_POST);

    $_POST['approvedOnDateTime'] = DateUtility::isoDateFormat($_POST['approvedOnDateTime'] ?? '', true);
    $_POST['sampleTestingDateAtLab'] = DateUtility::isoDateFormat($_POST['sampleTestingDateAtLab'] ?? '', true);
    $_POST['resultDispatchedOn'] = DateUtility::isoDateFormat($_POST['resultDispatchedOn'] ?? '', true);
    $_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);

    // PNG SPECIFIC
    $_POST['failedTestDate'] = DateUtility::isoDateFormat($_POST['failedTestDate'] ?? '', true);
    $_POST['qcDate'] = DateUtility::isoDateFormat($_POST['qcDate'] ?? '');
    $_POST['reportDate'] = DateUtility::isoDateFormat($_POST['reportDate'] ?? '');
    $_POST['clinicDate'] = DateUtility::isoDateFormat($_POST['clinicDate'] ?? '');
    // DRC SPECIFIC
    $_POST['dateOfCompletionOfViralLoad'] = DateUtility::isoDateFormat($_POST['dateOfCompletionOfViralLoad'] ?? '', true);


    if (!empty($_POST['newRejectionReason'])) {
        $rejectionReasonQuery = "SELECT rejection_reason_id
                    FROM r_vl_sample_rejection_reasons
                    WHERE rejection_reason_name like ?";
        $rejectionResult = $db->rawQueryOne($rejectionReasonQuery, [$_POST['newRejectionReason']]);
        if (empty($rejectionResult)) {
            $data = [
                'rejection_reason_name' => $_POST['newRejectionReason'],
                'rejection_type' => 'general',
                'rejection_reason_status' => 'active',
                'updated_datetime' => DateUtility::getCurrentDateTime()
            ];
            $id = $db->insert('r_vl_sample_rejection_reasons', $data);
            $_POST['rejectionReason'] = $db->getInsertId();
        } else {
            $_POST['rejectionReason'] = $rejectionResult['rejection_reason_id'];
        }
    }

    if ($formId == '5') {
        $_POST['vlResult'] = $_POST['finalViralLoadResult'] ?? $_POST['cphlVlResult'] ?? $_POST['vlResult'] ?? null;
    }

    // Let us process the result entered by the user
    $processedResults = $vlService->processViralLoadResultFromForm($_POST);

    $isRejected = $processedResults['isRejected'];
    $finalResult = $processedResults['finalResult'];
    $absDecimalVal = $processedResults['absDecimalVal'];
    $absVal = $processedResults['absVal'];
    $logVal = $processedResults['logVal'];
    $txtVal = $processedResults['txtVal'];
    $hivDetection = $processedResults['hivDetection'];
    $resultStatus = $processedResults['resultStatus'] ?? null;

    if (VlService::refusesResultWithoutPlatform((array) $_POST, $processedResults, $keepSavedResult)) {
        $_SESSION['alertMsg'] = _translate("Nothing was saved. Please choose the testing platform for the result.");
        MiscUtility::redirect($sampleAccess->url('/vl/results/update-vl-test-result.php', (int) $_POST['vlSampleId']));
    }

    // The result-change reason is appended (preserving prior history) further below, after the
    // previous row is fetched -- see appendResultChangeReason near the result_modified check.

    if (($_POST['failedTestingTech'] ?? '') != '') {
        $platForm = explode("##", (string) $_POST['failedTestingTech']);
        $_POST['failedTestingTech'] = $platForm[0];
    }


    $vlData = [
        'vlsm_instance_id' => $instanceId,
        // 'lab_id' => $_POST['labId'] ?? null,
        'vl_test_platform' => $testingPlatform ?? null,
        'instrument_id' => $instrumentId ?? null,
        'sample_received_at_hub_datetime' => $_POST['sampleReceivedAtHubOn'],
        'sample_received_at_lab_datetime' => $_POST['sampleReceivedDate'],
        'sample_tested_datetime' => $_POST['sampleTestingDateAtLab'],
        'result_dispatched_datetime' => $_POST['resultDispatchedOn'] ?? null,
        'is_sample_rejected' => $isRejected,
        'reason_for_sample_rejection' => $_POST['rejectionReason'] ?? null,
        'rejection_on' => DateUtility::isoDateFormat($_POST['rejectionDate']),
        'result_value_absolute' => $absVal ?? null,
        'result_value_absolute_decimal' => $absDecimalVal ?? null,
        'result_value_text' => $txtVal ?? null,
        //'cphl_vl_result' => $finalResult ?? null,
        'cphl_vl_result' => $_POST['cphlVlResult'] ?? null,
        'result' => $finalResult ?? null,
        'result_value_log' => $logVal ?? null,
        'result_value_hiv_detection' => $hivDetection ?? null,
        'reason_for_failure' => $_POST['reasonForFailure'] ?? null,
        'result_reviewed_by' => $_POST['reviewedBy'] ?? null,
        'result_reviewed_datetime' => $_POST['reviewedOn'] ?? null,
        'cv_number' => $_POST['cvNumber'] ?? null,
        // 'lab_assigned_code' is set below, only when the field was actually
        // submitted, so non-LIS forms (where the input isn't rendered) don't
        // wipe the existing lab code on every manual result save.
        'vl_focal_person' => $_POST['vlFocalPerson'] ?? null,
        'vl_focal_person_phone_number' => $_POST['vlFocalPersonPhoneNumber'] ?? null,
        'tested_by' => $_POST['testedBy'] ?? null,
        'result_approved_by' => $_POST['approvedBy'] ?? null,
        'result_approved_datetime' => $_POST['approvedOnDateTime'] ?? null,
        'lab_tech_comments' => $_POST['labComments'] ?? null,
        // reason_for_result_changes set below (after the previous row is fetched)
        'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? ($_SESSION['userId'] ?? $_POST['userId']) : null,
        'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : null,
        'last_modified_by' => $_SESSION['userId'] ?? $_POST['userId'],
        'last_modified_datetime' => DateUtility::getCurrentDateTime(),
        'manual_result_entry' => 'yes',
        'data_sync' => 0,
        'result_printed_datetime' => null,
        'failed_test_date' => $_POST['failedTestDate'] ?? null,
        'qc_date' => $_POST['qcDate'] ?? null,
        'clinic_date' => $_POST['clinicDate'] ?? null,
        'report_date' => $_POST['reportDate'] ?? null,
        'batch_quality' => $_POST['batchQuality'] ?? null,
        'sample_test_quality' => $_POST['testQuality'] ?? null,
        'tech_name_png' => $_POST['techName'] ?? null,
        'qc_tech_name' => $_POST['qcTechName'] ?? null,
        'qc_tech_sign' => $_POST['qcTechSign'] ?? null,
    ];


    //For PNG form
    $pngSpecificFields = [];
    if (isset($formId) && $formId == '5') {

        if (isset($_POST['failedTestingTech']) && $_POST['failedTestingTech'] != '') {
            $platForm = explode("##", (string) $_POST['failedTestingTech']);
            $_POST['failedTestingTech'] = $platForm[0];
        }


        $pngSpecificFields['art_cd_cells'] = $_POST['cdCells'];
        $pngSpecificFields['art_cd_date'] = DateUtility::isoDateFormat($_POST['cdDate'] ?? '');
        $pngSpecificFields['who_clinical_stage'] = $_POST['clinicalStage'];
        $pngSpecificFields['sample_to_transport'] = $_POST['typeOfSample'] ?? null;
        $pngSpecificFields['whole_blood_ml'] = $_POST['wholeBloodOne'] ?? null;
        $pngSpecificFields['whole_blood_vial'] = $_POST['wholeBloodTwo'] ?? null;
        $pngSpecificFields['plasma_ml'] = $_POST['plasmaOne'] ?? null;
        $pngSpecificFields['plasma_vial'] = $_POST['plasmaTwo'] ?? null;
        $pngSpecificFields['plasma_process_time'] = $_POST['processTime'] ?? null;
        $pngSpecificFields['plasma_process_tech'] = $_POST['processTech'] ?? null;
        $pngSpecificFields['sample_collected_by'] = $_POST['collectedBy'] ?? null;
        $pngSpecificFields['tech_name_png'] = $_POST['techName'] ?? null;
        $pngSpecificFields['cphl_vl_result'] = $_POST['cphlVlResult'] ?? null;
        $pngSpecificFields['batch_quality'] = $_POST['batchQuality'] ?? null;
        $pngSpecificFields['sample_test_quality'] = $_POST['testQuality'] ?? null;
        $pngSpecificFields['sample_batch_id'] = MiscUtility::rowIdOrNull($_POST['batchNo'] ?? null);
        $pngSpecificFields['failed_test_date'] = DateUtility::isoDateFormat($_POST['failedTestDate'] ?? '', true);
        $pngSpecificFields['failed_test_tech'] = $_POST['failedTestingTech'] ?? null;
        $pngSpecificFields['failed_vl_result'] = $_POST['failedvlResult'] ?? null;
        $pngSpecificFields['failed_batch_quality'] = $_POST['failedbatchQuality'] ?? null;
        $pngSpecificFields['failed_sample_test_quality'] = $_POST['failedtestQuality'] ?? null;
        $pngSpecificFields['failed_batch_id'] = $_POST['failedbatchNo'] ?? null;
        $pngSpecificFields['qc_tech_name'] = $_POST['qcTechName'] ?? null;
        $pngSpecificFields['qc_tech_sign'] = $_POST['qcTechSign'] ?? null;
        $pngSpecificFields['qc_date'] = DateUtility::isoDateFormat($_POST['qcDate'] ?? '');
        $pngSpecificFields['report_date'] = DateUtility::isoDateFormat($_POST['reportDate'] ?? '');
    }
    $vlData = array_merge($vlData, $pngSpecificFields);


    $formAttributes = [
        'applicationVersion' => $general->getAppVersion(),
        'ip_address' => $general->getClientIpAddress()
    ];

    if (isset($_POST['freezer']) && $_POST['freezer'] != "" && $_POST['freezer'] != null) {

        $freezerCheck = $general->getDataFromOneFieldAndValue('lab_storage', 'storage_id', $_POST['freezer']);

        if (empty($freezerCheck)) {
            $storageId = MiscUtility::generateULID();
            $freezerCode = $_POST['freezer'];
            $d = [
                'storage_id' => $storageId,
                'storage_code' => $freezerCode,
                'lab_id' => $_POST['labId'],
                'storage_status' => 'active'
            ];
            $db->insert('lab_storage', $d);
        } else {
            $storageId = $_POST['freezer'];
            $freezerCode = $freezerCheck['storage_code'];
        }

        $formAttributes['storage'] = [
            "storageId" => $storageId,
            "storageCode" => $freezerCode,
            "rack" => $_POST['rack'],
            "box" => $_POST['box'],
            "position" => $_POST['position'],
            "volume" => $_POST['volume']
        ];
    }

    $formAttributes = JsonUtility::jsonToSetString(json_encode($formAttributes), 'form_attributes');
    $vlData['form_attributes'] = $db->func($formAttributes);

    $db->whereEq('vl_sample_id', (int) $_POST['vlSampleId']);
    $getPrevResult = $db->getOne('form_vl');
    // The result counts as modified when the value changed or the sample flipped
    // between rejected and not rejected -- the same rule the change history is logged on.
    $previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
    $currentState = [
        'result' => $keepSavedResult ? $getPrevResult['result'] : $finalResult,
        'is_sample_rejected' => $isRejected,
    ];
    $vlData['result_modified'] = MiscUtility::resultOrRejectionChanged($previousState, $currentState) ? "yes" : "no";

    // Append the change reason (preserving prior history) whenever the result or rejection changed.
    $reasonForChanges = MiscUtility::appendResultChangeReason(
        $getPrevResult['reason_for_result_changes'] ?? null,
        $_SESSION['userId'] ?? $_POST['userId'] ?? null,
        $_POST['reasonForResultChanges'] ?? null,
        $previousState,
        $currentState
    );
    if ($reasonForChanges !== null) {
        $vlData['reason_for_result_changes'] = $reasonForChanges;
    }

    // Only touch lab_assigned_code when the field was part of the submitted
    // form. On non-LIS instances the input isn't rendered, so the key is absent
    // and we must preserve the previously stored value instead of nulling it.
    if (array_key_exists('labAssignedCode', $_POST)) {
        $vlData['lab_assigned_code'] = $_POST['labAssignedCode'];
    }


    // Only a rejection may change the status of a sample whose saved result is kept:
    // a status derived from an entry that is not being written would mark it
    // Awaiting Approval with no result on record.
    $resultStatus = VlService::resultStatusToWrite($processedResults, $keepSavedResult);

    // A result cleared, or a rejection undone with no result entered, leaves nothing
    // for the old status to describe: the sample is waiting for testing again
    // The helper always writes the receipt date, so the one it writes is the one that counts
    $receivedAtLab = $vlData['sample_received_at_lab_datetime'];
    $isSts = $general->isSTSInstance();
    $accessType = $_SESSION['accessType'] ?? null;
    $leavesWaiting = VlService::leavesSampleWaiting($_POST, $getPrevResult, $processedResults, $keepSavedResult);
    $resultStatus = $leavesWaiting
        ? SampleStatusUtility::waitingForTestingStatus($receivedAtLab, $isSts, $accessType)
        : $resultStatus;
    if ($resultStatus !== null) {
        $vlData['result_status'] = $resultStatus;
    }

    // The log and absolute columns are derived in a dozen places and nothing downstream
    // checks they can be true. Drop any that cannot before they reach the table.
    if ($keepSavedResult) {
        $vlData = VlService::withoutResultColumns($vlData);
    } else {
        $vlData = $vlService->sanitizeResultColumnsForWrite($vlData, 'update-vl-result');

        $vlData['vl_result_category'] = $vlService->getVLResultCategory(
            $vlData['result_status'] ?? null,
            $vlData['result']
        );
    }

    // Retain the outgoing result before it is replaced. Editing a result overwrites it just
    // as surely as a re-test does, and the change-reason history above only records the
    // previous value when the operator typed a reason -- leaving it blank discarded it.
    // Nothing is written when there is no prior result to keep, so first-time result entry
    // is unaffected.
    /** @var TestAttemptService $attempts */
    $attempts = ContainerRegistry::get(TestAttemptService::class);

    $db->beginTransaction();

    try {
        // A kept result is not being replaced, so there is nothing to archive
        if (!$keepSavedResult || $vlData['result_modified'] === 'yes') {
            $attempts->archive(
                'vl',
                (int) $_POST['vlSampleId'],
                TestAttemptService::BY_RESULT_EDIT,
                $_POST['reasonForResultChanges'] ?? null,
                $vlData['sample_tested_datetime'] ?? null
            );
        }

        // Drop every one this form did not send.
        foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
            if (!in_array($column, $resultColumnsPosted, true)) {
                unset($vlData[$column]);
            }
        }

        // The review and approval belonged to the result or rejection that is gone
        if ($leavesWaiting) {
            $vlData = SampleStatusUtility::withoutSignoff($vlData);
        }
        $vlData = SampleStatusUtility::withoutStaleRejection($vlData, $_POST);

        // A signer this session's lab may not name is not saved: see withSignersInScope().
        $vlData = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($vlData, 'form_vl', 'vl_sample_id', (int) $_POST['vlSampleId']);
        $db->whereEq('vl_sample_id', (int) $_POST['vlSampleId']);
        $id = $db->update($tableName, $vlData);

        $db->commitTransaction();
    } catch (Throwable $e) {
        $db->rollbackTransaction();
        throw $e;
    }

    $patientId = $_POST['artNo'] ?? '';
    if ($id === true) {
        $_SESSION['alertMsg'] = _translate("VL result updated successfully");
        //Log result updates
        $data = ['user_id' => $_SESSION['userId'], 'vl_sample_id' => $_POST['vlSampleId'], 'test_type' => 'vl', 'updated_datetime' => DateUtility::getCurrentDateTime()];
        $db->insert($tableName2, $data);

        $eventType = 'update-vl-result';
        $action = $_SESSION['userName'] . ' updated result for the sample id ' . $_POST['sampleCode'] . ' and patient id ' . $patientId;
        $resource = 'vl-result';
        $general->activityLog($eventType, $action, $resource);
    } else {
        $_SESSION['alertMsg'] = _translate("Please try again later");
    }

    MiscUtility::redirect("/vl/results/vl-test-result.php");
} catch (Throwable $exception) {
    // A refusal, such as a sample of another lab, is shown as one, not as a failed save.
    if ($exception instanceof SystemException && $exception->getCode() >= 400 && $exception->getCode() < 500) {
        throw $exception;
    }
    throw new SystemException($exception->getMessage(), 500, $exception);
}
