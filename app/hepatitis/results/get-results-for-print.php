<?php

use App\Services\SampleCodeSearch;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\VlResultDisplayUtility;
use App\Utilities\DataTableUtility;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\HepatitisService;
use App\Utilities\DateUtility;



$formConfigQuery = "SELECT * FROM `global_config` WHERE `name`='vl_form'";
$configResult = $db->query($formConfigQuery);
$arr = [];
// now we create an associative array so that we can easily create view variables
$counter = count($configResult);
// now we create an associative array so that we can easily create view variables
for ($i = 0; $i < $counter; $i++) {
    $arr[$configResult[$i]['name']] = $configResult[$i]['value'];
}
//system config
$systemConfigQuery = "SELECT * FROM `system_config`";
$systemConfigResult = $db->query($systemConfigQuery);
$sarr = [];
// now we create an associative array so that we can easily create view variables
$counter = count($systemConfigResult);
// now we create an associative array so that we can easily create view variables
for ($i = 0; $i < $counter; $i++) {
    $sarr[$systemConfigResult[$i]['name']] = $systemConfigResult[$i]['value'];
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);

//$hepatitisResults = $hepatitisService->getHepatitisResults();
$key = (string) $general->getGlobalConfig('key');

$tableName = "form_hepatitis";
$primaryKey = "hepatitis_id";

$sampleCode = 'sample_code';
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'l.facility_name', 'vl.hcv_vl_count', 'vl.hbv_vl_count', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'        => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code' => 'vl.remote_sample_code',
    'batch_code'         => 'b.batch_code',
    'patient_id'         => 'vl.patient_id',
    'patient_name'       => 'vl.patient_name',
    'facility'           => 'f.facility_name',
    'lab'                => 'l.facility_name',
    'state'              => 'f.facility_state',
    'district'           => 'f.facility_district',
    'hcv_vl_count'       => 'vl.hcv_vl_count',
    'hbv_vl_count'       => 'vl.hbv_vl_count',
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
$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.hepatitis_id') ?? '';


$sWhere = [];
if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
    $searchArray = explode(" ", (string) $_POST['sSearch']);
    $sWhereSub = "";
    foreach ($searchArray as $search) {
        $search = $db->escape($search);
        if ($sWhereSub === "") {
            $sWhereSub .= " (";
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
// reads the samples first. Every join is a key lookup from vl, so the page then
// reads the samples in the order of the index its sort follows and stops at the
// page, instead of sorting every matching sample first.
$sQuery = "SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */ vl.*,b.batch_code,ts.*,imp.*,
            f.facility_name, f.facility_district,f.facility_state,
            l.facility_name as labName,
            l.facility_logo as facilityLogo,
            l.header_text as headerText,
            f.facility_code,f.facility_state,f.facility_district,
            imp.i_partner_name,
            u_d.user_name as reviewedBy,
            a_u_d.user_name as approvedBy,
            c.iso_name as nationality,
            rs.rejection_reason_name
            FROM form_hepatitis as vl
            LEFT JOIN r_countries as c ON vl.patient_nationality=c.id
            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
            LEFT JOIN facility_details as l ON vl.lab_id=l.facility_id
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
            LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
            LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
            LEFT JOIN r_hepatitis_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
            LEFT JOIN r_implementation_partners as imp ON imp.i_partner_id=vl.implementing_partner";
[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
[$t_start_date, $t_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
[$r_start_date, $r_end_date] = DateUtility::dayRange($_POST['sampleReceivedDate'] ?? '');

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
    'district' => ['f.facility_district_id', ListingFilterClauseBuilder::EQUALS],
    'state' => ['f.facility_state_id', ListingFilterClauseBuilder::EQUALS],
    'patientId' => ['vl.patient_id', ListingFilterClauseBuilder::CONTAINS],
    'patientName' => [ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), ListingFilterClauseBuilder::CONTAINS],
    'sampleType' => ['vl.specimen_type', ListingFilterClauseBuilder::EQUALS],
    'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
    'labId' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
    'artNo' => ['vl.child_id', ListingFilterClauseBuilder::CONTAINS],
    'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
    'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
])];


if (!empty($_POST['sampleCollectionDate'])) {
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}

if (isset($_POST['sampleTestDate']) && trim((string) $_POST['sampleTestDate']) !== '') {
    $sWhere[] = ' vl.sample_tested_datetime BETWEEN "' . $t_start_date . '" AND "' . $t_end_date . '"';
}

if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== '') {
    $sWhere[] = ' vl.sample_received_at_lab_datetime BETWEEN "' . $r_start_date . '" AND "' . $r_end_date . '"';
}


if (isset($_POST['status']) && trim((string) $_POST['status']) !== '') {
    if ($_POST['status'] == 'no_result') {
        $statusCondition = '  ((vl.hcv_vl_count IS NULL OR vl.hcv_vl_count = "") AND (vl.hbv_vl_count IS NULL OR vl.hbv_vl_count = ""))';
    } elseif ($_POST['status'] == 'result') {
        $statusCondition = ' (vl.hcv_vl_count != "" OR vl.hbv_vl_count != "")';
    } else {
        $statusCondition = ' vl.result_status = ' . REJECTED;
    }
    $sWhere[] = $statusCondition;
}
if (isset($_POST['gender']) && trim((string) $_POST['gender']) !== '') {
    if (trim((string) $_POST['gender']) === "unreported") {
        $sWhere[] = ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
    } else {
        $sWhere[] = ' vl.patient_gender ="' . $db->escape((string) $_POST['gender']) . '"';
    }
}
if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
    $sWhere[] = ' vl.funding_source ="' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '"';
}
if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
    $sWhere[] = ' vl.implementing_partner ="' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '"';
}


if (!isset($_POST['status']) || trim((string) $_POST['status']) === '') {
    if (isset($_POST['vlPrint']) && $_POST['vlPrint'] == 'not-print') {
        $sWhere[] = " ((vl.result_status = 7 AND (vl.hcv_vl_count != '' OR vl.hbv_vl_count != '')) OR (vl.result_status = 4 AND (vl.hcv_vl_count is NULL OR vl.hcv_vl_count  ='' OR vl.hbv_vl_count is NULL OR vl.hbv_vl_count  =''))) AND (result_printed_datetime is NULL OR result_printed_datetime = '0000-00-00 00:00:00')";
    } else {
        $sWhere[] = " ((vl.result_status = 7 AND (vl.hcv_vl_count != '' OR vl.hbv_vl_count != '')) OR (vl.result_status = 4 AND (vl.hcv_vl_count is NULL OR vl.hcv_vl_count  ='' OR vl.hbv_vl_count is NULL OR vl.hbv_vl_count  =''))) AND (result_printed_datetime is not NULL)";
    }
} else {
    $sWhere[] = " vl.result_status != " . RECEIVED_AT_CLINIC;
}
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}
if ($sWhere !== []) {
    $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
        ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_hepatitis');
    $sQuery = $sQuery . ' WHERE' . implode(" AND ", $sWhere);
}
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = "$sQuery ORDER BY $sOrder";
}
$_SESSION['hepatitisPrintQuery'] = $sQuery;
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
    $row = [];
    if (isset($_POST['vlPrint'])) {
        if (isset($_POST['vlPrint']) && $_POST['vlPrint'] == 'not-print') {
            $row[] = '<input type="checkbox" name="chk[]" class="checkRows" id="chk' . $aRow['hepatitis_id'] . '"  value="' . $aRow['hepatitis_id'] . '" onclick="checkedRow(this);"  />';
        } else {
            $row[] = '<input type="checkbox" name="chkPrinted[]" class="checkPrintedRows" id="chkPrinted' . $aRow['hepatitis_id'] . '"  value="' . $aRow['hepatitis_id'] . '" onclick="checkedPrintedRow(this);"  />';
        }
        $print = '<a href="javascript:void(0);" class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Print") . '" onclick="resultPDF(' . $aRow['hepatitis_id'] . ')"><em class="fa-solid fa-print"></em> ' . _translate("Print") . '</a>';
    }

    $patientFname = $general->crypto('doNothing', $aRow['patient_name'], $aRow['patient_id']);
    $patientLname = $general->crypto('doNothing', $aRow['patient_surname'], $aRow['patient_id']);

    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
        $patientFname = $general->crypto('decrypt', $patientFname, $key);
        $patientLname = $general->crypto('decrypt', $patientLname, $key);
    }
    $row[] = $aRow['batch_code'];
    $row[] = $aRow['patient_id'];
    $row[] = ($patientFname . " " . $patientLname);
    $row[] = ($aRow['facility_name']);
    $row[] = ($aRow['labName']);
    $row[] = ($aRow['facility_state']);
    $row[] = ($aRow['facility_district']);
    $row[] = VlResultDisplayUtility::iuPerMl($aRow['hcv_vl_count']);
    $row[] = VlResultDisplayUtility::iuPerMl($aRow['hbv_vl_count']);


    $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '');
    $row[] = ($aRow['status_name']);
    $row[] = $print;
    $output['aaData'][] = $row;
}

echo json_encode($output);
