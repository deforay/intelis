<?php

use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\PatientsService;
use App\Exceptions\SystemException;
use App\Utilities\PostedFieldUtility;
use App\Utilities\ValidationUtility;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Utilities\SampleStatusUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

$formId = (int) $general->getGlobalConfig('vl_form');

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
    'sample_tested_datetime'     => 'sampleTestingDateAtLab',
    'result_dispatched_datetime' => 'resultDispatchedOn',
    'result_reviewed_by'         => 'reviewedBy',
    'result_reviewed_datetime'   => 'reviewedOn',
    'tested_by'                  => 'testedBy',
    'result_approved_by'         => 'approvedBy',
    'result_approved_datetime'   => 'approvedOnDateTime',
    'lab_tech_comments'          => 'labComments',
    // The rest of the lab section, which a clinic user does not see
    // An answer can switch a field off. The section is there when the rejection question is
    'result_modified' => ['cd4Result', 'isSampleRejected'],
    'sample_received_at_lab_datetime' => 'sampleReceivedDate',
    'cd4_result' => ['cd4Result', 'isSampleRejected'],
    'cd4_result_percentage' => ['cd4ResultPercentage', 'isSampleRejected'],
    'crag_test_results' => ['crAgResults', 'isSampleRejected'],
    'cd4_test_platform' => ['testingPlatform', 'isSampleRejected'],
    'instrument_id' => ['testingPlatform', 'isSampleRejected'],
];
$resultColumnsPosted = [];
foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
    if (array_intersect((array) $postKey, array_keys((array) $_POST)) !== []) {
        $resultColumnsPosted[] = $column;
    }
}

$tableName = "form_cd4";
$tableName1 = "activity_log";
$vlTestReasonTable = "r_cd4_test_reasons";
$fDetails = "facility_details";
$status = null;
$instanceId = $general->getInstanceId();

try {
     // Acting as a LIS: the Testing Lab is this install's own lab, not a free
     // choice. The forms already constrain the dropdown, but AJAX endpoints
     // bypass ACL, so the rule only holds if it holds here. No-op on STS and
     // standalone installs, and on any LIS session with no resolved lab.
     $_POST['labId'] = $general->resolveRequestLabId($_POST['labId'] ?? null, $tableName, 'cd4_id', $_POST['cd4SampleId'] ?? null);


     // The sample id is posted, so the save checks it again: the user's
     // facilities and, in cloud-LIS, the user's lab, as when the page opened it.
     ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('cd4', (int) ($_POST['cd4SampleId'] ?? 0));
     if (!empty($_POST['facilityId'])) {
          $general->assertFacilityAllowed((int) $_POST['facilityId']);
     }

     $mandatoryFields = [
          $_POST['cd4SampleId'],
          $_POST['sampleCode'],
          $_POST['sampleCollectionDate']
     ];
     if (ValidationUtility::validateMandatoryFields($mandatoryFields) === false) {
          $_SESSION['alertMsg'] = _translate("Please enter all mandatory fields to save the test request");
          header("Location:cd4-add-request.php");
          exit(0);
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

     // The "other" box. CD4 shares r_vl_art_regimen with VL, so this resolves through the
     // same path as the VL helpers and the API rather than registering regimens its own way.
     //
     // The lookup this replaces passed no bind parameters to a query holding a `?`, so it
     // matched nothing and the branch below it inserted a fresh row on every save --
     // re-typing an existing regimen added a duplicate to the dropdown rather than reusing
     // it, in a table VL reads too. resolveArtRegimen() matches art_code, then the alias
     // table, and inserts only when both miss.
     if (isset($_POST['newArtRegimen']) && trim((string) $_POST['newArtRegimen']) !== "") {
          $_POST['artRegimen'] = $vlService->resolveArtRegimen($_POST['newArtRegimen'], 'form');
     }


     //update facility code
     if (trim((string) $_POST['facilityCode']) !== '') {
          $fData = ['facility_code' => $_POST['facilityCode']];
          $db->whereEq('facility_id', (int) ($_POST['facilityId'] ?? 0));
          $id = $db->update($fDetails, $fData);
     }

     if (isset($_POST['gender']) && trim((string) $_POST['gender']) === 'male') {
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
                         FROM r_cd4_sample_rejection_reasons
                         WHERE rejection_reason_name like ?";
          $rejectionResult = $db->rawQueryOne($rejectionReasonQuery, [$_POST['newRejectionReason']]);
          if (empty($rejectionResult)) {
               $data = [
                    'rejection_reason_name' => $_POST['newRejectionReason'],
                    'rejection_type' => 'general',
                    'rejection_reason_status' => 'active',
                    'updated_datetime' => DateUtility::getCurrentDateTime()
               ];
               $id = $db->insert('r_cd4_sample_rejection_reasons', $data);
               $_POST['rejectionReason'] = $db->getInsertId();
          } else {
               $_POST['rejectionReason'] = $rejectionResult['rejection_reason_id'];
          }
     }

     if ($_POST['reasonForCD4Testing'] == "baselineInitiation") {
          $lastDate = $_POST['baselineInitiationLastCd4Date'];
          $lastResult = $_POST['baselineInitiationLastCd4Result'];
          $lastResultPercentage = $_POST['baselineInitiationLastCd4ResultPercentage'];
          $lastCrAgResult = $_POST['baselineInitiationLastCrAgResult'];
     } elseif ($_POST['reasonForCD4Testing'] == "assessmentAHD") {
          $lastDate = $_POST['assessmentAHDLastCd4Date'];
          $lastResult = $_POST['assessmentAHDLastCd4Result'];
          $lastResultPercentage = $_POST['assessmentAHDLastCd4ResultPercentage'];
          $lastCrAgResult = $_POST['assessmentAHDLastCrAgResult'];
     } elseif ($_POST['reasonForCD4Testing'] == "treatmentCoinfection") {
          $lastDate = $_POST['treatmentCoinfectionLastCd4Date'];
          $lastResult = $_POST['treatmentCoinfectionLastCd4Result'];
          $lastResultPercentage = $_POST['treatmentCoinfectionLastCd4ResultPercentage'];
          $lastCrAgResult = $_POST['treatmentCoinfectionLastCrAgResult'];
     }

     //set cd4 test reason
     if (isset($_POST['reasonForCD4Testing']) && trim((string) $_POST['reasonForCD4Testing']) !== "" && !is_numeric($_POST['reasonForCD4Testing'])) {

          if ($_POST['reasonForCD4Testing'] == "other") {
               $_POST['reasonForCD4Testing'] = $_POST['newreasonForCD4Testing'];
          }
          $reasonQuery = "SELECT test_reason_id FROM r_cd4_test_reasons
                              WHERE test_reason_name= ?";
          $reasonResult = $db->rawQuery($reasonQuery, [$_POST['reasonForCD4Testing']]);
          if (isset($reasonResult[0]['test_reason_id']) && $reasonResult[0]['test_reason_id'] != '') {
               $_POST['reasonForCD4Testing'] = $reasonResult[0]['test_reason_id'];
          } else {
               $data = ['test_reason_name' => $_POST['reasonForCD4Testing'], 'test_reason_status' => 'active'];
               $id = $db->insert('r_cd4_test_reasons', $data);
               $_POST['reasonForCD4Testing'] = $id;
          }
     }
     //update facility emails
     if (trim((string) $_POST['emailHf']) !== '') {
          $fData = ['facility_emails' => $_POST['emailHf']];
          $db->whereEq('facility_id', (int) ($_POST['facilityId'] ?? 0));
          $id = $db->update($fDetails, $fData);
     }


     if (isset($_POST['treatmentIndication']) && $_POST['treatmentIndication'] == "Other") {
          $_POST['treatmentIndication'] = $_POST['newTreatmentIndication'] . '_Other';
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

     if (isset($_POST['isSampleRejected']) && $_POST['isSampleRejected'] == 'yes') {
          $_POST['cd4Result'] = null;
          $_POST['cd4ResultPercentage'] = null;
          $_POST['crAgResults'] = null;
          $status = REJECTED;
          $resultSentToSource = 'pending';
     }

     if (!empty($_POST['cd4Result'])) {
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


     // $systemGeneratedCode = $patientsService->getSystemPatientId($_POST['artNo'], $_POST['gender'], DateUtility::isoDateFormat($_POST['dob'] ?? ''));

     $vlData = [
          'vlsm_instance_id' => $instanceId,
          'vlsm_country_id' => $formId,
          'external_sample_code' => $_POST['serialNo'] ?? null,
          'facility_id' => $_POST['facilityId'] ?? null,
          'sample_collection_date' => DateUtility::isoDateFormat($_POST['sampleCollectionDate'] ?? '', true),
          'sample_dispatched_datetime' => DateUtility::isoDateFormat($_POST['sampleDispatchedDate'] ?? '', true),
          'patient_gender' => $_POST['gender'] ?? null,
          //'system_patient_code' => $systemGeneratedCode,
          'patient_dob' => DateUtility::isoDateFormat($_POST['dob'] ?? ''),
          'patient_age_in_years' => _castVariable($_POST['ageInYears'] ?? null, 'int'),
          'patient_age_in_months' => _castVariable($_POST['ageInMonths'] ?? null, 'int'),
          'is_patient_pregnant' => $_POST['patientPregnant'] ?? null,
          'is_patient_breastfeeding' => $_POST['breastfeeding'] ?? null,
          'patient_art_no' => $_POST['artNo'] ?? null,
          'is_patient_new' => $_POST['isPatientNew'] ?? null,
          'is_patient_initiated_on_art' => $_POST['isPatientInitiatedOnArt'] ?? null,
          'treatment_initiated_date' => DateUtility::isoDateFormat($_POST['dateOfArtInitiation'] ?? ''),
          'current_regimen' => $_POST['artRegimen'] ?? null,
          'has_patient_changed_regimen' => $_POST['hasChangedRegimen'] ?? null,
          'reason_for_regimen_change' => $_POST['reasonForArvRegimenChange'] ?? null,
          'regimen_change_date' => DateUtility::isoDateFormat($_POST['dateOfArvRegimenChange'] ?? ''),
          'date_of_initiation_of_current_regimen' => DateUtility::isoDateFormat($_POST['regimenInitiatedOn'] ?? ''),
          'patient_mobile_number' => $_POST['patientPhoneNumber'] ?? null,
          'consent_to_receive_sms' => $_POST['receiveSms'] ?? 'no',
          'specimen_type' => $_POST['specimenType'] ?? null,
          'sample_reordered' => $_POST['isSampleReordered'] ?? null,
          'arv_adherance_percentage' => $_POST['arvAdherence'] ?? null,
          'reason_for_cd4_testing' => $_POST['reasonForCD4Testing'] ?? null,
          'last_cd4_date' => DateUtility::isoDateFormat($lastDate ?? ''),
          'last_cd4_result' => $lastResult ?? null,
          'last_cd4_result_percentage' => $lastResultPercentage ?? null,
          'last_cd4_crag_result' => $lastCrAgResult ?? null,
          'cd4_result' => $_POST['cd4Result'] ?? null,
          'cd4_result_percentage' => $_POST['cd4ResultPercentage'] ?? null,
          'crag_test_results' => $_POST['crAgResults'] ?? null,
          'request_clinician_name' => $_POST['reqClinician'] ?? null,
          'request_clinician_phone_number' => $_POST['reqClinicianPhoneNumber'] ?? null,
          'test_requested_on' => DateUtility::isoDateFormat($_POST['requestDate'] ?? '', true),
          'cd4_focal_person' => $_POST['cd4FocalPerson'] ?? null,
          'cd4_focal_person_phone_number' => $_POST['cd4FocalPersonPhoneNumber'] ?? null,
          'lab_id' => $_POST['labId'] ?? null,
          'cd4_test_platform' => $testingPlatform ?? null,
          'instrument_id' => $instrumentId ?? null,
          'sample_received_at_hub_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedAtHubOn'] ?? '', true),
          'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($_POST['sampleReceivedDate'] ?? '', true),
          'sample_tested_datetime' => DateUtility::isoDateFormat($_POST['sampleTestingDateAtLab'] ?? '', true),
          'result_dispatched_datetime' => DateUtility::isoDateFormat($_POST['resultDispatchedOn'] ?? '', true),
          'is_sample_rejected' => $_POST['isSampleRejected'] ?? null,
          'reason_for_sample_rejection' => (isset($_POST['rejectionReason']) && trim((string) $_POST['rejectionReason']) !== '') ? $_POST['rejectionReason'] : null,
          'rejection_on' => DateUtility::isoDateFormat($_POST['rejectionDate'] ?? ''),
          'result_reviewed_by' => $_POST['reviewedBy'] ?? null,
          'result_reviewed_datetime' => DateUtility::isoDateFormat($_POST['reviewedOn'] ?? ''),
          'tested_by' => $_POST['testedBy'] ?? null,
          'result_approved_by' => $_POST['approvedBy'] ?? null,
          'result_approved_datetime' => DateUtility::isoDateFormat($_POST['approvedOnDateTime'] ?? '', true),
          'date_test_ordered_by_physician' => DateUtility::isoDateFormat($_POST['dateOfDemand'] ?? ''),
          'lab_tech_comments' => $_POST['labComments'] ?? null,
          'result_status' => $status,
          'last_modified_datetime' => DateUtility::getCurrentDateTime(),
          'result_modified' => 'no',
          // Flag the row for the next results sync. Without it a rejection or result
          // saved here stayed on the lab and never reached the STS.
          'data_sync' => 0,
          'manual_result_entry' => 'yes',
          'funding_source' => (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') ? base64_decode((string) $_POST['fundingSource']) : null,
          'implementing_partner' => (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') ? base64_decode((string) $_POST['implementingPartner']) : null,
     ];


     $db->whereEq('cd4_id', (int) $_POST['cd4SampleId']);
     $getPrevResult = $db->getOne('form_cd4');
     // The request edit is not where a result gets removed. A save that carries no
     // result while the status still says Accepted leaves a row that every printing,
     // dispatch and reporting query passes over, because they all read Accepted as
     // "there is a result here". So the stored result stands and the edit keeps its
     // other changes. Rejecting a sample is unaffected: that branch above moves the
     // status off Accepted first, and clearing a result outright belongs to the
     // result page, which owns that column.
     if (
         SampleStatusUtility::assertsAResult($status)
         && !SampleStatusUtility::rowHasResult('cd4', $vlData)
     ) {
         $vlData['cd4_result'] = $getPrevResult['cd4_result'];
         $_POST['cd4Result'] = $getPrevResult['cd4_result'];
     }
     // The result counts as modified when the value changed or the sample flipped
     // between rejected and not rejected -- the same rule the change history is logged on.
     $previousState = ['result' => $getPrevResult['cd4_result'], 'result_status' => $getPrevResult['result_status'], 'is_sample_rejected' => $getPrevResult['is_sample_rejected'] ?? null];
     // What the form does not show has not changed.
     $currentState = [
          'result' => in_array('cd4_result', $resultColumnsPosted, true)
               ? $_POST['cd4Result'] ?? null
               : $previousState['result'],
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

     $vlData['patient_first_name'] = $_POST['patientFirstName'] ?? '';
     $vlData['patient_middle_name'] = $_POST['patientMiddleName'] ?? '';
     $vlData['patient_last_name'] = $_POST['patientLastName'] ?? '';


     // only if result status has changed, let us update
     if (!empty($resultStatus)) {
          $vlData['result_status'] = $resultStatus;
     }


     $vlData['is_encrypted'] = 'no';
     if (isset($_POST['encryptPII']) && $_POST['encryptPII'] == 'yes') {
          $key = (string) $general->getGlobalConfig('key');
          $encryptedPatientId = $general->crypto('encrypt', $vlData['patient_art_no'], $key);
          $encryptedPatientFirstName = $general->crypto('encrypt', $vlData['patient_first_name'], $key);
          $encryptedPatientMiddleName = $general->crypto('encrypt', $vlData['patient_middle_name'], $key);
          $encryptedPatientLastName = $general->crypto('encrypt', $vlData['patient_last_name'], $key);

          $vlData['patient_art_no'] = $encryptedPatientId;
          $vlData['patient_first_name'] = $encryptedPatientFirstName;
          $vlData['patient_middle_name'] = $encryptedPatientMiddleName;
          $vlData['patient_last_name'] = $encryptedPatientLastName;
          $vlData['is_encrypted'] = 'yes';
     } else {
          $vlData['is_encrypted'] = null;
     }

     // Drop every result column this form did not send.
     foreach ($resultColumnsOwnedByTheForm as $column => $postKey) {
         if (!in_array($column, $resultColumnsPosted, true)) {
             unset($vlData[$column]);
         }
     }

     // A result cleared, or a rejection undone with no result entered, leaves the
     // sample waiting for testing, and the old review and approval go with it
     $isRejected = ($_POST['isSampleRejected'] ?? null) === 'yes';
     $rejectionPosted = array_key_exists('isSampleRejected', (array) $_POST);
     $isSts = $general->isSTSInstance();
     $accessType = $_SESSION['accessType'] ?? null;
     $waitingStatus = SampleStatusUtility::waitingStatusAfterSave(
         'cd4',
         $getPrevResult,
         $vlData,
         $isRejected,
         $rejectionPosted,
         $isSts,
         $accessType
     );
     if ($waitingStatus !== null) {
         $vlData['result_status'] = $waitingStatus;
         $vlData = SampleStatusUtility::withoutSignoff($vlData);
     } elseif (
         SampleStatusUtility::undoesRejectionWithResult(
             'cd4',
             $getPrevResult,
             $vlData,
             $isRejected,
             array_key_exists('isSampleRejected', (array) $_POST)
         )
     ) {
         // The review and approval were of the rejection
         $vlData['result_status'] = PENDING_APPROVAL;
         $vlData = SampleStatusUtility::withoutSignoff($vlData);
     }

     $vlData = SampleStatusUtility::withoutStaleRejection($vlData, $_POST);
     // A form without the rejection question (a collection site's edit, say) must
     // not undo a rejection it never showed: keep the stored answer, reason and date
     if (!array_key_exists('isSampleRejected', $_POST)) {
          unset($vlData['is_sample_rejected'], $vlData['reason_for_sample_rejection'], $vlData['rejection_on']);
     }

     // A signer this session's lab may not name is not saved: see withSignersInScope().
     $vlData = \App\Registries\ContainerRegistry::get(\App\Services\UsersService::class)->withSignersInScope($vlData, 'form_cd4', 'cd4_id', (int) $_POST['cd4SampleId']);
     $db->whereEq('cd4_id', (int) $_POST['cd4SampleId']);
     // The form may not show every field the API sets: keep the saved ones
     $vlData = PostedFieldUtility::keepUnposted($vlData, $_POST);
     $id = $db->update($tableName, $vlData);
     if ($db->getLastErrno() > 0) {
          LoggerUtility::logError("DB ERROR :: " . $db->getLastError(), [
               'exception' => $db->getLastError(),
               'file' => __FILE__,
               'line' => __LINE__
          ]);
     }
     if ($id === true) {
          $_SESSION['alertMsg'] = _translate("CD4 request updated successfully");

          $eventType = 'update-vl-request-sudan';
          $action = $_SESSION['userName'] . ' updated request with the sample id ' . $_POST['sampleCode'];
          $resource = 'cd4-requests';

          $general->activityLog($eventType, $action, $resource);
     } else {
          $_SESSION['alertMsg'] = _translate("Please try again later");
     }
     header("Location:/cd4/requests/cd4-requests.php");
} catch (Exception $exc) {
     // A refusal, such as a sample of another lab, is shown as one, not as a failed save.
     if ($exc instanceof SystemException && $exc->getCode() >= 400 && $exc->getCode() < 500) {
          throw $exc;
     }
     throw new SystemException($exc->getMessage(), 500, $exc);
}
