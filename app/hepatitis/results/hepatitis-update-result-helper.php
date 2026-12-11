<?php

use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\TestAttemptService;




/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$tableName = "form_hepatitis";
$tableName1 = "activity_log";
$tableName2 = "log_result_updates";
$testTableName = 'hepatitis_tests';

$resultSentToSource = null;

try {
	// Acting as a LIS: a result can only be recorded for this install's own lab.
	// A sample already saved against another lab (referred in) keeps that lab, so
	// this never reassigns someone else's sample. No-op on STS and standalone.
	$_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'hepatitis_id', $_POST['hepatitisSampleId'] ?? null);

	// The sample id is posted, so the save checks it again: the user's
	// facilities and, in cloud-LIS, the user's lab, as when the page opened it.
	ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('hepatitis', (int) ($_POST['hepatitisSampleId'] ?? 0));

	//Set sample received date

	$resultSentToSource = 'pending';

	if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
     $_POST['hcvCount'] = $_POST['hbvCount'] = null;
     $resultSentToSource = 'pending';
 } elseif (empty($_POST['hcvCount']) && empty($_POST['hbvCount'])) {
     $resultSentToSource = null;
 }

	$testingPlatform = null;
	$instrumentId = null;
	if (isset($_POST['hepatitisPlatform']) && trim((string) $_POST['hepatitisPlatform']) !== '') {
		$platForm = explode("##", (string) $_POST['hepatitisPlatform']);
		$testingPlatform = $platForm[0];
		$instrumentId = $platForm[1] ?? null;
	}

	$hepatitisData = [
		'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true),
		'lab_id' => $_POST['labId'] ?? null,
		'sample_condition' => $_POST['sampleCondition'] ?? ($_POST['specimenQuality'] ?? null),
		'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['sampleTestedDateTime'] ?? '', true),
		'vl_testing_site' => $_POST['vlTestingSite'] ?? null,
		'is_sample_rejected' => ($_POST['isSampleRejected'] ?? null),
		'result' => $_POST['result'] ?? null,
		'hcv_vl_count' => $_POST['hcvCount'] ?? null,
		'hbv_vl_count' => $_POST['hbvCount'] ?? null,
		'hepatitis_test_platform' => $testingPlatform,
		'instrument_id' => $instrumentId,
		'import_machine_name' => $_POST['machineName'] ?? null,
		'is_result_authorised' => $_POST['isResultAuthorized'] ?? null,
		'result_reviewed_by' => (isset($_POST['reviewedBy']) && $_POST['reviewedBy'] != "") ? $_POST['reviewedBy'] : null,
		'result_reviewed_datetime' => DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true),
		'authorized_by' => $_POST['authorizedBy'] ?? null,
		'authorized_on' => isset($_POST['authorizedOn']) ? DateUtility::isoDateFormat($_POST['authorizedOn']) : null,
		'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? $_SESSION['userId'] : null,
		'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : null,
		'result_status' => PENDING_APPROVAL,
		'result_sent_to_source' => $resultSentToSource,
		'data_sync' => 0,
		'last_modified_by' => $_SESSION['userId'],
		'last_modified_datetime' => DateUtility::getCurrentDateTime(),
		'result_printed_datetime' => null,
		'result_dispatched_datetime' => null,
		'reason_for_vl_test' => $_POST['reasonVlTest'] ?? null,
	];

	$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
	$getPrevResult = $db->getOne('form_hepatitis');
	// The result counts as modified when the value changed or the sample flipped
	// between rejected and not rejected -- the same rule the change history is logged on.
	$previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
	$currentState = ['result' => $_POST['result'] ?? null, 'is_sample_rejected' => $_POST['isSampleRejected'] ?? null];
	$hepatitisData['result_modified'] = MiscUtility::resultOrRejectionChanged($previousState, $currentState) ? "yes" : "no";

	// Append the change reason (preserving prior history) whenever the result or rejection changed.
	$reasonForChanges = MiscUtility::appendResultChangeReason(
		$getPrevResult['reason_for_changing'] ?? null,
		$_SESSION['userId'] ?? $_POST['userId'] ?? null,
		$_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null,
		$previousState,
		$currentState
	);
	if ($reasonForChanges !== null) {
		$hepatitisData['reason_for_changing'] = $reasonForChanges;
	}

	// Retain the outgoing result before it is replaced. See TestAttemptService: editing a
	// result overwrites it just as surely as a re-test does, and nothing is written when
	// there is no prior result to keep.
	/** @var TestAttemptService $attempts */
	$attempts = ContainerRegistry::get(TestAttemptService::class);

	$db->beginTransaction();

	try {
		$attempts->archive(
			'hepatitis',
			(int) $_POST['hepatitisSampleId'],
			TestAttemptService::BY_RESULT_EDIT,
			$_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null,
			$hepatitisData['sample_tested_datetime'] ?? null
		);

		// A rejection used to be saved as Awaiting Approval, with no reason or date.
		// Awaiting Approval needs a result: a result cleared, or a rejection undone with
		// no result entered, leaves the sample waiting for testing, and the old review
		// and approval go with it. Saved with no result otherwise, the status stays.
		$isRejected = ($_POST['isSampleRejected'] ?? null) === 'yes';
		if ($isRejected) {
			$hepatitisData['result'] = null;
			$hepatitisData['result_status'] = REJECTED;
			$hepatitisData['reason_for_sample_rejection'] = $_POST['sampleRejectionReason'] ?? null;
			$hepatitisData['rejection_on'] = DateUtility::isoDateFormat($_POST['rejectionDate'] ?? '');
		}
		$isSts = $general->isSTSInstance();
		$accessType = $_SESSION['accessType'] ?? null;
		$waitingStatus = SampleStatusUtility::waitingStatusAfterSave(
			'hepatitis',
			$getPrevResult,
			$hepatitisData,
			$isRejected,
			array_key_exists('isSampleRejected', (array) $_POST),
			$isSts,
			$accessType
		);
		if ($waitingStatus !== null) {
			$hepatitisData['result_status'] = $waitingStatus;
			$hepatitisData = SampleStatusUtility::withoutSignoff($hepatitisData);
		} elseif (SampleStatusUtility::leavesNoResult('hepatitis', $getPrevResult, $hepatitisData, $isRejected)) {
			unset($hepatitisData['result_status']);
		}
		$hepatitisData = SampleStatusUtility::withoutStaleRejection($hepatitisData, $_POST);

		$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
		$id = $db->update($tableName, $hepatitisData);

		$db->commitTransaction();
	} catch (Throwable $e) {
		$db->rollbackTransaction();
		throw $e;
	}
	error_log($db->getLastError() . PHP_EOL);
	if ($id === true) {
		$_SESSION['alertMsg'] = _translate("Hepatitis result updated successfully");
	} else {
		$_SESSION['alertMsg'] = _translate("Please try again later");
	}
	//Add event log
	$eventType = 'update-hepatitis-result';
	$action = $_SESSION['userName'] . ' updated a result for the hepatitis sample no. ' . $_POST['sampleCode'];
	$resource = 'hepatitis-result';

	$general->activityLog($eventType, $action, $resource);

	header("Location:hepatitis-manual-results.php");
} catch (Exception $e) {
	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	throw $e;
}
