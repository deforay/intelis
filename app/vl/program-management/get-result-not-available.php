<?php

use App\Services\SampleCodeSearch;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\EXPIRED;
use App\Utilities\WebSession;
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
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
$key = (string) $general->getGlobalConfig('key');

$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", "DATE_FORMAT(vl.sample_received_at_lab_datetime,'%d-%b-%Y')", 'fd.facility_name', 'ts.status_name', 'r_i_p.i_partner_name'];
$orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_art_no', 'vl.patient_first_name', 'vl.sample_collection_date', 'vl.sample_received_at_lab_datetime', 'fd.facility_name', 'ts.status_name', 'r_i_p.i_partner_name'];
if ($general->isStandaloneInstance()) {
    $aColumns = MiscUtility::removeMatchingElements($aColumns, ['vl.remote_sample_code']);
    $orderColumns = MiscUtility::removeMatchingElements($orderColumns, ['vl.remote_sample_code']);
}

$sOffset = $sLimit = null;
if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
    $sOffset = (int) $_POST['iDisplayStart'];
    $sLimit = (int) $_POST['iDisplayLength'];
}

$sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
    $sWhere['search'] = $columnSearch;
}

$sQuery = "SELECT vl.*,
            f.*,s.*,fd.facility_name as labName,
            ts.status_name,
            r_i_p.i_partner_name
            FROM form_vl as vl
            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
            -- INNER on purpose: a sample that never reached a lab is not part
            -- of tracking tested samples; the data export applies the same
            -- rule, so this report and the export agree.
            INNER JOIN facility_details as fd ON fd.facility_id=vl.lab_id
            LEFT JOIN r_vl_sample_type as s ON s.sample_id=vl.specimen_type
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
            LEFT JOIN r_vl_art_regimen as art ON vl.current_regimen=art.art_id
            LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status";

$sWhere[] = ' vl.result_status != ' . REJECTED;
$sWhere[] = ' vl.sample_code IS NOT NULL';
// A Failed sample was tested and failed, so it is not a sample still
// awaiting a result, even when its result field is empty.
$sWhere[] = " (vl.result IS NULL OR vl.result='')";
$sWhere[] = ' vl.result_status != ' . TEST_FAILED;
// The report joins the lab. The code lookup must leave out a sample whose lab does not
// exist too: an empty one can be stored as 0.
$sWhere[] = ' vl.lab_id IN (SELECT facility_id FROM facility_details)';

if (isset($_POST['noResultBatchCode']) && trim((string) $_POST['noResultBatchCode']) !== '') {
    // The filter is fed by a dropdown of exact batch codes; LIKE made
    // batch "B1" also match "B12".
    $sWhere[] = ' b.batch_code = "' . $db->escape((string) $_POST['noResultBatchCode']) . '"';
}

if (isset($_POST['noResultSampleTestDate']) && trim((string) $_POST['noResultSampleTestDate']) !== '') {
    [$start_date, $end_date] = DateUtility::dayRange($_POST['noResultSampleTestDate'] ?? '');
    $sWhere[] = " vl.sample_collection_date BETWEEN '$start_date' AND '$end_date'";
}
if (isset($_POST['noResultSampleType']) && $_POST['noResultSampleType'] != '') {
    $sWhere[] = ' vl.specimen_type = ' . (int) $_POST['noResultSampleType'];
}
if (isset($_POST['noResultState']) && trim((string) $_POST['noResultState']) !== '') {
    $sWhere[] = ' f.facility_state_id = ' . (int) $_POST['noResultState'];
}
if (isset($_POST['noResultDistrict']) && trim((string) $_POST['noResultDistrict']) !== '') {
    $sWhere[] = ' f.facility_district_id = ' . (int) $_POST['noResultDistrict'];
}
if (isset($_POST['noResultFacilityName']) && $_POST['noResultFacilityName'] != '') {
    $sWhere[] = ' f.facility_id IN (' . $db->inIntList($_POST['noResultFacilityName']) . ')';
}
if (isset($_POST['noResultGender']) && $_POST['noResultGender'] != '') {
    if (trim((string) $_POST['noResultGender']) === "unreported") {
        $sWhere[] = ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
    } else {
        $sWhere[] = ' vl.patient_gender ="' . $db->escape((string) $_POST['noResultGender']) . '"';
    }
}
if (isset($_POST['noResultPatientPregnant']) && $_POST['noResultPatientPregnant'] != '') {
    $sWhere[] = ' vl.is_patient_pregnant = "' . $db->escape((string) $_POST['noResultPatientPregnant']) . '"';
}
if (isset($_POST['noResultPatientBreastfeeding']) && $_POST['noResultPatientBreastfeeding'] != '') {
    $sWhere[] = ' vl.is_patient_breastfeeding = "' . $db->escape((string) $_POST['noResultPatientBreastfeeding']) . '"';
}
if (isset($_POST['noResultImplementingPartner']) && trim((string) $_POST['noResultImplementingPartner']) !== '') {
    $sWhere[] = ' vl.implementing_partner = "' . $db->escape(base64_decode((string) $_POST['noResultImplementingPartner'])) . '"';
}
// An expired sample will never get a result, so it is noise when this report
// is read as a backlog; counting them stays the default for continuity.
if (($_POST['noResultIncludeExpired'] ?? '') === 'no') {
    $sWhere[] = ' vl.result_status != ' . EXPIRED;
}
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}
// A cancelled sample was called off before testing, so it is not work
// this report should count.
$sWhere[] = SampleCountUtility::countableWhere('vl');

$sWhere = ContainerRegistry::get(SampleCodeSearch::class)
    ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_vl');
$sQuery .= ' WHERE ' . implode(' AND ', $sWhere);
$sQuery .= ' group by vl.vl_sample_id';
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
    $sQuery = "$sQuery ORDER BY $sOrder";
}
$_SESSION['resultNotAvailable'] = $sQuery;

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}


[$rResult, $resultCount] = $db->getDataAndCount($sQuery);
WebSession::keepCount('resultNotAvailable', $sQuery, $resultCount);


$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => []
];

foreach ($rResult as $aRow) {

    $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
    $patientFname = $aRow['patient_first_name'] ?? '';
    $patientMname = $aRow['patient_middle_name'] ?? '';
    $patientLname = $aRow['patient_last_name'] ?? '';
    $row = [];

    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_art_no'] = $general->crypto('decrypt', $aRow['patient_art_no'], $key);
        $patientFname = $general->crypto('decrypt', $patientFname, $key);
        $patientMname = $general->crypto('decrypt', $patientMname, $key);
        $patientLname = $general->crypto('decrypt', $patientLname, $key);
    }
    $row[] = $aRow['facility_name'];
    $row[] = $aRow['patient_art_no'];
    $row[] = trim("$patientFname $patientMname $patientLname");
    $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
    $row[] = DateUtility::humanReadableDateFormat($aRow['sample_received_at_lab_datetime'] ?? '');
    $row[] = $aRow['labName'];
    $row[] = $aRow['status_name'];
    $row[] = $aRow['i_partner_name'];
    $output['aaData'][] = $row;
}
echo json_encode($output);
