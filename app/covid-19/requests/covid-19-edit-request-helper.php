<?php

///  if you change anyting in this file make sure Api file for covid 19 update also
// Path   /vlsm/api/covid-19/v1/update-request.php
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Services\ApiService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Utilities\PostedFieldUtility;
use App\Utilities\SampleStatusUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);


/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);


$tableName = "form_covid19";
$tableName1 = "activity_log";
$testTableName = 'covid19_tests';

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
    'result'                   => 'result',
    'result_reviewed_by'       => 'reviewedBy',
    'result_reviewed_datetime' => 'reviewedOn',
    'result_approved_by'       => 'approvedBy',
    'result_approved_datetime' => 'approvedOn',
    'tested_by'                => 'testedBy',
    // The rest of the lab section, which a clinic user does not see
    // An answer can switch a field off. The section is there when the rejection question is
    'result_modified' => ['result', 'isSampleRejected'],
    'sample_received_at_lab_datetime' => 'sampleReceivedDate',
    'other_diseases' => 'otherDiseases',
    'is_result_authorised' => ['isResultAuthorized', 'isSampleRejected'],
    'authorized_by' => ['authorizedBy', 'isSampleRejected'],
    'authorized_on' => ['authorizedOn', 'isSampleRejected'],
    'recommended_corrective_action' => 'correctiveAction',
    'lab_technician' => 'labTechnician',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_intersect((array) $postKey, array_keys((array) $_POST)) !== []) {
        $resultColumnsPosted[] = $column;
    }
}

// One country's form shows the authorization answer without the authorizer. An
// answer other than yes switches the authorizer's fields off, and clears them.
foreach (['authorized_by' => 'authorizedBy', 'authorized_on' => 'authorizedOn'] as $column => $postKey) {
    if (($_POST['isResultAuthorized'] ?? null) === 'yes' && !array_key_exists($postKey, (array) $_POST)) {
        $resultColumnsPosted = array_diff($resultColumnsPosted, [$column]);
    }
}

try {
	// Acting as a LIS: the Testing Lab is this install's own lab, not a free
	// choice. The forms already constrain the dropdown, but AJAX endpoints
	// bypass ACL, so the rule only holds if it holds here. No-op on STS and
	// standalone installs, and on any LIS session with no resolved lab.
	// Read before the lab is resolved, which always sets it
	$labSent = array_key_exists('labId', $_POST);
	$labAsked = $_POST['labId'] ?? null;
	$_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'covid19_id', $_POST['covid19SampleId'] ?? null);

	// The sample id is posted, so the save checks it again: the user's
	// facilities and, in cloud-LIS, the user's lab, as when the page opened it.
	ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('covid19', (int) ($_POST['covid19SampleId'] ?? 0));
	if (!empty($_POST['facilityId'])) {
		$general->assertFacilityAllowed((int) $_POST['facilityId']);
	}

	$sarr = $general->getSystemConfig();
	$instanceId = '';
	if (isset($_SESSION['instanceId'])) {
		$instanceId = $_SESSION['instanceId'];
	}

	if (isset($_POST['sampleCollectionDate']) && trim((string) $_POST['sampleCollectionDate']) !== "") {
		$_POST['sampleCollectionDate'] = DateUtility::isoDateFormat($_POST['sampleCollectionDate'], true);
	} else {
		$_POST['sampleCollectionDate'] = null;
	}

	if (isset($_POST['sampleDispatchedDate']) && trim((string) $_POST['sampleDispatchedDate']) !== "") {
		$_POST['sampleDispatchedDate'] = DateUtility::isoDateFormat($_POST['sampleDispatchedDate'], true);
	} else {
		$_POST['sampleDispatchedDate'] = null;
	}

	//Set sample received date
	if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== "") {
		$_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($_POST['sampleReceivedDate'], true);
	} else {
		$_POST['sampleReceivedDate'] = null;
	}

	if (isset($_POST['sampleTestedDateTime']) && trim((string) $_POST['sampleTestedDateTime']) !== "") {
		$_POST['sampleTestedDateTime'] = DateUtility::isoDateFormat($_POST['sampleTestedDateTime'], true);
	} else {
		$_POST['sampleTestedDateTime'] = null;
	}


	if (isset($_POST['arrivalDateTime']) && trim((string) $_POST['arrivalDateTime']) !== "") {
		$_POST['arrivalDateTime'] = DateUtility::isoDateFormat($_POST['arrivalDateTime'], true);
	} else {
		$_POST['arrivalDateTime'] = null;
	}


	if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') {
		$sampleCode = 'remote_sample_code';
		$sampleCodeKey = 'remote_sample_code_key';
	} else {
		$sampleCode = 'sample_code';
		$sampleCodeKey = 'sample_code_key';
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



	if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') {
		$status = RECEIVED_AT_CLINIC;
	}

	if (!empty($_POST['oldStatus'])) {
		$status = $_POST['oldStatus'];
	}

	if ($general->isLISInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$status = RECEIVED_AT_TESTING_LAB;
	}

	$resultSentToSource = null;

	// Not posted by a form that does not ask; read once, without a warning
	$rejectionAnswer = $_POST['isSampleRejected'] ?? '';
	if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
		$_POST['result'] = null;
		$status = REJECTED;
		$resultSentToSource = 'pending';
	}

	if (!empty($_POST['result'])) {
		$resultSentToSource = 'pending';
	}


	if ($general->isSTSInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$_POST['status'] = RECEIVED_AT_CLINIC;
	} elseif ($general->isLISInstance() && $_POST['oldStatus'] == RECEIVED_AT_CLINIC) {
		$_POST['status'] = RECEIVED_AT_TESTING_LAB;
	}
	if (isset($_POST['status']) && $_POST['status'] == '') {
		$_POST['status'] = $_POST['oldStatus'];
	}

	$_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);
	$_POST['approvedOn'] = DateUtility::isoDateFormat($_POST['approvedOn'] ?? '', true);

	//Update patient Information in Patients Table
	//$systemPatientCode = $patientsService->savePatient($_POST, 'form_covid19');


	$patientAge = trim((string) ($_POST['ageInYears'] ?? $_POST['patientAge'] ?? ''));

	$covid19Data = [
		'external_sample_code' => empty($_POST['externalSampleCode']) ? null : $_POST['externalSampleCode'],
		'facility_id' => empty($_POST['facilityId']) ? null : $_POST['facilityId'],
		'investigator_name' => empty($_POST['investigatorName']) ? null : $_POST['investigatorName'],
		'investigator_phone' => empty($_POST['investigatorPhone']) ? null : $_POST['investigatorPhone'],
		'investigator_email' => empty($_POST['investigatorEmail']) ? null : $_POST['investigatorEmail'],
		'clinician_name' => empty($_POST['clinicianName']) ? null : $_POST['clinicianName'],
		'clinician_phone' => empty($_POST['clinicianPhone']) ? null : $_POST['clinicianPhone'],
		'clinician_email' => empty($_POST['clinicianEmail']) ? null : $_POST['clinicianEmail'],
		'test_number' => empty($_POST['testNumber']) ? null : $_POST['testNumber'],
		'province_id' => empty($_POST['provinceId']) ? null : $_POST['provinceId'],
		'lab_id' => empty($_POST['labId']) ? null : $_POST['labId'],
		//'system_patient_code' => $systemPatientCode,
		'funding_source' => (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') ? base64_decode((string) $_POST['fundingSource']) : null,
		'implementing_partner' => (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') ? base64_decode((string) $_POST['implementingPartner']) : null,
		'source_of_alert' => empty($_POST['sourceOfAlertPOE']) ? null : $_POST['sourceOfAlertPOE'],
		'source_of_alert_other' => (!empty($_POST['sourceOfAlertPOE']) && $_POST['sourceOfAlertPOE'] == 'others') ? $_POST['alertPoeOthers'] : null,
		'patient_id' => empty($_POST['patientId']) ? null : $_POST['patientId'],
		'patient_name' => empty($_POST['firstName']) ? null : $_POST['firstName'],
		'patient_surname' => empty($_POST['lastName']) ? null : $_POST['lastName'],
		'patient_dob' => empty($_POST['dob']) ? null : DateUtility::isoDateFormat($_POST['dob']),
		'patient_gender' => empty($_POST['patientGender']) ? null : $_POST['patientGender'],
		'health_insurance_code' => $_POST['healthInsuranceCode'] ?? null,
		'is_patient_pregnant' => empty($_POST['isPatientPregnant']) ? null : $_POST['isPatientPregnant'],
		// Cameroon forms post ageInYears; the other country forms post patientAge
		'patient_age' => $patientAge === '' ? null : $patientAge,
		'patient_phone_number' => empty($_POST['patientPhoneNumber']) ? null : $_POST['patientPhoneNumber'],
		'patient_email' => empty($_POST['patientEmail']) ? null : $_POST['patientEmail'],
		'patient_address' => empty($_POST['patientAddress']) ? null : $_POST['patientAddress'],
		'patient_province' => empty($_POST['patientProvince']) ? null : $_POST['patientProvince'],
		'patient_district' => empty($_POST['patientDistrict']) ? null : $_POST['patientDistrict'],
		'patient_city' => empty($_POST['patientCity']) ? null : $_POST['patientCity'],
		'patient_zone' => empty($_POST['patientZone']) ? null : $_POST['patientZone'],
		'patient_occupation' => empty($_POST['patientOccupation']) ? null : $_POST['patientOccupation'],
		'does_patient_smoke' => empty($_POST['doesPatientSmoke']) ? null : $_POST['doesPatientSmoke'],
		'patient_nationality' => empty($_POST['patientNationality']) ? null : $_POST['patientNationality'],
		'patient_passport_number' => empty($_POST['patientPassportNumber']) ? null : $_POST['patientPassportNumber'],
		'vaccination_status' => empty($_POST['vaccinationStatus']) ? null : $_POST['vaccinationStatus'],
		'vaccination_dosage' => empty($_POST['vaccinationDosage']) ? null : $_POST['vaccinationDosage'],
		'vaccination_type' => empty($_POST['vaccinationType']) ? null : $_POST['vaccinationType'],
		'vaccination_type_other' => empty($_POST['vaccinationTypeOther']) ? null : $_POST['vaccinationTypeOther'],
		'flight_airline' => empty($_POST['airline']) ? null : $_POST['airline'],
		'flight_seat_no' => empty($_POST['seatNo']) ? null : $_POST['seatNo'],
		'flight_arrival_datetime' => empty($_POST['arrivalDateTime']) ? null : $_POST['arrivalDateTime'],
		'flight_airport_of_departure' => empty($_POST['airportOfDeparture']) ? null : $_POST['airportOfDeparture'],
		'flight_transit' => empty($_POST['transit']) ? null : $_POST['transit'],
		'reason_of_visit' => empty($_POST['reasonOfVisit']) ? null : $_POST['reasonOfVisit'],
		'is_sample_collected' => empty($_POST['isSampleCollected']) ? null : $_POST['isSampleCollected'],
		'reason_for_covid19_test' => empty($_POST['reasonForCovid19Test']) ? null : $_POST['reasonForCovid19Test'],
		'type_of_test_requested' => empty($_POST['testTypeRequested']) ? null : $_POST['testTypeRequested'],
		'specimen_type' => empty($_POST['specimenType']) ? null : $_POST['specimenType'],
		'specimen_taken_before_antibiotics' => empty($_POST['specimenTakenBeforeAntibiotics']) ? null : $_POST['specimenTakenBeforeAntibiotics'],
		'sample_collection_date' => empty($_POST['sampleCollectionDate']) ? null : $_POST['sampleCollectionDate'],
		'sample_dispatched_datetime' => empty($_POST['sampleDispatchedDate']) ? null : $_POST['sampleDispatchedDate'],
		'health_outcome' => empty($_POST['healthOutcome']) ? null : $_POST['healthOutcome'],
		'health_outcome_date' => empty($_POST['outcomeDate']) ? null : DateUtility::isoDateFormat($_POST['outcomeDate']),
		'is_sample_post_mortem' => empty($_POST['isSamplePostMortem']) ? null : $_POST['isSamplePostMortem'],
		'priority_status' => empty($_POST['priorityStatus']) ? null : $_POST['priorityStatus'],
		'number_of_days_sick' => empty($_POST['numberOfDaysSick']) ? null : $_POST['numberOfDaysSick'],
		'suspected_case' => empty($_POST['suspectedCase']) ? null : $_POST['suspectedCase'],
		'asymptomatic' => empty($_POST['asymptomatic']) ? null : $_POST['asymptomatic'],
		'date_of_symptom_onset' => empty($_POST['dateOfSymptomOnset']) ? null : DateUtility::isoDateFormat($_POST['dateOfSymptomOnset']),
		'date_of_initial_consultation' => empty($_POST['dateOfInitialConsultation']) ? null : DateUtility::isoDateFormat($_POST['dateOfInitialConsultation']),
		'fever_temp' => empty($_POST['feverTemp']) ? null : $_POST['feverTemp'],
		'medical_history' => empty($_POST['medicalHistory']) ? null : $_POST['medicalHistory'],
		'recent_hospitalization' => empty($_POST['recentHospitalization']) ? null : $_POST['recentHospitalization'],
		'patient_lives_with_children' => empty($_POST['patientLivesWithChildren']) ? null : $_POST['patientLivesWithChildren'],
		'patient_cares_for_children' => empty($_POST['patientCaresForChildren']) ? null : $_POST['patientCaresForChildren'],
		'temperature_measurement_method' => empty($_POST['temperatureMeasurementMethod']) ? null : $_POST['temperatureMeasurementMethod'],
		'respiratory_rate' => empty($_POST['respiratoryRate']) ? null : $_POST['respiratoryRate'],
		'oxygen_saturation' => empty($_POST['oxygenSaturation']) ? null : $_POST['oxygenSaturation'],
		'close_contacts' => empty($_POST['closeContacts']) ? null : $_POST['closeContacts'],
		'contact_with_confirmed_case' => empty($_POST['contactWithConfirmedCase']) ? null : $_POST['contactWithConfirmedCase'],
		'has_recent_travel_history' => empty($_POST['hasRecentTravelHistory']) ? null : $_POST['hasRecentTravelHistory'],
		'travel_country_names' => empty($_POST['countryName']) ? null : $_POST['countryName'],
		'travel_return_date' => empty($_POST['returnDate']) ? null : DateUtility::isoDateFormat($_POST['returnDate']),
		'sample_received_at_lab_datetime' => empty($_POST['sampleReceivedDate']) ? null : $_POST['sampleReceivedDate'],
		'sample_condition' => empty($_POST['sampleCondition']) ? (!empty($_POST['specimenQuality']) ? $_POST['specimenQuality'] : null) : ($_POST['sampleCondition']),
		// 'lab_technician'                       => (!empty($_POST['labTechnician']) && $_POST['labTechnician'] != '') ? $_POST['labTechnician'] :  $_SESSION['userId'],
		'is_sample_rejected' => empty($_POST['isSampleRejected']) ? null : $_POST['isSampleRejected'],
		'result' => empty($_POST['result']) ? null : $_POST['result'],
		'result_sent_to_source' => $resultSentToSource,
		'if_have_other_diseases' => (empty($_POST['ifOtherDiseases'])) ? null : $_POST['ifOtherDiseases'],
		'other_diseases' => (!empty($_POST['otherDiseases']) && $_POST['result'] != 'positive') ? $_POST['otherDiseases'] : null,
		'result_reviewed_by' => (isset($_POST['reviewedBy']) && $_POST['reviewedBy'] != "") ? $_POST['reviewedBy'] : "",
		'result_reviewed_datetime' => (isset($_POST['reviewedOn']) && $_POST['reviewedOn'] != "") ? $_POST['reviewedOn'] : null,
		'result_approved_by' => (isset($_POST['approvedBy']) && $_POST['approvedBy'] != '') ? $_POST['approvedBy'] : null,
		'result_approved_datetime' => (isset($_POST['approvedOn']) && $_POST['approvedOn'] != '') ? $_POST['approvedOn'] : null,
		'tested_by' => empty($_POST['testedBy']) ? null : $_POST['testedBy'],
		'is_result_authorised' => empty($_POST['isResultAuthorized']) ? null : $_POST['isResultAuthorized'],
		'authorized_by' => empty($_POST['authorizedBy']) ? null : $_POST['authorizedBy'],
		'authorized_on' => empty($_POST['authorizedOn']) ? null : DateUtility::isoDateFormat($_POST['authorizedOn']),
		'revised_by' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? $_SESSION['userId'] : "",
		'revised_on' => (isset($_POST['revised']) && $_POST['revised'] == "yes") ? DateUtility::getCurrentDateTime() : null,
		'rejection_on' => (!empty($_POST['rejectionDate']) && $rejectionAnswer === 'yes') ? DateUtility::isoDateFormat($_POST['rejectionDate']) : null,
		//'reason_for_changing' => (!empty($_POST['reasonForChanging'])) ? $_POST['reasonForChanging'] : null,
		'result_status' => $status,
		'data_sync' => 0,
		'reason_for_sample_rejection' => (!empty($_POST['sampleRejectionReason']) && $rejectionAnswer === 'yes') ? $_POST['sampleRejectionReason'] : null,
		'recommended_corrective_action' => (isset($_POST['correctiveAction']) && trim((string) $_POST['correctiveAction']) !== '') ? $_POST['correctiveAction'] : null,
		'last_modified_by' => $_SESSION['userId'],
		'last_modified_datetime' => DateUtility::getCurrentDateTime(),
	];

	$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
	$getPrevResult = $db->getOne('form_covid19');
	// The request edit is not where a result gets removed. A save that carries no
	// result while the status still says Accepted leaves a row that every printing,
	// dispatch and reporting query passes over, because they all read Accepted as
	// "there is a result here". So the stored result stands and the edit keeps its
	// other changes. Rejecting a sample is unaffected: that branch above moves the
	// status off Accepted first, and clearing a result outright belongs to the
	// result page, which owns that column.
	if (
		SampleStatusUtility::assertsAResult($status)
		&& !SampleStatusUtility::rowHasResult('covid19', $covid19Data)
	) {
		$covid19Data['result'] = $getPrevResult['result'];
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


	if (!empty($_POST['labId'])) {
		$facility = $facilitiesService->getFacilityById($_POST['labId']);
		if (isset($facility['contact_person']) && $facility['contact_person'] != "") {
			$covid19Data['lab_manager'] = $facility['contact_person'];
		}
	}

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
		// A point named "0" is a point
		$covid19Data['testing_point'] = $_POST['testingPoint'] === '' ? null : $_POST['testingPoint'];
	} elseif ($labSent && (string) ($getPrevResult['lab_id'] ?? '') !== (string) ($covid19Data['lab_id'] ?? '')) {
		// A form without the field, or a point for a lab not saved: the saved
		// point stays, unless the sample moves to another lab, whose list
		// does not have it
		$covid19Data['testing_point'] = null;
	}

	$covid19Data['last_modified_by'] = $_SESSION['userId'];
	$covid19Data['lab_technician'] = (!empty($_POST['labTechnician']) && $_POST['labTechnician'] != '') ? $_POST['labTechnician'] : $_SESSION['userId'];

	if (isset($_POST['deletedRow']) && trim((string) $_POST['deletedRow']) !== '' && in_array($rejectionAnswer, ['no', ''], true)) {
		$deleteRows = explode(',', (string) $_POST['deletedRow']);
		foreach ($deleteRows as $delete) {
			// A test id from the post changes a test of this sample only.
			$db->whereEq('test_id', (int) base64_decode($delete));
			$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
			$db->delete($testTableName);
		}
	}
	$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
	$sid = $db->delete("covid19_patient_symptoms");
	//if (isset($_POST['asymptomatic']) && $_POST['asymptomatic'] != "yes") {
	if (!empty($_POST['symptomDetected']) || (!empty($_POST['symptom']))) {
		$counter = count($_POST['symptomDetected']);
		for ($i = 0; $i < $counter; $i++) {
			$symptomData = [];
			$symptomData["covid19_id"] = $_POST['covid19SampleId'];
			$symptomData["symptom_id"] = $_POST['symptomId'][$i];
			$symptomData["symptom_detected"] = $_POST['symptomDetected'][$i];
			$symptomData["symptom_details"] = (empty($_POST['symptomDetails'][$_POST['symptomId'][$i]])) ? null : json_encode($_POST['symptomDetails'][$_POST['symptomId'][$i]]);
			//var_dump($symptomData);
			$db->insert("covid19_patient_symptoms", $symptomData);
		}
	}
	//}

	$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
	$db->delete("covid19_reasons_for_testing");
	if (!empty($_POST['reasonDetails'])) {
		$reasonData = [];
		$reasonData["covid19_id"] = $_POST['covid19SampleId'];
		$reasonData["reasons_id"] = $_POST['reasonForCovid19Test'];
		$reasonData["reasons_detected"] = "yes";
		$reasonData["reason_details"] = json_encode($_POST['reasonDetails']);
		$db->insert("covid19_reasons_for_testing", $reasonData);
	} elseif (!empty($_POST['reasonForCovid19Test'])) {
		$reasonData = [];
		$reasonData["covid19_id"] = $_POST['covid19SampleId'];
		$reasonData["reasons_id"] = $_POST['reasonForCovid19Test'];
		$reasonData["reasons_detected"] = "yes";
		$reasonData["reason_details"] = null;
		$db->insert("covid19_reasons_for_testing", $reasonData);
	}

	$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
	$pid = $db->delete("covid19_patient_comorbidities");
	if (!empty($_POST['comorbidityDetected'])) {
		$counter = count($_POST['comorbidityDetected']);
		for ($i = 0; $i < $counter; $i++) {
			$comorbidityData = [];
			$comorbidityData["covid19_id"] = $_POST['covid19SampleId'];
			$comorbidityData["comorbidity_id"] = $_POST['comorbidityId'][$i];
			$comorbidityData["comorbidity_detected"] = $_POST['comorbidityDetected'][$i];
			$db->insert("covid19_patient_comorbidities", $comorbidityData);
		}
	}


	if (isset($_POST['covid19SampleId']) && $_POST['covid19SampleId'] != '' && in_array($rejectionAnswer, ['no', ''], true)) {

		if (!empty($_POST['testName'])) {
			foreach ($_POST['testName'] as $testKey => $testName) {
				if (trim((string) $_POST['testName'][$testKey]) !== "") {
					$testingPlatform = null;
					$instrumentId = null;
					if (isset($_POST['testingPlatform'][$testKey]) && trim((string) $_POST['testingPlatform'][$testKey]) !== '') {
						$platForm = explode("##", (string) $_POST['testingPlatform'][$testKey]);
						$testingPlatform = $platForm[0];
						$instrumentId = $platForm[1];
					}

					$covid19TestData = ['covid19_id' => $_POST['covid19SampleId'], 'test_name' => ($testName == 'other') ? $_POST['testNameOther'][$testKey] : $testName, 'facility_id' => $testLab, 'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true), 'testing_platform' => $testingPlatform ?? null, 'instrument_id' => $instrumentId ?? null, 'kit_lot_no' => (str_contains((string) $testName, 'RDT')) ? $_POST['lotNo'][$testKey] : null, 'kit_expiry_date' => (str_contains((string) $testName, 'RDT')) ? DateUtility::isoDateFormat($_POST['expDate'][$testKey]) : null, 'result' => $_POST['testResult'][$testKey]];
					if (isset($_POST['testId'][$testKey]) && $_POST['testId'][$testKey] != '') {
						// A test id from the post changes a test of this sample only.
						$db->whereEq('test_id', (int) base64_decode((string) $_POST['testId'][$testKey]));
						$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
						$db->update($testTableName, $covid19TestData);
					} else {
						$db->insert($testTableName, $covid19TestData);
					}
					$covid19Data['sample_tested_datetime'] = DateUtility::isoDateFormat($_POST['testDate'][$testKey] ?? '', true);
					$covid19Data['covid19_test_platform'] = $_POST['testingPlatform'][$testKey];
					$covid19Data['covid19_test_name'] = $_POST['testName'][$testKey];
				}
			}
		}
	} else {
		$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
		$db->delete($testTableName);
		$covid19Data['sample_tested_datetime'] = null;
	}
	//echo "<pre>";print_r($covid19Data);die;

	$covid19Data['is_encrypted'] = 'no';
	if (isset($_POST['encryptPII']) && $_POST['encryptPII'] == 'yes') {
		$key = (string) $general->getGlobalConfig('key');
		$encryptedPatientId = $general->crypto('encrypt', $covid19Data['patient_id'], $key);
		$encryptedPatientName = $general->crypto('encrypt', $covid19Data['patient_name'], $key);
		$encryptedPatientSurName = $general->crypto('encrypt', $covid19Data['patient_surname'], $key);

		$covid19Data['patient_id'] = $encryptedPatientId;
		$covid19Data['patient_name'] = $encryptedPatientName;
		$covid19Data['patient_surname'] = $encryptedPatientSurName;
		$covid19Data['is_encrypted'] = 'yes';
	}

	$id = 0;
	if (isset($_POST['covid19SampleId']) && $_POST['covid19SampleId'] != '') {
		// Drop every result column this form did not send.
		foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
		    if (!in_array($column, $resultColumnsPosted, true)) {
		        unset($covid19Data[$column]);
		    }
		}

		// A result cleared, or a rejection undone with no result entered, leaves the
		// sample waiting for testing, and the old review and approval go with it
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
		} elseif (
			SampleStatusUtility::undoesRejectionWithResult(
				'covid19',
				$getPrevResult,
				$covid19Data,
				$isRejected,
				array_key_exists('isSampleRejected', (array) $_POST)
			)
		) {
			// The review and approval were of the rejection
			$covid19Data['result_status'] = PENDING_APPROVAL;
			$covid19Data = SampleStatusUtility::withoutSignoff($covid19Data);
		}

		$covid19Data = SampleStatusUtility::withoutStaleRejection($covid19Data, $_POST);
		// A form without the rejection question (a collection site's edit, say) must
		// not undo a rejection it never showed: keep the stored answer, reason and date
		if (!array_key_exists('isSampleRejected', $_POST)) {
			unset(
				$covid19Data['is_sample_rejected'],
				$covid19Data['reason_for_sample_rejection'],
				$covid19Data['rejection_on']
			);
		}

		// A signer this session's lab may not name is not saved: see withSignersInScope().
		$covid19Data = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($covid19Data, 'form_covid19', 'covid19_id', (int) $_POST['covid19SampleId']);
		$db->whereEq('covid19_id', (int) $_POST['covid19SampleId']);
		// The form may not show every field the API sets: keep the saved ones
		$covid19Data = PostedFieldUtility::keepUnposted($covid19Data, $_POST);
		$id = $db->update($tableName, $covid19Data);
		if ($db->getLastError() !== '') {
			error_log(__FILE__ . ":" . __LINE__ . ":" . $db->getLastError());
		}
	}

	if ($id > 0 || $sid > 0 || $pid > 0) {
		$_SESSION['alertMsg'] = _translate("Covid-19 request updated successfully");
		//Add event log
		$eventType = 'update-covid-19-request';
		$action = $_SESSION['userName'] . ' updated Covid-19 request with the sample id  ' . $_POST['sampleCode'];
		$resource = 'covid-19-edit-request';

		$general->activityLog($eventType, $action, $resource);
	} else {
		$_SESSION['alertMsg'] = _translate("Please try again later");
	}
	header("Location:/covid-19/requests/covid-19-requests.php");
} catch (Exception $exc) {
	throw new SystemException($exc->getMessage(), $exc->getCode(), $exc);
}
