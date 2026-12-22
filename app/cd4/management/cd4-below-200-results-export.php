<?php

use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, ['cd4Below200Results', 'cd4Below200ResultsCount'])) {
	return;
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$globalConfig = $general->getGlobalConfig();

$delimiter = $globalConfig['default_csv_delimiter'] ?? ',';
$enclosure = $globalConfig['default_csv_enclosure'] ?? '"';

$key = (string) $general->getGlobalConfig('key');

if (isset($_SESSION['cd4Below200Results']) && trim((string) $_SESSION['cd4Below200Results']) !== "") {

     $output = [];

     $headings = ['Sample ID', 'Remote Sample ID', "Facility Name", "Patient's Name", "Patient ART Number", "Patient Phone Number", "Sample Collection Date", "Sample Tested Date", "Lab Name", "CD4 Result"];
     if ($general->isStandaloneInstance()) {
          $headings = MiscUtility::removeMatchingElements($headings, ['Remote Sample ID']);
     }

     $cd4SampleId = [];
     $resultSet = $db->rawQueryGenerator($_SESSION['cd4Below200Results']);
     foreach ($resultSet as $aRow) {
          ExportJobUtility::tick();
          $row = [];
          //sample collecion date
          $sampleCollectionDate = '';
          $sampleTestDate = '';
          if ($aRow['sample_collection_date'] != null && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
               $expStr = explode(" ", (string) $aRow['sample_collection_date']);
               $sampleCollectionDate = date("d-m-Y", strtotime($expStr[0]));
          }
          if ($aRow['sample_tested_datetime'] != null && trim((string) $aRow['sample_tested_datetime']) !== '' && $aRow['sample_tested_datetime'] != '0000-00-00 00:00:00') {
               $expStr = explode(" ", (string) $aRow['sample_tested_datetime']);
               $sampleTestDate = date("d-m-Y", strtotime($expStr[0]));
          }

          $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
          $patientFname = ($general->crypto('doNothing', $aRow['patient_first_name'], $aRow[$decrypt]));
          $row[] = $aRow['sample_code'];
          if (!$general->isStandaloneInstance()) {
               $row[] = $aRow['remote_sample_code'];
          }
          if (!empty($aRow['is_encrypted']) && $aRow['is_encrypted'] == 'yes') {
               $aRow['patient_art_no'] = $general->crypto('decrypt', $aRow['patient_art_no'], $key);
               $patientFname = $general->crypto('decrypt', $patientFname, $key);
          }
          $row[] = ($aRow['facility_name']);
          $row[] = ($patientFname);
          $row[] = $aRow['patient_art_no'];
          $row[] = $aRow['patient_mobile_number'];
          $row[] = $sampleCollectionDate;
          $row[] = $sampleTestDate;
          $row[] = $aRow['labName'];
          $row[] = ($aRow['cd4_result']);
          $cd4SampleId[] = $aRow['cd4_id'];
          $output[] = array_map('_plainText', $row);
     }
     if ($_POST['markAsComplete'] == 'true') {
          $vlId = implode(",", $cd4SampleId);
     }
     if (isset($_SESSION['cd4Below200ResultsCount']) && $_SESSION['cd4Below200ResultsCount'] > 50000) {
          $fileName = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-CD4-Below-200-Report'
              . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.csv';
          $fileName = MiscUtility::generateCsv($headings, $output, $fileName, $delimiter, $enclosure);
          // we dont need the $output variable anymore
          unset($output);
          echo _downloadToken($fileName);
     } else {
          $fileName = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-CD4-Below-200-Report'
              . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';

          $writer = new Writer();
          $writer->openToFile($fileName);
          $writer->addRow(SpreadsheetUtility::row($headings));
          foreach ($output as $rowData) {
               $writer->addRow(SpreadsheetUtility::row($rowData));
          }
          $writer->close();

          echo _downloadToken($fileName);
     }
}
