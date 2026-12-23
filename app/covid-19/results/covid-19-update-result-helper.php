<?php

use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\TestAttemptService;




/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

$tableName = "form_covid19";
$tableName1 = "activity_log";
$tableName2 = "log_result_updates";
$testTableName = 'covid19_tests';
// Acting as a LIS: a result can only be recorded for this install's own lab.
// A sample already saved against another lab (referred in) keeps that lab, so
// this never reassigns someone else's sample. No-op on STS and standalone.
// Read before the lab is resolved, which always sets it
$labSent = array_key_exists('labId', $_POST);
$labAsked = $_POST['labId'] ?? null;
$_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'covid19_id', $_POST['covid19SampleId'] ?? null);

// The sample id is posted, so the save checks it again: the user's
// facilities and, in cloud-LIS, the user's lab, as when the page opened it.
ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('covid19', (int) ($_POST['covid19SampleId'] ?? 0));

//Set sample received date
if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== "") {
	$sampleReceivedDate = explode(" ", (string) $_POST['sampleReceivedDate']);
	$_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($sampleReceivedDate[0]) . " " . $sampleReceivedDate[1];
} else {
	$_POST['sampleReceivedDate'] = null;
}

if (isset($_POST['sampleTestedDateTime']) && trim((string) $_POST['sampleTestedDateTime']) !== "") {
	$sampleTestedDate = explode(" ", (string) $_POST['sampleTestedDateTime']);
	$_POST['sampleTestedDateTime'] = DateUtility::isoDateFormat($sampleTestedDate[0]) . " " . $sampleTestedDate[1];
} else {
	$_POST['sampleTestedDateTime'] = null;
}

$resultSentToSource = null;

if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
	$_POST['result'] = null;
	$resultSentToSource = 'pending';
}

if (!empty($_POST['newRejectionReason'])) {
	$rejectionReasonQuery = "SELECT rejection_reason_id
					FROM r_covid19_sample_rejection_reasons
					WHERE rejection_reason_name like ?";
	$rejectionResult = $db->rawQueryOne($rejectionReasonQuery, [$_POST['newRejectionReason']]);
	if (empty($rejectionResult)) {
		$data = ['rejection_reason_name' => $_POST['newRejectionReason'], 'rejection_type' => 'general', 'rejection_reason_status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
		$id = $db->insert('r_covid19_sample_rejection_reasons', $data);
		$_POST['sampleRejectionReason'] = $id;
	} else {
		$_POST['sampleRejectionReason'] = $rejectionResult['rejection_reason_id'];
	}
}

if (!empty($_POST['result'])) {
	$resultSentToSource = 'pending';
}

$_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);
// Which of these the form actually sent, recorded before the lines below can add
// a key -- the approved-on normalisation uses ?? '' and would create an absent
// one. A result form that does not render a field must not blank it: the PNG
// forms carry no approver, and writing NULL there erases what the request edit
// recorded. Keyed on what was posted, not on a country list.
$resultColumnsOwnedByTheForm = [
    'result_approved_by'       => 'approvedBy',
    'result_approved_datetime' => 'approvedOn',
    'authorized_by'            => 'authorizedBy',
    'authorized_on'            => 'authorizedOn',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    // An authorization answer other than yes switches the authorizer's fields off, and clears them.
    $switchedOff = str_starts_with($column, 'authorized_') && ($_POST['isResultAuthorized'] ?? null) !== 'yes';
    if ($switchedOff || array_key_exists($postKey, (array) $_POST)) {
        $resultColumnsPosted[] = $column;
    }
}

$_POST['approvedOn'] = DateUtility::isoDateFormat($_POST['approvedOn'] ?? '', true);
$_POST['authorizedOn'] = DateUtility::isoDateFormat($_POST['authorizedOn'] ?? '', true);



$covid19Data = [
	'sample_received_at_lab_datetime' => $_POST['sampleReceivedDate'],
	'lab_id' => $_POST['labId'] ?? null,
	'sample_condition' => $_POST['specimenQuality'] ?? ($_POST['specimenQuality'] ?? null),
	'lab_technician' => (isset($_POST['labTechnician']) && $_POST['labTechnician'] != '') ? $_POST['labTechnician'] : null,
	'is_sample_rejected' => ($_POST['isSampleRejected'] ?? null),
	'result' => $_POST['result'] ?? null,
	'result_sent_to_source' => $resultSentToSource,
	'other_diseases' => (isset($_POST['otherDiseases']) && $_POST['result'] != 'positive') ? $_POST['otherDiseases'] : null,
	'tested_by' => $_POST['testedBy'] ?? null,
	'result_approved_by' => (isset($_POST['approvedBy']) && $_POST['approvedBy'] != '') ? $_POST['approvedBy'] : null,
	'result_approved_datetime' => (isset($_POST['approvedOn']) && $_POST['approvedOn'] != '') ? $_POST['approvedOn'] : null,
	'is_result_authorised' => $_POST['isResultAuthorized'] ?? null,
	'authorized_by' => $_POST['authorizedBy'] ?? null,
	'authorized_on' => (isset($_POST['authorizedOn']) && $_POST['authorizedOn'] != '') ? $_POST['authorizedOn'] : null,
	'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? $_SESSION['userId'] : "",
	'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : null,
	'result_reviewed_by' => (isset($_POST['reviewedBy']) && $_POST['reviewedBy'] != "") ? $_POST['reviewedBy'] : "",
	'result_reviewed_datetime' => (isset($_POST['reviewedOn']) && $_POST['reviewedOn'] != "") ? $_POST['reviewedOn'] : null,
	// reason_for_changing is set below as a JSON object once the previous result is known.
	'rejection_on' => (isset($_POST['rejectionDate']) && $_POST['isSampleRejected'] == 'yes') ? DateUtility::isoDateFormat($_POST['rejectionDate']) : null,
	'result_status' => PENDING_APPROVAL,
	'data_sync' => 0,
	'reason_for_sample_rejection' => (isset($_POST['sampleRejectionReason']) && $_POST['isSampleRejected'] == 'yes') ? $_POST['sampleRejectionReason'] : null,
	'recommended_corrective_action' => (isset($_POST['correctiveAction']) && trim((string) $_POST['correctiveAction']) !== '') ? $_POST['correctiveAction'] : null,
	'last_modified_by' => $_SESSION['userId'],
	'result_printed_datetime' => null,
	'result_dispatched_datetime' => null,
	'last_modified_datetime' => DateUtility::getCurrentDateTime()
];

$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
$getPrevResult = $db->getOne('form_covid19');
// A form without the lab field leaves the sample's lab as it is. The lab
// rules gave no lab for it, so the save would otherwise erase it.
if (!$labSent && $_POST['labId'] === null) {
	unset($covid19Data['lab_id']);
}

// A test row is done at the sample's lab: the saved one when the form
// sends no lab field
$testLab = $_POST['labId'] ?? ($labSent ? null : ($getPrevResult['lab_id'] ?? null));

// The point the form sent is for the lab it sent. When the save keeps
// another lab, such as a manifest's, the point is not that lab's.
$pointForLab = !$labSent || (int) $labAsked === (int) ($covid19Data['lab_id'] ?? 0);
if (array_key_exists('testingPoint', $_POST) && $pointForLab) {
	// Stored as the request forms store it, through the input purifier,
	// so every page reads the column the same way
	$sent = is_scalar($_POST['testingPoint']) ? (string) _sanitizeInput((string) $_POST['testingPoint']) : '';
	$covid19Data['testing_point'] = $sent === '' ? null : $sent;
} elseif ($labSent && (string) ($getPrevResult['lab_id'] ?? '') !== (string) ($covid19Data['lab_id'] ?? '')) {
	// A form without the field, or a point for a lab not saved: the saved
	// point stays, unless the sample moves to another lab, whose list
	// does not have it
	$covid19Data['testing_point'] = null;
}

// The result counts as modified when the value changed or the sample flipped
// between rejected and not rejected -- the same rule the change history is logged on.
$previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
$currentState = ['result' => $_POST['result'] ?? null, 'is_sample_rejected' => $_POST['isSampleRejected'] ?? null];
$covid19Data['result_modified'] = MiscUtility::resultOrRejectionChanged($previousState, $currentState) ? "yes" : "no";

// Retain the outgoing result before anything below mutates it. This has to run here
// rather than next to the form update, because the covid19_tests rows are deleted and
// rebuilt further down and that table carries no audit triggers -- once deleted they are
// gone. Nothing is written when there is no prior result to keep.
/** @var TestAttemptService $attempts */
$attempts = ContainerRegistry::get(TestAttemptService::class);
$attempts->archive(
	'covid19',
	(int) $_POST['covid19SampleId'],
	TestAttemptService::BY_RESULT_EDIT,
	$_POST['reasonForResultChanges'] ?? $_POST['reasonForChanging'] ?? null
);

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

if (!empty($_POST['labId'])) {
	$facility = $facilitiesService->getFacilityById($_POST['labId']);
	if (isset($facility['contact_person']) && $facility['contact_person'] != "") {
		$covid19Data['lab_manager'] = $facility['contact_person'];
	}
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
		$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
		$id = $db->delete($testTableName);
	}
}
// echo "<pre>";print_r($_POST);die;
if (isset($_POST['covid19SampleId']) && $_POST['covid19SampleId'] != '' && ($_POST['isSampleRejected'] == 'no' || $_POST['isSampleRejected'] == '')) {
	if (!empty($_POST['testName'])) {
		foreach ($_POST['testName'] as $testKey => $testName) {
			if (trim((string) $_POST['testName'][$testKey]) !== "") {
				$testPlatform = null;
				$testInstrumentId = null;
				if (isset($_POST['testingPlatform'][$testKey]) && trim((string) $_POST['testingPlatform'][$testKey]) !== '') {
					$platForm = explode("##", (string) $_POST['testingPlatform'][$testKey]);
					$testPlatform = $platForm[0];
					$testInstrumentId = $platForm[1] ?? null;
				}
				$covid19TestData = ['covid19_id' => $_POST['covid19SampleId'], 'test_name' => ($_POST['testName'][$testKey] == 'other') ? $_POST['testNameOther'][$testKey] : $_POST['testName'][$testKey], 'facility_id' => $testLab, 'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true), 'testing_platform' => $testPlatform, 'instrument_id' => $testInstrumentId, 'kit_lot_no' => (str_contains((string)$testName, 'RDT')) ? $_POST['lotNo'][$testKey] : null, 'kit_expiry_date' => (str_contains((string)$testName, 'RDT')) ? DateUtility::isoDateFormat($_POST['expDate'][$testKey]) : null, 'result' => $_POST['testResult'][$testKey]];
				if (isset($_POST['testId'][$testKey]) && $_POST['testId'][$testKey] != '') {
					// A test id from the post changes a test of this sample only.
					$db->whereEq('test_id', (int) base64_decode((string) $_POST['testId'][$testKey]));
					$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
					$db->update($testTableName, $covid19TestData);
				} else {
					$db->insert($testTableName, $covid19TestData);
				}
				$covid19Data['sample_tested_datetime'] = DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true);
				$covid19Data['covid19_test_platform'] = $testPlatform;
				$covid19Data['instrument_id'] = $testInstrumentId;
				$covid19Data['covid19_test_name'] = $_POST['testName'][$testKey];
			}
		}
	}
} else {
	$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
	$id = $db->delete($testTableName);
	$covid19Data['sample_tested_datetime'] = null;
}
/* echo "<pre>";
		  print_r($covid19Data);die; */
// Drop every one this form did not send.
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (!in_array($column, $resultColumnsPosted, true)) {
        unset($covid19Data[$column]);
    }
}

// Awaiting Approval needs a result. A result cleared, or a rejection undone with
// no result entered, leaves the sample waiting for testing, and the old review and
// approval go with it. Saved with no result otherwise, the status stays as it is.
$isRejected = ($_POST['isSampleRejected'] ?? null) === 'yes';
$isSts = $general->isSTSInstance();
$accessType = $_SESSION['accessType'] ?? null;
$waitingStatus = SampleStatusUtility::waitingStatusAfterSave(
	'covid19',
	$getPrevResult,
	$covid19Data,
	$isRejected,
	array_key_exists('isSampleRejected', (array) $_POST),
	$isSts,
	$accessType
);
if ($waitingStatus !== null) {
	$covid19Data['result_status'] = $waitingStatus;
	$covid19Data = SampleStatusUtility::withoutSignoff($covid19Data);
} elseif (SampleStatusUtility::leavesNoResult('covid19', $getPrevResult, $covid19Data, $isRejected)) {
	unset($covid19Data['result_status']);
}
$covid19Data = SampleStatusUtility::withoutStaleRejection($covid19Data, $_POST);

// A signer this session's lab may not name is not saved: see withSignersInScope().
$covid19Data = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($covid19Data, 'form_covid19', 'covid19_id', (int) $_POST['covid19SampleId']);
$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
$id = $db->update($tableName, $covid19Data);
if ($id === true) {
	$_SESSION['alertMsg'] = _translate("Covid-19 result updated successfully");
} else {
	$_SESSION['alertMsg'] = _translate("Please try again later");
}
//Add event log
$eventType = 'update-covid-19-result';
$action = $_SESSION['userName'] . ' updated result for the sample id ' . $_POST['sampleCode'];
$resource = 'covid-19-result';

$general->activityLog($eventType, $action, $resource);

$data = ['user_id' => $_SESSION['userId'], 'vl_sample_id' => $_POST['covid19SampleId'], 'test_type' => 'covid19', 'updated_datetime' => DateUtility::getCurrentDateTime()];
$db->insert($tableName2, $data);

header("Location:covid-19-manual-results.php");
