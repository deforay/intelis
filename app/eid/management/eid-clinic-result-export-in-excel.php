<?php


use const COUNTRY\DRC;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use App\Services\DatabaseService;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__, null, ['eidPositiveResult', 'eidPositiveResultCount'])) {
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


if (isset($_SESSION['eidPositiveResult']) && trim((string) $_SESSION['eidPositiveResult']) !== "") {

     $output = [];
     $headings = ['Sample ID', 'Remote Sample ID', "Facility Name", "Child's ID", "Child's Name", "Caretaker phone no.", "Sample Collection Date", "Sample Tested Date", "Lab Name", "Result", "Implementing Partner"];
     if ($general->isStandaloneInstance()) {
          $headings = MiscUtility::removeMatchingElements($headings, ['Remote Sample ID']);
     }
     if ($formId == DRC) {
          $headings = MiscUtility::removeMatchingElements($headings, ["Child's Name"]);
     }


     $vlSampleId = [];
     $resultSet = $db->rawQuery($_SESSION['eidPositiveResult']);
     foreach ($resultSet as $aRow) {
          ExportJobUtility::tick();
          $row = [];
          //sample collecion date
          $sampleCollectionDate = '';
          $sampleTestDate = '';
          if ($aRow['sample_collection_date'] != null && trim((string) $aRow['sample_collection_date']) !== '' && $aRow['sample_collection_date'] != '0000-00-00 00:00:00') {
               $expStr = explode(" ", (string) $aRow['sample_collection_date']);
               $sampleCollectionDate =  date("d-m-Y", strtotime($expStr[0]));
          }
          if ($aRow['sample_tested_datetime'] != null && trim((string) $aRow['sample_tested_datetime']) !== '' && $aRow['sample_tested_datetime'] != '0000-00-00 00:00:00') {
               $expStr = explode(" ", (string) $aRow['sample_tested_datetime']);
               $sampleTestDate =  date("d-m-Y", strtotime($expStr[0]));
          }

          $decrypt = $aRow['remote_sample'] == 'yes' ? 'remote_sample_code' : 'sample_code';
          $childName = ($general->crypto('doNothing', $aRow['child_name'], $aRow[$decrypt]));
          $row[] = $aRow['sample_code'];
          if (!$general->isStandaloneInstance()) {
               $row[] = $aRow['remote_sample_code'];
          }
          $row[] = ($aRow['facility_name']);
          $row[] = $aRow['child_id'];
          if ($formId != DRC) {
               $row[] = trim(($childName ?? '') . ' ' . ($aRow['child_surname'] ?? ''));
          }
          $row[] = $aRow['caretaker_phone_number'];
          $row[] = $sampleCollectionDate;
          $row[] = $sampleTestDate;
          $row[] = $aRow['labName'];
          $row[] = $aRow['result'];
          $row[] = $aRow['i_partner_name'];
          $vlSampleId[] = $aRow['eid_id'];
          $output[] = array_map('_plainText', $row);
     }
     if ($_POST['markAsComplete'] == 'true') {
          $vlId = implode(",", $vlSampleId);
     }

     if (isset($_SESSION['eidPositiveResultCount']) && $_SESSION['eidPositiveResultCount'] > 50000) {
          $fileName = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Data-Quality-report'
              . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.csv';
          $fileName = MiscUtility::generateCsv($headings, $output, $fileName, $delimiter, $enclosure);
          // we dont need the $output variable anymore
          unset($output);
          echo _downloadToken($fileName);
     } else {
          $filename = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-EID-CLINIC-RESULT-EXPORT-'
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
