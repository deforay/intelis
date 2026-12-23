<?php

use App\Services\SampleCodeSearch;
use App\Utilities\WebSession;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Utilities\CollectionArea;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


$gconfig = $general->getGlobalConfig();
$sarr = $general->getSystemConfig();

// An Outreach sample has its own province, district and place.
$area = CollectionArea::columns();

$tableName = "form_generic";
$primaryKey = "sample_id";

$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), $area['facility'], 'testingLab.facility_name', 'vl.sample_collection_date', 's.sample_type_name', 'vl.sample_tested_datetime', 'vl.result', 'ts.status_name', 'funding_source_name', 'i_partner_name', 'vl.request_created_datetime', 'vl.last_modified_datetime'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'            => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code'     => 'vl.remote_sample_code',
    'batch_code'             => 'b.batch_code',
    'patient_id'             => 'vl.patient_id',
    'patient_name'           => 'vl.patient_first_name',
    'facility'               => $area['facility'],
    'lab'                    => 'testingLab.facility_name',
    'sample_collection_date' => 'vl.sample_collection_date',
    'sample_type'            => 's.sample_type_name',
    'sample_tested_on'       => 'vl.sample_tested_datetime',
    'result'                 => 'vl.result',
    'status'                 => 'ts.status_name',
    'funding_source'         => 'funding_source_name',
    'implementing_partner'   => 'i_partner_name',
    'request_created'        => 'vl.request_created_datetime',
    'last_modified'          => 'vl.last_modified_datetime',
];
$sampleCode = 'sample_code';
if ($general->isSTSInstance()) {
     $sampleCode = 'remote_sample_code';
} elseif ($general->isStandaloneInstance()) {
     $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
}
/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;
$sTable = $tableName;

$sOffset = $sLimit = null;
if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
     $sOffset = (int) $_POST['iDisplayStart'];
     $sLimit = (int) $_POST['iDisplayLength'];
}

$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.sample_id');

$sWhere = [];
$sWhere[] = " (reason_for_testing != 9999 or reason_for_testing is null) ";
$columnSearch = $general->multipleColumnSearch($_POST['sSearch'] ?? null, $aColumns);
if (!empty($columnSearch)) {
     $sWhere['search'] = $columnSearch;
}




// NO_BNL keeps MySQL from hash-joining the small lookup tables, and JOIN_PREFIX(vl)
// reads the samples first. Every join is a key lookup from vl, so the page then
// reads the samples in the order of the index its sort follows and stops at the
// page, instead of sorting every matching sample first.
$sQuery = "SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */
                        vl.sample_id,
                        vl.test_type,
                        vl.sample_code,
                        vl.remote_sample_code,
                        vl.patient_id,
                        vl.patient_first_name,
                        vl.patient_middle_name,
                        vl.patient_last_name,
                        vl.patient_dob,
                        vl.patient_gender,
                        vl.patient_age_in_years,
                        vl.sample_collection_date,
                        vl.treatment_initiated_date,
                        vl.test_requested_on,
                        vl.sample_tested_datetime,
                        vl.is_sample_rejected,
                        vl.reason_for_sample_rejection,
                        vl.result,
                        vl.is_patient_pregnant,
                        vl.is_patient_breastfeeding,
                        vl.request_clinician_name,
                        vl.lab_tech_comments,
                        vl.sample_received_at_hub_datetime,
                        vl.sample_received_at_lab_datetime,
                        vl.result_dispatched_datetime,
                        vl.request_created_datetime,
                        vl.result_printed_datetime,
                        vl.last_modified_datetime,
                        vl.result_status,
                        UPPER(s.sample_type_name) as sample_type_name,
                        b.batch_code,
                        ts.status_name,
                        {$area['facility']} AS facility_name,
                        testingLab.facility_name as lab_name,
                        f.facility_code,
                        {$area['province']} AS facility_state,
                        {$area['district']} AS facility_district,
                        u_d.user_name as reviewedBy,
                        a_u_d.user_name as approvedBy,
                        rs.rejection_reason_name,
                        tr.test_reason,
                        r_f_s.funding_source_name,
                        r_i_p.i_partner_name,
                        rs.rejection_reason_name as rejection_reason

                        FROM form_generic as vl

                        LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
                        LEFT JOIN facility_details as testingLab ON vl.lab_id=testingLab.facility_id
                        LEFT JOIN r_generic_sample_types as s ON s.sample_type_id=vl.specimen_type
                        LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
                        LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
                        LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
                        LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
                        LEFT JOIN r_generic_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
                        LEFT JOIN r_generic_test_reasons as tr ON tr.test_reason_id=vl.reason_for_testing
                        LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
                        LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner";
/* Sample collection date filter */
[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
/* Sample recevied date filter */
[$sSampleReceivedDate, $eSampleReceivedDate] = DateUtility::dayRange($_POST['sampleReceivedDate'] ?? '');
/* Sample type filter */
if (isset($_POST['sampleType']) && trim((string) $_POST['sampleType']) !== '') {
     $sWhere[] =  ' vl.specimen_type IN (' . $db->inIntList($_POST['sampleType']) . ')';
}
if (isset($_POST['state']) && trim((string) $_POST['state']) !== '') {
     $sWhere[] = " {$area['provinceId']} = " . (int) $_POST['state'] . ' ';
}
if (isset($_POST['district']) && trim((string) $_POST['district']) !== '') {
     $sWhere[] = " {$area['districtId']} = " . (int) $_POST['district'] . ' ';
}
/* Facility id filter */
if (isset($_POST['facilityName']) && trim((string) $_POST['facilityName']) !== '') {
     $sWhere[] =  ' f.facility_id IN (' . $db->inIntList($_POST['facilityName']) . ')';
}
/* lab id filter */
if (isset($_POST['vlLab']) && trim((string) $_POST['vlLab']) !== '') {
     $sWhere[] =  '  vl.lab_id IN (' . $db->inIntList($_POST['vlLab']) . ')';
}
/* Sample test date filter */
$sTestDate = '';
$eTestDate = '';
if (isset($_POST['sampleTestDate']) && trim((string) $_POST['sampleTestDate']) !== '') {
     [$sTestDate, $eTestDate] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
}

$sPrintDate = '';
$ePrintDate = '';
if (isset($_POST['printDate']) && trim((string) $_POST['printDate']) !== '') {
     [$sPrintDate, $ePrintDate] = DateUtility::dayRange($_POST['printDate'] ?? '');
}
/* Sex filter */
if (isset($_POST['gender']) && trim((string) $_POST['gender']) !== '') {
     if (trim((string) $_POST['gender']) === "unreported") {
          $sWhere[] =  ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
     } else {
          $sWhere[] =  ' (vl.patient_gender IS NOT NULL AND vl.patient_gender ="' . $db->escape((string) $_POST['gender']) . '") ';
     }
}

/* Sample status filter */
$statusIds = !empty($_POST['status'])
     ? array_values(array_filter(array_map('intval', explode(',', (string) $_POST['status'])), fn($v) => $v > 0))
     : [];
if ($statusIds === []) {
     $statusIds = [SAMPLE_STATUS\ACCEPTED, SAMPLE_STATUS\REJECTED, SAMPLE_STATUS\PENDING_APPROVAL];
}
$sWhere[] = ' vl.result_status IN (' . implode(',', $statusIds) . ')';
/* Show only recorded sample filter */
if (isset($_POST['showReordSample']) && trim((string) $_POST['showReordSample']) === 'yes') {
     $sWhere[] =  '  (vl.sample_reordered is NOT NULL AND vl.sample_reordered ="yes") ';
}
/* Is patient pregnant filter */
if (isset($_POST['patientPregnant']) && trim((string) $_POST['patientPregnant']) !== '') {
     $sWhere[] = '  vl.is_patient_pregnant ="' . $db->escape((string) $_POST['patientPregnant']) . '"';
}
/* Is patient breast feeding filter */
if (isset($_POST['breastFeeding']) && trim((string) $_POST['breastFeeding']) !== '') {
     $sWhere[] = '  vl.is_patient_breastfeeding ="' . $db->escape((string) $_POST['breastFeeding']) . '"';
}
/* Batch code filter */
if (isset($_POST['batchCode']) && trim((string) $_POST['batchCode']) !== '') {
     $sWhere[] =  '  b.batch_code = "' . $db->escape((string) $_POST['batchCode']) . '"';
}
/* Funding src filter */
if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
     $sWhere[] = '  vl.funding_source ="' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '"';
}
/* Implemening partner filter */
if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
     $sWhere[] =  '  vl.implementing_partner ="' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '"';
}
if (isset($_POST['patientId']) && $_POST['patientId'] != "") {
     $sWhere[] = ' vl.patient_id like "%' . $db->escapeLike($_POST['patientId']) . '%"';
}
if (isset($_POST['patientName']) && $_POST['patientName'] != "") {
     // CONCAT_WS keeps a space between the name parts, so searching
     // "John Doe" matches; plain CONCAT only matched "JohnDoe".
     $sWhere[] = " CONCAT_WS(' ', NULLIF(vl.patient_first_name,''), NULLIF(vl.patient_middle_name,''), NULLIF(vl.patient_last_name,'')) like '%" . $db->escapeLike($_POST['patientName']) . "%'";
}
if (isset($_POST['manifestCode']) && trim((string) $_POST['manifestCode']) !== '') {
     $sWhere[] = ' vl.sample_package_code = "' . $db->escape((string) $_POST['manifestCode']) . '"';
}
/* Assign date time filters */
if (!empty($_POST['sampleCollectionDate'])) {
     $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
if (isset($_POST['sampleTestDate']) && trim((string) $_POST['sampleTestDate']) !== '' && in_array(SAMPLE_STATUS\ACCEPTED, $statusIds, true)) {
     $sWhere[] = ' vl.sample_tested_datetime BETWEEN "' . $sTestDate . '" AND "' . $eTestDate . '"';
}
if (isset($_POST['printDate']) && trim((string) $_POST['printDate']) !== '') {
     $sWhere[] = ' vl.result_printed_datetime BETWEEN "' . $sPrintDate . '" AND "' . $ePrintDate . '"';
}
if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== '') {
     $sWhere[] = ' vl.sample_received_at_lab_datetime BETWEEN "' . $sSampleReceivedDate . '" AND "' . $eSampleReceivedDate . '"';
}
if (isset($_POST['requestCreatedDatetime']) && trim((string) $_POST['requestCreatedDatetime']) !== '') {
     $sRequestCreatedDatetime = '';
     $eRequestCreatedDatetime = '';

     [$sRequestCreatedDatetime, $eRequestCreatedDatetime] = DateUtility::dayRange($_POST['requestCreatedDatetime'] ?? '');

     $sWhere[] = ' vl.request_created_datetime BETWEEN "' . $sRequestCreatedDatetime . '" AND "' . $eRequestCreatedDatetime . '"';
}


if (!empty($_SESSION['facilityMap'])) {
     $sWhere[] =  "  vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}
if ($labScope = $general->labScopeWhere('vl')) {
     $sWhere[] = $labScope;
}
if (!empty($sWhere)) {
     $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
         ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_generic');
     $sWhere = implode(" AND ", $sWhere);
}

$sQuery = $sQuery . ' WHERE ' . $sWhere;

if (isset($sOrder) && $sOrder != "") {
     $sOrder = preg_replace('/\s+/', ' ', $sOrder);
     $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

$_SESSION['genericResultQuery'] = $sQuery;

if (isset($sLimit) && isset($sOffset)) {
     $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);

WebSession::keepCount('genericResultQuery', $sQuery, $resultCount);


$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];

foreach ($rResult as $aRow) {

     $patientFname = ($general->crypto('doNothing', $aRow['patient_first_name'], $aRow['patient_id']));
     $patientMname = ($general->crypto('doNothing', $aRow['patient_middle_name'], $aRow['patient_id']));
     $patientLname = ($general->crypto('doNothing', $aRow['patient_last_name'], $aRow['patient_id']));

     $row = [];
     $row[] = $aRow['sample_code'];
     if (!$general->isStandaloneInstance()) {
          $row[] = $aRow['remote_sample_code'];
     }
     $row[] = $aRow['batch_code'];
     $row[] = $aRow['patient_id'];
     $row[] = ($patientFname . " " . $patientMname . " " . $patientLname);
     $row[] = ($aRow['facility_name']);
     $row[] = ($aRow['lab_name']);
     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
     $row[] = ($aRow['sample_type_name']);
     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_tested_datetime'] ?? '');
     $row[] = $aRow['result'];
     $row[] = ($aRow['status_name']);
     $row[] = $aRow['funding_source_name'] ?? null;
     $row[] = $aRow['i_partner_name'] ?? null;
     $row[] = DateUtility::humanReadableDateFormat($aRow['request_created_datetime'], true);
     $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'], true);

     $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
