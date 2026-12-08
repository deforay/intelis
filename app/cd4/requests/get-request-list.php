<?php

use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use const SAMPLE_STATUS\ACCEPTED;
use App\Services\FacilitiesService;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

try {

     /** @var CommonService $general */
     $general = ContainerRegistry::get(CommonService::class);

     /** @var TestRequestsService $testRequestsService */
     $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
     $testRequestsService->processSampleCodeQueue();

     /** @var FacilitiesService $facilitiesService */
     $facilitiesService = ContainerRegistry::get(FacilitiesService::class);

     /** @var SampleAccessService $sampleAccess */
     $sampleAccess = ContainerRegistry::get(SampleAccessService::class);

     $barCodePrinting = (string) $general->getGlobalConfig('bar_code_printing');
     $key = (string) $general->getGlobalConfig('key');


     $tableName = "form_cd4";
     $primaryKey = "cd4_id";

     $sampleCode = 'sample_code';
     $aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'testingLab.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_name', 'vl.cd4_result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y %H:%i:%s')", 'ts.status_name'];
     $orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'vl.sample_collection_date', 'b.batch_code', 'vl.patient_art_no', 'vl.patient_first_name', 'testingLab.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_name', 'vl.cd4_result', 'vl.last_modified_datetime', 'ts.status_name'];
     if ($general->isSTSInstance()) {
          $sampleCode = 'remote_sample_code';
     } elseif ($general->isStandaloneInstance()) {
          $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
          $orderColumns = array_values(array_diff($orderColumns, ['vl.remote_sample_code']));
     }

     /* Indexed column (used for fast and accurate table cardinality) */
     $sIndexColumn = $primaryKey;

     $sTable = $tableName;

     [$sOffset, $sLimit] = DataTableUtility::paging($_POST);

     $sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

     $columnSearch = DataTableUtility::buildSearchWhereEscaped($_POST, $aColumns);

     $sWhere = [];
     if (!empty($columnSearch)) {
          $sWhere[] = $columnSearch;
     }

     $sQuery = "SELECT
               vl.cd4_id,
               vl.sample_code,
               vl.remote_sample_code,
               vl.patient_art_no,
               vl.patient_first_name,
               vl.patient_middle_name,
               vl.patient_last_name,
               vl.patient_dob,
               vl.patient_gender,
               vl.patient_age_in_years,
               vl.sample_collection_date,
               vl.treatment_initiated_date,
               vl.date_of_initiation_of_current_regimen,
               vl.test_requested_on,
               vl.sample_tested_datetime,
               vl.arv_adherance_percentage,
               vl.is_sample_rejected,
               vl.reason_for_sample_rejection,
               vl.cd4_result,
               vl.cd4_result_percentage,
               vl.current_regimen,
               vl.is_patient_pregnant,
               vl.is_patient_breastfeeding,
               vl.request_clinician_name,
               vl.lab_tech_comments,
               vl.sample_received_at_hub_datetime,
               vl.sample_received_at_lab_datetime,
               vl.result_dispatched_datetime,
               vl.request_created_datetime,
               vl.result_printed_datetime,
               vl.last_modified_datetime,
               vl.result_status,
               vl.locked,
               vl.data_sync,
               vl.is_encrypted,
               vl.sample_package_code,
               s.sample_name as sample_name,
               b.batch_code,
               ts.status_name,
               f.facility_name,
               testingLab.facility_name as lab_name,
               f.facility_code,
               f.facility_state,
               f.facility_district,
               u_d.user_name as reviewedBy,
               a_u_d.user_name as approvedBy,
               rs.rejection_reason_name,
               tr.test_reason_name,
               r_f_s.funding_source_name,
               r_i_p.i_partner_name,
               rs.rejection_reason_name as rejection_reason

               FROM form_cd4 as vl

               LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
               LEFT JOIN facility_details as testingLab ON vl.lab_id=testingLab.facility_id
               LEFT JOIN r_cd4_sample_types as s ON s.sample_id=vl.specimen_type
               LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
               LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
               LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
               LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
               LEFT JOIN r_cd4_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
               LEFT JOIN r_cd4_test_reasons as tr ON tr.test_reason_id=vl.reason_for_cd4_testing
               LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
               LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";



     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
          'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
          'sampleType' => ['s.sample_id', ListingFilterClauseBuilder::EQUALS],
          'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
          'vlLab' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
          'showReordSample' => ['vl.sample_reordered', ListingFilterClauseBuilder::EQUALS],
          'patientPregnant' => ['vl.is_patient_pregnant', ListingFilterClauseBuilder::EQUALS],
          'breastFeeding' => ['vl.is_patient_breastfeeding', ListingFilterClauseBuilder::EQUALS],
          'district' => ['f.facility_district_id', ListingFilterClauseBuilder::EQUALS],
          'state' => ['f.facility_state_id', ListingFilterClauseBuilder::EQUALS],
          'srcOfReq' => ['vl.source_of_request', ListingFilterClauseBuilder::LIKE],
          'srcOfReqModel' => ['vl.source_of_request', ListingFilterClauseBuilder::LIKE],
          'labIdModel' => ['vl.lab_id', ListingFilterClauseBuilder::LIKE],
          'patientId' => ['vl.patient_art_no', ListingFilterClauseBuilder::LIKE],
          'patientName' => [ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), ListingFilterClauseBuilder::CONTAINS],
          'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
     ])];
     if (!empty($_POST['sampleCollectionDate'])) {
          [$startDate, $endDate] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
          $sWhere[] = " vl.sample_collection_date BETWEEN '$startDate' AND '$endDate'";
     }
     if (isset($_POST['sampleReceivedDateAtLab']) && trim((string) $_POST['sampleReceivedDateAtLab']) !== '') {
          [$labStartDate, $labEndDate] = DateUtility::dayRange($_POST['sampleReceivedDateAtLab'] ?? '');
          $sWhere[] = " vl.sample_received_at_lab_datetime BETWEEN '$labStartDate' AND '$labEndDate'";
     }
     if (isset($_POST['sampleTestedDate']) && trim((string) $_POST['sampleTestedDate']) !== '') {
          [$testedStartDate, $testedEndDate] = DateUtility::dayRange($_POST['sampleTestedDate'] ?? '');
          $sWhere[] = " vl.sample_tested_datetime BETWEEN '$testedStartDate' AND '$testedEndDate'";
     }


     if (isset($_POST['gender']) && trim((string) $_POST['gender']) !== '') {
          if (trim((string) $_POST['gender']) === "unreported") {
               $sWhere[] = ' (vl.patient_gender="unreported" OR vl.patient_gender="" OR vl.patient_gender IS NULL)';
          } else {
               $sWhere[] = ' vl.patient_gender IN ("' . $db->escape((string) $_POST['gender']) . '")';
          }
     }

     /* Sample status filter */
     if (!empty($_POST['status'])) {
          $sWhere[] = ' vl.result_status IN (' . $db->inIntList($_POST['status']) . ')';
     }
     if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
          $sWhere[] = ' vl.funding_source IN ("' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '")';
     }
     if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
          $sWhere[] = ' vl.implementing_partner IN ("' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '")';
     }

     if (isset($_POST['reqSampleType']) && trim((string) $_POST['reqSampleType']) === 'result') {
          $sWhere[] = ' vl.cd4_result != "" ';
     } elseif (isset($_POST['reqSampleType']) && trim((string) $_POST['reqSampleType']) === 'noresult') {
          $sWhere[] = ' (vl.cd4_result IS NULL OR vl.cd4_result = "") ';
     }
     /* Source of request show model conditions */
     if (isset($_POST['dateRangeModel']) && trim((string) $_POST['dateRangeModel']) !== '') {
          [$modelStart, $modelEnd] = DateUtility::dayRange($_POST['dateRangeModel']);
          $sWhere[] = " vl.sample_collection_date BETWEEN '$modelStart' AND '$modelEnd'";
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == 4) {
          $sWhere[] = ' ' . SampleRejectionUtility::sqlPredicate('vl') . ' ';
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == 6) {
          $sWhere[] = " vl.sample_received_at_lab_datetime is NOT NULL ";
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == 7) {
          $sWhere[] = ' vl.cd4_result is not null AND vl.cd4_result not like "" AND result_status = ' . ACCEPTED;
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == "sent") {
          $sWhere[] = ' vl.result_sent_to_source is not null and vl.result_sent_to_source = "sent"';
     }

     if (!empty($_POST['rejectedSamples']) && $_POST['rejectedSamples'] == 'no') {
          $sWhere[] = " IFNULL(vl.is_sample_rejected, 'no') not like 'yes' ";
     }

     if (!empty($_POST['requestCreatedDatetime'])) {
          [$sRequestCreatedDatetime, $eRequestCreatedDatetime] = DateUtility::dayRange($_POST['requestCreatedDatetime'] ?? '');
          $sWhere[] = " vl.request_created_datetime BETWEEN '$sRequestCreatedDatetime' AND '$eRequestCreatedDatetime' ";
     }

     if (isset($_POST['printDate']) && trim((string) $_POST['printDate']) !== '') {
          [$sPrintDate, $ePrintDate] = DateUtility::dayRange($_POST['printDate'] ?? '');
          $sWhere[] = " vl.result_printed_datetime BETWEEN '$sPrintDate' AND '$ePrintDate'";
     }

     if ($general->isSTSInstance()) {
          if (!empty($_SESSION['facilityMap'])) {
               $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
          }
          // Testing-lab users work the lab side only: hide samples still at the clinic.
          if (($_SESSION['accessType'] ?? '') === 'testing-lab') {
               $sWhere[] = ' vl.result_status != ' . RECEIVED_AT_CLINIC;
          }
     } elseif (!$_POST['hidesrcofreq']) {
          $sWhere[] = ' vl.result_status != ' . RECEIVED_AT_CLINIC;
     }

     // Lab axis: a user who acts as a single lab (LIS / cloud-LIS) sees only their
     // own lab's samples, plus not-yet-assigned (NULL lab_id) ones. Additive to
     // the facilityMap filter; a no-op for collection-site and pre-feature sessions.
     if ($labScope = $general->labScopeWhere('vl')) {
          $sWhere[] = $labScope;
     }

     // A cancelled sample was called off before testing, so it is not work this
     // grid should list. Matches the VL requests grid.
     $sWhere[] = SampleCountUtility::countableWhere('vl');

     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::groupingClauses($_POST['groupingFilter'] ?? null)];
     if (!empty($sWhere)) {
          $_SESSION['vlRequestData']['sWhere'] = $sWhere = implode(" AND ", $sWhere);
          $sQuery = "$sQuery WHERE $sWhere";
     }

     if (!empty($sOrder) && $sOrder !== '') {
          $_SESSION['vlRequestData']['sOrder'] = $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
          $sQuery = "$sQuery ORDER BY $sOrder";
     }


     $_SESSION['cd4RequestQuery'] = $sQuery;

     if (isset($sLimit) && isset($sOffset)) {
          $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
     }
     [$rResult, $resultCount] = $db->getDataAndCount($sQuery);

     $_SESSION['cd4RequestQueryCount'] = $resultCount;

     $output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];
     $editRequest = $syncRequest = false;
     if (_isAllowed("/cd4/requests/cd4-edit-request.php")) {
          $editRequest = $syncRequest = true;
     }

     $sampleCodeColumn = $general->isSTSInstance() ? 'remote_sample_code' : 'sample_code';

     foreach ($rResult as $aRow) {

          $vlResult = '';
          $edit = '';
          $sync = '';
          $barcode = '';

          $patientFname = $aRow['patient_first_name'];
          $patientMname = $aRow['patient_middle_name'];
          $patientLname = $aRow['patient_last_name'];

          if (empty($aRow[$sampleCodeColumn]) && empty($aRow['sample_code'])) {
               $aRow[$sampleCodeColumn] = _translate("Generating...");
          }

          $row = [];
          $sampleCodeTooltipLines = [];
          $patientTooltipLines = [];
          if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes' && !empty($key)) {
               $aRow['patient_art_no'] = CommonService::crypto('decrypt', $aRow['patient_art_no'], $key);
               $patientFname = CommonService::crypto('decrypt', $patientFname, $key);
               $patientMname = CommonService::crypto('decrypt', $patientMname, $key);
               $patientLname = CommonService::crypto('decrypt', $patientLname, $key);
          }
          if (!empty($aRow['sample_package_code'])) {
               $sampleCodeTooltipLines[] = _translate("Manifest Code") . " : " . $aRow['sample_package_code'];
          }
          if (!empty($aRow['batch_code'])) {
               $sampleCodeTooltipLines[] = _translate("Batch Code") . " : " . $aRow['batch_code'];
          }
          if (!empty($aRow['patient_dob'])) {
               $patientTooltipLines[] = _translate("Patient DoB") . " : " . DateUtility::humanReadableDateFormat($aRow['patient_dob']);
          }
          if (!empty($aRow['patient_age_in_years'])) {
               $patientTooltipLines[] = _translate("Patient Age") . " : " . $aRow['patient_age_in_years'];
          }
          if (!empty($aRow['patient_gender'])) {
               $patientTooltipLines[] = _translate("Patient Sex") . " : " . $aRow['patient_gender'];
          }
          if (!empty($aRow['current_regimen'])) {
               $patientTooltipLines[] = _translate("Current Regimen") . " : " . $aRow['current_regimen'];
          }

          $sampleCodeTooltip = _tooltipAttribute($sampleCodeTooltipLines);
          $patientTooltip = _tooltipAttribute($patientTooltipLines);

          if ($sampleCodeTooltip !== '') {
               $row[] = '<span class="top-tooltip"' . $sampleCodeTooltip . '>' . $aRow['sample_code'] . '</span>';
          } else {
               $row[] = '<span>' . $aRow['sample_code'] . '</span>';
          }
          if (!$general->isStandaloneInstance()) {
               if ($sampleCodeTooltip !== '') {
                    $row[] = '<span class="top-tooltip"' . $sampleCodeTooltip . '>' . $aRow['remote_sample_code'] . '</span>';
               } else {
                    $row[] = '<span>' . $aRow['remote_sample_code'] . '</span>';
               }
          }
          $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
          $row[] = $aRow['batch_code'];
          if ($patientTooltip !== '') {
               $row[] = '<span class="top-tooltip"' . $patientTooltip . '>' . $aRow['patient_art_no'] . '</span>';
          } else {
               $row[] = '<span>' . $aRow['patient_art_no'] . '</span>';
          }
          $row[] = trim(implode(" ", [$patientFname, $patientMname, $patientLname]));
          $row[] = $aRow['lab_name'];
          $row[] = $aRow['facility_name'];
          $row[] = $aRow['facility_state'];
          $row[] = $aRow['facility_district'];
          $row[] = $aRow['sample_name'];
          $row[] = $aRow['cd4_result'];
          $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '', true);
          $row[] = $aRow['status_name'];

          if ($editRequest) {
               if ($general->isLISInstance() && $aRow['result_status'] == 9) {
                    $edit = '';
               } else {
                    $edit = '<a href="' . $sampleAccess->url('/cd4/requests/cd4-edit-request.php', (int) $aRow['cd4_id']) . '" class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Edit") . '"><em class="fa-solid fa-pen-to-square"></em> ' . _translate("Edit") . '</em></a>';
               }
               if ($aRow['result_status'] == 7 && $aRow['locked'] == 'yes' && !_isAllowed("/cd4/requests/edit-locked-cd4-samples")) {
                    $edit = '<a href="javascript:void(0);" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _translate("Locked") . '" disabled><em class="fa-solid fa-lock"></em>' . _translate("Locked") . '</a>';
               }
          }

          if (isset($barCodePrinting) && $barCodePrinting !== "off") {
               $fac = ($aRow['facility_name']) . " | " . $aRow['sample_collection_date'];
               $barcode = '<br><a href="javascript:void(0)" onclick="' . "printBarcodeLabel(" . _jsAttributeEscape($aRow[$sampleCode]) . ', ' . _jsAttributeEscape($fac) . ')" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _translate("Barcode") . '"><em class="fa-solid fa-barcode"></em> ' . _translate("Barcode") . ' </a>';
          }

          if ($syncRequest && $general->isLISInstance() && ($aRow['result_status'] == 7 || $aRow['result_status'] == 4)) {
               if ($aRow['data_sync'] == 0) {
                    $sync = '<a href="javascript:void(0);" class="btn btn-info btn-xs" style="margin-right: 2px;" title="' . _translate("Sync Sample") . '" onclick="' . "forceResultSync(" . _jsAttributeEscape($aRow['sample_code']) . ')"> ' . _translate("Sync") . '</a>';
               }
          } else {
               $sync = "";
          }

          $actions = "";
          if ($editRequest) {
               $actions .= $edit;
          }
          if ($syncRequest) {
               $actions .= $sync;
          }
          if (!$_POST['hidesrcofreq']) {
               $row[] = $actions . $barcode;
          }

          // A sample with no Sample ID yet shows its tags under the Remote Sample ID.
          $idCell = trim((string) ($aRow['sample_code'] ?? '')) === '' && !$general->isStandaloneInstance() ? 1 : 0;
          $row[$idCell] .= _sampleGroupingLabels($aRow['batch_code'] ?? null, $aRow['sample_package_code'] ?? null);
          $output['aaData'][] = $row;
     }
     echo JsonUtility::encodeUtf8Json($output);
} catch (Throwable $e) {
     LoggerUtility::logError($e->getMessage(), [
          'trace' => $e->getTraceAsString(),
          'file' => $e->getFile(),
          'line' => $e->getLine(),
          'last_db_error' => $db->getLastError(),
          'last_db_query' => $db->getLastQuery(),

     ]);
     throw $e;
}
