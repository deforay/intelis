<?php

use const COUNTRY\CAMEROON;
use App\Services\VlService;
use App\Utilities\VlResultDisplayUtility;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use App\Services\DataIssuesService;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;
use App\Services\FacilitiesService;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

try {

     /** @var CommonService $general */
     $general = ContainerRegistry::get(CommonService::class);

     /** @var TestRequestsService $testRequestsService */
     $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
     $testRequestsService->processSampleCodeQueue();

     $formId = (int) $general->getGlobalConfig('vl_form');

     /** @var FacilitiesService $facilitiesService */
     $facilitiesService = ContainerRegistry::get(FacilitiesService::class);

     /** @var UsersService $usersService */
     $usersService = ContainerRegistry::get(UsersService::class);

     /** @var SampleAccessService $sampleAccess */
     $sampleAccess = ContainerRegistry::get(SampleAccessService::class);

     $barCodePrinting = (string) $general->getGlobalConfig('bar_code_printing');
     $key = (string) $general->getGlobalConfig('key');


     $tableName = "form_vl";
     $primaryKey = "vl_sample_id";

     $sampleCode = 'sample_code';
     $aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'testingLab.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_name', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y %H:%i:%s')", 'ts.status_name'];
     $orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'vl.sample_collection_date', 'b.batch_code', 'vl.patient_art_no', 'vl.patient_first_name', 'testingLab.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_name', 'vl.result', 'vl.last_modified_datetime', 'ts.status_name'];


     if ($formId == CAMEROON) {
          $CountrySpecificFields = ['health_insurance_code', 'lab_assigned_code'];

          $index = array_search('s.sample_name', $aColumns);
          if ($index !== false) {
               array_splice($aColumns, $index + 1, 0, $CountrySpecificFields);
               array_splice($orderColumns, $index + 1, 0, $CountrySpecificFields);
          }
     }

     if ($general->isSTSInstance()) {
          $sampleCode = 'remote_sample_code';
     } elseif ($general->isStandaloneInstance()) {
          $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
          $orderColumns = array_values(array_diff($orderColumns, ['vl.remote_sample_code']));
     }


     [$sOffset, $sLimit] = DataTableUtility::paging($_POST);

     $sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

     $columnSearch = DataTableUtility::buildSearchWhereEscaped($_POST, $aColumns);

     $sWhere = [];
     if (!empty($columnSearch)) {
          $sWhere[] = $columnSearch;
     }

     $sQuery = "SELECT
               vl.vl_sample_id,
               vl.sample_code,
               vl.remote_sample_code,
               vl.patient_art_no,
               vl.patient_first_name,
               vl.patient_middle_name,
               vl.patient_last_name,
               vl.patient_mobile_number,
               vl.request_clinician_phone_number,
               vl.patient_dob,
               vl.patient_gender,
               vl.health_insurance_code,
               vl.patient_age_in_years,
               vl.sample_collection_date,
               vl.treatment_initiated_date,
               vl.date_of_initiation_of_current_regimen,
               vl.test_requested_on,
               vl.sample_tested_datetime,
               vl.arv_adherance_percentage,
               vl.is_sample_rejected,
               vl.reason_for_sample_rejection,
               vl.result_value_log,
               vl.result_value_absolute,
               vl.result,
               vl.result_value_hiv_detection,
               vl.current_regimen,
               vl.is_patient_pregnant,
               vl.is_patient_breastfeeding,
               vl.request_clinician_name,
               vl.cv_number,
               vl.lab_tech_comments,
               vl.sample_received_at_hub_datetime,
               vl.sample_received_at_lab_datetime,
               vl.result_dispatched_datetime,
               vl.request_created_datetime,
               vl.request_created_by,
               vl.result_printed_datetime,
               vl.last_modified_datetime,
               vl.last_modified_by,
               vl.result_status,
               vl.locked,
               vl.data_sync,
               vl.is_encrypted,
               vl.form_attributes,
               vl.health_insurance_code,
               vl.lab_assigned_code,
               vl.sample_package_code,
               s.sample_name as sample_name,
               b.batch_code,
               ts.status_name,
               f.facility_name,
               testingLab.facility_name as lab_name,
               f.facility_code,
               f.facility_state,
               f.facility_district,
               rs.rejection_reason_name,
               tr.test_reason_name,
               r_f_s.funding_source_name,
               r_i_p.i_partner_name,
               rs.rejection_reason_name as rejection_reason

               FROM form_vl as vl

               LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
               LEFT JOIN facility_details as testingLab ON vl.lab_id=testingLab.facility_id
               LEFT JOIN r_vl_sample_type as s ON s.sample_id=vl.specimen_type
               LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
               LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
               LEFT JOIN r_vl_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
               LEFT JOIN r_vl_test_reasons as tr ON tr.test_reason_id=vl.reason_for_vl_testing
               LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
               LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";





     // The Needs attention card counts flagged records; this is how it shows
     // them. EXISTS rather than a join because one record can carry more than
     // one flag and must still appear once. The card's age limit is applied here
     // too, or "Show them" would answer a count of 4 with a listing of 400.
     if (!empty($_POST['dataIssue'])) {
          $issue = (string) $_POST['dataIssue'];
          if (array_key_exists($issue, DataIssuesService::predicates('vl'))) {
               $sWhere[] = " EXISTS (SELECT 1 FROM " . DataIssuesService::TABLE . " AS di
                                      WHERE di.test_type = 'vl'
                                        AND di.record_id = vl.vl_sample_id
                                        AND di.issue_key = '" . $db->escape($issue) . "') ";
               $sWhere[] = ' ' . DataIssuesService::recencyClause('vl') . ' ';
          }
     }

     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
          'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
          'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
          'sampleType' => ['s.sample_id', ListingFilterClauseBuilder::EQUALS],
          'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
          'vlLab' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
          'showReordSample' => ['vl.sample_reordered', ListingFilterClauseBuilder::EQUALS],
          'communitySample' => ['vl.community_sample', ListingFilterClauseBuilder::EQUALS],
          'patientPregnant' => ['vl.is_patient_pregnant', ListingFilterClauseBuilder::EQUALS],
          'breastFeeding' => ['vl.is_patient_breastfeeding', ListingFilterClauseBuilder::EQUALS],
          'district' => ['f.facility_district_id', ListingFilterClauseBuilder::EQUALS],
          'state' => ['f.facility_state_id', ListingFilterClauseBuilder::EQUALS],
          'srcOfReq' => ['vl.source_of_request', ListingFilterClauseBuilder::EQUALS],
          'srcOfReqModel' => ['vl.source_of_request', ListingFilterClauseBuilder::EQUALS],
          'labIdModel' => ['vl.lab_id', ListingFilterClauseBuilder::EQUALS],
          'patientId' => ['vl.patient_art_no', ListingFilterClauseBuilder::EQUALS],
          'patientName' => [ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), ListingFilterClauseBuilder::CONTAINS],
     ])];
     if (!empty($_POST['sampleCollectionDate'])) {
          [$startDate, $endDate] = DateUtility::convertDateRange($_POST['sampleCollectionDate'] ?? '', includeTime: true);
          $sWhere[] = " vl.sample_collection_date BETWEEN '$startDate' AND '$endDate'";
     }
     if (isset($_POST['sampleReceivedDateAtLab']) && trim((string) $_POST['sampleReceivedDateAtLab']) !== '') {
          [$labStartDate, $labEndDate] = DateUtility::convertDateRange($_POST['sampleReceivedDateAtLab'] ?? '', includeTime: true);
          $sWhere[] = " vl.sample_received_at_lab_datetime BETWEEN '$labStartDate' AND '$labEndDate'";
     }
     if (isset($_POST['sampleTestedDate']) && trim((string) $_POST['sampleTestedDate']) !== '') {
          [$testedStartDate, $testedEndDate] = DateUtility::convertDateRange($_POST['sampleTestedDate'] ?? '', includeTime: true);
          $sWhere[] = " vl.sample_tested_datetime BETWEEN '$testedStartDate' AND '$testedEndDate'";
     }
     /* Viral load filter */
     if (isset($_POST['vLoad']) && trim((string) $_POST['vLoad']) !== '') {
          if ($_POST['vLoad'] === 'suppressed') {
               $sWhere[] = " vl.vl_result_category = 'suppressed' AND vl.vl_result_category is NOT NULL ";
          } else {
               $sWhere[] = "  vl.vl_result_category = 'not suppressed' AND vl.vl_result_category is NOT NULL ";
          }
     }

     if (isset($_POST['gender']) && trim((string) $_POST['gender']) !== '') {
          if (trim((string) $_POST['gender']) === "unreported") {
               $sWhere[] = ' (vl.patient_gender="unreported" OR vl.patient_gender="" OR vl.patient_gender IS NULL)';
          } else {
               $sWhere[] = ' vl.patient_gender = "' . $db->escape((string) $_POST['gender']) . '"';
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
          $sWhere[] = ' vl.result != "" ';
     } elseif (isset($_POST['reqSampleType']) && trim((string) $_POST['reqSampleType']) === 'noresult') {
          $sWhere[] = ' (vl.result IS NULL OR vl.result = "") ';
     }
     /* Source of request show model conditions */
     if (isset($_POST['dateRangeModel']) && trim((string) $_POST['dateRangeModel']) !== '') {
          [$modelStart, $modelEnd] = DateUtility::dayRange($_POST['dateRangeModel']);
          $sWhere[] = " vl.sample_collection_date BETWEEN '$modelStart' AND '$modelEnd'";
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == REJECTED) {
          $sWhere[] = ' ' . SampleRejectionUtility::sqlPredicate('vl') . ' ';
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == RECEIVED_AT_TESTING_LAB) {
          $sWhere[] = " vl.sample_received_at_lab_datetime is NOT NULL ";
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == ACCEPTED) {
          $sWhere[] = ' vl.result is not null AND vl.result != "" AND result_status = ' . ACCEPTED;
     }
     if (isset($_POST['srcStatus']) && $_POST['srcStatus'] == "sent") {
          $sWhere[] = " IFNULL(vl.result_sent_to_source, '') = 'sent' ";
     }
     if (!empty($_POST['rejectedSamples']) && $_POST['rejectedSamples'] == 'no') {
          $sWhere[] = " IFNULL(vl.is_sample_rejected, 'no') != 'yes' ";
     }
     if (!empty($_POST['requestCreatedDatetime'])) {
          [$sRequestCreatedDatetime, $eRequestCreatedDatetime] = DateUtility::convertDateRange($_POST['requestCreatedDatetime'] ?? '', includeTime: true);
          $sWhere[] = " vl.request_created_datetime BETWEEN '$sRequestCreatedDatetime' AND '$eRequestCreatedDatetime' ";
     }

     if (isset($_POST['printDate']) && trim((string) $_POST['printDate']) !== '') {
          [$sPrintDate, $ePrintDate] = DateUtility::convertDateRange($_POST['printDate'] ?? '', includeTime: true);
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

     $sWhere[] = SampleCountUtility::countableWhere('vl');

     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::groupingClauses($_POST['groupingFilter'] ?? null)];
     if ($sWhere !== []) {
          $_SESSION['vlRequestData']['sWhere'] = $sWhere = implode(" AND ", $sWhere);
          $sQuery = "$sQuery WHERE $sWhere";
     }

     if (!empty($sOrder) && $sOrder !== '') {
          $_SESSION['vlRequestData']['sOrder'] = $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
          $sQuery = "$sQuery ORDER BY $sOrder";
     }


     $_SESSION['vlRequestQuery'] = $sQuery;

     if (isset($sLimit) && isset($sOffset)) {
          $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
     }

     [$rResult, $resultCount] = $db->getDataAndCount($sQuery);

     $_SESSION['vlRequestQueryCount'] = $resultCount;

     $output = [
          "sEcho" => (int) $_POST['sEcho'],
          "iTotalRecords" => $resultCount,
          "iTotalDisplayRecords" => $resultCount,
          "aaData" => []
     ];

     $canEditRequest = $canSyncRequest = _isAllowed("/vl/requests/edit-vl-request.php");
     $canRejectRequest = $canEditRequest && VlService::canRejectFromListing();
     $canEditLocked = _isAllowed("/vl/requests/edit-locked-vl-samples");

     $sampleCodeColumn = $general->isSTSInstance() ? 'remote_sample_code' : 'sample_code';

     foreach ($rResult as $aRow) {

          $vlResult = '';
          $edit = '';
          $reject = '';
          $sync = '';
          $barcode = '';

          $patientFname = $aRow['patient_first_name'];
          $patientMname = $aRow['patient_middle_name'];
          $patientLname = $aRow['patient_last_name'];

          if (empty($aRow[$sampleCodeColumn]) && empty($aRow['sample_code'])) {
               $aRow[$sampleCodeColumn] = _htmlTranslate("Generating...");
          }


          $row = [];
          $sampleCodeTooltip = [];
          $patientTooltip = [];
          if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes' && !empty($key)) {
               $aRow['patient_art_no'] = CommonService::crypto('decrypt', $aRow['patient_art_no'], $key);
               $patientFname = CommonService::crypto('decrypt', $patientFname, $key);
               $patientMname = CommonService::crypto('decrypt', $patientMname, $key);
               $patientLname = CommonService::crypto('decrypt', $patientLname, $key);
          }

          $sampleCodeTooltip[] = _translate("Request Created On") . " : " . DateUtility::humanReadableDateFormat($aRow['request_created_datetime'] ?? '', true);
          $sampleCodeTooltip[] = _translate("Request Created By") . " : " . $usersService->getUserName($aRow['request_created_by'] ?? '');
          if (!empty($aRow['last_modified_by']) && $aRow['last_modified_by'] != '') {
               $sampleCodeTooltip[] = _translate("Last Modified By") . " : " . $usersService->getUserName($aRow['last_modified_by'] ?? '');
          }

          if (!empty($aRow['sample_package_code'])) {
               $sampleCodeTooltip[] = _translate("Manifest Code") . " : " . $aRow['sample_package_code'];
          }
          if (!empty($aRow['batch_code'])) {
               $sampleCodeTooltip[] = _translate("Batch Code") . " : " . $aRow['batch_code'];
          }
          if ($aRow['form_attributes'] != "") {
               $formAttributes = json_decode((string) $aRow['form_attributes']);

               if (!empty($formAttributes->storage) && is_string($formAttributes->storage)) {
                    $storageObj = json_decode($formAttributes->storage);

                    $freezer = $storageObj->storageCode;
                    $rack = $storageObj->rack;
                    $box = $storageObj->box;
                    $position = $storageObj->position;

                    $sampleCodeTooltip[] = _translate("Freezer") . ' - ' . $freezer . ', ' . _translate("Rack") . ' - ' . $rack . ', ' . _translate("Box") . ' - ' . $box . ', ' . _translate("Position") . ' - ' . $position;
               }
          }

          if (!empty($aRow['patient_dob'])) {
               $patientTooltip[] = _translate("Patient Date of Birth") . " : " . DateUtility::humanReadableDateFormat($aRow['patient_dob']);
          }
          if (!empty($aRow['patient_age_in_years'])) {
               $patientTooltip[] = _translate("Patient Age") . " : " . $aRow['patient_age_in_years'];
          }
          if (!empty($aRow['patient_gender'])) {
               $patientTooltip[] = _translate("Patient Sex") . " : " . $aRow['patient_gender'];
          }
          if (!empty($aRow['current_regimen'])) {
               $patientTooltip[] = _translate("Current Regimen") . " : " . $aRow['current_regimen'];
          }

          // _tooltipAttribute returns '' when there is nothing to show, so the
          // class only goes on spans that actually carry a tooltip.
          $patientTooltip = _tooltipAttribute($patientTooltip);
          $patientTooltip = $patientTooltip === '' ? '' : ' class="top-tooltip"' . $patientTooltip;

          $sampleCodeTooltip = _tooltipAttribute($sampleCodeTooltip);
          $sampleCodeTooltip = $sampleCodeTooltip === '' ? '' : ' class="top-tooltip"' . $sampleCodeTooltip;

          $row[] = "<span$sampleCodeTooltip>" . $aRow['sample_code'] . '</span>';

          if ($general->isStandaloneInstance() === false) {
               $row[] = "<span$sampleCodeTooltip>" . $aRow['remote_sample_code'] . '</span>';
          }

          $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
          $row[] = $aRow['batch_code'];
          $row[] = "<span$patientTooltip>" . $aRow['patient_art_no'] . "</span>";
          $row[] = trim(implode(" ", [$patientFname, $patientMname, $patientLname]));
          $row[] = $aRow['lab_name'];
          $row[] = $aRow['facility_name'];
          $row[] = $aRow['facility_state'];
          $row[] = $aRow['facility_district'];
          $row[] = $aRow['sample_name'];
          if ($formId == CAMEROON) {
               $row[] = $aRow['health_insurance_code'] ?? null;
               $row[] = $aRow['lab_assigned_code'];
          }
          $row[] = VlResultDisplayUtility::copies($aRow['result']);
          $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '', true);
          $row[] = $aRow['status_name'];

          $isLocked = $aRow['locked'] == 'yes';

          // BUTTONS
          if ($canEditRequest) {
               $editButtonText = $isLocked ? _htmlTranslate("Locked") : _htmlTranslate("Edit");
               $editButtonTitle = $isLocked ? _htmlTranslate("Locked Request") : _htmlTranslate("Edit Sample Request");
               if ($general->isLISInstance() && $aRow['result_status'] == RECEIVED_AT_CLINIC) {
                    $edit = '';
               } else {
                    $edit = '<a href="' . $sampleAccess->url('/vl/requests/edit-vl-request.php', (int) $aRow['vl_sample_id']) . '" class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . $editButtonTitle . '"><em class="fa-solid fa-pen-to-square"></em> ' . $editButtonText . '</em></a>';
               }
               if (!SampleAccessService::mayEditIfLocked('vl', $aRow)) {
                    $edit = '<a href="javascript:void(0);" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _htmlTranslate("Cannot Edit Locked Sample") . '" disabled><em class="fa-solid fa-lock"></em>' . $editButtonText . '</a>';
               }
          }

          if ($canRejectRequest && VlService::isRejectableFromListing($aRow, $general->isLISInstance(), $canEditLocked)) {
               $reject = '<a href="javascript:void(0);" class="btn btn-danger btn-xs reject-sample" style="margin-right: 2px;" title="' . _htmlTranslate("Reject Sample") . '" data-id="' . $sampleAccess->encode((int) $aRow['vl_sample_id']) . '" data-code="' . htmlspecialchars((string) ($aRow['sample_code'] ?: $aRow['remote_sample_code']), ENT_QUOTES) . '"><em class="fa-solid fa-ban"></em> ' . _htmlTranslate("Reject") . '</a>';
          }

          if (isset($barCodePrinting) && $barCodePrinting !== "off") {
               $fac = ($aRow['facility_name']) . " | " . $aRow['sample_collection_date'];
               $barcode = "<br><a href='javascript:void(0)' onclick=\"printBarcodeLabel(" . _jsAttributeEscape($aRow[$sampleCode]) . ", " . _jsAttributeEscape($fac) . ", " . _jsAttributeEscape($aRow['patient_art_no']) . ")\" class='btn btn-default btn-xs' style='margin-right: 2px;' title='" . _htmlTranslate("Barcode") . "'><em class='fa-solid fa-barcode'></em> " . _htmlTranslate("Barcode") . " </a>";
          }

          $sync = "";
          if ($canSyncRequest && $general->isLISInstance() && ($aRow['result_status'] == 7 || $aRow['result_status'] == 4) && $aRow['data_sync'] == 0) {
               $sync = '<a href="javascript:void(0);" class="btn btn-info btn-xs" style="margin-right: 2px;" title="' . _htmlTranslate("Sync Sample") . '" onclick="' . "forceResultSync(" . _jsAttributeEscape($aRow['sample_code']) . ')"> ' . _htmlTranslate("Sync") . '</a>';
          }

          $actions = "";
          if ($canEditRequest) {
               $actions .= $edit . $reject;
          }
          if ($canSyncRequest) {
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
          'exception' => $e,
          'file' => $e->getFile(),
          'line' => $e->getLine(),
          'last_db_query' => $db->getLastQuery(),
          'last_db_error' => $db->getLastError(),
          'stacktrace' => $e->getTraceAsString()
     ]);
     throw $e;
}
