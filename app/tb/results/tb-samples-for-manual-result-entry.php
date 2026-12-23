<?php

use App\Services\SampleCodeSearch;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\DataTableUtility;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ACCEPTED;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TbService;
use App\Services\SampleAccessService;
use App\Utilities\DateUtility;




/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$key = (string) $general->getGlobalConfig('key');

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$arr = $general->getGlobalConfig();
$sarr = $general->getSystemConfig();



/** @var TbService $tbService */
$tbService = ContainerRegistry::get(TbService::class);
$tbResults = $tbService->getResultLabels() ?? [];

$tableName = "form_tb";
$primaryKey = "tb_id";

$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'        => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code' => 'vl.remote_sample_code',
    'batch_code'         => 'b.batch_code',
    'facility'           => 'f.facility_name',
    'patient_id'         => 'vl.patient_id',
    'patient_name'       => ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'),
    'result'             => DataTableUtility::byLabel($db, 'vl.result', $tbResults),
    'last_modified'      => 'vl.last_modified_datetime',
    'status'             => 'ts.status_name',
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



$sOrder = "";

$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.tb_id') ?? '';


$sWhere = [];
if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
    $searchArray = explode(" ", (string) $_POST['sSearch']);
    $sWhereSub = "";
    foreach ($searchArray as $search) {
        $search = $db->escape($search);
        if ($sWhereSub === "") {
            $sWhereSub .= "(";
        } else {
            $sWhereSub .= " AND (";
        }
        $colSize = count($aColumns);

        for ($i = 0; $i < $colSize; $i++) {
            if ($i < $colSize - 1) {
                $sWhereSub .= $aColumns[$i] . " LIKE '%" . ($search) . "%' OR ";
            } else {
                $sWhereSub .= $aColumns[$i] . " LIKE '%" . ($search) . "%' ";
            }
        }
        $sWhereSub .= ")";
    }
    $sWhere['search'] = $sWhereSub;
}




// NO_BNL keeps MySQL from hash-joining the small lookup tables, and JOIN_PREFIX(vl)
// reads the samples first. Every join is a key lookup from vl, so the page reads
// the samples in the order of the index its sort follows and stops at the page,
// instead of sorting every matching sample first. Every filter here matches most
// samples or reads quickly in that order: no result yet, a result, rejected, or
// not yet printed.
$hint = 'NO_BNL() JOIN_PREFIX(vl)';
$sQuery = "SELECT /*+ $hint */ vl.tb_id,vl.sample_code, vl.external_sample_code,
    vl.remote_sample_code, vl.patient_id, vl.patient_name,
    vl.patient_surname,vl.patient_phone,vl.patient_gender,vl.reason_for_tb_test,
    vl.specimen_type,vl.tb_test_platform,vl.result_status,vl.locked,vl.is_sample_rejected,vl.reason_for_sample_rejection,
    vl.result,vl.result_reviewed_datetime,vl.result_reviewed_by,vl.result_approved_datetime,vl.result_approved_by,vl.is_encrypted,
    vl.result_dispatched_datetime,vl.last_modified_datetime as lastModifiedDate,vl.last_modified_by,b.batch_code, ts.status_name,f.facility_name,
    f.facility_code,
    f.facility_state,
    f.facility_district

    FROM form_tb as vl
    LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
    INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
    LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";
$start_date = '';
$end_date = '';
$t_start_date = '';
$t_end_date = '';
if (!empty($_POST['sampleCollectionDate'])) {
    [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
}

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
    'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
    'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
    'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
    'vlLab' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
])];
if (!empty($_POST['sampleCollectionDate'])) {
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}

if (isset($_POST['status']) && trim((string) $_POST['status']) !== '') {
    if ($_POST['status'] == 'no_result') {
        $statusCondition = '  (vl.result is NULL OR vl.result = "") AND vl.result_status = ' . RECEIVED_AT_TESTING_LAB;
    } elseif ($_POST['status'] == 'result') {
        $statusCondition = ' (vl.result is NOT NULL AND vl.result != "") ';
    } else {
        $statusCondition = ' vl.is_sample_rejected = "yes" AND vl.result_status = ' . REJECTED;
    }
    $sWhere[] = $statusCondition;
} else {      // Only approved results can be printed

    $sWhere[] = ' ((vl.result_status = ' . ACCEPTED . ' AND vl.result is NOT NULL AND vl.result !="") OR (vl.result_status = ' . REJECTED . ' AND (vl.result is NULL OR vl.result = ""))) AND result_printed_datetime is NULL';
}

if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
    $sWhere[] = ' vl.funding_source ="' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '"';
}
if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
    $sWhere[] = ' vl.implementing_partner ="' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '"';
}

// Only approved results can be printed
/*if (isset($_POST['vlPrint']) && $_POST['vlPrint'] == 'print') {
    if (!isset($_POST['status']) || trim((string) $_POST['status']) == '') {
        $sWhere[] = "  ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = ''))) AND (result_printed_datetime is NULL OR result_printed_datetime = '0000-00-00 00:00:00')";
    }
} else {
    $sWhere[] = " vl.result_status != " . SAMPLE_STATUS\RECEIVED_AT_CLINIC;
}*/
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

if ($sWhere !== []) {
    $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
        ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_tb');
    $sWhere = ' WHERE ' . implode(' AND ', $sWhere);
} else {
    $sWhere = []; // Bcz using $swhere in line 212 & 215 or It prints Array in query
}
$sQuery .= $sWhere;



if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = (string) $sOrder;
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);


$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];

foreach ($rResult as $aRow) {
    $row = [];
    $print = '<a href="'.$sampleAccess->url('/tb/results/tb-update-result.php',(int) $aRow['tb_id']) . '" class="btn btn-success btn-xs" style="margin-right: 2px;" title="' . _translate("Result") . '"><em class="fa-solid fa-pen-to-square"></em> ' . _translate("Enter Result") . '</a>';
    if (!SampleAccessService::mayEditIfLocked('tb', $aRow)) {
        $print = '<a href="javascript:void(0);" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _translate("Locked") . '" disabled><em class="fa-solid fa-lock"></em> ' . _translate("Locked") . '</a>';
    }

    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
        $aRow['patient_name'] = $general->crypto('decrypt', $aRow['patient_name'], $key);
        $aRow['patient_surname'] = $general->crypto('decrypt', $aRow['patient_surname'], $key);
    }
    $row[] = $aRow['batch_code'];
    $row[] = ($aRow['facility_name']);
    $row[] = $aRow['patient_id'];
    $row[] = $aRow['patient_name'] . " " . $aRow['patient_surname'];
    $row[] = _escapeRequestValue($tbResults[(string) $aRow['result']] ?? $aRow['result'] ?? '');

    $row[] = DateUtility::humanReadableDateFormat($aRow['lastModifiedDate'] ?? '', true);
    $row[] = $aRow['status_name'];
    $row[] = $print;
    $output['aaData'][] = $row;
}

echo json_encode($output);
