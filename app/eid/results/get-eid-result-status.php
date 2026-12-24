<?php

use App\Services\SampleCodeSearch;
use const COUNTRY\DRC;
use App\Services\EidService;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;



/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$sarr = $general->getSystemConfig();
$key = (string) $general->getGlobalConfig('key');
$formId = (int) $general->getGlobalConfig('vl_form');


/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);
$eidResults = $eidService->getResultLabels();


$tableName = "form_eid";
$primaryKey = "eid_id";


$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.child_id', 'vl.child_name', 'vl.mother_id', 'vl.mother_name', 'f.facility_name', 'f.facility_code', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'            => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code'     => 'vl.remote_sample_code',
    'sample_collection_date' => 'vl.sample_collection_date',
    'batch_code'             => 'b.batch_code',
    'child_id'               => 'vl.child_id',
    'child_name'             => ListingFilterClauseBuilder::fullName('vl.child_name', 'vl.child_surname'),
    'mother_id'              => 'vl.mother_id',
    'mother_name'            => 'vl.mother_name',
    'facility'               => 'f.facility_name',
    'result'                 => DataTableUtility::byLabel($db, 'vl.result', $eidResults),
    'last_modified'          => 'vl.last_modified_datetime',
];
if ($general->isSTSInstance()) {
    $sampleCode = 'remote_sample_code';
} elseif ($general->isStandaloneInstance()) {
    $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
}

if ($formId == DRC) {
    $aColumns = array_values(array_diff($aColumns, ['vl.child_name', 'vl.mother_name']));
    // The DRC form does not show the names, so they do not sort either.
    unset($orderColumns['child_name'], $orderColumns['mother_name']);
}

/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;

$sTable = $tableName;

$sOffset = $sLimit = null;
if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
    $sOffset = (int) $_POST['iDisplayStart'];
    $sLimit = (int) $_POST['iDisplayLength'];
}


$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.eid_id');

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
    $sWhere['search'] = $columnSearch;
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
                b.batch_code
            FROM form_eid as vl
            INNER JOIN facility_details as f ON vl.facility_id=f.facility_id
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";


[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
[$tested_start_date, $tested_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');

if (isset($_POST['batchCode']) && trim((string) $_POST['batchCode']) !== '') {
    $sWhere[] = ' b.batch_code = "' . $db->escape((string) $_POST['batchCode']) . '"';
}
if (isset($_POST['manifestCode']) && trim((string) $_POST['manifestCode']) !== '') {
    $sWhere[] = ' vl.sample_package_code = "' . $db->escape((string) $_POST['manifestCode']) . '"';
}
if (!empty($_POST['sampleCollectionDate'])) {
    $sWhere[] = " vl.sample_collection_date BETWEEN '" . $db->escape($start_date) . "' AND '" . $db->escape($end_date) . "'";
}
if (!empty($_POST['sampleTestDate'])) {
    $sWhere[] = " vl.sample_tested_datetime BETWEEN '" . $db->escape($tested_start_date) . "' AND '" . $db->escape($tested_end_date) . "'";
}
if (isset($_POST['facilityName']) && $_POST['facilityName'] != '') {
    $sWhere[] =  '  f.facility_id IN (' . $db->inIntList($_POST['facilityName']) . ')';
}
$cancellableFilter = (isset($_POST['statusFilter']) && $_POST['statusFilter'] == 'cancellable');
if (isset($_POST['statusFilter']) && $_POST['statusFilter'] != '') {
    if ($_POST['statusFilter'] == 'approvedOrRejected') {
        $sWhere[] =  ' vl.result_status IN (4,7)';
    } elseif ($waitingForReview) {
        //$sWhere[] = ' vl.result_status NOT IN (4,7)';
        $sWhere[] = ' vl.result_status IN (6,8)';
    } elseif ($cancellableFilter) {
        // Cancellation is allowed for any sample that is not already Expired (10) or Cancelled (12),
        // regardless of whether it has been tested yet.
        $sWhere[] = ' vl.result_status NOT IN (10,12)';
    }
}

if (!empty($_SESSION['facilityMap'])) {
    $sWhere[] = "  vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// Untested samples (no result yet) are still cancellable.
if (!$cancellableFilter) {
    $sWhere[] =  ' vl.result not like "" AND vl.result is not null ';
}
// The list joins the clinic and the status. The code lookup must leave out a sample
// when one of them does not exist too: an empty one can be stored as 0.
$sWhere[] = ' f.facility_id IS NOT NULL';
$sWhere[] = ' vl.result_status IN (SELECT status_id FROM r_sample_status)';
$sWhere = ContainerRegistry::get(SampleCodeSearch::class)
    ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_eid');
$sWhere = $sWhere === [] ? [] : ' where ' . implode(' AND ', $sWhere);
$sQuery = $sQuery . ' ' . $sWhere;


if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = (string) $sOrder;
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}
// echo $sQuery;
[$rResult, $iTotal] = $db->getDataAndCount($sQuery);
$iFilteredTotal = $iTotal;



$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $iTotal, "iTotalDisplayRecords" => $iFilteredTotal, "aaData" => []];
$vlRequest = false;
$vlView = false;
if ((_isAllowed("/eid/requests/eid-edit-request.php"))) {
    $vlRequest = true;
}
if ((_isAllowed("/eid/requests/eid-requests.php"))) {
    $vlView = true;
}

foreach ($rResult as $aRow) {
    if (isset($aRow['sample_collection_date']) && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
        $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
    } else {
        $aRow['sample_collection_date'] = '';
    }




    $row = [];
    $row[] = '<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['eid_id'] . '"  value="' . $aRow['eid_id'] . '" onclick="toggleTest(this);"  />';
    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['child_id'] = $general->crypto('decrypt', $aRow['child_id'], $key);
        $aRow['child_name'] = $general->crypto('decrypt', $aRow['child_name'], $key);
        $aRow['child_surname'] = $general->crypto('decrypt', $aRow['child_surname'], $key);
        $aRow['mother_id'] = $general->crypto('decrypt', $aRow['mother_id'], $key);
        $aRow['mother_name'] = $general->crypto('decrypt', $aRow['mother_name'], $key);
    }
    $row[] = $aRow['sample_collection_date'];
    $row[] = $aRow['batch_code'];
    $row[] = $aRow['child_id'];
    if ($formId != DRC) {
        $row[] = _escapeRequestValue(trim(($aRow['child_name'] ?? '') . ' ' . ($aRow['child_surname'] ?? '')));
    }
    $row[] = $aRow['mother_id'];
    if ($formId != DRC) {
        $row[] = $aRow['mother_name'];
    }
    $row[] = ($aRow['facility_name']);
    $row[] = _escapeRequestValue($eidResults[(string) $aRow['result']] ?? $aRow['result'] ?? '');
    $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '');

    $output['aaData'][] = $row;
}

echo json_encode($output);
