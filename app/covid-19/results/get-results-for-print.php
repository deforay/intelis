<?php

use App\Services\SampleCodeSearch;
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\DataTableUtility;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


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
$aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_name', 'l_f.facility_name', 'f.facility_state', 'f.facility_district', 's.sample_name', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y')", 'ts.status_name'];
// Each sortable column by the name its <th data-name> gives it. The table sends
// the names, so a column shown only on some installs cannot shift the sort.
$orderColumns = [
    'sample_code'        => ['vl.sample_code', 'vl.facility_id'],
    'remote_sample_code' => 'vl.remote_sample_code',
    'batch_code'         => 'b.batch_code',
    'patient_id'         => 'vl.patient_id',
    'patient_name'       => 'vl.patient_name',
    'facility'           => 'f.facility_name',
    'lab'                => 'l_f.facility_name',
    'state'              => 'f.facility_state',
    'district'           => 'f.facility_district',
    'sample_type'        => 's.sample_name',
    'result'             => DataTableUtility::byLabel($db, 'vl.result', $covid19Results),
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
$sOrder = DataTableUtility::buildOrderByName($_POST, $orderColumns, 'vl.covid19_id') ?? '';



$sWhere = [];
if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
    $searchArray = explode(" ", (string) $_POST['sSearch']);
    $sWhereSub = "";
    foreach ($searchArray as $search) {
        if ($sWhereSub === "") {
            $sWhereSub .= " (";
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
// reads the samples first. Every join is a key lookup from vl, so the page then
// reads the samples in the order of the index its sort follows and stops at the
// page, instead of sorting every matching sample first.
$sQuery = "SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */ vl.*,b.batch_code,ts.*,imp.*,
            f.facility_name, f.facility_district,f.facility_state,
            l_f.facility_name as labName,
            s.sample_name as sample_name,
            l_f.facility_logo as facilityLogo,
            l_f.header_text as headerText,
            l_f.report_format as reportFormat,
            f.facility_code,
            imp.i_partner_name,
            u_d.user_name as reviewedBy,
            a_u_d.user_name as approvedBy,
            c.iso_name as nationality,
            rs.rejection_reason_name,
            b.batch_code
            FROM form_covid19 as vl
            LEFT JOIN r_countries as c ON vl.patient_nationality=c.id
            INNER JOIN facility_details as f ON vl.facility_id=f.facility_id
            INNER JOIN facility_details as l_f ON vl.lab_id=l_f.facility_id
            LEFT JOIN r_covid19_sample_type as s ON s.sample_id=vl.specimen_type
            INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status
            LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
            LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
            LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
            LEFT JOIN r_covid19_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection
            LEFT JOIN r_implementation_partners as imp ON imp.i_partner_id=vl.implementing_partner";

[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
[$t_start_date, $t_end_date] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
[$r_start_date, $r_end_date] = DateUtility::dayRange($_POST['sampleReceivedDate'] ?? '');

$sWhere = [...$sWhere, ...ListingFilterClauseBuilder::clauses($db, $_POST, [
    'district' => ['f.facility_district_id', ListingFilterClauseBuilder::EQUALS],
    'state' => ['f.facility_state_id', ListingFilterClauseBuilder::EQUALS],
    'patientId' => ['vl.patient_id', ListingFilterClauseBuilder::CONTAINS],
    'patientName' => [ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), ListingFilterClauseBuilder::CONTAINS],
    'batchCode' => ['b.batch_code', ListingFilterClauseBuilder::EQUALS],
    'manifestCode' => ['vl.sample_package_code', ListingFilterClauseBuilder::EQUALS],
    'sampleType' => ['s.sample_id', ListingFilterClauseBuilder::EQUALS],
    'facilityName' => ['f.facility_id', ListingFilterClauseBuilder::INT_LIST],
    'labId' => ['vl.lab_id', ListingFilterClauseBuilder::INT_LIST],
    'artNo' => ['vl.child_id', ListingFilterClauseBuilder::CONTAINS],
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
        $statusCondition = '  (vl.result is NULL OR vl.result ="")';
    } elseif ($_POST['status'] == 'result') {
        $statusCondition = ' (vl.result is NOT NULL AND vl.result !="")';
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

// Only approved results can be printed
if (!isset($_POST['status']) || trim((string) $_POST['status']) === '') {
    if (isset($_POST['vlPrint']) && $_POST['vlPrint'] == 'not-print') {
        $sWhere[] = " ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = ''))) AND (result_printed_datetime is NULL)";
    } else {
        $sWhere[] = " ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = ''))) AND (result_printed_datetime is NOT NULL)";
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
    // The list joins the lab, the clinic and the status. The code lookup must leave out a sample
    // when one of them does not exist too: an empty one can be stored as 0.
    $sWhere[] = ' vl.lab_id IN (SELECT facility_id FROM facility_details)';
    $sWhere[] = ' f.facility_id IS NOT NULL';
    $sWhere[] = ' vl.result_status IN (SELECT status_id FROM r_sample_status)';
    $sWhere = ContainerRegistry::get(SampleCodeSearch::class)
        ->apply($sWhere, $_POST['sSearch'] ?? null, $aColumns, 'form_covid19');
    $sQuery = $sQuery . ' WHERE' . implode(" AND ", $sWhere);
}
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = (string) $sOrder;
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

$_SESSION['covid19PrintQuery'] = $sQuery;

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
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
    if (isset($_POST['vlPrint']) && $_POST['vlPrint'] == 'not-print') {
        $row[] = '<input type="checkbox" name="chk[]" class="checkRows" id="chk' . $aRow['covid19_id'] . '"  value="' . $aRow['covid19_id'] . '" onclick="checkedRow(this);"  />';
    } else {
        $row[] = '<input type="checkbox" name="chkPrinted[]" class="checkPrintedRows" id="chkPrinted' . $aRow['covid19_id'] . '"  value="' . $aRow['covid19_id'] . '" onclick="checkedPrintedRow(this);"  />';
    }
    $print = '<a href="javascript:void(0);" class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Print") . '" onclick="resultPDF(' . $aRow['covid19_id'] . ')"><em class="fa-solid fa-print"></em> ' . _translate("Print") . '</a>';

    $patientFname = $general->crypto('doNothing', $aRow['patient_name'], $aRow['patient_id']);
    $patientLname = $general->crypto('doNothing', $aRow['patient_surname'], $aRow['patient_id']);

    if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
        $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
        $patientFname = $general->crypto('decrypt', $patientFname, $key);
        $patientLname = $general->crypto('decrypt', $patientLname, $key);
    }

    $row[] = $aRow['sample_code'];
    if (!$general->isStandaloneInstance()) {
        $row[] = $aRow['remote_sample_code'];
    }
    $row[] = $aRow['batch_code'];
    $row[] = $aRow['patient_id'];
    $row[] = ($patientFname . " " . $patientLname);
    $row[] = ($aRow['facility_name']);
    $row[] = ($aRow['labName']);
    $row[] = ($aRow['facility_state']);
    $row[] = ($aRow['facility_district']);
    $row[] = ($aRow['sample_name']);
    $row[] = _escapeRequestValue($covid19Results[(string) $aRow['result']] ?? $aRow['result'] ?? '');
    $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '');
    $row[] = ($aRow['status_name']);
    $row[] = $print;
    $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
