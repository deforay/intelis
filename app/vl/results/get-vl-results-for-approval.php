<?php

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\LOST_OR_MISSING;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\EXPIRED;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$key = (string) $general->getGlobalConfig('key');

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'f.facility_name', 'f.facility_code', 's.sample_name', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
$orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'vl.sample_collection_date', 'b.batch_code', 'vl.patient_art_no', 'vl.patient_first_name', 'f.facility_name', 'f.facility_code', 's.sample_name', 'vl.result', 'vl.last_modified_datetime', 'ts.status_name'];
if ($general->isSTSInstance()) {
     $sampleCode = 'remote_sample_code';
} elseif ($general->isStandaloneInstance()) {
     $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
     $orderColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
}

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);

$sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
     $sWhere[] = $columnSearch;
}

$sQuery = "SELECT vl.*,
               f.facility_name,
               s.sample_name,
               b.batch_code
               FROM form_vl as vl
               LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
               LEFT JOIN r_vl_sample_type as s ON s.sample_id=vl.specimen_type
               LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
               LEFT JOIN r_vl_art_regimen as art ON vl.current_regimen=art.art_id
               LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
               LEFT JOIN r_implementation_partners as imp ON imp.i_partner_id=vl.implementing_partner";


$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
     'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
])];
if (!empty($_POST['sampleCollectionDate'])) {
     [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
     $sWhere[] = " vl.sample_collection_date BETWEEN '" . $db->escape($start_date) . "' AND '" . $db->escape($end_date) . "'";
}
if (!empty($_POST['sampleTestDate'])) {
     [$tested_start_date, $tested_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
     $sWhere[] = " vl.sample_tested_datetime BETWEEN '" . $db->escape($tested_start_date) . "' AND '" . $db->escape($tested_end_date) . "'";
}
$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'sampleType' => ['s.sample_id', ListingFilterClauseBuilder::EQUALS],
     'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
])];
$cancellableFilter = (isset($_POST['statusFilter']) && $_POST['statusFilter'] == 'cancellable');
if (isset($_POST['statusFilter']) && $_POST['statusFilter'] != '') {
     if ($_POST['statusFilter'] == 'approvedOrRejected') {
          $sWhere[] = ' vl.result_status IN (4,7)';
     } elseif ($_POST['statusFilter'] == 'notApprovedOrRejected') {
          $sWhere[] = ' vl.result_status IN (6,8)';
     } elseif ($cancellableFilter) {
          // Cancellation is allowed for any sample that is not already Expired or Cancelled,
          // regardless of whether it has been tested yet.
          $sWhere[] = ' vl.result_status NOT IN (' . EXPIRED . ',' . CANCELLED . ')';
     }
}

if (!empty($_SESSION['facilityMap'])) {
     $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// Untested samples (no result yet) are still cancellable, so only require a result
// for the approve/reject workflow buckets.
if (!$cancellableFilter) {
     $sWhere[] = ' vl.result not like "" AND vl.result is not null ';
}

$sWhere = $sWhere !== [] ? ' WHERE ' . implode(' AND ', $sWhere) : '';

$sQuery .= $sWhere;
if (!empty($sOrder) && $sOrder !== '') {
     $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
     $sQuery = "$sQuery ORDER BY $sOrder";
}

if (isset($sLimit) && isset($sOffset)) {
     $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);

$output = [
     "sEcho" => (int) $_POST['sEcho'],
     "iTotalRecords" => $resultCount,
     "iTotalDisplayRecords" => $resultCount,
     "aaData" => []
];

foreach ($rResult as $aRow) {

     $status = '<select class="form-control"  name="status[]" id="' . $aRow['vl_sample_id'] . '" title="' . _translate("Select status") . '" onchange="updateStatus(this,' . (int) $aRow['result_status'] . ')">
               <option value="">' . _translate("-- Select --") . '</option>
               <option value="' . ACCEPTED . '" ' . ($aRow['result_status'] == ACCEPTED ? "selected=selected" : "") . '>' . _translate("Accepted") . '</option>
               <option value="' . REJECTED . '" ' . ($aRow['result_status'] == REJECTED ? "selected=selected" : "") . '>' . _translate("Rejected") . '</option>
               <option value="' . LOST_OR_MISSING . '" ' . ($aRow['result_status'] == LOST_OR_MISSING ? "selected=selected" : "") . '>' . _translate("Lost") . '</option>
               <option value="' . CANCELLED . '" ' . ($aRow['result_status'] == CANCELLED ? "selected=selected" : "") . '>' . _translate("Cancelled") . '</option>
               </select><br><br>';

     $row = [];
     $row[] = '<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['vl_sample_id'] . '"  value="' . $aRow['vl_sample_id'] . '" onclick="toggleTest(this);"  />';
     $row[] = $aRow['sample_code'];
     if (!$general->isStandaloneInstance()) {
          $row[] = $aRow['remote_sample_code'];
     }
     if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
          $aRow['patient_art_no'] = $general->crypto('decrypt', $aRow['patient_art_no'], $key);
          $patientFname = $general->crypto('decrypt', $aRow['patient_first_name'], $key);
          $patientMname = $general->crypto('decrypt', $aRow['patient_middle_name'], $key);
          $patientLname = $general->crypto('decrypt', $aRow['patient_last_name'], $key);
     } else {
          $patientFname = $aRow['patient_first_name'];
          $patientMname = $aRow['patient_middle_name'];
          $patientLname = $aRow['patient_last_name'];
     }

     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
     $row[] = $aRow['batch_code'];
     $row[] = $aRow['patient_art_no'];
     $row[] = trim("$patientFname $patientMname $patientLname");
     $row[] = $aRow['facility_name'];
     $row[] = $aRow['sample_name'];
     $row[] = VlResultDisplayUtility::copies($aRow['result']);
     $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '', true);
     //$row[] = $status;

     $output['aaData'][] = $row;
}
echo json_encode($output);
