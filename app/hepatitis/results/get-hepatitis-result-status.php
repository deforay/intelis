<?php
use App\Services\SampleCodeSearch;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\EXPIRED;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\VlResultDisplayUtility;
use App\Utilities\DataTableUtility;
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\HepatitisService;
use App\Registries\ContainerRegistry;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);
$hepatitisResults = $hepatitisService->getHepatitisResults();


$tableName = "form_hepatitis";
$primaryKey = "hepatitis_id";
$key = (string) $general->getGlobalConfig('key');


$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.external_sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'l.facility_name', 'vl.hcv_vl_count', 'vl.hbv_vl_count', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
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
    'hcv_result'             => 'vl.hcv_vl_count',
    'hbv_result'             => 'vl.hbv_vl_count',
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


$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.hepatitis_id');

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
$sQuery = "SELECT /*+ $hint */ vl.*, b.batch_code, f.facility_name FROM form_hepatitis as vl
            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
            LEFT JOIN facility_details as l ON vl.lab_id=l.facility_id
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";



$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
    'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
    'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
    'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
])];
if (!empty($_POST['sampleCollectionDate'])) {
    [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
    $sWhere[] = " vl.sample_collection_date BETWEEN '" . $db->escape($start_date) . "' AND '" . $db->escape($end_date) . "'";
}
if (!empty($_POST['sampleTestDate'])) {
    [$tested_start_date, $tested_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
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
        //$sWhere[] = ' vl.result_status NOT IN (10,12)';
        $sWhere[] = ' vl.result_status NOT IN (' . EXPIRED . ',' . CANCELLED . ')';

    }
}
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// Untested samples (no viral load count yet) are still cancellable.
if (!$cancellableFilter) {
    // A count that is NULL fails != '' too, so this needs no IS NOT NULL. A
    // rejected sample has no count, and its result PDF still has a page.
    $sWhere[] = " (vl.hcv_vl_count != '' OR vl.hbv_vl_count != '' OR vl.result_status = " . REJECTED . ") ";
}

/* Implode all the where fields for filtering the data */
if ($sWhere !== []) {
    $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
        ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_hepatitis');
    $sQuery = $sQuery . ' WHERE ' . implode(" AND ", $sWhere);
}

//echo $sQuery;
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
    $sQuery = "$sQuery ORDER BY $sOrder";
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);


$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];
$vlRequest = false;
$vlView = false;
if ((_isAllowed("/hepatitis/requests/hepatitis-edit-request.php"))) {
    $vlRequest = true;
}
if ((_isAllowed("/hepatitis/requests/hepatitis-requests.php"))) {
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
    $row[] = '<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['hepatitis_id'] . '"  value="' . $aRow['hepatitis_id'] . '" onclick="toggleTest(this);"  />';
    $row[] = $aRow['sample_code'] . (empty($aRow['external_sample_code']) ? '' : "<br>/" . $aRow['external_sample_code']);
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
    $row[] = "$patientFname $patientLname";
    $row[] = $aRow['facility_name'];
    $row[] = VlResultDisplayUtility::iuPerMl($aRow['hcv_vl_count']);
    $row[] = VlResultDisplayUtility::iuPerMl($aRow['hbv_vl_count']);

    $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '');

    $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
