<?php

use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Exceptions\SystemException;
use App\Utilities\MiscUtility;
use App\Utilities\PostedFieldUtility;
use App\Utilities\ValidationUtility;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\GenericTestsService;
use App\Services\OutreachService;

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

// What the form sent, before anything below adds a key
$posted = (array) $_POST;
// The lab section's fields, which the edit form does not show
$labFields = [
     'testing_lab_focal_person' => ['vlFocalPerson'],
     'testing_lab_focal_person_phone_number' => ['vlFocalPersonPhoneNumber'],
     'test_platform' => ['testPlatform'],
     'instrument_id' => ['testPlatform'],
     'sample_received_at_hub_datetime' => ['sampleReceivedAtHubOn'],
     'sample_received_at_lab_datetime' => ['sampleReceivedDate'],
     'result_dispatched_datetime' => ['resultDispatchedOn'],
     'lab_tech_comments' => ['labComments'],
];

$tableName = "form_generic";
$testTableName = "generic_test_results";
$vlTestReasonTable = "r_generic_test_reasons";
$fDetails = "facility_details";
$vlResult = null;
$resultStatus = null;
try {
     // Acting as a LIS: the Testing Lab is this install's own lab, not a free
     // choice. The forms already constrain the dropdown, but AJAX endpoints
     // bypass ACL, so the rule only holds if it holds here. No-op on STS and
     // standalone installs, and on any LIS session with no resolved lab.
     $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'sample_id', $_POST['requestSampleId'] ?? null);
     // Same rule for the per-test cards on this form: every card runs at the
     // request's lab, unless that lab already has tests on this sample (referred in).
     // Blank cards are left blank so no phantom test is created.
     if (!empty($_POST['testResult']['labId']) && is_array($_POST['testResult']['labId'])) {
         $_POST['testResult']['labId'] = $general->resolveTestCardLabIds($_POST['testResult']['labId'], $_POST['labId'] ?? null, 'generic_test_results', 'generic_id', $_POST['requestSampleId'] ?? null);
     }

     // The sample id is posted, so the save checks it again: the user's
     // facilities and, in cloud-LIS, the user's lab, as when the page opened it.
     ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('generic-tests', (int) ($_POST['requestSampleId'] ?? 0));
     $_POST = ContainerRegistry::get(OutreachService::class)->applyToPost('generic-tests', $_POST, $db->rawQueryOne(
          'SELECT facility_id, test_type, collection_district_id FROM form_generic WHERE sample_id = ?',
          [(int) ($_POST['requestSampleId'] ?? 0)]
     ) ?: null);
     if (!empty($_POST['facilityId'])) {
          $general->assertFacilityAllowed((int) $_POST['facilityId']);
     }

     $mandatoryFields = [
          $_POST['sampleCode'],
          $_POST['sampleCollectionDate']
     ];
     if (ValidationUtility::validateMandatoryFields($mandatoryFields) === false) {
          $_SESSION['alertMsg'] = _translate("Please enter all mandatory fields to save the test request");
          header("Location:add-vl-request.php");
          die;
     }

     $sarr = $general->getSystemConfig();

     //add province
     // $splitProvince = explode("##", (string) $_POST['province']);
     // if (isset($splitProvince[0]) && trim($splitProvince[0]) !== '') {
     //      $provinceQuery = "SELECT * from geographical_divisions where geo_name='" . $splitProvince[0] . "'";
     //      $provinceInfo = $db->query($provinceQuery);
     //      if (empty($provinceInfo)) {
     //           $db->insert('geographical_divisions', ['geo_name' => $splitProvince[0], 'geo_code' => $splitProvince[1]]);
     //      }
     // }
     if (isset($_POST['sampleCollectionDate']) && trim((string) $_POST['sampleCollectionDate']) !== "") {
          $sampleDate = explode(" ", (string) $_POST['sampleCollectionDate']);
          $_POST['sampleCollectionDate'] = DateUtility::isoDateFormat($sampleDate[0]) . " " . $sampleDate[1];
     } else {
          $_POST['sampleCollectionDate'] = null;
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
     if (trim((string) $_POST['facilityCode']) !== '') {
          $fData = ['facility_code' => $_POST['facilityCode']];
          $db->whereEq('facility_id', (int) ($_POST['facilityId'] ?? 0));
          $id = $db->update($fDetails, $fData);
     }

     if (isset($_POST['gender']) && (trim((string) $_POST['gender']) === 'male' || trim((string) $_POST['gender']) === 'unreported')) {
          $_POST['patientPregnant'] = "N/A";
          $_POST['breastfeeding'] = "N/A";
     }

     $instanceId = '';
     if (isset($_SESSION['instanceId'])) {
          $instanceId = $_SESSION['instanceId'];
     }
     $testingPlatform = '';
     $instrumentId = null;
     if (isset($_POST['testPlatform']) && trim((string) $_POST['testPlatform']) !== '') {
          $platForm = explode("##", (string) $_POST['testPlatform']);
          $testingPlatform = $platForm[0];
          $instrumentId = $platForm[3] ?? null;
     }
     if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== "") {
          $sampleReceivedDateLab = explode(" ", (string) $_POST['sampleReceivedDate']);
          $_POST['sampleReceivedDate'] = DateUtility::isoDateFormat($sampleReceivedDateLab[0]) . " " . $sampleReceivedDateLab[1];
     } else {
          $_POST['sampleReceivedDate'] = null;
     }


     if (isset($_POST['sampleReceivedAtHubOn']) && trim((string) $_POST['sampleReceivedAtHubOn']) !== "") {
          $sampleReceivedAtHubOn = explode(" ", (string) $_POST['sampleReceivedAtHubOn']);
          $_POST['sampleReceivedAtHubOn'] = DateUtility::isoDateFormat($sampleReceivedAtHubOn[0]) . " " . $sampleReceivedAtHubOn[1];
     } else {
          $_POST['sampleReceivedAtHubOn'] = null;
     }

     if (isset($_POST['approvedOn']) && trim((string) $_POST['approvedOn']) !== "") {
          $approvedOn = explode(" ", (string) $_POST['approvedOn']);
          $_POST['approvedOn'] = DateUtility::isoDateFormat($approvedOn[0]) . " " . $approvedOn[1];
     } else {
          $_POST['approvedOn'] = null;
     }

     if (isset($_POST['sampleTestingDateAtLab']) && trim((string) $_POST['sampleTestingDateAtLab']) !== "") {
          $sampleTestingDateAtLab = explode(" ", (string) $_POST['sampleTestingDateAtLab']);
          $_POST['sampleTestingDateAtLab'] = DateUtility::isoDateFormat($sampleTestingDateAtLab[0]) . " " . $sampleTestingDateAtLab[1];
     } else {
          $_POST['sampleTestingDateAtLab'] = null;
     }
     if (isset($_POST['resultDispatchedOn']) && trim((string) $_POST['resultDispatchedOn']) !== "") {
          $resultDispatchedOn = explode(" ", (string) $_POST['resultDispatchedOn']);
          $_POST['resultDispatchedOn'] = DateUtility::isoDateFormat($resultDispatchedOn[0]) . " " . $resultDispatchedOn[1];
     } else {
          $_POST['resultDispatchedOn'] = null;
     }
     if (isset($_POST['sampleDispatchedDate']) && trim((string) $_POST['sampleDispatchedDate']) !== "") {
          $sampleDispatchedDate = explode(" ", (string) $_POST['sampleDispatchedDate']);
          $_POST['sampleDispatchedDate'] = DateUtility::isoDateFormat($sampleDispatchedDate[0]) . " " . $sampleDispatchedDate[1];
     } else {
          $_POST['sampleDispatchedDate'] = null;
     }

     if (isset($_POST['newRejectionReason']) && trim((string) $_POST['newRejectionReason']) !== "") {
          $rejectionReasonQuery = "SELECT rejection_reason_id FROM r_generic_sample_rejection_reasons where rejection_reason_name='" . $db->escape((string) $_POST['newRejectionReason']) . "' OR rejection_reason_name='" . $db->escape(strtolower((string) $_POST['newRejectionReason'])) . "' OR rejection_reason_name='" . $db->escape(strtolower((string) $_POST['newRejectionReason'])) . "'";
          $rejectionResult = $db->rawQuery($rejectionReasonQuery);
          if (!isset($rejectionResult[0]['rejection_reason_id'])) {
               $data = [
                    'rejection_reason_name' => $_POST['newRejectionReason'],
                    'rejection_type' => 'general',
                    'rejection_reason_status' => 'active',
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
               ];
               $id = $db->insert('r_generic_sample_rejection_reasons', $data);
               $_POST['rejectionReason'] = $id;
          } else {
               $_POST['rejectionReason'] = $rejectionResult[0]['rejection_reason_id'];
          }
     }

     // 'yes' or 'no' when the form showed the question; null when it did not (the
     // multi-test form hides it), and then the saved rejection is left as it is.
     // The status used to be set on an array that was replaced below, so a
     // rejection saved here never moved the sample.
     $rejectionAnswer = $_POST['isSampleRejected'] ?? null;
     if ($rejectionAnswer === 'yes') {
          $resultStatus = REJECTED;
     } elseif ($rejectionAnswer === 'no') {
          // Un-rejected: back to where a received sample waits, as on the result page.
          $db->whereEq('sample_id', (int) ($_POST['requestSampleId'] ?? 0));
          if ((int) $db->getValue($tableName, 'result_status') === REJECTED) {
               $resultStatus = ($general->isSTSInstance() && ($_SESSION['accessType'] ?? '') === 'collection-site')
                    ? RECEIVED_AT_CLINIC
                    : RECEIVED_AT_TESTING_LAB;
          }
     }

     // Result-change history is stored as a JSON array of {usr, msg, dtime} entries.
     // The hidden field carries the base64-encoded existing history; MiscUtility::parseResultChangeHistory
     // tolerates both the JSON format and any legacy "##"/"vlsm" rows that predate the migration.
     $resultChangeHistory = MiscUtility::parseResultChangeHistory(
          base64_decode((string) ($_POST['reasonForResultChangesHistory'] ?? ''))
     );
     if (isset($_POST['reasonForResultChanges']) && trim((string) $_POST['reasonForResultChanges']) !== '') {
          $resultChangeHistory[] = ['usr' => $_SESSION['userId'], 'msg' => $_POST['reasonForResultChanges'], 'dtime' => DateUtility::getCurrentDateTime()];
     }
     $resultChangeHistoryJson = !empty($resultChangeHistory) ? json_encode($resultChangeHistory) : null;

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


     //Update patient Information in Patients Table
     //$systemPatientCode = $patientsService->savePatient($_POST, 'form_generic');

     $genericData = [
          'vlsm_instance_id' => $instanceId,
          'vlsm_country_id' => $formId,
          //'system_patient_code' => $systemPatientCode,
          'sample_reordered' => $_POST['sampleReordered'] ?? 'no',
          'external_sample_code' => (isset($_POST['serialNo']) && $_POST['serialNo'] != '' ? $_POST['serialNo'] : null),
          'facility_id' => (isset($_POST['facilityId']) && $_POST['facilityId'] != '') ? $_POST['facilityId'] : null,
          'collection_district_id' => $_POST['collectionDistrictId'],
          'collection_place' => $_POST['collectionPlace'],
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
          'is_sample_rejected' => (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] != '') ? $_POST['isSampleRejected'] : null,
          'reason_for_sample_rejection' => (isset($_POST['rejectionReason']) && $_POST['rejectionReason'] != '') ? $_POST['rejectionReason'] : null,
          'rejection_on' => (empty($_POST['rejectionDate'])) ? null : DateUtility::isoDateFormat($_POST['rejectionDate']),
          // result, interpretation, tested_by and reviewed/approved fields are owned by the result page
          // (update-generic-test-result-helper.php). A request edit must NOT write them, or an
          // already-resulted sample loses its result. Omitting them here leaves those columns untouched.
          'date_test_ordered_by_physician' => DateUtility::isoDateFormat($_POST['dateOfDemand'] ?? ''),
          'lab_tech_comments' => (isset($_POST['labComments']) && trim((string) $_POST['labComments']) !== '') ? trim((string) $_POST['labComments']) : null,
          'funding_source' => (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') ? base64_decode((string) $_POST['fundingSource']) : null,
          'implementing_partner' => (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') ? base64_decode((string) $_POST['implementingPartner']) : null,
          'test_number' => (isset($_POST['viralLoadNo']) && $_POST['viralLoadNo'] != '') ? $_POST['viralLoadNo'] : null,
          'last_modified_datetime' => DateUtility::getCurrentDateTime(),
          'test_type' => $_POST['testType'],
          'sub_tests' => (isset($_POST['subTestResult']) && is_array($_POST['subTestResult'])) ? implode("##", $_POST['subTestResult']) : $_POST['subTestResult'],
          'test_type_form' => json_encode($_POST['dynamicFields']),
          'data_sync' => 0,
     ];

     if ($rejectionAnswer !== 'yes' && $rejectionAnswer !== 'no') {
          unset($genericData['is_sample_rejected'], $genericData['reason_for_sample_rejection'], $genericData['rejection_on']);
     }

     // only if result status has changed, let us update
     if ($resultStatus !== null) {
          $genericData['result_status'] = $resultStatus;
     }

     // Persist the result-change history (only when there is something to store, so an
     // unparseable legacy value is left untouched instead of being wiped).
     if ($resultChangeHistoryJson !== null) {
          $genericData['reason_for_test_result_changes'] = $resultChangeHistoryJson;
     }

     $genericData['last_modified_by'] = $_SESSION['userId'] ?? $_POST['userId'] ?? null;

     if ($general->isSTSInstance()) {
          $genericData['remote_sample_code'] = (isset($_POST['sampleCode']) && $_POST['sampleCode'] != '') ? $_POST['sampleCode'] : null;
     } elseif ($_POST['sampleCodeCol'] != '') {
          $genericData['sample_code'] = (isset($_POST['sampleCodeCol']) && $_POST['sampleCodeCol'] != '') ? $_POST['sampleCodeCol'] : null;
     }



     $genericData['patient_first_name'] = $general->crypto('doNothing', $_POST['patientFirstName'], $genericData['patient_id']);


     $db->whereEq('sample_id', (int) $_POST['requestSampleId']);
     // The form may not show every field the API sets: keep the saved ones
     $genericData = PostedFieldUtility::keepUnposted($genericData, $posted, $labFields);
     $id = $db->update($tableName, $genericData);

     // Multi-test result cards from the edit form (LIS / cloud-LIS, opt-in via the
     // section's toggle). Persisted AFTER the request-field update so the shared
     // write path (GenericTestsService::saveMultiTestResults -- same as the result
     // page) owns the result columns and result_status. Runs only when a card was
     // actually filled or an existing test's deletion was confirmed; an opted-out
     // or untouched section posts nothing and leaves results untouched.
     $gtCardLabs = array_filter((array) ($_POST['testResult']['labId'] ?? []));
     if (!empty($gtCardLabs) || !empty($_POST['deletedTestIds'])) {
          // The test cards also save the lab fields they are given
          foreach (array_merge(...array_values($labFields)) as $field) {
               if (!array_key_exists($field, $posted)) {
                    unset($_POST[$field]);
               }
          }
          $genericTestsService->saveMultiTestResults((int) $_POST['requestSampleId'], $_POST, (string) ($_SESSION['userId'] ?? ''));
     }
     if ($id === true) {
          $_SESSION['alertMsg'] = _translate("Request updated successfully");
          //Add event log

          $eventType = 'update-lab-test-request';
          $action = $_SESSION['userName'] . ' updated request with the sample id ' . $_POST['sampleCode'];
          $resource = 'lab-test-request';

          $general->activityLog($eventType, $action, $resource);
     } else {
          $_SESSION['alertMsg'] = _translate("Please try again later");
     }
     header("Location:view-requests.php");
} catch (Throwable $e) {
     throw new SystemException($e->getMessage(), $e->getCode(), $e);
}
