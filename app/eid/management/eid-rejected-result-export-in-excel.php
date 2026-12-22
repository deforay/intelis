<?php

use const COUNTRY\DRC;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, ['eidRejectionReport', 'eidRejectionReportCount'])) {
	return;
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


$arr = $general->getGlobalConfig();

$delimiter = $arr['default_csv_delimiter'] ?? ',';
$enclosure = $arr['default_csv_enclosure'] ?? '"';
$formId = (int) $general->getGlobalConfig('vl_form');

if (isset($_SESSION['eidRejectionReport']) && trim((string) $_SESSION['eidRejectionReport']) !== "") {

     $output = [];
     $headings = ['Sample ID', 'Remote Sample ID', "Facility Name", "Child ID", "Child's Name", "Sample Collection Date", "Lab Name", "Rejection Reason", "Recommended Corrective Action", "Implementing Partner"];
     if ($general->isStandaloneInstance()) {
          $headings = MiscUtility::removeMatchingElements($headings, ['Remote Sample ID']);
     }
     if ($formId == DRC) {
          $headings = MiscUtility::removeMatchingElements($headings, ["Child's Name"]);
     }

     $resultSet = $db->rawQuery($_SESSION['eidRejectionReport']);
     foreach ($resultSet as $aRow) {
          ExportJobUtility::tick();
          $row = [];
          //sample collecion date
          $sampleCollectionDate = '';
          if ($aRow['sample_collection_date'] != null && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
               $expStr = explode(" ", (string) $aRow['sample_collection_date']);
               $sampleCollectionDate = date("d-m-Y", strtotime($expStr[0]));
          }

          $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';

          $patientFname = ($general->crypto('doNothing', $aRow['child_name'], $aRow[$decrypt]));

          $row[] = $aRow['sample_code'];
          if (!$general->isStandaloneInstance()) {
               $row[] = $aRow['remote_sample_code'];
          }
          $row[] = ($aRow['facility_name']);
          $row[] = $aRow['child_id'];
          if ($formId != DRC) {
               $row[] = trim(($patientFname ?? '') . ' ' . ($aRow['child_surname'] ?? ''));
          }
          $row[] = $sampleCollectionDate;
          $row[] = $aRow['labName'];
          $row[] = $aRow['rejection_reason_name'];
          $row[] = $aRow['recommended_corrective_action_name'];
          $row[] = $aRow['i_partner_name'];
          $output[] = array_map('_plainText', $row);
     }
     if (isset($_SESSION['eidRejectionReportCount']) && $_SESSION['eidRejectionReportCount'] > 50000) {
          $fileName = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Rejected-Data-report'
              . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.csv';
          $fileName = MiscUtility::generateCsv($headings, $output, $fileName, $delimiter, $enclosure);
          // we dont need the $output variable anymore
          unset($output);
          echo _downloadToken($fileName);
     } else {
          $filename = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Rejected-Data-report'
              . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';

          $writer = new Writer();
          $writer->openToFile($filename);
          $writer->addRow(SpreadsheetUtility::row($headings));
          foreach ($output as $rowData) {
               $writer->addRow(SpreadsheetUtility::row($rowData));
          }
          $writer->close();

          echo _downloadToken($filename);
     }
}
