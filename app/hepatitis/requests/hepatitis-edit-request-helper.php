<?php

use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;
use App\Services\SampleAccessService;
use App\Utilities\PostedFieldUtility;
use App\Utilities\SampleStatusUtility;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

// Which result fields this form actually sent. Taken before anything below can add
// a key, so an absent field cannot look present. Writing a result column the form
// never rendered blanks whatever was already there -- the defect fixed for Custom
// Tests in b20503799 and for TB in 2a7c80af3. Keyed on what was posted rather than
// on a country list, so a new form gets this right without anyone remembering.
$resultColumnsOwnedByTheForm = [
    'sample_tested_datetime'   => 'sampleTestedDateTime',
    'result'                   => 'result',
    'hcv_vl_count'             => 'hcvCount',
    'hbv_vl_count'             => 'hbvCount',
    'result_reviewed_by'       => 'reviewedBy',
    'result_reviewed_datetime' => 'reviewedOn',
    // The rest of the lab section, which a clinic user does not see
    // An answer can switch a field off. The section is there when the rejection question is
    'result_modified' => ['result', 'isSampleRejected'],
    'is_result_authorised' => ['isResultAuthorized', 'isSampleRejected'],
    'sample_received_at_lab_datetime' => 'sampleReceivedDate',
    'hepatitis_test_platform' => 'hepatitisPlatform',
    'instrument_id' => 'hepatitisPlatform',
    'import_machine_name' => 'machineName',
    'reason_for_vl_test' => 'reasonVlTest',
    'vl_testing_site' => 'vlTestingSite',
    'authorized_by' => ['authorizedBy', 'isSampleRejected'],
    'authorized_on' => ['authorizedOn', 'isSampleRejected'],
    'lab_technician' => 'labTechnician',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_intersect((array) $postKey, array_keys((array) $_POST)) !== []) {
        $resultColumnsPosted[] = $column;
    }
}

$tableName = "form_hepatitis";
$tableName1 = "activity_log";

try {
	// Acting as a LIS: the Testing Lab is this install's own lab, not a free
	// choice. The forms already constrain the dropdown, but AJAX endpoints
	// bypass ACL, so the rule only holds if it holds here. No-op on STS and
	// standalone installs, and on any LIS session with no resolved lab.
	$_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'hepatitis_id', $_POST['hepatitisSampleId'] ?? null);

	// The sample id is posted, so the save checks it again: the user's
	// facilities and, in cloud-LIS, the user's lab, as when the page opened it.
	ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('hepatitis', (int) ($_POST['hepatitisSampleId'] ?? 0));
	if (!empty($_POST['facilityId'])) {
		$general->assertFacilityAllowed((int) $_POST['facilityId']);
	}

	$instanceId = '';
	if (isset($_SESSION['instanceId'])) {
		$instanceId = $_SESSION['instanceId'];
	}

	if (isset($_POST['sampleCollectionDate']) && trim((string) $_POST['sampleCollectionDate']) !== "") {
		$sampleCollectionDate = explode(" ", (string) $_POST['sampleCollectionDate']);
		$_POST['sampleCollectionDate'] = DateUtility::isoDateFormat($sampleCollectionDate[0]) . " " . $sampleCollectionDate[1];
	} else {
		$_POST['sampleCollectionDate'] = null;
	}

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


	if (isset($_POST['arrivalDateTime']) && trim((string) $_POST['arrivalDateTime']) !== "") {
		$arrivalDate = explode(" ", (string) $_POST['arrivalDateTime']);
		$_POST['arrivalDateTime'] = DateUtility::isoDateFormat($arrivalDate[0]) . " " . $arrivalDate[1];
	} else {
		$_POST['arrivalDateTime'] = null;
	}


	if ($general->isSTSInstance()) {
		$sampleCode = 'remote_sample_code';
		$sampleCodeKey = 'remote_sample_code_key';
	} else {
		$sampleCode = 'sample_code';
		$sampleCodeKey = 'sample_code_key';
	}

	if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') {
		$status = RECEIVED_AT_CLINIC;
	}

	if (!empty($_POST['oldStatus'])) {
		$status = $_POST['oldStatus'];
	}

	if ($general->isLISInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$status = RECEIVED_AT_TESTING_LAB;
	}

	// Not posted by a form that does not ask; read once, without a warning
	$rejectionAnswer = $_POST['isSampleRejected'] ?? '';
	if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
		$_POST['result'] = null;
		$status = REJECTED;
	}


	if ($general->isSTSInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$_POST['status'] = RECEIVED_AT_CLINIC;
	} elseif ($general->isLISInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$_POST['status'] = RECEIVED_AT_TESTING_LAB;
	}
	if (isset($_POST['status']) && $_POST['status'] == '') {
		$_POST['status'] = $_POST['oldStatus'];
	}
	$resultSentToSource = 'pending';

	if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
		$_POST['hcvCount'] = null;
		$_POST['hbvCount'] = null;
		$resultSentToSource = 'pending';
	} elseif (empty($_POST['hcvCount']) && empty($_POST['hbvCount'])) {
		$resultSentToSource = null;
	}

	$_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);
	$_POST['approvedOn'] = DateUtility::isoDateFormat($_POST['approvedOn'] ?? '', true);

	$testingPlatform = null;
	$instrumentId = null;
	if (isset($_POST['hepatitisPlatform']) && trim((string) $_POST['hepatitisPlatform']) !== '') {
		$platForm = explode("##", (string) $_POST['hepatitisPlatform']);
		$testingPlatform = $platForm[0];
		$instrumentId = $platForm[1];
	}

	//Update patient Information in Patients Table
	//$systemPatientCode = $patientsService->savePatient($_POST, 'form_hepatitis');


	$hepatitisData = [
		'external_sample_code' => $_POST['externalSampleCode'] ?? null,
		'hepatitis_test_type' => $_POST['hepatitisTestType'] ?? 'hcv',
		'facility_id' => $_POST['facilityId'] ?? null,
		'test_number' => $_POST['testNumber'] ?? null,
		'province_id' => $_POST['provinceId'] ?? null,
		'lab_id' => $_POST['labId'] ?? null,
		//'system_patient_code' => $systemPatientCode,
		'implementing_partner' => $_POST['implementingPartner'] ?? null,
		'funding_source' => $_POST['fundingSource'] ?? null,
		'patient_id' => $_POST['patientId'] ?? null,
		'patient_name' => $_POST['firstName'] ?? null,
		'patient_surname' => $_POST['lastName'] ?? null,
		'patient_dob' => isset($_POST['dob']) ? DateUtility::isoDateFormat($_POST['dob']) : null,
		'patient_gender' => $_POST['patientGender'] ?? null,
		'patient_age' => $_POST['patientAge'] ?? null,
		'patient_marital_status' => $_POST['maritalStatus'] ?? null,
		'patient_insurance' => $_POST['insurance'] ?? null,
		'patient_phone_number' => $_POST['patientPhoneNumber'] ?? null,
		'patient_address' => $_POST['patientAddress'] ?? null,
		'patient_province' => $_POST['patientProvince'] ?? null,
		'patient_district' => $_POST['patientDistrict'] ?? null,
		'patient_city' => $_POST['patientCity'] ?? null,
		'patient_occupation' => $_POST['patientOccupation'] ?? null,
		'patient_nationality' => $_POST['patientNationality'] ?? null,
		'hbv_vaccination' => $_POST['HbvVaccination'] ?? null,
		'is_sample_collected' => $_POST['isSampleCollected'] ?? null,
		'type_of_test_requested' => $_POST['testTypeRequested'] ?? null,
		'reason_for_vl_test' => $_POST['reasonVlTest'] ?? null,
		'specimen_type' => $_POST['specimenType'] ?? null,
		'sample_collection_date' => $_POST['sampleCollectionDate'] ?? null,
		'sample_received_at_lab_datetime' => $_POST['sampleReceivedDate'] ?? null,
		'sample_tested_datetime' => $_POST['sampleTestedDateTime'] ?? null,
		'vl_testing_site' => $_POST['vlTestingSite'] ?? null,
		'sample_condition' => $_POST['sampleCondition'] ?? ($_POST['specimenQuality'] ?? null),
		'is_sample_rejected' => ($_POST['isSampleRejected'] ?? null),
		'hbsag_result' => $_POST['HBsAg'] ?? null,
		'anti_hcv_result' => $_POST['antiHcv'] ?? null,
		'result' => $_POST['result'] ?? null,
		'hcv_vl_count' => $_POST['hcvCount'] ?? null,
		'hbv_vl_count' => $_POST['hbvCount'] ?? null,
		'hepatitis_test_platform' => $testingPlatform ?? null,
		'instrument_id' => $instrumentId ?? null,
		'import_machine_name' => $_POST['machineName'] ?? null,
		'is_result_authorised' => $_POST['isResultAuthorized'] ?? null,
		'result_reviewed_by' => (isset($_POST['reviewedBy']) && $_POST['reviewedBy'] != "") ? $_POST['reviewedBy'] : null,
		'result_reviewed_datetime' => (isset($_POST['reviewedOn']) && $_POST['reviewedOn'] != "") ? $_POST['reviewedOn'] : null,
		'authorized_by' => $_POST['authorizedBy'] ?? null,
		'authorized_on' => isset($_POST['authorizedOn']) ? DateUtility::isoDateFormat($_POST['authorizedOn']) : null,
		'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? $_SESSION['userId'] : "",
		'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : "",
		'rejection_on' => (isset($_POST['rejectionDate']) && $rejectionAnswer === 'yes') ? DateUtility::isoDateFormat($_POST['rejectionDate']) : null,
		'result_status' => $status,
		'result_sent_to_source' => $resultSentToSource,
		'data_sync' => 0,
		'reason_for_sample_rejection' => (isset($_POST['sampleRejectionReason']) && $rejectionAnswer === 'yes') ? $_POST['sampleRejectionReason'] : null,
		'last_modified_by' => $_SESSION['userId'],
		'last_modified_datetime' => DateUtility::getCurrentDateTime(),
		'lab_technician' => (isset($_POST['labTechnician']) && $_POST['labTechnician'] != '') ? $_POST['labTechnician'] : $_SESSION['userId'],
	];

	$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
	$getPrevResult = $db->getOne('form_hepatitis');
	// The request edit is not where a result gets removed. A save that carries no
	// result while the status still says Accepted leaves a row that every printing,
	// dispatch and reporting query passes over, because they all read Accepted as
	// "there is a result here". So the stored result stands and the edit keeps its
	// other changes. Rejecting a sample is unaffected: that branch above moves the
	// status off Accepted first, and clearing a result outright belongs to the
	// result page, which owns that column.
	if (
		SampleStatusUtility::assertsAResult($status)
		&& !SampleStatusUtility::rowHasResult('hepatitis', $hepatitisData)
	) {
		$hepatitisData['result'] = $getPrevResult['result'];
		$_POST['result'] = $getPrevResult['result'];
	}
	// The result counts as modified when the value changed or the sample flipped
	// between rejected and not rejected -- the same rule the change history is logged on.
	$previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
	// What the form does not show has not changed.
	$currentState = [
		'result' => in_array('result', $resultColumnsPosted, true) ? $_POST['result'] ?? null : $previousState['result'],
		'is_sample_rejected' => array_key_exists('isSampleRejected', (array) $_POST)
			? $_POST['isSampleRejected']
			: $previousState['is_sample_rejected'],
	];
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

	// For Save Comorbidity
	if (isset($_POST['hepatitisSampleId']) && $_POST['hepatitisSampleId'] != 0) {

		$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
		$db->delete("hepatitis_patient_comorbidities");
		if (!empty($_POST['comorbidity'])) {

			foreach ($_POST['comorbidity'] as $id => $value) {
				$comorbidityData = [];
				$comorbidityData["hepatitis_id"] = $_POST['hepatitisSampleId'];
				$comorbidityData["comorbidity_id"] = $id;
				$comorbidityData["comorbidity_detected"] = (isset($value) && $value == 'other') ? $_POST['comorbidityOther'][$id] : $value;
				$db->insert("hepatitis_patient_comorbidities", $comorbidityData);
			}
		}
		// For Save Risk factors
		$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
		$db->delete("hepatitis_risk_factors");
		if (!empty($_POST['riskFactors'])) {

			foreach ($_POST['riskFactors'] as $id => $value) {
				$riskFactorsData = [];
				$riskFactorsData["hepatitis_id"] = $_POST['hepatitisSampleId'];
				$riskFactorsData["riskfactors_id"] = $id;
				$riskFactorsData["riskfactors_detected"] = (isset($value) && $value == 'other') ? $_POST['riskFactorsOther'][$id] : $value;
				$db->insert("hepatitis_risk_factors", $riskFactorsData);
			}
		}

		$hepatitisData['is_encrypted'] = 'no';
		if (isset($_POST['encryptPII']) && $_POST['encryptPII'] == 'yes') {
			$key = (string) $general->getGlobalConfig('key');
			$encryptedPatientId = $general->crypto('encrypt', $hepatitisData['patient_id'], $key);
			$encryptedPatientName = $general->crypto('encrypt', $hepatitisData['patient_name'], $key);
			$encryptedPatientSurName = $general->crypto('encrypt', $hepatitisData['patient_surname'], $key);

			$hepatitisData['patient_id'] = $encryptedPatientId;
			$hepatitisData['patient_name'] = $encryptedPatientName;
			$hepatitisData['patient_surname'] = $encryptedPatientSurName;
			$hepatitisData['is_encrypted'] = 'yes';
		}



		$id = 0;
		if (isset($_POST['hepatitisSampleId']) && $_POST['hepatitisSampleId'] != '') {
			// Drop every result column this form did not send.
			foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
			    if (!in_array($column, $resultColumnsPosted, true)) {
			        unset($hepatitisData[$column]);
			    }
			}

			// A result cleared, or a rejection undone with no result entered, leaves the
			// sample waiting for testing, and the old review and approval go with it
			$isRejected = ($_POST['isSampleRejected'] ?? null) === 'yes';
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
			} elseif (
				SampleStatusUtility::undoesRejectionWithResult(
					'hepatitis',
					$getPrevResult,
					$hepatitisData,
					$isRejected,
					array_key_exists('isSampleRejected', (array) $_POST)
				)
			) {
				// The review and approval were of the rejection
				$hepatitisData['result_status'] = PENDING_APPROVAL;
				$hepatitisData = SampleStatusUtility::withoutSignoff($hepatitisData);
			}

			$hepatitisData = SampleStatusUtility::withoutStaleRejection($hepatitisData, $_POST);
			// A form without the rejection question (a collection site's edit, say) must
			// not undo a rejection it never showed: keep the stored answer, reason and date
			if (!array_key_exists('isSampleRejected', $_POST)) {
				unset(
					$hepatitisData['is_sample_rejected'],
					$hepatitisData['reason_for_sample_rejection'],
					$hepatitisData['rejection_on']
				);
			}

			// A signer this session's lab may not name is not saved: see withSignersInScope().
			$hepatitisData = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($hepatitisData, 'form_hepatitis', 'hepatitis_id', (int) $_POST['hepatitisSampleId']);
			$db->whereEq('hepatitis_id', (int) $_POST['hepatitisSampleId']);
			// The form may not show every field the API sets: keep the saved ones
			$hepatitisData = PostedFieldUtility::keepUnposted($hepatitisData, $_POST);
			$id = $db->update($tableName, $hepatitisData);
		}
	} else {
		$id = 0;
	}

	if ($id > 0 || $sid > 0 || $pid > 0) {
		$_SESSION['alertMsg'] = _translate("Hepatitis request updated successfully");
		//Add event log
		$eventType = 'update-hepatitis-request';
		$action = $_SESSION['userName'] . ' updated hepatitis request with the Sample ID/Code  ' . $_POST['hepatitisSampleId'];
		$resource = 'hepatitis-edit-request';

		$general->activityLog($eventType, $action, $resource);
	} else {
		$_SESSION['alertMsg'] = _translate("Please try again later");
	}
	header("Location:/hepatitis/requests/hepatitis-requests.php");
} catch (Exception $e) {
	// A refusal, such as a sample of another lab, is shown as one, not as a failed save.
	if ($e instanceof SystemException && $e->getCode() >= 400 && $e->getCode() < 500) {
		throw $e;
	}
	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	// Don't leave the user on a blank page: surface a message and send them
	// back to the requests list instead of dying silently after logging.
	$_SESSION['alertMsg'] = _translate("Unable to update this Hepatitis sample. Please try again later");
	header("Location:/hepatitis/requests/hepatitis-requests.php");
}
