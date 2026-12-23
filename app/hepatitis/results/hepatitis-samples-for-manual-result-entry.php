<?php

use App\Services\SampleCodeSearch;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\VlResultDisplayUtility;
use App\Utilities\DataTableUtility;
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ACCEPTED;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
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

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$key = (string) $general->getGlobalConfig('key');

$tableName = "form_hepatitis";
$primaryKey = "hepatitis_id";


$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.external_sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'vl.hcv_vl_count', 'vl.hbv_vl_count', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
     'sample_code'        => ['vl.sample_code', 'vl.facility_id'],
     'remote_sample_code' => 'vl.remote_sample_code',
     'batch_code'         => 'b.batch_code',
     'facility'           => 'f.facility_name',
     'patient_id'         => 'vl.patient_id',
     'patient_name'       => ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'),
     'hcv_result'         => 'vl.hcv_vl_count',
     'hbv_result'         => 'vl.hbv_vl_count',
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


$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.hepatitis_id');

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);
$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
     $sWhere['search'] = $columnSearch;
}

// NO_BNL keeps MySQL from hash-joining the small lookup tables, and JOIN_PREFIX(vl)
// reads the samples first. Every join is a key lookup from vl, so the page reads
// the samples in the order of the index its sort follows and stops at the page,
// instead of sorting every matching sample first. Every filter here matches most
// samples or reads quickly in that order: no result yet, a result, rejected, or
// not yet printed.
$hint = 'NO_BNL() JOIN_PREFIX(vl)';
$sQuery = "SELECT /*+ $hint */ vl.hepatitis_id,vl.sample_code, vl.external_sample_code,
          vl.remote_sample_code, vl.patient_id, vl.patient_name,
          vl.patient_surname,vl.patient_phone_number,vl.patient_gender,vl.is_sample_collected,vl.reason_for_hepatitis_test,
          vl.specimen_type,vl.hepatitis_test_platform,vl.result_status,vl.locked,vl.is_sample_rejected,vl.reason_for_sample_rejection,
          vl.result,vl.result_reviewed_datetime,vl.result_reviewed_by,vl.result_approved_datetime,vl.result_approved_by,
          vl.hcv_vl_count,vl.hbv_vl_count,vl.is_encrypted,
          vl.result_dispatched_datetime,vl.last_modified_datetime as lastModifiedDate,vl.last_modified_by ,b.batch_code, ts.status_name,f.facility_name,
          f.facility_code,
          f.facility_state,
          f.facility_district
          FROM form_hepatitis as vl
          LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
          INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
          LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id";


$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
     'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
     'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
     'vlLab' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
])];
if (!empty($_POST['sampleCollectionDate'])) {
     [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate']);
     $sWhere[] = " vl.sample_collection_date BETWEEN '$start_date' AND '$end_date'";
}


if (isset($_POST['status']) && trim((string) $_POST['status']) !== '') {
     if ($_POST['status'] == 'no_result') {
          $statusCondition = ' ((vl.hcv_vl_count is NULL OR vl.hcv_vl_count  = "" OR vl.hbv_vl_count is NULL OR vl.hbv_vl_count  = "") AND vl.result_status = ' . RECEIVED_AT_TESTING_LAB . ')';
     } elseif ($_POST['status'] == 'result') {
          $statusCondition = ' (vl.hcv_vl_count != "" OR vl.hbv_vl_count != "") ';
     } else {
          $statusCondition = ' vl.is_sample_rejected = "yes" AND vl.result_status = ' . REJECTED;
     }
     $sWhere[] = $statusCondition;
} else {
     $sWhere[] = " ((vl.result_status = " . ACCEPTED . " AND ((vl.hcv_vl_count IS NULL OR vl.hcv_vl_count = '') AND (vl.hbv_vl_count IS NULL OR vl.hbv_vl_count = ''))) OR (vl.result_status = " . REJECTED . " AND ((vl.hcv_vl_count IS NULL OR vl.hcv_vl_count = '') AND (vl.hbv_vl_count IS NULL OR vl.hbv_vl_count = '')))) AND (result_printed_datetime is NULL OR result_printed_datetime = '0000-00-00 00:00:00')";
}

if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
     $sWhere[] = '  vl.funding_source ="' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '"';
}
if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
     $sWhere[] = '  vl.implementing_partner ="' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '"';
}

if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
     $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")  ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

if ($sWhere !== []) {
     $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
         ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_hepatitis');
     $sWhere = implode(' AND ', $sWhere);
     $sQuery = "$sQuery WHERE $sWhere";
}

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

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);
$hepatitisResults = $hepatitisService->getHepatitisResults();
foreach ($rResult as $aRow) {
     $row = [];
     $print = '<a href="' . $sampleAccess->url('/hepatitis/results/hepatitis-update-result.php', (int) $aRow['hepatitis_id']) . '" class="btn btn-success btn-xs" style="margin-right: 2px;" title="' . _translate("Result") . '"><em class="fa-solid fa-pen-to-square"></em> ' . _translate("Enter Result") . '</a>';
     if (!SampleAccessService::mayEditIfLocked('hepatitis', $aRow)) {
          $print = '<a href="javascript:void(0);" class="btn btn-default btn-xs" style="margin-right: 2px;" title="' . _translate("Locked") . '" disabled><em class="fa-solid fa-lock"></em> ' . _translate("Locked") . '</a>';
     }

     $row[] = $aRow['sample_code'] . (empty($aRow['external_sample_code']) ? '' : "<br>/" . $aRow['external_sample_code']);
     if (!$general->isStandaloneInstance()) {
          $row[] = $aRow['remote_sample_code'];
     }
     if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
          $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
          $aRow['patient_name'] = $general->crypto('decrypt', $aRow['patient_name'], $key);
          $aRow['patient_surname'] = $general->crypto('decrypt', $aRow['patient_surname'], $key);
     }
     $row[] = $aRow['batch_code'];
     $row[] = $aRow['facility_name'];
     $row[] = $aRow['patient_id'];
     $row[] = $aRow['patient_name'] . " " . $aRow['patient_surname'];
     $row[] = VlResultDisplayUtility::iuPerMl($aRow['hcv_vl_count']);
     $row[] = VlResultDisplayUtility::iuPerMl($aRow['hbv_vl_count']);

     if (isset($aRow['lastModifiedDate']) && trim((string) $aRow['lastModifiedDate']) !== '' && $aRow['lastModifiedDate'] != '0000-00-00 00:00:00') {
          $aRow['last_modified_datetime'] = DateUtility::humanReadableDateFormat($aRow['lastModifiedDate'], true);
     } else {
          $aRow['last_modified_datetime'] = '';
     }

     $row[] = $aRow['last_modified_datetime'];
     $row[] = $aRow['status_name'];
     $row[] = $print;
     $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
