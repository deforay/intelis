<?php

use App\Registries\ContainerRegistry;
use App\Utilities\SampleRejectionUtility;
use App\Services\CommonService;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, ['genericTestsRejectedSamples'])) {
	return;
}

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

if (isset($_SESSION['genericTestsRejectedSamples']) && trim((string) $_SESSION['genericTestsRejectedSamples']) !== "") {
     $rResult = $db->rawQuery($_SESSION['genericTestsRejectedSamples']);

     $output = [];
     $headings = ["Lab Name", "Facility Name", "Rejection Reason", "Reason Category", "No. of Samples"];

     $nameValue = '';
     foreach ($_POST as $key => $value) {
          if (trim((string) $value) !== '' && trim((string) $value) !== '-- Select --') {
               $nameValue .= str_replace("_", " ", $key) . " : " . $value . "&nbsp;&nbsp;";
          }
     }

     foreach ($rResult as $aRow) {
          ExportJobUtility::tick();
          $row = [];
          $row[] = ucwords((string) $aRow['labname']);
          $row[] = ucwords((string) $aRow['facility_name']);
          $row[] = SampleRejectionUtility::reasonLabel($aRow['rejection_reason_name'] ?? null);
          $row[] = strtoupper((string) $aRow['rejection_type']);
          $row[] = (int) $aRow['total'];
          $output[] = $row;
     }

     $filename = 'LAB-TESTS-Rejected-Data-report'
         . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';

     $writer = new Writer();
     $writer->openToFile(TEMP_PATH . DIRECTORY_SEPARATOR . $filename);
     $writer->addRow(SpreadsheetUtility::row([html_entity_decode($nameValue)]));
     $writer->addRow(SpreadsheetUtility::row(['']));
     $writer->addRow(SpreadsheetUtility::row(array_map('html_entity_decode', $headings)));
     foreach ($output as $rowData) {
          $writer->addRow(SpreadsheetUtility::row(array_map(static fn($value) => is_string($value) ? html_entity_decode($value) : $value, $rowData)));
     }
     $writer->close();

     echo _downloadToken($filename);
}
