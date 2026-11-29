<?php

use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$tableName = "form_covid19";
$tableName1 = "activity_log";
$tableName2 = "log_result_updates";
$testTableName = 'covid19_tests';

try {
	// The sample id is posted, so the save checks it again: the user's
	// facilities and, in cloud-LIS, the user's lab, as when the page opened it.
	// Read as a number, as the check reads it: anything else matches no sample.
	$sampleId = is_scalar($_POST['covid19SampleId'] ?? null) ? (int) $_POST['covid19SampleId'] : 0;
	ContainerRegistry::get(SampleAccessService::class)->assertCanChange('covid19', $sampleId);
	// Acting as a LIS, the testing lab is this install's own lab, as in the other result saves.
	$_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'covid19_id', $_POST['covid19SampleId'] ?? null);

	$covid19Data = [
		'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true),
		'lab_id' => $_POST['labId'] ?? null,
		'is_sample_rejected' => $_POST['isSampleRejected'] ?? null,
		'result' => $_POST['result'] ?? null,
		'is_result_authorised' => $_POST['isResultAuthorized'] ?? null,
		'authorized_by' => $_POST['authorizedBy'] ?? null,
		'authorized_on' => DateUtility::isoDateFormat($_POST['authorizedOn'] ?? ''),
		// reason_for_changing is set below as a JSON object once the previous result is known.
		'rejection_on' => (isset($_POST['rejectionDate']) && $_POST['isSampleRejected'] == 'yes') ? DateUtility::isoDateFormat($_POST['rejectionDate']) : null,
		'result_status' => RECEIVED_AT_TESTING_LAB,
		'data_sync' => 0,
		'reason_for_sample_rejection' => (isset($_POST['sampleRejectionReason']) && $_POST['isSampleRejected'] == 'yes') ? $_POST['sampleRejectionReason'] : null,
		'last_modified_by' => $_SESSION['userId'],
		'last_modified_datetime' => DateUtility::getCurrentDateTime()
	];

	$db->whereEq('covid19_id', $sampleId);
	$getPrevResult = $db->getOne($tableName);
	// The result counts as modified when the value changed or the sample flipped
	// between rejected and not rejected -- the same rule the change history is logged on.
	$previousState = ['result' => $getPrevResult['result'] ?? null, 'result_status' => $getPrevResult['result_status'] ?? null, 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
	$currentState = ['result' => $_POST['result'] ?? null, 'is_sample_rejected' => $_POST['isSampleRejected'] ?? null];
	$covid19Data['result_modified'] = MiscUtility::resultOrRejectionChanged($previousState, $currentState) ? "yes" : "no";

	// Append the change reason (preserving prior history) whenever the result or rejection changed.
	$reasonForChanges = MiscUtility::appendResultChangeReason(
		$getPrevResult['reason_for_changing'] ?? null,
		$_SESSION['userId'] ?? $_POST['userId'] ?? null,
		$_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null,
		$previousState,
		$currentState
	);
	if ($reasonForChanges !== null) {
		$covid19Data['reason_for_changing'] = $reasonForChanges;
	}


	if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
		$covid19Data['result'] = null;
		$covid19Data['result_status'] = REJECTED;
	}
	if (isset($_POST['deletedRow']) && trim((string) $_POST['deletedRow']) !== '' && ($_POST['isSampleRejected'] == 'no' || $_POST['isSampleRejected'] == '')) {
		$deleteRows = explode(',', (string) $_POST['deletedRow']);
		foreach ($deleteRows as $delete) {
			// A test id from the post changes a test of this sample only.
			$db->whereEq('test_id', (int) base64_decode($delete));
			$db->whereEq('covid19_id', $sampleId);
			$id = $db->delete($testTableName);
		}
	}
	if (isset($_POST['covid19SampleId']) && $_POST['covid19SampleId'] != '' && ($_POST['isSampleRejected'] == 'no' || $_POST['isSampleRejected'] == '')) {
		if (!empty($_POST['testName'])) {
			foreach ($_POST['testName'] as $testKey => $testerName) {
				$covid19TestData = ['covid19_id' => $_POST['covid19SampleId'], 'test_name' => $_POST['testName'][$testKey], 'facility_id' => $_POST['labId'] ?? null, 'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true), 'result' => $_POST['testResult'][$testKey]];
				if (isset($_POST['testId'][$testKey]) && $_POST['testId'][$testKey] != '') {
					// A test id from the post changes a test of this sample only.
					$db->whereEq('test_id', (int) base64_decode((string) $_POST['testId'][$testKey]));
					$db->whereEq('covid19_id', $sampleId);
					$db->update($testTableName, $covid19TestData);
				} else {
					$db->insert($testTableName, $covid19TestData);
				}
				$covid19Data['sample_tested_datetime'] = DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true);
				$covid19Data['covid19_test_platform'] = $_POST['testingPlatform'][$testKey];
				$covid19Data['covid19_test_name'] = $_POST['testName'][$testKey];
			}
		}
	} else {
		$db->whereEq('covid19_id', $sampleId);
		$id = $db->delete($testTableName);
		$covid19Data['sample_tested_datetime'] = null;
	}
	$db->whereEq('covid19_id', $sampleId);
	$id = $db->update($tableName, $covid19Data);

	$_SESSION['alertMsg'] = "Covid-19 result updated successfully";
	//Add event log
	$eventType = 'update-covid-19-result';
	$action = $_SESSION['userName'] . ' updated a result for the Covid-19 sample no. ' . $_POST['sampleCode'];
	$resource = 'covid-19-result';

	$general->activityLog($eventType, $action, $resource);

	$data = ['user_id' => $_SESSION['userId'], 'vl_sample_id' => $_POST['covid19SampleId'], 'test_type' => 'covid19', 'updated_datetime' => DateUtility::getCurrentDateTime()];
	$db->insert($tableName2, $data);

	header("Location:update-record-confirmatory-tests.php");
} catch (Exception $e) {
	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	throw $e;
}
