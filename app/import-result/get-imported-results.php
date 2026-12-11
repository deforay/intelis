<?php

use App\Services\EidService;
use App\Utilities\DataTableUtility;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Utilities\JsonUtility;
use const SAMPLE_STATUS\ON_HOLD;
use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Services\ImportedSampleMatcher;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$dateFormat = $_SESSION['jsDateRangeFormat'] ?? 'DD-MMM-YYYY';
$dateTimeFormat = "$dateFormat HH:mm";

$importedBy = $_SESSION['userId'];
$module = $_POST['module'];

if ($module == 'vl') {
    $mainTableName = "form_vl";
    $rejectionTableName = 'r_vl_sample_rejection_reasons';
} elseif ($module == 'eid') {
    $mainTableName = "form_eid";
    $rejectionTableName = 'r_eid_sample_rejection_reasons';
    $eidObj = ContainerRegistry::get(EidService::class);
    $eidResults = $eidObj->getEidResults();
} elseif ($module == 'covid19') {
    $mainTableName = "form_covid19";
    $rejectionTableName = 'r_covid19_sample_rejection_reasons';
    /** @var Covid19Service $covid19Service */
    $covid19Service = ContainerRegistry::get(Covid19Service::class);
    $covid19Results = $covid19Service->getCovid19Results();
} elseif ($module == 'hepatitis') {
    $mainTableName = "form_hepatitis";
    $rejectionTableName = 'r_hepatitis_sample_rejection_reasons';
} elseif ($module == 'tb') {
    $mainTableName = "form_tb";
    $rejectionTableName = 'r_tb_sample_rejection_reasons';
}

// Staged rows carry the sample they were matched to, in the lab the file was for.
$primaryKey = TestsService::getPrimaryColumn($module);
$moduleSql = $db->escape((string) $module);

// Matched again where no match is recorded: rows staged before the match was kept, and
// codes registered since the file was read. Only this importer's unprocessed samples.
$sampleMatcher = ContainerRegistry::get(ImportedSampleMatcher::class);
$unmatched = $db->rawQuery(
    "SELECT temp_sample_id, sample_code, lab_id, sample_tested_datetime FROM temp_sample_import
        WHERE imported_by = ? AND module = ? AND temp_sample_status = 0
            AND matched_sample_id IS NULL AND LOWER(sample_type) = 's'",
    [$importedBy, $module]
) ?: [];
foreach ($unmatched as $staged) {
    $restaged = $sampleMatcher->stage($module, [
        'sample_code' => $staged['sample_code'],
        'lab_id' => $staged['lab_id'],
        'sample_tested_datetime' => $staged['sample_tested_datetime'],
    ]);
    $db->where('temp_sample_id', $staged['temp_sample_id']);
    $db->update('temp_sample_import', $restaged);
}

$allowImportingNonMatchingSamples = $general->getGlobalConfig('import_non_matching_sample');
if (!empty($allowImportingNonMatchingSamples) && $allowImportingNonMatchingSamples == 'no') {
    $sql = "DELETE FROM temp_sample_import
            WHERE imported_by = ? AND module = ? AND matched_sample_id IS NULL
                AND IFNULL(sample_details, '') NOT IN (?, ?, ?, ?)";
    // A code shared by several samples, another lab's, a locked one or one whose
    // result is already released stays so the user sees why.
    $db->rawQuery($sql, [
        $importedBy, $module, ImportedSampleMatcher::DETAILS_AMBIGUOUS, ImportedSampleMatcher::DETAILS_OTHER_LAB,
        ImportedSampleMatcher::DETAILS_LOCKED, ImportedSampleMatcher::DETAILS_KEPT,
    ]);
}

$sQuery = "SELECT tsr.temp_sample_id,
                tsr.module,tsr.sample_code,
                tsr.sample_details,tsr.matched_sample_id,
                    tsr.result_value_absolute,
                    tsr.result_value_log,
                    tsr.result_value_text,
                    vl.sample_collection_date,
                    tsr.sample_tested_datetime,
                    tsr.lot_number,
                    tsr.lot_expiration_date,
                    tsr.batch_code,fd.facility_name,
                    rsrr.rejection_reason_name,
                    tsr.sample_type,tsr.result,
                    tsr.result_status,
                    ts.status_name
                    FROM temp_sample_import as tsr
                    LEFT JOIN $mainTableName as vl ON vl.$primaryKey=tsr.matched_sample_id AND tsr.module = '$moduleSql'
                    LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                    LEFT JOIN $rejectionTableName as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
                    INNER JOIN r_sample_status as ts ON ts.status_id=tsr.result_status";

if (isset($allowImportingNonMatchingSamples) && $allowImportingNonMatchingSamples == 'no') {
    //check matched samples avaiable or not
    $sampleQuery = "SELECT tsr.temp_sample_id,vl.sample_collection_date
    FROM temp_sample_import as tsr
    LEFT JOIN $mainTableName as vl
    ON vl.$primaryKey=tsr.matched_sample_id AND tsr.module = '$moduleSql'";
    $sampleResultResult = $db->rawQuery($sampleQuery);
    if (empty($sampleResultResult)) {
        $db->where('sample_type', 'S');
        $delId = $db->delete('temp_sample_import');

        $sQuery = "SELECT
                    tsr.temp_sample_id,tsr.sample_code,
                    tsr.sample_details,tsr.matched_sample_id,
                    tsr.result_value_absolute,
                    tsr.result_value_log,tsr.result_value_text,
                    vl.sample_collection_date,
                    tsr.sample_tested_datetime,
                    tsr.lot_number,
                    tsr.lot_expiration_date,tsr.batch_code,
                    fd.facility_name,rsrr.rejection_reason_name,tsr.sample_type,
                    tsr.result,tsr.result_status,ts.status_name
                    FROM temp_sample_import as tsr
                    LEFT JOIN $mainTableName as vl ON vl.$primaryKey=tsr.matched_sample_id AND tsr.module = '$moduleSql'
                    LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                    LEFT JOIN $rejectionTableName as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
                    INNER JOIN r_sample_status as ts ON ts.status_id=tsr.result_status";
    }
}

// $rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM $rejectionTableName WHERE rejection_reason_status ='active'";
// $rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);

// //sample rejection reason
// $rejectionQuery = "SELECT * FROM $rejectionTableName where rejection_reason_status = 'active'";
// $rejectionResult = $db->rawQuery($rejectionQuery);

//$tsResult = $general->getSampleStatus();

$scResult = $general->getSampleControls();
//in-house control limit
$inQuery = "SELECT ic.number_of_in_house_controls,ic.number_of_manufacturer_controls,i.machine_name
            FROM temp_sample_import as ts
            INNER JOIN instruments as i ON i.machine_name=ts.vl_test_platform
            INNER JOIN instrument_controls as ic ON ic.instrument_id=i.instrument_id
            WHERE ic.test_type = '" . $db->escape((string) $module) . "' limit 0,1";

$inResult = $db->rawQuery($inQuery);

$sampleTypeTotal = 0;
if (isset($_SESSION['refno']) && $_SESSION['refno'] > 0) {
    $sampleTypeTotal = $_SESSION['refno'];
}
$totalControls = 0;
if (isset($tsrResult[0]['count']) && $tsrResult[0]['count'] > 0) {
    $totalControls = $inResult[0]['number_of_manufacturer_controls'] + $inResult[0]['number_of_in_house_controls'];
}

$aColumns = ['tsr.sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y H:i')", "DATE_FORMAT(tsr.sample_tested_datetime,'%d-%b-%Y')", 'fd.facility_name', 'rsrr.rejection_reason_name', 'tsr.sample_type', 'tsr.result', 'ts.status_name'];


[$sOffset, $sLimit] = DataTableUtility::paging($_POST);

$columnSearch = $general->multipleColumnSearch($_POST['sSearch'], $aColumns);

$sWhere = [];
if (!empty($columnSearch) && $columnSearch != '') {
    $sWhere[] = $columnSearch;
}


// This module's rows only: the matched sample ids are ids in this module's table.
$sWhere[] = "temp_sample_status=0 AND imported_by ='$importedBy' AND tsr.module = '$moduleSql'";
$whereCondition = "";
if ($sWhere !== []) {
    $whereCondition = "WHERE " . implode(" AND ", $sWhere);
}
$sQuery = "$sQuery $whereCondition ORDER BY temp_sample_id ASC";

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery, returnGenerator: false);


$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => []
];

$refno = abs($sampleTypeTotal - $totalControls);
foreach ($rResult as $aRow) {
    $row = [];
    $rsDetails = '';
    $sampleCode = "'" . $aRow['sample_code'] . "'";
    $batchCode = "'" . $aRow['batch_code'] . "'";
    $controlCode = "'" . $aRow['sample_type'] . "'";
    $color = '';
    $status = '';
    if (!empty($aRow['matched_sample_id'])) {
        $batchCodeQuery = "SELECT batch_code from batch_details as b_d INNER JOIN $mainTableName as vl ON vl.sample_batch_id = b_d.batch_id WHERE vl.$primaryKey = ?";
        $batchCodeResult = $db->rawQueryOne($batchCodeQuery, [$aRow['matched_sample_id']]);
        if (!empty($batchCodeResult)) {
            $batchCode = "'" . $batchCodeResult['batch_code'] . "'";
            $aRow['batch_code'] = $batchCodeResult['batch_code'];
        }
    }
    $collectionDateIso = DateUtility::isoDateFormat($aRow['sample_collection_date'] ?? null, true) ?? '';
    $sampleCollectionDate = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');

    $testDateIso = DateUtility::isoDateFormat($aRow['sample_tested_datetime'] ?? null, true) ?? '';
    // Always show datepicker for test dates
    if (isset($aRow['sample_tested_datetime']) && trim((string) $aRow['sample_tested_datetime']) !== '' && $aRow['sample_tested_datetime'] != '0000-00-00 00:00:00') {
        // Has existing date - show datepicker with the date pre-filled
        $existingDate = DateUtility::humanReadableDateFormat($aRow['sample_tested_datetime'], true);
        $aRow['sample_tested_datetime'] = '<input type="text" class="test-date-picker form-control" id="testDate' . $aRow['temp_sample_id'] . '"
           data-temp-sample-id="' . $aRow['temp_sample_id'] . '"
           data-date-format="' . $dateTimeFormat . '"
           data-collection-date="' . $collectionDateIso . '"
           data-test-date="' . $testDateIso . '"
           value="' . $existingDate . '"
           placeholder="' . _translate('Click to select date') . '" readonly />' .
            '<input type="hidden" class="missing-test-date-flag" id="missingTestDateFlag' . $aRow['temp_sample_id'] . '" value="0">';
    } else {
        // No date - show empty datepicker
        $aRow['sample_tested_datetime'] = '<input type="text" class="test-date-picker form-control" id="testDate' . $aRow['temp_sample_id'] . '"
           data-temp-sample-id="' . $aRow['temp_sample_id'] . '"
           data-date-format="' . $dateTimeFormat . '"
           data-collection-date="' . $collectionDateIso . '"
           data-test-date=""
           placeholder="' . _translate('Click to select date') . '" readonly />' .
            '<input type="hidden" class="missing-test-date-flag" id="missingTestDateFlag' . $aRow['temp_sample_id'] . '" value="1">';
    }

    $sampleSourceClass = 'source-existing';
    $sampleDetails = (string) $aRow['sample_details'];
    if ($sampleDetails === ImportedSampleMatcher::DETAILS_HAS_RESULT || $sampleDetails === _translate('Result already exists')) {
        $rsDetails = _translate('Existing Result');
        $sampleSourceClass = 'source-existing';
    } elseif ($sampleDetails === ImportedSampleMatcher::DETAILS_OTHER_LAB) {
        // Not saved: the code is another lab's sample.
        $rsDetails = _htmlTranslate('This Sample ID belongs to another lab. The result will not be saved.');
        $sampleSourceClass = 'source-new';
    } elseif ($sampleDetails === ImportedSampleMatcher::DETAILS_LOCKED) {
        $rsDetails = _htmlTranslate('This sample is locked. The result will not be saved.');
        $sampleSourceClass = 'source-new';
    } elseif ($sampleDetails === ImportedSampleMatcher::DETAILS_KEPT) {
        // Same run or older, over a result already approved, printed or entered by hand.
        $rsDetails = _htmlTranslate(
            'This sample already has an approved or printed result for this test. The result will not be saved.'
        );
        $sampleSourceClass = 'source-new';
    } elseif ($sampleDetails === ImportedSampleMatcher::DETAILS_AMBIGUOUS) {
        $rsDetails = _htmlTranslate('This Sample ID matches more than one sample. Correct it, or the result will not be saved.');
        $sampleSourceClass = 'source-new';
    } elseif ($sampleDetails === ImportedSampleMatcher::DETAILS_NEW || $sampleDetails === _translate('New Sample')) {
        $rsDetails = _translate('Unknown Sample');
        $sampleSourceClass = 'source-new';
    } else {
        $rsDetails = _translate('Result for Sample');
        $sampleSourceClass = 'source-known';
    }
    //$row[]='<input type="checkbox" name="chk[]" class="checkTests" id="chk' . $aRow['temp_sample_id'] . '"  value="' . $aRow['temp_sample_id'] . '" onclick="toggleTest(this);"  />';
    $status = '<select class="form-control"  name="status[]" id="' . $aRow['temp_sample_id'] . '" title="' . _htmlTranslate("Select status") . '" onchange="toggleTest(this,' . $sampleCode . ')">
			<option value="">' . _translate("-- Select --") . '</option>
			<option value="' . ACCEPTED . '" ' . ($aRow['result_status'] == ACCEPTED ? "selected=selected" : "") . '>' . _translate("Accepted") . '</option>
			<option value="' . ON_HOLD . '" ' . ($aRow['result_status'] == ON_HOLD ? "selected=selected" : "") . '>' . _translate("Hold") . '</option>
			<option value="' . REJECTED . '" ' . ($aRow['result_status'] == REJECTED ? "selected=selected" : "") . '>' . _translate("Rejected") . '</option>
			<option value="' . TEST_FAILED . '" ' . ($aRow['result_status'] == TEST_FAILED ? "selected=selected" : "") . '>' . _translate("Failed") . '</option>
			</select><br><br>';
    //}
    //sample to control & control to sample
    if (!empty($scResult) && !empty($inResult) && !empty($inResult[0]) && !empty($scResult) && $inResult[0]['number_of_in_house_controls'] > 0 && $tsrResult[0]['count'] > 0 && $tsrResult[0]['count'] > $refno) {
        $controlName = '<select class="form-control"  name="controlName[]" id="controlName' . $aRow['temp_sample_id'] . '" title="' . _htmlTranslate('Select the control') . '" onchange="sampleToControl(this,' . $controlCode . ',' . $aRow['temp_sample_id'] . ')"><option value="">' . _translate("-- Select --") . '</option>';
    } elseif ($aRow['sample_type'] == 'S' || $aRow['sample_type'] == 's') {
        $controlName = '<select class="form-control"  name="controlName[]" id="controlName' . $aRow['temp_sample_id'] . '" title="' . _htmlTranslate('Select the control') . '" onchange="sampleToControlAlert(' . $totalControls . ')"><option value="">' . _translate("-- Select --") . '</option>';
    } else {
        $controlName = '<select class="form-control"  name="controlName[]" id="controlName' . $aRow['temp_sample_id'] . '" title="' . _htmlTranslate('Select the control') . '" onchange="sampleToControl(this,' . $controlCode . ',' . $aRow['temp_sample_id'] . ')"><option value="">' . _translate("-- Select --") . '</option>';
    }

    foreach ($scResult as $control) {
        if (trim((string) $control['r_sample_control_name']) !== '') {
            $controlName .= '<option value="' . $control['r_sample_control_name'] . '" ' . ($aRow['sample_type'] == ($control['r_sample_control_name']) ? "selected=selected" : "") . '>' . ($control['r_sample_control_name']) . '</option>';
        }
    }
    $controlName .= '</select><br><br>';
    $row[] = '<div class="sample-source-block ' . $sampleSourceClass . '" title="' . $rsDetails . '"><input style="width:90%;" type="text" name="sampleCode" id="sampleCode' . $aRow['temp_sample_id'] . '" title="' . $rsDetails . '" value="' . $aRow['sample_code'] . '" onchange="updateSampleCode(this,' . $sampleCode . ',' . $aRow['temp_sample_id'] . ');"/></div>';
    $row[] = '<span class="collection-date-text">' . $sampleCollectionDate . '</span>';
    $row[] = $aRow['sample_tested_datetime'];
    $row[] = $aRow['facility_name'];
    $row[] = '<input style="width:90%;" type="text" name="batchCode" id="batchCode' . $aRow['temp_sample_id'] . '" value="' . $aRow['batch_code'] . '" onchange="updateBatchCode(this,' . $batchCode . ',' . $aRow['temp_sample_id'] . ');"/>';
    $row[] = $aRow['lot_number'];
    $row[] = DateUtility::humanReadableDateFormat($aRow['lot_expiration_date']);
    $row[] = '<span id="rejectReasonName' . $aRow['temp_sample_id'] . '"><input type="hidden" id="rejectedReasonId' . $aRow['temp_sample_id'] . '" name="rejectedReasonId[]"/>'
        . $aRow['rejection_reason_name'] .
        '</span>';
    $row[] = $controlName;
    if ($aRow['module'] == 'eid') {
        $row[] = $eidResults[$aRow['result']] ?? $aRow['result'];
    } elseif ($aRow['module'] == 'covid19') {
        $row[] = $covid19Results[$aRow['result']] ?? $aRow['result'];
    } else {
        $row[] = $aRow['result'];
    }

    $row[] = $status;
    $output['aaData'][] = $row;
}

echo JsonUtility::encodeUtf8Json($output);
