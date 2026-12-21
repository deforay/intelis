<?php

use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Services\EidService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;
use App\Services\TestAttemptService;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$tableName = "form_eid";
$tableName1 = "activity_log";
$tableName2 = "log_result_updates";

// Refused before anything is written, back to this sample's result page
if (EidService::refusesResultWithoutPlatform((array) $_POST)) {
    $_SESSION['alertMsg'] = _translate("Nothing was saved. Please choose the testing platform for the result.");
    $eidSampleId = (int) ($_POST['eidSampleId'] ?? 0);
    MiscUtility::redirect($eidSampleId > 0
        ? ContainerRegistry::get(SampleAccessService::class)->url('/eid/results/eid-update-result.php', $eidSampleId)
        : '/eid/results/eid-manual-results.php');
}

try {
  // Acting as a LIS: a result can only be recorded for this install's own lab.
  // A sample already saved against another lab (referred in) keeps that lab, so
  // this never reassigns someone else's sample. No-op on STS and standalone.
  $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'eid_id', $_POST['eidSampleId'] ?? null);

  // The sample id is posted, so the save checks it again: the user's
  // facilities and, in cloud-LIS, the user's lab, as when the page opened it.
  ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('eid', (int) ($_POST['eidSampleId'] ?? 0));

  $_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true);
  $_POST['sampleTestedDateTime'] = DateUtility::isoDateFormat($_POST['sampleTestedDateTime'] ?? '', true);
  $_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);
// Which of these the form actually sent, recorded before the lines below can add
// a key -- the approved-on normalisation uses ?? '' and would create an absent
// one. A result form that does not render a field must not blank it: the PNG
// forms carry no approver, and writing NULL there erases what the request edit
// recorded. Keyed on what was posted, not on a country list.
$resultColumnsOwnedByTheForm = [
    'result_approved_by'       => 'approvedBy',
    'result_approved_datetime' => 'approvedOnDateTime',
    'lab_tech_comments'        => 'labTechCmt',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_key_exists($postKey, (array) $_POST)) {
        $resultColumnsPosted[] = $column;
    }
}

  $_POST['approvedOnDateTime'] = DateUtility::isoDateFormat($_POST['approvedOnDateTime'] ?? '', true);
  $_POST['resultDispatchedOn'] = DateUtility::isoDateFormat($_POST['resultDispatchedOn'] ?? '', true);


  if (!empty($_POST['newRejectionReason'])) {
    $rejectionReasonQuery = "SELECT rejection_reason_id
                FROM r_eid_sample_rejection_reasons
                WHERE rejection_reason_name like ?";
    $rejectionResult = $db->rawQueryOne($rejectionReasonQuery, [$_POST['newRejectionReason']]);
    if (empty($rejectionResult)) {
      $data = [
        'rejection_reason_name' => $_POST['newRejectionReason'],
        'rejection_type' => 'general',
        'rejection_reason_status' => 'active',
        'updated_datetime' => DateUtility::getCurrentDateTime()
      ];
      $id = $db->insert('r_eid_sample_rejection_reasons', $data);
      $_POST['sampleRejectionReason'] = $id;
    } else {
      $_POST['sampleRejectionReason'] = $rejectionResult['rejection_reason_id'];
    }
  }

  $testingPlatform = null;
  $instrumentId = null;
  if (isset($_POST['eidPlatform']) && trim((string) $_POST['eidPlatform']) !== '') {
    $platForm = explode("##", (string) $_POST['eidPlatform']);
    $testingPlatform = $platForm[0];
    $instrumentId = $platForm[1] ?? null;
  }

  $eidData = [
    'sample_received_at_lab_datetime' => $_POST['sampleReceivedDate'],
    'eid_number' => $_POST['eidNumber'] ?? null,
    'eid_test_platform' => $testingPlatform,
    'instrument_id' => $instrumentId,
    'import_machine_name' => $_POST['machineName'] ?? null,
    'sample_tested_datetime' => $_POST['sampleTestedDateTime'],
    'is_sample_rejected' => ($_POST['isSampleRejected'] ?? null),
    'result' => $_POST['result'] ?? null,
    'tested_by' => (isset($_POST['testedBy']) && $_POST['testedBy'] != '') ? $_POST['testedBy'] : null,
    'lab_tech_comments' => (isset($_POST['labTechCmt']) && $_POST['labTechCmt'] != '') ? $_POST['labTechCmt'] : null,
    'result_approved_by' => (isset($_POST['approvedBy']) && $_POST['approvedBy'] != '') ? $_POST['approvedBy'] : null,
    'result_approved_datetime' => (isset($_POST['approvedOnDateTime']) && $_POST['approvedOnDateTime'] != '') ? $_POST['approvedOnDateTime'] : null,
    'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? $_SESSION['userId'] : null,
    'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : null,
    'result_reviewed_by' => (isset($_POST['reviewedBy']) && $_POST['reviewedBy'] != "") ? $_POST['reviewedBy'] : null,
    'result_reviewed_datetime' => (isset($_POST['reviewedOn']) && $_POST['reviewedOn'] != "") ? $_POST['reviewedOn'] : null,
    'result_dispatched_datetime' => (isset($_POST['resultDispatchedOn']) && $_POST['resultDispatchedOn'] != "") ? $_POST['resultDispatchedOn'] : null,
    // reason_for_changing is set below as a JSON object once the previous result is known.
    'result_status' => PENDING_APPROVAL,
    'data_sync' => 0,
    'reason_for_sample_rejection' => $_POST['sampleRejectionReason'] ?? null,
    'rejection_on' => isset($_POST['rejectionDate']) ? DateUtility::isoDateFormat($_POST['rejectionDate']) : null,
    'last_modified_by' => $_SESSION['userId'],
    'result_printed_datetime' => null,
    'last_modified_datetime' => DateUtility::getCurrentDateTime()
  ];

  $db->whereEq('eid_id', (int) $_POST['eidSampleId']);
  $getPrevResult = $db->getOne('form_eid');
  // The result counts as modified when the value changed or the sample flipped
  // between rejected and not rejected -- the same rule the change history is logged on.
  $previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
  $currentState = ['result' => $_POST['result'] ?? null, 'is_sample_rejected' => $_POST['isSampleRejected'] ?? null];
  $eidData['result_modified'] = MiscUtility::resultOrRejectionChanged($previousState, $currentState) ? "yes" : "no";

  // Append the change reason (preserving prior history) whenever the result or rejection changed.
  $reasonForChanges = MiscUtility::appendResultChangeReason(
    $getPrevResult['reason_for_changing'] ?? null,
    $_SESSION['userId'] ?? $_POST['userId'] ?? null,
    $_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null,
    $previousState,
    $currentState
  );
  if ($reasonForChanges !== null) {
    $eidData['reason_for_changing'] = $reasonForChanges;
  }


  if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
    $eidData['result'] = null;
    $eidData['result_status'] = REJECTED;
  }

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
  $eidData['form_attributes'] = $db->func($formAttributes);

  // Only touch lab_assigned_code when the field was part of the submitted form,
  // so EID result forms that don't render it don't wipe the stored lab code.
  if (array_key_exists('labAssignedCode', $_POST)) {
      $eidData['lab_assigned_code'] = $_POST['labAssignedCode'];
  }

  // Retain the outgoing result before it is replaced. See TestAttemptService: editing a
  // result overwrites it just as surely as a re-test does, and nothing is written when
  // there is no prior result to keep.
  /** @var TestAttemptService $attempts */
  $attempts = ContainerRegistry::get(TestAttemptService::class);

  $db->beginTransaction();

  try {
      $attempts->archive(
          'eid',
          (int) $_POST['eidSampleId'],
          TestAttemptService::BY_RESULT_EDIT,
          $_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null,
          $eidData['sample_tested_datetime'] ?? null
      );

      // Drop every one this form did not send.
      foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
          if (!in_array($column, $resultColumnsPosted, true)) {
              unset($eidData[$column]);
          }
      }

      // Awaiting Approval needs a result. A result cleared, or a rejection undone with
      // no result entered, leaves the sample waiting for testing, and the old review and
      // approval go with it. Saved with no result otherwise, the status stays as it is.
      $isRejected = ($_POST['isSampleRejected'] ?? null) === 'yes';
      $isSts = $general->isSTSInstance();
      $accessType = $_SESSION['accessType'] ?? null;
      $waitingStatus = SampleStatusUtility::waitingStatusAfterSave(
          'eid',
          $getPrevResult,
          $eidData,
          $isRejected,
          array_key_exists('isSampleRejected', (array) $_POST),
          $isSts,
          $accessType
      );
      if ($waitingStatus !== null) {
          $eidData['result_status'] = $waitingStatus;
          $eidData = SampleStatusUtility::withoutSignoff($eidData);
      } elseif (SampleStatusUtility::leavesNoResult('eid', $getPrevResult, $eidData, $isRejected)) {
          unset($eidData['result_status']);
      }
      $eidData = SampleStatusUtility::withoutStaleRejection($eidData, $_POST);

      // A signer this session's lab may not name is not saved: see withSignersInScope().
      $eidData = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($eidData, 'form_eid', 'eid_id', (int) $_POST['eidSampleId']);
      $db->whereEq('eid_id', (int) $_POST['eidSampleId']);
      $id = $db->update($tableName, $eidData);

      $db->commitTransaction();
  } catch (Throwable $e) {
      $db->rollbackTransaction();
      throw $e;
  }

  $_SESSION['alertMsg'] = _translate("EID result updated successfully");
  //Add event log
  $eventType = 'update-eid-result';
  $action = $_SESSION['userName'] . ' updated result for the sample id ' . $_POST['sampleCode'] . ' and child id ' . $_POST['childId'];
  $resource = 'eid-result';

  $general->activityLog($eventType, $action, $resource);

  $data = [
    'user_id' => $_SESSION['userId'],
    'vl_sample_id' => $_POST['eidSampleId'],
    'test_type' => 'eid',
    'updated_datetime' => DateUtility::getCurrentDateTime()
  ];
  $db->insert($tableName2, $data);
} catch (Exception $e) {
  // A refusal, such as a sample of another lab, is shown as one, not as a failed save.
  if ($e instanceof SystemException && $e->getCode() >= 400 && $e->getCode() < 500) {
    throw $e;
  }
  LoggerUtility::logError($e->getFile() . ' : ' . $e->getLine() . ' : ' . $db->getLastError());
  LoggerUtility::logError($e->getMessage(), [
    'file' => $e->getFile(),
    'line' => $e->getLine(),
    'trace' => $e->getTraceAsString()
  ]);
}

header("Location:eid-manual-results.php");
