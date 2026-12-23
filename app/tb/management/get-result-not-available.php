<?php

use App\Services\SampleCodeSearch;
use App\Utilities\WebSession;
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Utilities\SampleCountUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\DataTableUtility;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$tableName = "form_tb";
$primaryKey = "tb_id";
$key = (string) $general->getGlobalConfig('key');

$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", "DATE_FORMAT(vl.sample_received_at_lab_datetime,'%d-%b-%Y')", 'fd.facility_name'];
$orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_id', 'vl.patient_name', 'vl.sample_collection_date', 'vl.sample_received_at_lab_datetime', 'fd.facility_name'];
if ($general->isStandaloneInstance()) {
    $aColumns = ['vl.sample_code', 'f.facility_name', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", "DATE_FORMAT(vl.sample_received_at_lab_datetime,'%d-%b-%Y')", 'fd.facility_name'];
    $orderColumns = ['vl.sample_code', 'f.facility_name', 'vl.patient_id', 'vl.patient_name', 'vl.sample_collection_date', 'vl.sample_received_at_lab_datetime', 'fd.facility_name'];
}

/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;

$sTable = $tableName;

$sOffset = $sLimit = null;
if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
    $sOffset = (int) $_POST['iDisplayStart'];
    $sLimit = (int) $_POST['iDisplayLength'];
}



$sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

$sWhere = [];
$columnSearch = $general->multipleColumnSearch($_POST['sSearch'] ?? null, $aColumns);
if (!empty($columnSearch)) {
    $sWhere['search'] = $columnSearch;
}




$sQuery = "SELECT vl.*,
            f.*, s.*,
            fd.facility_name as labName,
            ts.status_name FROM form_tb as vl
            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
            LEFT JOIN facility_details as fd ON fd.facility_id=vl.lab_id
            LEFT JOIN r_tb_sample_type as s ON s.sample_id=vl.specimen_type
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status";

$sWhere[] = ' vl.result_status != ' . REJECTED;
$sWhere[] = ' vl.sample_code IS NOT NULL';
// A Failed sample was tested and failed, so it is not a sample still
// awaiting a result, even when its result field is empty.
$sWhere[] = " (vl.result IS NULL OR vl.result='')";
$sWhere[] = ' vl.result_status != ' . TEST_FAILED;
// The report joins the status. The code lookup must leave out a sample whose status does not
// exist too: an empty one can be stored as 0.
$sWhere[] = ' vl.result_status IN (SELECT status_id FROM r_sample_status)';
$start_date = '';
$end_date = '';
if (isset($_POST['noResultBatchCode']) && trim((string) $_POST['noResultBatchCode']) !== '') {
    // The filter is fed by a dropdown of exact batch codes; LIKE made
    // batch "B1" also match "B12".
    $sWhere[] = ' b.batch_code = "' . $db->escape((string) $_POST['noResultBatchCode']) . '"';
}
[$start_date, $end_date] = DateUtility::dayRange($_POST['noResultSampleTestDate'] ?? '');
if (isset($_POST['noResultSampleTestDate']) && trim((string) $_POST['noResultSampleTestDate']) !== '') {
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
if (isset($_POST['noResultSampleType']) && $_POST['noResultSampleType'] != '') {
    $sWhere[] = ' vl.specimen_type = ' . (int) $_POST['noResultSampleType'];
}
if (isset($_POST['noResultState']) && trim((string) $_POST['noResultState']) !== '') {
    $sWhere[] = ' f.facility_state_id = ' . (int) $_POST['noResultState'] . ' ';
}
if (isset($_POST['noResultDistrict']) && trim((string) $_POST['noResultDistrict']) !== '') {
    $sWhere[] = ' f.facility_district_id = ' . (int) $_POST['noResultDistrict'] . ' ';
}
if (isset($_POST['noResultFacilityName']) && $_POST['noResultFacilityName'] != '') {
    $sWhere[] = ' f.facility_id IN (' . $db->inIntList($_POST['noResultFacilityName']) . ')';
}
if (isset($_POST['noResultGender']) && $_POST['noResultGender'] != '') {
    if (trim((string) $_POST['noResultGender']) === "unreported") {
        // Parenthesised: joined into an AND chain, a bare OR let every
        // NULL-sex record leak past all the other filters.
        $sWhere[] = ' (vl.patient_gender="unreported" OR vl.patient_gender="" OR vl.patient_gender IS NULL)';
    } else {
        $sWhere[] = ' vl.patient_gender = "' . $db->escape((string) $_POST['noResultGender']) . '"';
    }
}
if (isset($_POST['noResultPatientPregnant']) && $_POST['noResultPatientPregnant'] != '') {
    $sWhere[] = ' vl.is_patient_pregnant = "' . $db->escape((string) $_POST['noResultPatientPregnant']) . '"';
}
if (isset($_POST['noResultPatientBreastfeeding']) && $_POST['noResultPatientBreastfeeding'] != '') {
    $sWhere[] = ' vl.is_patient_breastfeeding = "' . $db->escape((string) $_POST['noResultPatientBreastfeeding']) . '"';
}

if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// A cancelled sample was called off before testing, so it is not
// a sample still awaiting a result. Same rule the other modules'
// Result Not Available tabs apply.
$sWhere[] = SampleCountUtility::countableWhere('vl');

$sWhere = ContainerRegistry::get(SampleCodeSearch::class)
    ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_tb');
$sQuery .= ' WHERE ' . implode(' AND ', $sWhere);

if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}
$_SESSION['tbResultNotAvailable'] = $sQuery;

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);

WebSession::keepCount('tbResultNotAvailable', $sQuery, $resultCount);


$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];

foreach ($rResult as $aRow) {
    if (isset($aRow['sample_collection_date']) && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
        $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
    } else {
        $aRow['sample_collection_date'] = '';
    }
    $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
    $patientFname = $general->crypto('doNothing', $aRow['patient_name'], $aRow[$decrypt]);
    // $patientMname = $general->crypto('doNothing',$aRow['patient_middle_name'],$aRow[$decrypt]);
    $patientLname = $general->crypto('doNothing', $aRow['patient_surname'], $aRow[$decrypt]);
    $row = [];

    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
        $patientFname = $general->crypto('decrypt', $patientFname, $key);
        $patientMname = $general->crypto('decrypt', $patientMname, $key);
    }
    $row[] = ($aRow['facility_name']);
    $row[] = $aRow['patient_id'];
    $row[] = ($patientFname . " " . $patientLname);
    $row[] = $aRow['sample_collection_date'];
    $row[] = DateUtility::humanReadableDateFormat($aRow['sample_received_at_lab_datetime'] ?? '');
    $row[] = ($aRow['labName']);
    $row[] = ($aRow['status_name']);
    $output['aaData'][] = $row;
}
echo json_encode($output);
