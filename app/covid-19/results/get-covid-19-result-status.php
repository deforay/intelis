<?php

use App\Services\SampleCodeSearch;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\DataTableUtility;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;



/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$key = (string) $general->getGlobalConfig('key');

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);
$covid19Results = $covid19Service->getResultLabels();


$tableName = "form_covid19";
$primaryKey = "covid19_id";


$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'f.facility_code', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'            => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code'     => 'vl.remote_sample_code',
    'sample_collection_date' => 'vl.sample_collection_date',
    'batch_code'             => 'b.batch_code',
    'patient_id'             => 'vl.patient_id',
    'patient_name'           => ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'),
    'facility'               => 'f.facility_name',
    'result'                 => DataTableUtility::byLabel($db, 'vl.result', $covid19Results),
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



$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.covid19_id') ?? '';



$sWhere =  [];
$sWhereSub = "";
if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
    $searchArray = explode(" ", (string) $_POST['sSearch']);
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
$sQuery = "SELECT /*+ $hint */ vl.*,b.batch_code,f.facility_name FROM form_covid19 as vl
            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
            LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";


$start_date = '';
$end_date = '';
if (!empty($_POST['sampleCollectionDate'])) {
    [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
}

$tested_start_date = '';
$tested_end_date = '';
if (!empty($_POST['sampleTestDate'])) {
    [$tested_start_date, $tested_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
}

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
    'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::CONTAINS],
    'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
    'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
])];
if (!empty($_POST['sampleCollectionDate'])) {
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
if (!empty($_POST['sampleTestDate'])) {
    $sWhere[] = ' vl.sample_tested_datetime BETWEEN "' . $tested_start_date . '" AND "' . $tested_end_date . '"';
}
$cancellableFilter = (isset($_POST['statusFilter']) && $_POST['statusFilter'] == 'cancellable');
if (isset($_POST['statusFilter']) && $_POST['statusFilter'] != '') {
    if ($_POST['statusFilter'] == 'approvedOrRejected') {
        $sWhere[] =  ' vl.result_status IN (4,7)';
    } elseif ($waitingForReview) {
        $sWhere[] = ' vl.result_status IN (6,8)';
    } elseif ($cancellableFilter) {
        // Cancellation is allowed for any sample that is not already Expired (10) or Cancelled (12),
        // regardless of whether it has been tested yet.
        $sWhere[] = ' vl.result_status NOT IN (10,12)';
    }
}

if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// Untested samples (no result yet) are still cancellable.
if (!$cancellableFilter) {
    $sWhere[] =  ' vl.result not like "" AND vl.result is not null ';
}
$sWhere = ContainerRegistry::get(SampleCodeSearch::class)
    ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_covid19');
$sWhere = $sWhere !== [] ? ' WHERE ' . implode(' AND ', $sWhere) : '';

$sQuery = $sQuery . ' ' . $sWhere;

if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = (string) $sOrder;
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}
// die($sQuery);
// echo $sQuery;
[$rResult, $iTotal] = $db->getDataAndCount($sQuery);
$iFilteredTotal = $iTotal;

$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $iTotal, "iTotalDisplayRecords" => $iFilteredTotal, "aaData" => []];
$vlRequest = false;
$vlView = false;
if ((_isAllowed("/covid-19/requests/covid-19-edit-request.php"))) {
    $vlRequest = true;
}
if ((_isAllowed("/covid-19/requests/covid-19-requests.php"))) {
    $vlView = true;
}

foreach ($rResult as $aRow) {
    if (isset($aRow['sample_collection_date']) && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
        $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
    } else {
        $aRow['sample_collection_date'] = '';
    }

    $patientFname = ($general->crypto('doNothing', $aRow['patient_name'], $aRow['patient_id']));
    $patientLname = ($general->crypto('doNothing', $aRow['patient_surname'], $aRow['patient_id']));



    $row = [];
    $row[] = '<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['covid19_id'] . '"  value="' . $aRow['covid19_id'] . '" onclick="toggleTest(this);"  />';
    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
        $patientFname = $general->crypto('decrypt', $patientFname, $key);
        $patientLname = $general->crypto('decrypt', $patientLname, $key);
    }
    $row[] = $aRow['sample_collection_date'];
    $row[] = $aRow['batch_code'];
    $row[] = $aRow['patient_id'];
    $row[] = $patientFname . " " . $patientLname;
    $row[] = ($aRow['facility_name']);
    $row[] = _escapeRequestValue($covid19Results[(string) $aRow['result']] ?? $aRow['result'] ?? '');
    $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '');

    $output['aaData'][] = $row;
}

echo json_encode($output);
