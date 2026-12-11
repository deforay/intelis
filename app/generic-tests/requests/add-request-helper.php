<?php

use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REJECTED;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Exceptions\SystemException;
use App\Utilities\ValidationUtility;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\GenericTestsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var GenericTestsService $genericTestsService */
$genericTestsService = ContainerRegistry::get(GenericTestsService::class);

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

$formId = (int) $general->getGlobalConfig('vl_form');

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

$tableName = "form_generic";
$testTableName = "generic_test_results";
$tableName1 = "activity_log";
$vlTestReasonTable = "r_generic_test_reasons";
$fDetails = "facility_details";
$vl_result_category = null;
try {
    // Acting as a LIS: the Testing Lab is this install's own lab, not a free
    // choice. The forms already constrain the dropdown, but AJAX endpoints
    // bypass ACL, so the rule only holds if it holds here. No-op on STS and
    // standalone installs, and on any LIS session with no resolved lab.
    $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null);
    // Same rule for the per-test cards on this form: every card runs at the
    // request's lab, unless that lab already has tests on this sample (referred in).
    // Blank cards are left blank so no phantom test is created.
    if (!empty($_POST['testResult']['labId']) && is_array($_POST['testResult']['labId'])) {
        $_POST['testResult']['labId'] = $general->resolveTestCardLabIds($_POST['testResult']['labId'], $_POST['labId'] ?? null, 'generic_test_results', 'generic_id', $_POST['requestSampleId'] ?? null);
    }


    $general->assertFacilityAllowed((int) ($_POST['facilityId'] ?? 0));
    // The add page reserved a row for this user and posts its id. Only that
    // row is filled in: any other id would overwrite an existing request.
    ContainerRegistry::get(SampleAccessService::class)->assertCanComplete('generic-tests', $_POST['requestSampleId'] ?? null);

    $mandatoryFields = [
        $_POST['sampleCode'],
        $_POST['sampleCollectionDate']
    ];
    if (ValidationUtility::validateMandatoryFields($mandatoryFields) === false) {
        $_SESSION['alertMsg'] = _translate("Please enter all mandatory fields to save the test request");
        header("Location:add-request.php");
        die;
    }


    $resultStatus = RECEIVED_AT_TESTING_LAB;

    if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') {
        $resultStatus = RECEIVED_AT_CLINIC;
    }
    $countryFormId = $_POST['countryFormId'] ?? '';
    //add province
    $splitProvince = explode("##", (string) $_POST['province']);
    if (isset($splitProvince[0]) && trim($splitProvince[0]) !== '') {
        $provinceQuery = "SELECT * from geographical_divisions where geo_name=?";
        $provinceInfo = $db->rawQuery($provinceQuery, [$splitProvince[0]]);
        if (empty($provinceInfo)) {
            $db->insert('geographical_divisions', ['geo_name' => $splitProvince[0], 'geo_code' => $splitProvince[1]]);
        }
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
    if (isset($_POST['dob']) && trim((string) $_POST['dob']) !== "") {
        $_POST['dob'] = DateUtility::isoDateFormat($_POST['dob']);
    } else {
        $_POST['dob'] = null;
    }

    //Sample type section
    if (isset($_POST['specimenType']) && trim((string) $_POST['specimenType']) !== "") {
        if (trim((string) $_POST['specimenType']) != 2) {
            $_POST['conservationTemperature'] = null;
            $_POST['durationOfConservation'] = null;
        }
    } else {
        $_POST['specimenType'] = null;
        $_POST['conservationTemperature'] = null;
        $_POST['durationOfConservation'] = null;
    }

    //update facility code
    if (isset($_POST['facilityCode']) && trim((string) $_POST['facilityCode']) !== '') {
        $fData = ['facility_code' => $_POST['facilityCode']];
        $db->whereEq('facility_id', (int) ($_POST['facilityId'] ?? 0));
        $id = $db->update($fDetails, $fData);
    }
    //update facility emails
    //if(trim($_POST['emailHf'])!=''){
    //   $fData = array('facility_emails'=>$_POST['emailHf']);
    //   $db=$db->where('facility_id',$_POST['facilityId']);
    //   $id=$db->update($fDetails,$fData);
    //}
    if (isset($_POST['gender']) && (trim((string) $_POST['gender']) === 'male' || trim((string) $_POST['gender']) === 'unreported')) {
        $_POST['patientPregnant'] = "N/A";
        $_POST['breastfeeding'] = "N/A";
    }
    $instanceId = '';
    if (isset($_SESSION['instanceId'])) {
        $instanceId = $_SESSION['instanceId'];
    }

    if (empty($instanceId) && $_POST['instanceId']) {
        $instanceId = $_POST['instanceId'];
    }
    $testingPlatform = '';
    $instrumentId = null;
    if (isset($_POST['testPlatform']) && trim((string) $_POST['testPlatform']) !== '') {
        $platForm = explode("##", (string) $_POST['testPlatform']);
        $testingPlatform = $platForm[0];
        $instrumentId = $platForm[3] ?? null;
    }
    if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== "") {
        $_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($_POST['sampleReceivedDate'], true);
    } else {
        $_POST['sampleReceivedDate'] = null;
    }
    if (isset($_POST['sampleTestingDateAtLab']) && trim((string) $_POST['sampleTestingDateAtLab']) !== "") {
        $_POST['sampleTestingDateAtLab'] = DateUtility::isoDateFormat($_POST['sampleTestingDateAtLab'], true);
    } else {
        $_POST['sampleTestingDateAtLab'] = null;
    }

    if (isset($_POST['sampleReceivedAtHubOn']) && trim((string) $_POST['sampleReceivedAtHubOn']) !== "") {
        $_POST['sampleReceivedAtHubOn'] = DateUtility::isoDateFormat($_POST['sampleReceivedAtHubOn'], true);
    } else {
        $_POST['sampleReceivedAtHubOn'] = null;
    }

    if (isset($_POST['approvedOn']) && trim((string) $_POST['approvedOn']) !== "") {
        $_POST['approvedOn'] = DateUtility::isoDateFormat($_POST['approvedOn'], true);
    } else {
        $_POST['approvedOn'] = null;
    }

    if (isset($_POST['resultDispatchedOn']) && trim((string) $_POST['resultDispatchedOn']) !== "") {
        $_POST['resultDispatchedOn'] = DateUtility::isoDateFormat($_POST['resultDispatchedOn'], true);
    } else {
        $_POST['resultDispatchedOn'] = null;
    }

    if (isset($_POST['newRejectionReason']) && trim((string) $_POST['newRejectionReason']) !== "") {
        $rejectionReasonQuery = "SELECT rejection_reason_id FROM r_generic_sample_rejection_reasons where rejection_reason_name='" . $db->escape((string) $_POST['newRejectionReason']) . "' OR rejection_reason_name='" . $db->escape(strtolower((string) $_POST['newRejectionReason'])) . "' OR rejection_reason_name='" . $db->escape(strtolower((string) $_POST['newRejectionReason'])) . "'";
        $rejectionResult = $db->rawQuery($rejectionReasonQuery);
        if (!isset($rejectionResult[0]['rejection_reason_id'])) {
            $data = ['rejection_reason_name' => $_POST['newRejectionReason'], 'rejection_type' => 'general', 'rejection_reason_status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
            $id = $db->insert('r_generic_sample_rejection_reasons', $data);
            $_POST['rejectionReason'] = $id;
        } else {
            $_POST['rejectionReason'] = $rejectionResult[0]['rejection_reason_id'];
        }
    }

    $isRejected = false;
    if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
        $vl_result_category = 'rejected';
        $isRejected = true;
        $resultStatus = REJECTED;
        $_POST['result'] = '';
        $_POST['vlLog'] = '';
    }

    if ($general->isSTSInstance()) {
        $sampleCode = 'remote_sample_code';
        $sampleCodeKey = 'remote_sample_code_key';
    } else {
        $sampleCode = 'sample_code';
        $sampleCodeKey = 'sample_code_key';
    }

    $_POST['reviewedOn'] = DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true);
    $_POST['approvedOn'] = DateUtility::isoDateFormat($_POST['approvedOn'] ?? '', true);

    if (isset($_POST['treatmentIndication']) && $_POST['treatmentIndication'] == "Other") {
        $_POST['treatmentIndication'] = $_POST['newTreatmentIndication'] . '_Other';
    }
    $interpretationResult = null;
    if (!empty($_POST['resultInterpretation'])) {
        foreach ($_POST['resultInterpretation'] as $row) {
            $interpretationResult = $row;
        }
    }

    if (isset($_POST['subTestResult']) && is_array($_POST['subTestResult']) && !empty($_POST['subTestResult'][0])) {
        $_POST['subTestResult'] = implode("##", $_POST['subTestResult']);
    } else {
        $_POST['subTestResult'] = 'default';
    }

    $genericData = [
        'vlsm_instance_id' => $instanceId,
        'vlsm_country_id' => $formId,
        'sample_reordered' => $_POST['sampleReordered'] ?? 'no',
        'external_sample_code' => $_POST['serialNo'] ?? null,
        'facility_id' => $_POST['facilityId'] ?? null,
        'sample_collection_date' => $_POST['sampleCollectionDate'],
        'sample_dispatched_datetime' => $_POST['sampleDispatchedDate'],
        'patient_gender' => (isset($_POST['gender']) && $_POST['gender'] != '') ? $_POST['gender'] : null,
        'patient_dob' => $_POST['dob'],
        'patient_age_in_years' => (isset($_POST['ageInYears']) && $_POST['ageInYears'] != '') ? $_POST['ageInYears'] : null,
        'patient_age_in_months' => (isset($_POST['ageInMonths']) && $_POST['ageInMonths'] != '') ? $_POST['ageInMonths'] : null,
        'is_patient_pregnant' => (isset($_POST['patientPregnant']) && $_POST['patientPregnant'] != '') ? $_POST['patientPregnant'] : null,
        'is_patient_breastfeeding' => (isset($_POST['breastfeeding']) && $_POST['breastfeeding'] != '') ? $_POST['breastfeeding'] : null,
        'pregnancy_trimester' => (isset($_POST['trimester']) && $_POST['trimester'] != '') ? $_POST['trimester'] : null,
        'patient_id' => (isset($_POST['artNo']) && $_POST['artNo'] != '') ? $_POST['artNo'] : null,
        'laboratory_number' => (isset($_POST['laboratoryNumber']) && $_POST['laboratoryNumber'] != '') ? $_POST['laboratoryNumber'] : null,
        'treatment_indication' => (isset($_POST['treatmentIndication']) && $_POST['treatmentIndication'] != '') ? $_POST['treatmentIndication'] : null,
        //'treatment_initiated_date'              => $_POST['dateOfArtInitiation'],
        'patient_mobile_number' => (isset($_POST['patientPhoneNumber']) && $_POST['patientPhoneNumber'] != '') ? $_POST['patientPhoneNumber'] : null,
        'consent_to_receive_sms' => (isset($_POST['receiveSms']) && $_POST['receiveSms'] != '') ? $_POST['receiveSms'] : null,
        'specimen_type' => (isset($_POST['specimenType']) && $_POST['specimenType'] != '') ? $_POST['specimenType'] : null,
        'request_clinician_name' => (isset($_POST['reqClinician']) && $_POST['reqClinician'] != '') ? $_POST['reqClinician'] : null,
        'request_clinician_phone_number' => (isset($_POST['reqClinicianPhoneNumber']) && $_POST['reqClinicianPhoneNumber'] != '') ? $_POST['reqClinicianPhoneNumber'] : null,
        'test_requested_on' => (isset($_POST['requestDate']) && $_POST['requestDate'] != '') ? DateUtility::isoDateFormat($_POST['requestDate']) : null,
        'testing_lab_focal_person' => (isset($_POST['vlFocalPerson']) && $_POST['vlFocalPerson'] != '') ? $_POST['vlFocalPerson'] : null,
        'testing_lab_focal_person_phone_number' => (isset($_POST['vlFocalPersonPhoneNumber']) && $_POST['vlFocalPersonPhoneNumber'] != '') ? $_POST['vlFocalPersonPhoneNumber'] : null,
        'lab_id' => (isset($_POST['labId']) && $_POST['labId'] != '') ? $_POST['labId'] : null,
        'test_platform' => $testingPlatform,
        'instrument_id' => $instrumentId ?? null,
        'sample_received_at_hub_datetime' => $_POST['sampleReceivedAtHubOn'],
        'sample_received_at_lab_datetime' => $_POST['sampleReceivedDate'],
        'reason_for_testing' => (isset($_POST['reasonForTesting']) && $_POST['reasonForTesting'] != '') ? $_POST['reasonForTesting'] : null,
        'result_dispatched_datetime' => $_POST['resultDispatchedOn'],
        'is_sample_rejected' => ($isRejected) ? 'yes' : 'no',
        'reason_for_sample_rejection' => (isset($_POST['rejectionReason']) && $_POST['rejectionReason'] != '') ? $_POST['rejectionReason'] : null,
        'rejection_on' => (empty($_POST['rejectionDate'])) ? null : DateUtility::isoDateFormat($_POST['rejectionDate']),
        // result, interpretation, tested_by and reviewed/approved fields are owned by the result page
        // (update-generic-test-result-helper.php), not request creation. A new request has no result yet.
        'date_test_ordered_by_physician' => DateUtility::isoDateFormat($_POST['dateOfDemand'] ?? ''),
        'lab_tech_comments' => (isset($_POST['labComments']) && trim((string) $_POST['labComments']) !== '') ? trim((string) $_POST['labComments']) : null,
        'result_status' => $resultStatus,
        'funding_source' => (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') ? base64_decode((string) $_POST['fundingSource']) : null,
        'implementing_partner' => (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') ? base64_decode((string) $_POST['implementingPartner']) : null,
        'test_number' => (isset($_POST['viralLoadNo']) && $_POST['viralLoadNo'] != '') ? $_POST['viralLoadNo'] : null,
        'request_created_datetime' => DateUtility::getCurrentDateTime(),
        'last_modified_datetime' => DateUtility::getCurrentDateTime(),
        //'vl_result_category'                    => $vl_result_category
        'test_type' => $_POST['testType'],
        'sub_tests' => (isset($_POST['subTestResult']) && is_array($_POST['subTestResult'])) ? implode("##", $_POST['subTestResult']) : $_POST['subTestResult'],
        'test_type_form' => json_encode($_POST['dynamicFields']),
    ];

    if ($general->isLISInstance() || $general->isStandaloneInstance()) {
        $genericData['source_of_request'] = 'vlsm';
    } elseif ($general->isSTSInstance()) {
        $genericData['source_of_request'] = 'vlsts';
    }

    $genericData['request_created_by'] = $_SESSION['userId'] ?? $_POST['userId'] ?? null;
    $genericData['last_modified_by'] = $_SESSION['userId'] ?? $_POST['userId'] ?? null;

    $genericData['patient_first_name'] = $_POST['patientFirstName'] ?? '';
    $id = 0;
    //dynamicFields[_7ccf3703a3e2adea][]    "_7ccf3703a3e2adea":["AFP","Cholera"]
    //Update patient Information in Patients Table
    // $patientsService->savePatient($_POST,'form_generic');
    if (isset($_POST['requestSampleId']) && $_POST['requestSampleId'] != '') {
        $db->whereEq('sample_id', (int) $_POST['requestSampleId']);
        $id = $db->update($tableName, $genericData);
        // The request is saved: a failure from here on must not let it be posted again.
        if ($id === true) {
            ContainerRegistry::get(SampleAccessService::class)->keepReservationUsed();
        }
    } else {
        //check existing sample id

        $existSampleQuery = "SELECT " . $sampleCode . "," . $sampleCodeKey . " FROM form_generic where " . $sampleCode . " ='" . $db->escape(trim((string) $_POST['sampleCode'])) . "'";
        $existResult = $db->rawQuery($existSampleQuery);
        if (isset($existResult[0][$sampleCodeKey]) && $existResult[0][$sampleCodeKey] != '') {
            if ($existResult[0][$sampleCodeKey] != '') {
                $sCode = $existResult[0][$sampleCodeKey] + 1;
                $strparam = strlen($sCode);
                $zeros = substr("000", $strparam);
                $maxId = $zeros . $sCode;
                $_POST['sampleCode'] = $_POST['sampleCodeFormat'] . $maxId;
                $_POST['sampleCodeKey'] = $maxId;
            } else {
                $_SESSION['alertMsg'] = _translate("Please check your Sample ID");
                header("Location:add-request.php");
            }
        }

        if ($general->isSTSInstance()) {
            $genericData['remote_sample_code'] = (isset($_POST['sampleCode']) && $_POST['sampleCode'] != '') ? $_POST['sampleCode'] : null;
            $genericData['remote_sample_code_key'] = (isset($_POST['sampleCodeKey']) && $_POST['sampleCodeKey'] != '') ? $_POST['sampleCodeKey'] : null;
            $genericData['remote_sample'] = 'yes';
        } else {
            $genericData['sample_code'] = (isset($_POST['sampleCode']) && $_POST['sampleCode'] != '') ? $_POST['sampleCode'] : null;
            $genericData['sample_code_key'] = (isset($_POST['sampleCodeKey']) && $_POST['sampleCodeKey'] != '') ? $_POST['sampleCodeKey'] : null;
        }
        $genericData['sample_code_format'] = (isset($_POST['sampleCodeFormat']) && $_POST['sampleCodeFormat'] != '') ? $_POST['sampleCodeFormat'] : null;
        $id = $db->insert($tableName, $genericData);
    }
    $patientId = (isset($_POST['artNo']) && $_POST['artNo'] != '') ? ' and patient id ' . $_POST['artNo'] : '';
    if ($id > 0) {
        // Multi-test result cards entered at registration (LIS / cloud-LIS add form,
        // opt-in via the section's toggle). Saved AFTER the request write so the shared
        // path (GenericTestsService::saveMultiTestResults -- same as the result page)
        // owns the result columns and result_status. requestSampleId is pre-created by
        // insert-sample.php for auto sample codes; otherwise the row was just inserted.
        $gtSampleId = !empty($_POST['requestSampleId']) ? (int) $_POST['requestSampleId'] : (int) $id;
        $gtCardLabs = array_filter((array) ($_POST['testResult']['labId'] ?? []));
        if (!empty($gtCardLabs)) {
            $genericTestsService->saveMultiTestResults($gtSampleId, $_POST, (string) ($_SESSION['userId'] ?? ''));
        }

        $_SESSION['alertMsg'] = _translate("Lab test request added successfully");
        //Add event log

        $eventType = 'add-lab-test-request';
        $action = $_SESSION['userName'] . " added a new request for Patient $patientId with the Sample ID : " . $_POST['sampleCode'];
        $resource = 'lab-test-request';

        $general->activityLog($eventType, $action, $resource);

        $barcode = "";
        if (isset($_POST['printBarCode']) && $_POST['printBarCode'] == 'on') {
            $s = $_POST['sampleCode'];
            $facQuery = "SELECT * FROM facility_details where facility_id=" . (int) $_POST['facilityId'];
            $facResult = $db->rawQuery($facQuery);
            $f = ($facResult[0]['facility_name']) . " | " . $_POST['sampleCollectionDate'];
            $barcode = "?barcode=true&s=$s&f=$f&p=$patientId";
        }

        // "Save and Next" reopens a fresh Add form pre-loaded with the same test type, so the
        // user can register the next sample for that test without re-selecting it. (This also
        // covers the retired "Save and Clone" -- clone-request.php has been removed.)
        if (!empty($_POST['saveNext'])) {
            header("Location:add-request.php?testType=" . urlencode((string) ($_POST['testType'] ?? '')));
        }
        if (empty($_POST['saveNext'])) {
            header("Location:view-requests.php");
        }
    } else {
        $_SESSION['alertMsg'] = _translate("Please try again later");
        header("Location:view-requests.php");
    }
} catch (Throwable $e) {
    // Unless the request row was saved, the user may submit it again.
    ContainerRegistry::get(SampleAccessService::class)->restoreReservation();
    LoggerUtility::logError($e->getMessage(), [
        'last_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError(),
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString()
    ]);
    throw new SystemException($e->getMessage(), $e->getCode(), $e);
}
