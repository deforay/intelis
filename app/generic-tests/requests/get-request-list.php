<?php

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Services\TestRequestsService;
use App\Services\SampleAccessService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

try {
     /** @var CommonService $general */
     $general = ContainerRegistry::get(CommonService::class);

     /** @var TestRequestsService $testRequestsService */
     $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
     $testRequestsService->processSampleCodeQueue();

     /** @var SampleAccessService $sampleAccess */
     $sampleAccess = ContainerRegistry::get(SampleAccessService::class);

     $barCodePrinting = $general->getGlobalConfig('bar_code_printing');


     $aColumns = ['vl.sample_code', 'ty.test_standard_name', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'l.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_type_name', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y %H:%i:%s')", 'ts.status_name'];
     $orderColumns = ['vl.sample_code', 'ty.test_standard_name', 'vl.sample_collection_date', 'b.batch_code', 'vl.patient_id', 'vl.patient_first_name', 'l.facility_name', 'f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_type_name', 'vl.result', 'vl.last_modified_datetime', 'ts.status_name'];
     if ($_SESSION['instance']['type'] !=  'standalone') {
          array_splice($aColumns, 1, 0, ['vl.remote_sample_code']);
          array_splice($orderColumns, 1, 0, ['vl.remote_sample_code']);
     }

     [$sOffset, $sLimit] = DataTableUtility::paging($_POST);

     $sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

     $columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);
     $sWhere = [];
     if (!empty($columnSearch) && $columnSearch != '') {
          $sWhere[] = $columnSearch;
     }

     if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
          $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
     }

     // Testing-lab users work the lab side only: hide samples still at the clinic.
     if ($general->isSTSInstance() && ($_SESSION['accessType'] ?? '') === 'testing-lab') {
          $sWhere[] = ' vl.result_status != ' . RECEIVED_AT_CLINIC;
     }

     // Lab axis: a user who acts as a single lab (LIS / cloud-LIS) sees only their
     // own lab's samples, plus not-yet-assigned (NULL lab_id) ones. Additive to
     // the facilityMap filter; a no-op for collection-site and pre-feature sessions.
     if ($labScope = $general->labScopeWhere('vl')) {
          $sWhere[] = $labScope;
     }

     $sQuery = "SELECT vl.*,
          ty.test_standard_name,
          s.sample_type_name,
          b.batch_code,
          ts.status_name,
          f.facility_name,
          l.facility_name as lab_name,
          f.facility_code,
          f.facility_state,
          f.facility_district,
          fs.funding_source_name,
          i.i_partner_name,
          rr.rejection_reason_name

          FROM form_generic as vl

          LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
          LEFT JOIN facility_details as l ON vl.lab_id=l.facility_id
          LEFT JOIN r_generic_sample_types as s ON s.sample_type_id=vl.specimen_type
          LEFT JOIN r_generic_sample_rejection_reasons as rr ON rr.rejection_reason_id=vl.reason_for_sample_rejection
          LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
          LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
          LEFT JOIN r_funding_sources as fs ON fs.funding_source_id=vl.funding_source
          LEFT JOIN r_test_types as ty ON vl.test_type=ty.test_type_id
          LEFT JOIN r_implementation_partners as i ON i.i_partner_id=vl.implementing_partner";

     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
          'testType' => ['vl.test_type', ListingFilterClauseBuilder::INT],
     ])];

     /* Sample status filter */
     if (!empty($_POST['status'])) {
          $sWhere[] = ' vl.result_status IN (' . $db->inIntList($_POST['status']) . ')';
     }

     $sWhere = [...$sWhere, ...ListingFilterClauseBuilder::groupingClauses($_POST['groupingFilter'] ?? null)];
     if (!empty($sWhere)) {
          $sWhere = ' WHERE ' . implode(' AND ', $sWhere);
          $sQuery = "$sQuery $sWhere";
     }

     if (!empty($sOrder) && $sOrder !== '') {
          $_SESSION['vlRequestData']['sOrder'] = $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
          $sQuery = "$sQuery ORDER BY $sOrder";
     }

     $_SESSION['genericRequestQuery'] = $sQuery;

     if (isset($sLimit) && isset($sOffset)) {
          $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
     }
     [$rResult, $resultCount] = $db->getDataAndCount($sQuery);

     $_SESSION['genericRequestQueryCount'] = $resultCount;

     $output = [
          "sEcho" => (int) $_POST['sEcho'],
          "iTotalRecords" => $resultCount,
          "iTotalDisplayRecords" => $resultCount,
          "aaData" => []
     ];

     $editRequest = false;
     if (_isAllowed("/generic-tests/requests/edit-request.php")) {
          $editRequest = true;
     }

     $sampleCodeColumn = $general->isSTSInstance() ? 'remote_sample_code' : 'sample_code';

     foreach ($rResult as $aRow) {
          $row = [];

          $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
          $aRow['last_modified_datetime'] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'], true);

          $patientFname = $general->crypto('doNothing', $aRow['patient_first_name'], $aRow['patient_id']);
          $patientMname = $general->crypto('doNothing', $aRow['patient_middle_name'], $aRow['patient_id']);
          $patientLname = $general->crypto('doNothing', $aRow['patient_last_name'], $aRow['patient_id']);

          if (empty($aRow[$sampleCodeColumn]) && empty($aRow['sample_code'])) {
               $aRow[$sampleCodeColumn] = _translate("Generating...");
          }

          $sampleCodeTooltipLines = [];
          $patientTooltipLines = [];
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
          $row[] = $aRow['test_standard_name'];
          $row[] = $aRow['sample_collection_date'];
          $row[] = $aRow['batch_code'];
          if ($patientTooltip !== '') {
               $row[] = '<span class="top-tooltip"' . $patientTooltip . '>' . $aRow['patient_id'] . '</span>';
          } else {
               $row[] = '<span>' . $aRow['patient_id'] . '</span>';
          }
          $row[] = trim(implode(" ", [$patientFname, $patientMname, $patientLname]));
          $row[] = $aRow['lab_name'];
          $row[] = $aRow['facility_name'];
          $row[] = $aRow['facility_state'];
          $row[] = $aRow['facility_district'];
          $row[] = $aRow['sample_type_name'];
          $row[] = $aRow['result'];
          $row[] = $aRow['last_modified_datetime'];
          $row[] = $aRow['status_name'];

          if ($editRequest && !SampleAccessService::mayEditIfLocked('generic-tests', $aRow)) {
               $row[] = '<a href="javascript:void(0);" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _translate("Locked") . '" disabled><em class="fa-solid fa-lock"></em>' . _translate("Locked") . '</a>';
          } elseif ($editRequest) {
               $row[] = '<a href="' . $sampleAccess->url('/generic-tests/requests/edit-request.php', (int) $aRow['sample_id']) . '" class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Edit") . '"><em class="fa-solid fa-pen-to-square"></em> ' . _translate("Edit") . '</em></a>';
          } else {
               $row[] = "";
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
