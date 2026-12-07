<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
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

    /** @var FacilitiesService $facilitiesService */
    $facilitiesService = ContainerRegistry::get(FacilitiesService::class);


    $tableName = "form_vl";
    $primaryKey = "vl_sample_id";

    $aColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_art_no', ListingFilterClauseBuilder::fullName('vl.patient_first_name', 'vl.patient_middle_name', 'vl.patient_last_name'), "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'fd.facility_name', 'rsrr.rejection_reason_name', 'r_c_a.recommended_corrective_action_name', 'r_i_p.i_partner_name'];
    $orderColumns = ['vl.sample_code', 'vl.remote_sample_code', 'f.facility_name', 'vl.patient_art_no', 'vl.patient_first_name', 'vl.sample_collection_date', 'fd.facility_name', 'rsrr.rejection_reason_name', 'r_c_a.recommended_corrective_action_name', 'r_i_p.i_partner_name'];

    if ($general->isStandaloneInstance()) {
        $aColumns = array_values(array_diff($aColumns, ['vl.remote_sample_code']));
        $orderColumns = array_values(array_diff($orderColumns, ['vl.remote_sample_code']));
    }

    /* Indexed column (used for fast and accurate table cardinality) */
    $sIndexColumn = $primaryKey;

    $sTable = $tableName;

    $sOffset = $sLimit = null;
    if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
        $sOffset = (int) $_POST['iDisplayStart'];
        $sLimit = (int) $_POST['iDisplayLength'];
    }

    $sWhere = [];

    $sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

    $columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

    $sWhere = [];
    if (!empty($columnSearch) && $columnSearch != '') {
        $sWhere[] = $columnSearch;
    }



    $sQuery = "SELECT vl.*,
            f.*,
            s.*,
            fd.facility_name as labName,
            rsrr.rejection_reason_name,
            r_c_a.recommended_corrective_action_name,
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
            LEFT JOIN r_vl_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
            LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action
            LEFT JOIN r_implementation_partners as r_i_p ON r_i_p.i_partner_id=vl.implementing_partner ";
    // Same rule the summary on this page counts on: the flag OR the status says
    // rejected. Flag-only made the table disagree with its own chart.
    $sWhere[] = SampleRejectionUtility::sqlPredicate('vl');
    // Control samples are excluded from every other VL report and export.
    $sWhere[] = " IFNULL(vl.reason_for_vl_testing, 0) != 9999 ";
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
        $sWhere[] = ' s.sample_id = ' . (int) $_POST['rjtSampleType'];
    }
    if (isset($_POST['rjtState']) && trim((string) $_POST['rjtState']) !== '') {
        $sWhere[] = ' f.facility_state_id = ' . (int) $_POST['rjtState'];
    }
    if (isset($_POST['rjtDistrict']) && trim((string) $_POST['rjtDistrict']) !== '') {
        $sWhere[] = ' f.facility_district_id = ' . (int) $_POST['rjtDistrict'];
    }
    if (isset($_POST['rjtFacilityName']) && $_POST['rjtFacilityName'] != '') {
        $sWhere[] = ' f.facility_id IN (' . $db->inIntList($_POST['rjtFacilityName']) . ')';
    }
    if (isset($_POST['rjtGender']) && $_POST['rjtGender'] != '') {
        if (trim((string) $_POST['rjtGender']) === "unreported") {
            $sWhere[] = ' (vl.patient_gender = "unreported" OR vl.patient_gender ="" OR vl.patient_gender IS NULL)';
        } else {
            $sWhere[] = ' vl.patient_gender ="' . $db->escape((string) $_POST['rjtGender']) . '"';
        }
    }
    if (isset($_POST['rjtPatientPregnant']) && $_POST['rjtPatientPregnant'] != '') {
        $sWhere[] = ' vl.is_patient_pregnant = "' . $db->escape((string) $_POST['rjtPatientPregnant']) . '"';
    }
    if (isset($_POST['rjtPatientBreastfeeding']) && $_POST['rjtPatientBreastfeeding'] != '') {
        $sWhere[] = ' vl.is_patient_breastfeeding = "' . $db->escape((string) $_POST['rjtPatientBreastfeeding']) . '"';
    }
    if (isset($_POST['rejectionReason']) && $_POST['rejectionReason'] != '') {
        $sWhere[] = ' vl.reason_for_sample_rejection = ' . (int) $_POST['rejectionReason'];
    }
    if (isset($_POST['rjtImplementingPartner']) && trim((string) $_POST['rjtImplementingPartner']) !== '') {
        $sWhere[] = ' vl.implementing_partner = "' . $db->escape(base64_decode((string) $_POST['rjtImplementingPartner'])) . '"';
    }

    if (!empty($_SESSION['facilityMap'])) {
        $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
    }

    if ($labScope = $general->labScopeWhere('vl')) {
        $sWhere[] = $labScope;
    }


    if ($sWhere !== []) {
        // A cancelled sample was called off before testing, so it is not work
        // this report should count.
        $sWhere[] = SampleCountUtility::countableWhere('vl');
        $sQuery = $sQuery . ' WHERE ' . implode(" AND ", $sWhere);
    }

    //$sQuery = $sQuery . ' GROUP BY vl.vl_sample_id';

    if (!empty($sOrder) && $sOrder !== '') {
        $sOrder = preg_replace('/\s+/', ' ', (string) $sOrder);
        $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
    }
    $_SESSION['rejectedViralLoadResult'] = $sQuery;

    if (isset($sLimit) && isset($sOffset)) {
        $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
    }

    [$rResult, $resultCount] = $db->getDataAndCount($sQuery);


    $_SESSION['rejectedViralLoadResultCount'] = $resultCount;

    /*
     * Output
     */
    $output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];

    foreach ($rResult as $aRow) {

        $aRow['sample_collection_date'] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');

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
        $row[] = ($aRow['facility_name']);
        $row[] = $aRow['patient_art_no'];
        $row[] = ($patientFname . " " . $patientMname . " " . $patientLname);
        $row[] = $aRow['sample_collection_date'];
        $row[] = $aRow['labName'];
        $row[] = SampleRejectionUtility::reasonLabel($aRow['rejection_reason_name'] ?? null);
        $row[] = $aRow['recommended_corrective_action_name'];
        $row[] = $aRow['i_partner_name'];
        $output['aaData'][] = $row;
    }
    echo JsonUtility::encodeUtf8Json($output);
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);
    throw $e;
}
