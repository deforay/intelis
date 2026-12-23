<?php

use App\Services\SampleCodeSearch;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\LOST_OR_MISSING;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Utilities\DataTableUtility;
use App\Registries\ContainerRegistry;
use App\Utilities\ListingFilterClauseBuilder;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$key = (string) $general->getGlobalConfig('key');

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


$tableName = "form_cd4";
$primaryKey = "cd4_id";

$vlsmFormId = (int) $general->getGlobalConfig('vl_form');



$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'f.facility_name', 'f.facility_code', 's.sample_name', 'vl.cd4_result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
     'sample_code'            => ['vl.sample_code', 'vl.facility_id'],
     'remote_sample_code'     => 'vl.remote_sample_code',
     'sample_collection_date' => 'vl.sample_collection_date',
     'batch_code'             => 'b.batch_code',
     'patient_id'             => 'vl.patient_art_no',
     'patient_name'           => ListingFilterClauseBuilder::fullName(
          'vl.patient_first_name',
          'vl.patient_middle_name',
          'vl.patient_last_name'
     ),
     'facility'               => 'f.facility_name',
     'sample_type'            => 's.sample_name',
     'result'                 => 'vl.cd4_result',
     'last_modified'          => 'vl.last_modified_datetime',
];
if ($general->isSTSInstance()) {
     $sampleCode = 'remote_sample_code';
} elseif ($general->isStandaloneInstance()) {
     $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
}

/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;

$sTable = $tableName;

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);



$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.cd4_id') ?? '';



$sWhere = [];

if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
     $searchArray = explode(" ", (string) $_POST['sSearch']);
     $sWhereSub = "";
     foreach ($searchArray as $search) {
          if ($sWhereSub === "") {
               $sWhereSub .= "(";
          } else {
               $sWhereSub .= " AND (";
          }
          $colSize = count($aColumns);

          for ($i = 0; $i < $colSize; $i++) {
               if ($i < $colSize - 1) {
                    $sWhereSub .= $aColumns[$i] . " LIKE '%" . $db->escape($search) . "%' OR ";
               } else {
                    $sWhereSub .= $aColumns[$i] . " LIKE '%" . $db->escape($search) . "%' ";
               }
          }
          $sWhereSub .= ")";
     }
     $sWhere['search'] = $sWhereSub;
}


// NO_BNL keeps MySQL from hash-joining the small lookup tables, and JOIN_PREFIX(vl)
// reads the samples first. Every join is a key lookup from vl, so the page reads
// the samples in the order of the index its sort follows and stops at the page,
// instead of sorting every matching sample first. That suits the filters most
// samples match. The results waiting for review are a few hundred samples among
// every sample received: those are read through the result_status index and sorted.
$waitingForReview = ($_POST['statusFilter'] ?? '') === 'notApprovedOrRejected';
$hint = $waitingForReview ? 'NO_BNL() JOIN_PREFIX(vl) INDEX(vl result_status)' : 'NO_BNL() JOIN_PREFIX(vl)';
$sQuery = "SELECT /*+ $hint */ vl.*,
               f.facility_name,
               s.sample_name,
               b.batch_code, ts.status_id
               FROM form_cd4 as vl
               LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
               LEFT JOIN r_cd4_sample_types as s ON s.sample_id=vl.specimen_type
               LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
               LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";


[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
[$tested_start_date, $tested_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');


$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
     'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
     'sampleType' => ['s.sample_id', ListingFilterClauseBuilder::EQUALS],
     'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
])];
if (!empty($_POST['sampleCollectionDate'])) {
     $sWhere[] = " vl.sample_collection_date BETWEEN '" . $db->escape($start_date) . "' AND '" . $db->escape($end_date) . "'";
}
if (!empty($_POST['sampleTestDate'])) {
     $sWhere[] = " vl.sample_tested_datetime BETWEEN '" . $db->escape($tested_start_date) . "' AND '" . $db->escape($tested_end_date) . "'";
}
$cancellableFilter = (isset($_POST['statusFilter']) && $_POST['statusFilter'] == 'cancellable');
if (isset($_POST['statusFilter']) && $_POST['statusFilter'] != '') {
     if ($_POST['statusFilter'] == 'approvedOrRejected') {
          $sWhere[] = ' vl.result_status IN (4,7)';
     } elseif ($waitingForReview) {
          $sWhere[] = ' vl.result_status IN (6,8)';
     } elseif ($cancellableFilter) {
          // Cancellation is allowed for any sample that is not already Expired (10) or Cancelled (12),
          // regardless of whether it has been tested yet.
          $sWhere[] = ' vl.result_status NOT IN (10,12)';
     }
}

if (!empty($_SESSION['facilityMap'])) {
     $sWhere[] =  " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// Untested samples (no result yet) are still cancellable.
if (!$cancellableFilter) {
     $sWhere[] =  ' vl.cd4_result not like "" AND vl.cd4_result is not null ';
}

if ($sWhere !== []) {
     $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
         ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_cd4');
     $sWhere = ' WHERE ' . implode(" AND ", $sWhere);
}

$sQuery .= $sWhere;
if (!empty($sOrder) && $sOrder !== '') {
     $sOrder = preg_replace('/\s+/', ' ', $sOrder);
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

     $status = '<select class="form-control"  name="status[]" id="' . $aRow['cd4_id'] . '" title="' . _translate("Select status") . '" onchange="updateStatus(this,' . $aRow['status_id'] . ')">
               <option value="">' . _translate("-- Select --") . '</option>
               <option value="' . ACCEPTED . '" ' . ($aRow['status_id'] == ACCEPTED ? "selected=selected" : "") . '>' . _translate("Accepted") . '</option>
               <option value="' . REJECTED . '" ' . ($aRow['status_id'] == REJECTED  ? "selected=selected" : "") . '>' . _translate("Rejected") . '</option>
               <option value="' . LOST_OR_MISSING . '" ' . ($aRow['status_id'] == LOST_OR_MISSING  ? "selected=selected" : "") . '>' . _translate("Lost") . '</option>
               </select><br><br>';

     $row = [];
     $row[] = '<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['cd4_id'] . '"  value="' . $aRow['cd4_id'] . '" onclick="toggleTest(this);"  />';
     $row[] = $aRow['sample_code'];
     if (!$general->isStandaloneInstance()) {
          $row[] = $aRow['remote_sample_code'];
     }
     $patientFname = $aRow['patient_first_name'];
     $patientMname = $aRow['patient_middle_name'];
     $patientLname = $aRow['patient_last_name'];
     if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
          $aRow['patient_art_no'] = $general->crypto('decrypt', $aRow['patient_art_no'], $key);
          $patientFname = $general->crypto('decrypt', $patientFname, $key);
          $patientMname = $general->crypto('decrypt', $patientMname, $key);
          $patientLname = $general->crypto('decrypt', $patientLname, $key);
     }

     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
     $row[] = $aRow['batch_code'];
     $row[] = $aRow['patient_art_no'];
     $row[] = _escapeRequestValue(trim("$patientFname $patientMname $patientLname"));
     $row[] = $aRow['facility_name'];
     $row[] = $aRow['sample_name'];
     $row[] = $aRow['cd4_result'];
     $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '', true);
     $row[] = $status;

     $output['aaData'][] = $row;
}

echo json_encode($output);
