<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Utilities\HeldBackPatient;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\PostedFieldUtility;
use App\Utilities\SampleStatusUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\StorageService;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Services\SampleAccessService;
use App\Exceptions\SystemException;
use App\Utilities\ValidationUtility;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

/** @var StorageService $storageService */
$storageService = ContainerRegistry::get(StorageService::class);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$formId = (int) $general->getGlobalConfig('vl_form');


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

// Which result fields this form actually sent. Taken before anything below can add a
// key, so an absent field cannot look present.
//
// VL edit forms differ by country -- the PNG one carries no sample-testing date while
// its result form does -- and writing a result column the form never rendered blanks
// whatever was there. Keyed on what was posted rather than on a country list.
$resultColumnsOwnedByTheForm = [
    'sample_tested_datetime'     => 'sampleTestingDateAtLab',
    'result_dispatched_datetime' => 'resultDispatchedOn',
    'result_reviewed_by'         => 'reviewedBy',
    'result_reviewed_datetime'   => 'reviewedOn',
    'tested_by'                  => 'testedBy',
    'result_approved_by'         => 'approvedBy',
    'result_approved_datetime'   => 'approvedOnDateTime',
    'lab_tech_comments'          => 'labComments',
    'reason_for_failure'         => 'reasonForFailure',
    // The rest of the lab section, which a clinic user does not see
    // An answer can switch a field off. The section is there when the rejection question is
    'result_modified' => [...VlService::RESULT_FORM_KEYS, 'isSampleRejected'],
    'sample_received_at_lab_datetime' => 'sampleReceivedDate',
    'vl_test_platform' => ['testingPlatform', 'isSampleRejected'],
    'instrument_id' => ['testingPlatform', 'isSampleRejected'],
    'sample_received_at_hub_datetime' => 'sampleReceivedAtHubOn',
    'vl_focal_person' => 'vlFocalPerson',
    'vl_focal_person_phone_number' => 'vlFocalPersonPhoneNumber',
    'recommended_corrective_action' => 'correctiveAction',
    'cv_number' => 'cvNumber',
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_intersect((array) $postKey, array_keys((array) $_POST)) !== []) {
        $resultColumnsPosted[] = $column;
    }
}
// The result itself is guarded the same way, but as a group: result, log, absolute and
// category are all derived from one entry. Rejecting the sample still clears it.
$keepSavedResult = VlService::mustKeepSavedResult((array) $_POST);

$tableName = "form_vl";
$tableName1 = "activity_log";
$vlTestReasonTable = "r_vl_test_reasons";
$fDetails = "facility_details";
$vl_result_category = null;
$vlResult = null;
$logVal = null;
$absDecimalVal = null;
$absVal = null;
$txtVal = null;
$finalResult = null;
$resultStatus = null;

$instanceId = $general->getInstanceId();

try {
     // Acting as a LIS: the Testing Lab is this install's own lab, not a free
     // choice. The forms already constrain the dropdown, but AJAX endpoints
     // bypass ACL, so the rule only holds if it holds here. No-op on STS and
     // standalone installs, and on any LIS session with no resolved lab.
     $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'vl_sample_id', $_POST['vlSampleId'] ?? null);

     // The sample id is posted, so the save checks it again: the user's
     // facilities and, in cloud-LIS, the user's lab, as when the page opened it.
     $sampleAccess->assertCanEdit('vl', (int) ($_POST['vlSampleId'] ?? 0));
     if (!empty($_POST['facilityId'])) {
          $general->assertFacilityAllowed((int) $_POST['facilityId']);
     }

     $mandatoryFields = [
          $_POST['vlSampleId'],
          $_POST['sampleCode'],
          $_POST['sampleCollectionDate']
     ];
     // Back to this sample's edit page, not the add page, when the save is refused
     $editPage = $sampleAccess->url('/vl/requests/edit-vl-request.php', (int) $_POST['vlSampleId']);
     if (ValidationUtility::validateMandatoryFields($mandatoryFields) === false) {
          $_SESSION['alertMsg'] = _translate("Please enter all mandatory fields to save the test request");
          MiscUtility::redirect($editPage);
          die;
     }

     if ($formId == '5') {
          $_POST['vlResult'] = $_POST['finalViralLoadResult'] ?? $_POST['cphlVlResult'] ?? $_POST['vlResult'] ?? null;
     }

     // Let us process the result entered by the user
     $processedResults = $vlService->processViralLoadResultFromForm($_POST);

     // Refused before anything is written
     if (VlService::refusesResultWithoutPlatform((array) $_POST, $processedResults, $keepSavedResult)) {
          $_SESSION['alertMsg'] = _translate("Nothing was saved. Please choose the testing platform for the result.");
          MiscUtility::redirect($editPage);
     }

     //add province
     $splitProvince = explode("##", (string) $_POST['province']);
     if (isset($splitProvince[0]) && trim($splitProvince[0]) !== '') {
          $provinceQuery = "SELECT * from geographical_divisions where geo_name=?";
          $provinceInfo = $db->rawQueryOne($provinceQuery, [$splitProvince[0]]);
          if (empty($provinceInfo)) {
               $db->insert(
                    'geographical_divisions',
                    ['geo_name' => $splitProvince[0], 'geo_code' => $splitProvince[1]]
               );
          }
     }

     // The "other" box. Resolved through the same path as an API-supplied regimen, so a
     // value typed here and one posted by an EMR cannot end up registered differently.
     //
     // The lookup this replaces passed no bind parameters to a query holding a `?`, so it
     // matched nothing and the branch below it inserted a fresh row on every save --
     // re-typing an existing regimen added a duplicate to the dropdown rather than reusing
     // it. resolveArtRegimen() matches art_code, then the alias table, and inserts only
     // when both miss.
     if (isset($_POST['newArtRegimen']) && trim((string) $_POST['newArtRegimen']) !== "") {
          $_POST['artRegimen'] = $vlService->resolveArtRegimen($_POST['newArtRegimen'], 'form');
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

     $testingPlatform = null;
     $instrumentId = null;
     if (isset($_POST['testingPlatform']) && trim((string) $_POST['testingPlatform']) !== '') {
          $platForm = explode("##", (string) $_POST['testingPlatform']);
          $testingPlatform = $platForm[0];
          $instrumentId = $platForm[3];
     }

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

     //Update patient Information in Patients Table
     //$systemPatientCode = $patientsService->savePatient($_POST, 'form_vl');

     $isRejected = $processedResults['isRejected'];
     $finalResult = $processedResults['finalResult'];
     $absDecimalVal = $processedResults['absDecimalVal'];
     $absVal = $processedResults['absVal'];
     $logVal = $processedResults['logVal'];
     $txtVal = $processedResults['txtVal'];
     $hivDetection = $processedResults['hivDetection'];
     $resultStatus = $processedResults['resultStatus'] ?? $resultStatus;


     if (isset($_POST['reasonForVLTesting']) && trim((string) $_POST['reasonForVLTesting']) !== "" && !is_numeric($_POST['reasonForVLTesting'])) {
          $reasonQuery = "SELECT test_reason_id FROM r_vl_test_reasons WHERE test_reason_name= ?";
          $reasonResult = $db->rawQueryOne($reasonQuery, [$_POST['reasonForVLTesting']]);
          if (isset($reasonResult['test_reason_id']) && $reasonResult['test_reason_id'] != '') {
               $_POST['reasonForVLTesting'] = $reasonResult['test_reason_id'];
          } else {
               $data = [
                    'test_reason_name' => $_POST['reasonForVLTesting'],
                    'test_reason_status' => 'active'
               ];
               $id = $db->insert('r_vl_test_reasons', $data);
               $_POST['reasonForVLTesting'] = $id;
          }
     }

     if (isset($_POST['treatmentIndication']) && $_POST['treatmentIndication'] == "Other") {
          $_POST['treatmentIndication'] = $_POST['newTreatmentIndication'] . '_Other';
     }



     $vlData = [
          'vlsm_instance_id' => $instanceId,
          'vlsm_country_id' => $formId,
          'sample_reordered' => $_POST['sampleReordered'] ?? 'no',
          'external_sample_code' => $_POST['serialNo'] ?? null,
          'facility_id' => $_POST['facilityId'] ?? null,
          //'system_patient_code' => $systemPatientCode,
          'sample_collection_date' => DateUtility::isoDateFormat($_POST['sampleCollectionDate'] ?? '', true),
          'sample_dispatched_datetime' => DateUtility::isoDateFormat($_POST['sampleDispatchedDate'] ?? '', true),
          'patient_gender' => $_POST['gender'] ?? null,
          'health_insurance_code' => $_POST['healthInsuranceCode'] ?? null,
          //'key_population' => $_POST['keyPopulation'] ?? null,
          'patient_dob' => DateUtility::isoDateFormat($_POST['dob'] ?? ''),
          'patient_last_name' => $_POST['patientLastName'] ?? null,
          'patient_age_in_years' => $_POST['ageInYears'] ?? null,
          'patient_age_in_months' => $_POST['ageInMonths'] ?? null,
          'is_patient_pregnant' => $_POST['patientPregnant'] ?? null,
          'no_of_pregnancy_weeks' => $_POST['noOfPregnancyWeeks'] ?? null,
          'is_patient_breastfeeding' => $_POST['breastfeeding'] ?? null,
          'no_of_breastfeeding_weeks' => $_POST['noOfBreastfeedingWeeks'] ?? null,
          'pregnancy_trimester' => $_POST['trimester'] ?? null,
          'patient_has_active_tb' => $_POST['activeTB'] ?? null,
          'patient_active_tb_phase' => $_POST['tbPhase'] ?? null,
          'patient_art_no' => $_POST['artNo'] ?? null,
          'is_patient_new' => $_POST['isPatientNew'] ?? null,
          'treatment_duration' => $_POST['treatmentDuration'] ?? null,
          'treatment_indication' => $_POST['treatmentIndication'] ?? null,
          'treatment_initiated_date' => DateUtility::isoDateFormat($_POST['dateOfArtInitiation'] ?? ''),
          'treatment_duration_precise' => (isset($_POST['treatmentDurationPrecise']) && $_POST['treatmentDurationPrecise'] != "More than 12 Months") ? $_POST['treatmentDurationPrecise'] : ($_POST['treatmentDurationPrecise1'] ?? ''),
          'last_cd4_result' => $_POST['cd4Result'] ?? null,
          'last_cd4_percentage' => $_POST['cd4Percentage'] ?? null,
          'last_cd4_date' => DateUtility::isoDateFormat($_POST['cd4Date'] ?? ''),
          'last_cd8_result' => $_POST['cd8Result'] ?? null,
          'last_cd8_date' => DateUtility::isoDateFormat($_POST['cd8Date'] ?? ''),
          'current_regimen' => $_POST['artRegimen'] ?? null,
          'has_patient_changed_regimen' => $_POST['hasChangedRegimen'] ?? null,
          'reason_for_regimen_change' => $_POST['reasonForArvRegimenChange'] ?? null,
          'regimen_change_date' => DateUtility::isoDateFormat($_POST['dateOfArvRegimenChange'] ?? ''),
          'line_of_treatment' => $_POST['lineOfTreatment'] ?? null,
          'line_of_treatment_failure_assessed' => $_POST['lineOfTreatmentFailureAssessed'] ?? null,
          'date_of_initiation_of_current_regimen' => DateUtility::isoDateFormat($_POST['regimenInitiatedOn'] ?? ''),
          'patient_mobile_number' => $_POST['patientPhoneNumber'] ?? null,
          'consent_to_receive_sms' => $_POST['receiveSms'] ?? 'no',
          'specimen_type' => $_POST['specimenType'] ?? null,
          'location_of_sample_collection' => $_POST['locationOfSampleCollection'] ?? null,
          'plasma_conservation_temperature' => $_POST['conservationTemperature'] ?? null,
          'plasma_conservation_duration' => $_POST['durationOfConservation'] ?? null,
          'arv_adherance_percentage' => $_POST['arvAdherence'] ?? null,
          'reason_for_vl_testing' => $_POST['controlVlTestingType'][$_POST['reasonForVLTesting']] ?? $_POST['reasonForVLTesting'],
          'reason_for_vl_testing_other' => $_POST['newreasonForVLTesting'] ?? null,
          /* 'control_vl_testing_type' => $_POST['controlVlTestingType'][$_POST['reasonForVLTesting']] ?? null,
             'coinfection_type' => $_POST['coinfectionType'] ?? null, */
          'last_viral_load_result' => $_POST['lastViralLoadResult'] ?? null,
          'last_viral_load_date' => DateUtility::isoDateFormat($_POST['lastViralLoadTestDate'] ?? ''),
          'community_sample' => $_POST['communitySample'] ?? null,
          'last_vl_date_routine' => DateUtility::isoDateFormat($_POST['rmTestingLastVLDate'] ?? null),
          'last_vl_result_routine' => $_POST['rmTestingVlValue'] ?? null,
          'last_vl_date_recency' => DateUtility::isoDateFormat($_POST['confirmRecencyTestingLastVLDate'] ?? ''),
          'last_vl_result_recency' => $_POST['confirmRecencyTestingVlValue'] ?? null,
          'last_vl_sample_type_routine' => $_POST['rmLastVLTestSampleType'] ?? null,
          'last_vl_date_failure_ac' => DateUtility::isoDateFormat($_POST['repeatTestingLastVLDate'] ?? null),
          'last_vl_result_failure_ac' => $_POST['repeatTestingVlValue'] ?? null,
          'last_vl_sample_type_failure_ac' => $_POST['repeatLastVLTestSampleType'] ?? null,
          'last_vl_date_failure' => DateUtility::isoDateFormat($_POST['suspendTreatmentLastVLDate'] ?? ''),
          'last_vl_result_failure' => $_POST['suspendTreatmentVlValue'] ?? null,
          'last_vl_sample_type_failure' => $_POST['suspendLastVLTestSampleType'] ?? null,
          'request_clinician_name' => $_POST['reqClinician'] ?? null,
          'request_clinician_phone_number' => $_POST['reqClinicianPhoneNumber'] ?? null,
          'test_requested_on' => DateUtility::isoDateFormat($_POST['requestDate'] ?? null),
          'test_request_date' => DateUtility::isoDateFormat($_POST['testRequestDate'] ?? '', true),
          'cv_number' => $_POST['cvNumber'] ?? null,
          // 'lab_assigned_code' is set below, only when the field was actually
          // submitted, so non-LIS forms (where the input isn't rendered) don't
          // wipe the existing lab code on every request edit.
          'vl_focal_person' => $_POST['vlFocalPerson'] ?? null,
          'vl_focal_person_phone_number' => $_POST['vlFocalPersonPhoneNumber'] ?? null,
          'lab_id' => $_POST['labId'] ?? null,
          'vl_test_platform' => $testingPlatform ?? null,
          'instrument_id' => $instrumentId ?? null,
          'sample_received_at_hub_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedAtHubOn'] ?? '', true),
          'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true),
          'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['sampleTestingDateAtLab'] ?? '', true),
          'result_dispatched_datetime' => DateUtility::isoDateFormat($_POST['resultDispatchedOn'] ?? '', true),
          'result_value_hiv_detection' => $hivDetection,
          'reason_for_failure' => $_POST['reasonForFailure'] ?? null,
          'is_sample_rejected' => $_POST['isSampleRejected'] ?? null,
          'reason_for_sample_rejection' => (isset($_POST['rejectionReason']) && trim((string) $_POST['rejectionReason']) !== '') ? $_POST['rejectionReason'] : null,
          'recommended_corrective_action' => (isset($_POST['correctiveAction']) && trim((string) $_POST['correctiveAction']) !== '') ? $_POST['correctiveAction'] : null,
          'rejection_on' => DateUtility::isoDateFormat($_POST['rejectionDate'] ?? ''),
          'result_value_absolute' => $absVal ?? null,
          'result_value_absolute_decimal' => $absDecimalVal ?? null,
          'result_value_text' => $txtVal ?? null,
          'result' => $finalResult ?? null,
          'result_value_log' => $logVal ?? null,
          'result_reviewed_by' => $_POST['reviewedBy'] ?? null,
          'result_reviewed_datetime' => DateUtility::isoDateFormat($_POST['reviewedOn'] ?? '', true),
          'tested_by' => $_POST['testedBy'] ?? null,
          'result_approved_by' => $_POST['approvedBy'] ?? null,
          'result_approved_datetime' => DateUtility::isoDateFormat($_POST['approvedOnDateTime'] ?? '', true),
          'date_test_ordered_by_physician' => DateUtility::isoDateFormat($_POST['dateOfDemand'] ?? ''),
          'lab_tech_comments' => $_POST['labComments'] ?? null,
          'funding_source' => (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') ? base64_decode((string) $_POST['fundingSource']) : null,
          'implementing_partner' => (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') ? base64_decode((string) $_POST['implementingPartner']) : null,
          'vl_test_number' => $_POST['viralLoadNo'] ?? null,
          'last_modified_datetime' => DateUtility::getCurrentDateTime(),
          // Flag the row for the next results sync. Without it a rejection or result
          // saved here stayed on the lab and never reached the STS.
          'data_sync' => 0,
          'manual_result_entry' => 'yes',
          'last_modified_by' => $_SESSION['userId'] ?? $_POST['userId'] ?? null,
     ];

     $db->whereEq('vl_sample_id', (int) $_POST['vlSampleId']);
     $getPrevResult = $db->getOne('form_vl');
     // The result counts as modified when the value changed or the sample flipped
     // between rejected and not rejected -- the same rule the change history is logged on.
     $previousState = ['result' => $getPrevResult['result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
     $currentState = [
          'result' => $keepSavedResult ? $getPrevResult['result'] : $finalResult,
          // What the form does not show has not changed
          'is_sample_rejected' => array_key_exists('isSampleRejected', (array) $_POST)
               ? $_POST['isSampleRejected']
               : $previousState['is_sample_rejected'],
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


     $vlData['patient_first_name'] = $_POST['patientFirstName'] ?? '';
     $vlData['patient_middle_name'] = $_POST['patientMiddleName'] ?? '';
     $vlData['patient_last_name'] = $_POST['patientLastName'] ?? '';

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
     // Drop every result column this form did not send, so an edit cannot blank a
     // result column the form never offered. Same defect fixed for Custom Tests in
     // b20503799 and for TB in 2a7c80af3.
     foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
         if (!in_array($column, $resultColumnsPosted, true)) {
             unset($vlData[$column]);
         }
     }

     // The review and approval belonged to the result or rejection that is gone
     if ($leavesWaiting) {
          $vlData = SampleStatusUtility::withoutSignoff($vlData);
     }

     // A kept result is dropped below, after the PNG columns are merged in
     if (!$keepSavedResult) {
          $vlData = $vlService->sanitizeResultColumnsForWrite($vlData, 'edit-vl-request');
          $vlData['vl_result_category'] = $vlService->getVLResultCategory(
              $vlData['result_status'] ?? null,
              $vlData['result']
          );
     }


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
     if ($keepSavedResult) {
          $vlData = VlService::withoutResultColumns($vlData);
     }

     // Only touch lab_assigned_code when the field was part of the submitted
     // form. On non-LIS instances the input isn't rendered, so the key is absent
     // and we must preserve the previously stored value instead of nulling it.
     if (array_key_exists('labAssignedCode', $_POST)) {
          $vlData['lab_assigned_code'] = $_POST['labAssignedCode'];
     }

     $vlData['is_encrypted'] = null;
     if (isset($_POST['encryptPII']) && $_POST['encryptPII'] == 'yes') {
          $vlData = CommonService::encryptPatientDetails(
               $vlData,
               ['patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name'],
               (string) $general->getGlobalConfig('key')
          );
     }
     $vlData = $general->keepHiddenPatientDetails(
          $vlData,
          $tableName,
          'vl_sample_id',
          (int) $_POST['vlSampleId'],
          ['patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name']
     );

     if ($general->isSTSInstance()) {
          $savedPatient = $db->rawQueryOne(
               'SELECT is_encrypted, remote_sample FROM form_vl WHERE vl_sample_id = ?',
               [(int) $_POST['vlSampleId']]
          ) ?: [];
          if (HeldBackPatient::isWithheldFromSts($savedPatient, 'vl', (int) $formId)) {
               $vlData = HeldBackPatient::withoutStsEntry($vlData);
          }
     }

     $vlData = SampleStatusUtility::withoutStaleRejection($vlData, $_POST);
     // A form without the rejection question (a collection site's edit, say) must
     // not undo a rejection it never showed: keep the stored answer, reason and date
     if (!array_key_exists('isSampleRejected', $_POST)) {
          unset($vlData['is_sample_rejected'], $vlData['reason_for_sample_rejection'], $vlData['rejection_on']);
     }

     // A signer this session's lab may not name is not saved: see withSignersInScope().
     $vlData = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($vlData, 'form_vl', 'vl_sample_id', (int) $_POST['vlSampleId']);
     $db->whereEq('vl_sample_id', (int) $_POST['vlSampleId']);
     // The form may not show every field the API sets: keep the saved ones
     $vlData = PostedFieldUtility::keepUnposted($vlData, $_POST);
     $id = $db->update($tableName, $vlData);
     if ($id === true) {
          $_SESSION['alertMsg'] = _translate("VL request updated successfully");

          $eventType = 'update-vl-request';
          $action = $_SESSION['userName'] . ' updated VL request with the sample id ' . $_POST['sampleCode'];
          $resource = 'vl-request';

          $general->activityLog($eventType, $action, $resource);
     } else {
          $_SESSION['alertMsg'] = _translate("Please try again later");
     }
     MiscUtility::redirect("/vl/requests/vl-requests.php");
} catch (Throwable $exc) {
     // A refusal, such as a sample of another lab, is shown as one, not as a failed save.
     if ($exc instanceof SystemException && $exc->getCode() >= 400 && $exc->getCode() < 500) {
          throw $exc;
     }
     throw new SystemException($exc->getMessage(), 500, $exc);
}
