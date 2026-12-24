<?php

use App\Services\SampleCodeSearch;
use const COUNTRY\CAMEROON;
use const SAMPLE_STATUS\CANCELLED;
use App\Utilities\WebSession;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;
use App\Utilities\JsonUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\MiscUtility;
use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

$_POST = _sanitizeInput($_POST, nullifyEmptyStrings: true);


/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

$gconfig = $general->getGlobalConfig();
$sarr = $general->getSystemConfig();
$key = (string) $general->getGlobalConfig('key');
$formId = (int) $general->getGlobalConfig('vl_form');


$tableName = "form_vl";
$primaryKey = "vl_sample_id";

$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), 'f.facility_name', 'testingLab.facility_name', 'vl.sample_collection_date', 's.sample_name', 'vl.sample_tested_datetime', 'vl.result', 'ts.status_name', 'funding_source_name', 'i_partner_name', 'vl.request_created_datetime', 'vl.last_modified_datetime'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'            => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code'     => 'vl.remote_sample_code',
    'batch_code'             => 'b.batch_code',
    'patient_id'             => 'vl.patient_art_no',
    'patient_name'           => 'vl.patient_first_name',
    'health_insurance_code'  => 'vl.health_insurance_code',
    'facility'               => 'f.facility_name',
    'lab'                    => 'testingLab.facility_name',
    'lab_assigned_code'      => 'vl.lab_assigned_code',
    'sample_collection_date' => 'vl.sample_collection_date',
    'sample_type'            => 's.sample_name',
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

if ($formId == CAMEROON) {
     $CountrySpecificFields = ['health_insurance_code', 'lab_assigned_code'];

     $index = array_search('s.sample_name', $aColumns);
     if ($index !== false) {
          array_splice($aColumns, $index + 1, 0, $CountrySpecificFields);
     }
}

/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;
$sTable = $tableName;

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);


$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.vl_sample_id');

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
     $sWhere['search'] = $columnSearch;
}

$sWhere[] = " IFNULL(reason_for_vl_testing, 0)  != 9999 ";

// NO_BNL keeps MySQL from hash-joining the small lookup tables, and JOIN_PREFIX(vl)
// reads the samples first. Every join is a key lookup from vl, so the page then
// reads the samples in the order of the index its sort follows and stops at the
// page, instead of sorting every matching sample first.
$sQuery = "SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */ vl.vl_sample_id,
               vl.sample_code,
               vl.remote_sample_code,
               vl.patient_art_no,
               vl.patient_first_name,
               vl.patient_middle_name,
               vl.patient_last_name,
               vl.patient_dob,
               vl.patient_gender,
               vl.health_insurance_code,
               vl.patient_mobile_number,
               vl.patient_age_in_years,
               vl.sample_collection_date,
               vl.sample_dispatched_datetime,
               vl.date_of_initiation_of_current_regimen,
               vl.test_requested_on,
               vl.sample_tested_datetime,
               vl.arv_adherance_percentage,
               vl.is_sample_rejected,
               vl.reason_for_sample_rejection,
               vl.result_value_log,
               vl.result_value_text,
               vl.result_value_absolute,
               vl.result,
               vl.current_regimen,
               vl.treatment_initiated_date,
               vl.has_patient_changed_regimen,
               vl.reason_for_regimen_change,
               vl.regimen_change_date,
               vl.is_patient_pregnant,
               vl.is_patient_breastfeeding,
               vl.request_clinician_name,
               vl.request_clinician_phone_number,
               vl.lab_tech_comments,
               vl.sample_received_at_hub_datetime,
               vl.sample_received_at_lab_datetime,
               vl.result_dispatched_datetime,
               vl.request_created_datetime,
               vl.result_printed_datetime,
               vl.last_modified_datetime,
               vl.result_status,
               vl.is_encrypted,
               vl.cv_number,
               vl.line_of_treatment,
               vl.vl_test_platform,
               vl.form_attributes,
               vl.vl_result_category,
               vl.result_value_hiv_detection,
               vl.lab_assigned_code,
               CASE
                    WHEN TIMESTAMPDIFF(DAY, vl.sample_collection_date, vl.result_approved_datetime) < 1
                    THEN TIMESTAMPDIFF(HOUR, vl.sample_collection_date, vl.result_approved_datetime)
                    ELSE TIMESTAMPDIFF(DAY, vl.sample_collection_date, vl.result_approved_datetime)
               END AS turnaround_collection,
               CASE
                    WHEN TIMESTAMPDIFF(DAY, vl.sample_received_at_lab_datetime, vl.result_approved_datetime) < 1
                    THEN  TIMESTAMPDIFF(HOUR, vl.sample_received_at_lab_datetime, vl.result_approved_datetime)
                    ELSE  TIMESTAMPDIFF(DAY, vl.sample_received_at_lab_datetime, vl.result_approved_datetime)
               END AS turnaround_reception,
               CASE
                    WHEN TIMESTAMPDIFF(DAY, vl.sample_collection_date, vl.sample_received_at_lab_datetime) < 1
                    THEN  TIMESTAMPDIFF(HOUR, vl.sample_collection_date, vl.sample_received_at_lab_datetime)
                    ELSE TIMESTAMPDIFF(DAY, vl.sample_collection_date, vl.sample_received_at_lab_datetime)
               END AS collection_lab_reception_delay,
               s.sample_name as sample_name,
               b.batch_code,
               ts.status_name,
               f.facility_name,
               testingLab.facility_name as lab_name,
               f.facility_code,
               f.facility_state,
               f.facility_district,
               u_d.user_name as reviewedBy,
               a_u_d.user_name as approvedBy,
               c_u_d.user_name as createdBy,
               rs.rejection_reason_name,
               r_c_a.recommended_corrective_action_name,
               tr.test_reason_name,
               r_f_s.funding_source_name as funding_source_name,
               r_i_p.i_partner_name,
               ins.lower_limit,ins.higher_limit,
               rs.rejection_reason_name as rejection_reason

               FROM form_vl as vl

               LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
               -- INNER on purpose: a sample that never reached a lab is not part
               -- of tracking tested samples; the clinic reports apply the same
               -- rule, so this export and the reports agree.
               INNER JOIN facility_details as testingLab ON vl.lab_id=testingLab.facility_id
               LEFT JOIN r_vl_sample_type as s ON s.sample_id=vl.specimen_type
               LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
               LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
               LEFT JOIN user_details as c_u_d ON c_u_d.user_id=vl.request_created_by
               LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
               LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
               LEFT JOIN r_vl_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
               LEFT JOIN r_vl_test_reasons as tr ON tr.test_reason_id=vl.reason_for_vl_testing
               LEFT JOIN r_funding_sources as r_f_s ON r_f_s.funding_source_id=vl.funding_source
               LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner
               LEFT JOIN instruments as ins ON ins.instrument_id=vl.instrument_id
               LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action";

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'sampleType' => ['vl.specimen_type', ListingFilterClauseBuilder::INT_LIST],
     'state' => ['f.facility_state_id', ListingFilterClauseBuilder::EQUALS],
     'district' => ['f.facility_district_id', ListingFilterClauseBuilder::EQUALS],
])];
/* Facility id filter */
if (isset($_POST['facilityName']) && trim((string) $_POST['facilityName']) !== '') {
     $sWhere[] =  ' f.facility_id IN (' . $db->inIntList($_POST['facilityName']) . ')';
}
/*Lab id filter */
if (isset($_POST['vlLab']) && trim((string) $_POST['vlLab']) !== '') {
     $sWhere[] =  '  vl.lab_id IN (' . $db->inIntList($_POST['vlLab']) . ')';
}

/* Viral load filter */
if (isset($_POST['vLoad']) && trim((string) $_POST['vLoad']) !== '') {
     if ($_POST['vLoad'] === 'suppressed') {
          $sWhere[] = " IFNULL(vl.vl_result_category, '') like 'suppressed' ";
     } else {
          $sWhere[] = " IFNULL(vl.vl_result_category, '') like 'not suppressed' ";
     }
}

/* Sex filter */
if (isset($_POST['gender']) && trim((string) $_POST['gender']) !== '') {
     if (trim((string) $_POST['gender']) === "unreported") {
          $sWhere[] =  ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
     } else {
          $sWhere[] =  ' (vl.patient_gender IS NOT NULL AND vl.patient_gender ="' . $db->escape((string) $_POST['gender']) . '") ';
     }
}

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'communitySample' => ['vl.community_sample', ListingFilterClauseBuilder::EQUALS],
])];
/* Sample status filter */
$statusFilter = !empty($_POST['status'])
     ? $db->inIntList($_POST['status'])
     : implode(',', [SAMPLE_STATUS\ACCEPTED, SAMPLE_STATUS\REJECTED, SAMPLE_STATUS\PENDING_APPROVAL]);
$sWhere[] = ' vl.result_status IN (' . $statusFilter . ')';
/* Show only recorded sample filter */
if (isset($_POST['showReordSample']) && trim((string) $_POST['showReordSample']) === 'yes') {
     $sWhere[] =  '  (vl.sample_reordered is NOT NULL AND vl.sample_reordered ="yes") ';
}
$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'patientPregnant' => ['vl.is_patient_pregnant', ListingFilterClauseBuilder::EQUALS],
     'breastFeeding' => ['vl.is_patient_breastfeeding', ListingFilterClauseBuilder::EQUALS],
     'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
     'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
])];
/* Funding src filter */
if (isset($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
     $sWhere[] = '  vl.funding_source ="' . $db->escape(base64_decode((string) $_POST['fundingSource'])) . '"';
}
/* Implemening partner filter */
if (isset($_POST['implementingPartner']) && trim((string) $_POST['implementingPartner']) !== '') {
     $sWhere[] =  '  vl.implementing_partner ="' . $db->escape(base64_decode((string) $_POST['implementingPartner'])) . '"';
}
$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
     'patientId' => ['vl.patient_art_no', ListingFilterClauseBuilder::CONTAINS],
     'patientName' => [ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), ListingFilterClauseBuilder::CONTAINS],
])];
/* Assign date time filters */
if (!empty($_POST['sampleCollectionDate'])) {
     [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
     $sWhere[] =  " vl.sample_collection_date BETWEEN '$start_date' AND '$end_date' ";
}
if (isset($_POST['sampleTestDate']) && trim((string) $_POST['sampleTestDate']) !== '') {
     [$sTestDate, $eTestDate] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
     $sWhere[] =  " vl.sample_tested_datetime BETWEEN '$sTestDate' AND '$eTestDate' ";
}

if (isset($_POST['printDate']) && trim((string) $_POST['printDate']) !== '') {
     [$sPrintDate, $ePrintDate] = DateUtility::dayRange($_POST['printDate'] ?? '');
     $sWhere[] =  "  vl.result_printed_datetime BETWEEN '$sPrintDate' AND '$ePrintDate'";
}
if (isset($_POST['sampleReceivedDate']) && trim((string) $_POST['sampleReceivedDate']) !== '') {
     [$sSampleReceivedDate, $eSampleReceivedDate] = DateUtility::dayRange($_POST['sampleReceivedDate'] ?? '');
     $sWhere[] =  "  vl.sample_received_at_lab_datetime BETWEEN '$sSampleReceivedDate' AND '$eSampleReceivedDate'";
}
if (isset($_POST['requestCreatedDatetime']) && trim((string) $_POST['requestCreatedDatetime']) !== '') {
     [$sRequestCreatedDatetime, $eRequestCreatedDatetime] = DateUtility::dayRange($_POST['requestCreatedDatetime'] ?? '');
     $sWhere[] =  "  vl.request_created_datetime BETWEEN '$sRequestCreatedDatetime' AND '$eRequestCreatedDatetime'";
}

if (!empty($_SESSION['facilityMap'])) {
     $sWhere[] =  "  vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
}

if ($labScope = $general->labScopeWhere('vl')) {
     $sWhere[] = $labScope;
}

$sWhere[] = ' vl.result_status != ' . CANCELLED;

if ($sWhere !== []) {
     // The list joins the lab. The code lookup must leave out a sample
     // whose lab does not exist too: an empty one can be stored as 0.
     $sWhere[] = ' vl.lab_id IN (SELECT facility_id FROM facility_details)';
     $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
         ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_vl');
     $sWhere = implode(" AND ", $sWhere);
}

$sQuery = "$sQuery WHERE $sWhere";

if (!empty($sOrder) && $sOrder !== '') {
     $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
     $sQuery = "$sQuery ORDER BY $sOrder";
}

$_SESSION['vlResultQuery'] = $sQuery;

if (isset($sLimit) && isset($sOffset)) {
     $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);

WebSession::keepCount('vlResultQuery', $sQuery, $resultCount);

$output = [
     "sEcho" => (int) $_POST['sEcho'],
     "iTotalRecords" => $resultCount,
     "iTotalDisplayRecords" => $resultCount,
     "aaData" => []
];

foreach ($rResult as $aRow) {

     $patientFname = $aRow['patient_first_name'];
     $patientMname = $aRow['patient_middle_name'];
     $patientLname = $aRow['patient_last_name'];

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
     $row[] = $aRow['batch_code'];
     $row[] = $aRow['patient_art_no'];
     $row[] = ($patientFname . " " . $patientMname . " " . $patientLname);
     if ($formId == CAMEROON) {
          $row[] = $aRow['health_insurance_code'] ?? null;
     }
     $row[] = ($aRow['facility_name']);
     $row[] = ($aRow['lab_name']);
     if ($formId == CAMEROON) {
          $row[] = $aRow['lab_assigned_code'];
     }

     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
     $row[] = ($aRow['sample_name']);
     $row[] = DateUtility::humanReadableDateFormat($aRow['sample_tested_datetime'] ?? '');
     $row[] = VlResultDisplayUtility::copies($aRow['result']);
     $row[] = $aRow['status_name'];
     $row[] = $aRow['funding_source_name'] ?? null;
     $row[] = $aRow['i_partner_name'] ?? null;
     $row[] = DateUtility::humanReadableDateFormat($aRow['request_created_datetime'], true);
     $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'], true);
     $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
