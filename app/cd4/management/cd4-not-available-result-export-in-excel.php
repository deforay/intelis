<?php

use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, ['cd4ResultNotAvailable'])) {
	return;
}

ini_set('memory_limit', '512M');
// A background job has no request to time out; a direct request keeps its limit.
if (!ExportJobUtility::inBackground()) {
	set_time_limit(300);
	ini_set('max_execution_time', 300);
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$key = (string) $general->getGlobalConfig('key');

if (isset($_SESSION['cd4ResultNotAvailable']) && trim((string) $_SESSION['cd4ResultNotAvailable']) !== "") {

    $headings = ['Sample ID', 'Remote Sample ID', "Facility Name", "Patient ID", "Patient's Name", "Sample Collection Date", "Sample Received at Testing Lab", "Lab Name", "Sample Status"];
    if ($general->isStandaloneInstance()) {
        $headings = MiscUtility::removeMatchingElements($headings, ['Remote Sample ID']);
    }

    $filename = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Results-Not-Available-Report-'
        . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';

    $writer = new Writer();
    $writer->openToFile($filename);
    $writer->addRow(SpreadsheetUtility::row($headings));

    $resultSet = $db->rawQueryGenerator($_SESSION['cd4ResultNotAvailable']);
    foreach ($resultSet as $aRow) {
        ExportJobUtility::tick();
        if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
            $aRow['patient_art_no'] = $general->crypto('decrypt', $aRow['patient_art_no'], $key);
            $aRow['patient_first_name'] = $general->crypto('decrypt', $aRow['patient_first_name'], $key);
        }
        $row = [];
        $row[] = $aRow['sample_code'];
        if (!$general->isStandaloneInstance()) {
            $row[] = $aRow['remote_sample_code'];
        }
        $row[] = $aRow['facility_name'];
        $row[] = $aRow['patient_art_no'];
        $row[] = $aRow['patient_first_name'];
        $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '');
        $row[] = DateUtility::humanReadableDateFormat($aRow['sample_received_at_lab_datetime'] ?? '');
        $row[] = $aRow['labName'];
        $row[] = $aRow['status_name'];

        $writer->addRow(SpreadsheetUtility::row(array_map('_plainText', $row)));
    }

    $writer->close();
    echo _downloadToken($filename);
}
