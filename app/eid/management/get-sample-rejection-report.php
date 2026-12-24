<?php

use App\Services\SampleCodeSearch;
use App\Utilities\WebSession;
use Psr\Http\Message\ServerRequestInterface;
use const COUNTRY\DRC;
use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;
use App\Services\CommonService;
use App\Utilities\DateUtility;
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
$formId = (int) $general->getGlobalConfig('vl_form');


/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


$tableName = "form_eid";
$primaryKey = "eid_id";

$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.child_id', 'vl.child_name', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'fd.facility_name', 'rsrr.rejection_reason_name', 'r_c_a.recommended_corrective_action_name', 'r_i_p.i_partner_name'];
$orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.child_id', 'vl.child_name', 'vl.sample_collection_date', 'fd.facility_name', 'rsrr.rejection_reason_name', 'r_c_a.recommended_corrective_action_name', 'r_i_p.i_partner_name'];

if ($general->isStandaloneInstance()) {
    $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
    $orderColumns = array_values(array_diff($orderColumns, ['vl.remote_sample_code']));
}
if ($formId == DRC) {
    $aColumns = array_values(array_diff($aColumns, ['vl.child_name']));
    $orderColumns = array_values(array_diff($orderColumns, ['vl.child_name']));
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



$aWhere = '';
// The lab join is INNER on purpose: a sample that never reached a lab is not
// part of tracking tested samples, and the data export applies the same rule,
// so this report and the export agree.
$sQuery = "SELECT vl.*,f.*,s.*,fd.facility_name as labName,rsrr.rejection_reason_name,r_c_a.recommended_corrective_action_name,r_i_p.i_partner_name FROM form_eid as vl LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
INNER JOIN facility_details as fd ON fd.facility_id=vl.lab_id
LEFT JOIN r_eid_sample_type as s ON s.sample_id=vl.specimen_type
LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
LEFT JOIN r_eid_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action
LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner ";

$sWhere[] = SampleRejectionUtility::sqlPredicate('vl');
if (isset($_POST['rjtBatchCode']) && trim((string) $_POST['rjtBatchCode']) !== '') {
    // The filter is fed by a dropdown of exact batch codes; LIKE made
    // batch "B1" also match "B12".
    $sWhere[] = '  b.batch_code = "' . $db->escape((string) $_POST['rjtBatchCode']) . '"';
}
[$start_date, $end_date] = DateUtility::dayRange($_POST['rjtSampleCollectionDate'] ?? '');
if ($start_date !== '' && $end_date !== '') {
    // Compared as a datetime rather than through DATE(): a function around the
    // column puts the index on it out of reach, so the filter read the whole
    // table to answer what the index already knew.
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
if (isset($_POST['rjtSampleType']) && $_POST['rjtSampleType'] != '') {
    $sWhere[] = ' vl.specimen_type = ' . (int) $_POST['rjtSampleType'];
}
if (isset($_POST['rjtState']) && trim((string) $_POST['rjtState']) !== '') {
    $sWhere[] = ' f.facility_state_id = ' . (int) $_POST['rjtState'] . ' ';
}
if (isset($_POST['rjtDistrict']) && trim((string) $_POST['rjtDistrict']) !== '') {
    $sWhere[] = ' f.facility_district_id = ' . (int) $_POST['rjtDistrict'] . ' ';
}
if (isset($_POST['rjtFacilityName']) && $_POST['rjtFacilityName'] != '') {
    $sWhere[] =  ' f.facility_id IN (' . $db->inIntList($_POST['rjtFacilityName']) . ')';
}
if (isset($_POST['rjtGender']) && $_POST['rjtGender'] != '') {
    if (trim((string) $_POST['rjtGender']) === "unreported") {
        $sWhere[] =  ' (vl.child_gender = "unreported" OR vl.child_gender ="" OR vl.child_gender IS NULL)';
    } else {
        $sWhere[] =  ' (vl.child_gender IS NOT NULL AND vl.child_gender ="' . $db->escape((string) $_POST['rjtGender']) . '") ';
    }
}
if (isset($_POST['rjtPatientPregnant']) && $_POST['rjtPatientPregnant'] != '') {
    $sWhere[] = '  vl.is_patient_pregnant = "' . $db->escape((string) $_POST['rjtPatientPregnant']) . '"';
}
if (isset($_POST['rjtPatientBreastfeeding']) && $_POST['rjtPatientBreastfeeding'] != '') {
    $sWhere[] = '  vl.is_patient_breastfeeding = "' . $db->escape((string) $_POST['rjtPatientBreastfeeding']) . '"';
}
if (isset($_POST['sampleRejectionReason']) && $_POST['sampleRejectionReason'] != '') {
    $sWhere[] = '  vl.reason_for_sample_rejection = ' . (int) $_POST['sampleRejectionReason'];
}
if (isset($_POST['rjtImplementingPartner']) && trim((string) $_POST['rjtImplementingPartner']) !== '') {
    $sWhere[] = ' vl.implementing_partner = "' . $db->escape(base64_decode((string) $_POST['rjtImplementingPartner'])) . '"';
}

if ($general->isSTSInstance() && !empty($_SESSION['facilityMap']) && !empty($_SESSION['facilityMap'])) {
    $sWhere[] =  " vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $sWhere[] = $labScope;
}

// A cancelled sample was called off before testing, so it is not work
// this report should count. Same rule the VL rejection report applies.
$sWhere[] = SampleCountUtility::countableWhere('vl');
if ($sWhere !== []) {
    // The list joins the lab. The code lookup must leave out a sample
    // whose lab does not exist too: an empty one can be stored as 0.
    $sWhere[] = ' vl.lab_id IN (SELECT facility_id FROM facility_details)';
    $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
        ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_eid');
    $sQuery = $sQuery . ' WHERE ' . implode(" AND ", $sWhere);
}
$sQuery .= ' group by vl.eid_id ';
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}
$_SESSION['eidRejectionReport'] = $sQuery;
if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}


[$rResult, $iTotal] = $db->getDataAndCount($sQuery);
$iFilteredTotal = $iTotal;
WebSession::keepCount('eidRejectionReport', $sQuery, $iTotal);

$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $iTotal, "iTotalDisplayRecords" => $iFilteredTotal, "aaData" => []];

foreach ($rResult as $aRow) {
    if (isset($aRow['sample_collection_date']) && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
        $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
    } else {
        $aRow['sample_collection_date'] = '';
    }
    $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
    $childName = $general->crypto('doNothing', $aRow['child_name'], $aRow[$decrypt]);

    $row = [];
    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['child_id'] = $general->crypto('decrypt', $aRow['child_id'], $key);
        $childName = $general->crypto('decrypt', $childName, $key);
    }
    $row[] = ($aRow['facility_name']);
    $row[] = $aRow['child_id'];
    if ($formId != DRC) {
        $row[] = trim(($childName ?? '') . ' ' . ($aRow['child_surname'] ?? ''));
    }
    $row[] = $aRow['sample_collection_date'];
    $row[] = $aRow['labName'];
    $row[] = SampleRejectionUtility::reasonLabel($aRow['rejection_reason_name'] ?? null);
    $row[] = $aRow['recommended_corrective_action_name'];
    $row[] = $aRow['i_partner_name'];
    $output['aaData'][] = $row;
}
echo json_encode($output);
