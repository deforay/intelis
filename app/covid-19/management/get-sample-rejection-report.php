<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\DataTableUtility;


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

try {

    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    $key = (string) $general->getGlobalConfig('key');

    $tableName = "form_covid19";
    $primaryKey = "covid19_id";

    $aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'fd.facility_name', 'rsrr.rejection_reason_name', 'Recommended Corrective Action'];
    $orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_id', 'vl.patient_name', 'vl.sample_collection_date', 'fd.facility_name', 'rsrr.rejection_reason_name', 'Recommended Corrective Action'];

    if ($general->isStandaloneInstance()) {
        $aColumns = MiscUtility::removeMatchingElements($aColumns, ['vl.remote_sample_code']);
        $orderColumns = MiscUtility::removeMatchingElements($orderColumns, ['vl.remote_sample_code']);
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
        $sWhere[] = $columnSearch;
    }


    $sQuery = "SELECT SQL_CALC_FOUND_ROWS vl.*,f.*,s.*,fd.facility_name as labName,rsrr.rejection_reason_name,r_c_a.recommended_corrective_action_name FROM form_covid19 as vl
        LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        LEFT JOIN facility_details as fd ON fd.facility_id=vl.lab_id
        LEFT JOIN r_covid19_sample_type as s ON s.sample_id=vl.specimen_type
        LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id
        LEFT JOIN r_covid19_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
        LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action ";

    $sWhere[] = SampleRejectionUtility::sqlPredicate('vl');
    if (isset($_POST['rjtBatchCode']) && trim((string) $_POST['rjtBatchCode']) !== '') {
        // The filter is fed by a dropdown of exact batch codes; LIKE made
        // batch "B1" also match "B12".
        $sWhere[] = ' b.batch_code = "' . $db->escape((string) $_POST['rjtBatchCode']) . '"';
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
        $sWhere[] = ' f.facility_id IN (' . $db->inIntList($_POST['rjtFacilityName']) . ')';
    }
    if (isset($_POST['rjtGender']) && $_POST['rjtGender'] != '') {
        if (trim((string) $_POST['rjtGender']) === "unreported") {
            $sWhere[] = ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
        } else {
            $sWhere[] = ' (vl.patient_gender IS NOT NULL AND vl.patient_gender ="' . $db->escape((string) $_POST['rjtGender']) . '") ';
        }
    }
    if (isset($_POST['rjtPatientPregnant']) && $_POST['rjtPatientPregnant'] != '') {
        $sWhere[] = ' vl.is_patient_pregnant = "' . $db->escape((string) $_POST['rjtPatientPregnant']) . '"';
    }
    if (isset($_POST['rjtPatientBreastfeeding']) && $_POST['rjtPatientBreastfeeding'] != '') {
        $sWhere[] = ' vl.is_patient_breastfeeding = "' . $db->escape((string) $_POST['rjtPatientBreastfeeding']) . '"';
    }
    if (isset($_POST['sampleRejectionReason']) && $_POST['sampleRejectionReason'] != '') {
        $sWhere[] = ' vl.reason_for_sample_rejection = ' . (int) $_POST['sampleRejectionReason'];
    }
    if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
        $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")   ";
    }

    if ($labScope = $general->labScopeWhere('vl')) {
        $sWhere[] = $labScope;
    }
    // A cancelled sample was called off before testing, so it is not work
    // this report should count. Same rule the VL rejection report applies.
    $sWhere[] = SampleCountUtility::countableWhere('vl');
    $sWhere = $sWhere === [] ? [] : ' AND ' . implode(' AND ', $sWhere);
    //echo $sWhere;
    $sQuery = $sQuery . ' ' . $sWhere;

    $sQuery .= ' GROUP BY vl.covid19_id';
    if (!empty($sOrder) && $sOrder !== '') {
        $sOrder = preg_replace('/\s+/', ' ', $sOrder);
        $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
    }
    $_SESSION['covid19RejectionReport'] = $sQuery;
    if (isset($sLimit) && isset($sOffset)) {
        $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
    }


    $rResult = $db->rawQuery($sQuery);

    $aResultFilterTotal = $db->rawQueryOne("SELECT FOUND_ROWS() as `totalCount`");
    $iTotal = $iFilteredTotal = $aResultFilterTotal['totalCount'];
    $_SESSION['covid19RejectionReportCount'] = $iTotal;

    /*
     * Output
     */
    $output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $iTotal, "iTotalDisplayRecords" => $iFilteredTotal, "aaData" => []];

    foreach ($rResult as $aRow) {
        if (isset($aRow['sample_collection_date']) && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
            $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
        } else {
            $aRow['sample_collection_date'] = '';
        }
        $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
        /*$patientFname = $general->crypto('doNothing', $aRow['patient_name'], $aRow[$decrypt]);
    $patientMname = $general->crypto('doNothing', $aRow['patient_middle_name'], $aRow[$decrypt]);
    $patientLname = $general->crypto('doNothing', $aRow['patient_surname'], $aRow[$decrypt]);*/
        if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
            $aRow['patient_id'] = $general->crypto('decrypt', $aRow['patient_id'], $key);
            $aRow['patient_name'] = $general->crypto('decrypt', $aRow['patient_name'], $key);
        }
        $row = [];
        $row[] = $aRow['sample_code'];
        if (!$general->isStandaloneInstance()) {
            $row[] = $aRow['remote_sample_code'];
        }
        $row[] = ($aRow['facility_name']);
        $row[] = $aRow['patient_id'];
        $row[] = $aRow['patient_name'];
        $row[] = $aRow['sample_collection_date'];
        $row[] = $aRow['labName'];
        $row[] = SampleRejectionUtility::reasonLabel($aRow['rejection_reason_name'] ?? null);
        $row[] = $aRow['recommended_corrective_action_name'];
        $output['aaData'][] = $row;
    }
    echo JsonUtility::encodeUtf8Json($output);
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery(),
    ]);
    throw $e;
}
