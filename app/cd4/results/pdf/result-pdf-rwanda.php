<?php

// This file is included in /cd4/results/generate-result-pdf.php
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\Cd4ReportHeader;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;


// The page is 180 mm wide between its margins: three 60 mm columns, or four of 45 mm.
$cd4ResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; }
td { padding: 0 1.5pt 0 1.5pt; vertical-align: top; text-align: left; }
table.fields { width: 180mm; margin-bottom: 9pt; }
table.fields td { line-height: 9.6pt; }
table.columns-3 td { width: 60mm; }
table.fields td.label { font-weight: bold; }
table.columns-4 td { width: 45mm; }
hr { color: #d3d3d3; height: 1.5pt; margin: 3pt 0 9pt 0; }
table.result { width: 180mm; margin: 12pt 0 42pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; padding: 6pt 6pt; }
table.result td.smiley { width: 45mm; }
img.signature { width: 52.5pt; }
p { margin: 0 0 7.5pt 1.5pt; line-height: 9.6pt; }
p.line { margin-bottom: 0; }
hr.previous { margin-top: 14pt; }
p.heading { font-weight: bold; margin-bottom: 7.5pt; }
hr.end { margin-top: 78pt; }
table.legend { width: 180mm; font-size: 7.5pt; }
table.legend td.key { width: 108mm; }
img.key { width: 7.5pt; height: 7.5pt; }
img.smiley { width: 37.5pt; }
CSS;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$remoteURL = $general->getRemoteURL();


if (!empty($result)) {
     $_SESSION['aliasPage'] = $page;
     if (!isset($result['labName'])) {
          $result['labName'] = '';
     }
     $draftTextShow = false;
     //Set watermark text
     $counter = count($mFieldArray);
     //Set watermark text
     for ($m = 0; $m < $counter; $m++) {
          if (!isset($result[$mFieldArray[$m]]) || trim((string) $result[$mFieldArray[$m]]) === '' || $result[$mFieldArray[$m]] == null || $result[$mFieldArray[$m]] == '0000-00-00 00:00:00') {
               $draftTextShow = true;
               break;
          }
     }
     if (MiscUtility::isImageValid(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $result['lab_id'] . DIRECTORY_SEPARATOR . $result['facilityLogo'])) {
          $logoPrintInPdf = $result['facilityLogo'];
     } else {
          $logoPrintInPdf = $arr['logo'];
     }
     if (!isset($result['facility_code']) || trim((string) $result['facility_code']) === '') {
          $result['facility_code'] = '';
     }
     if (!isset($result['facility_state']) || trim((string) $result['facility_state']) === '') {
          $result['facility_state'] = '';
     }
     if (!isset($result['facility_district']) || trim((string) $result['facility_district']) === '') {
          $result['facility_district'] = '';
     }
     if (!isset($result['facility_name']) || trim((string) $result['facility_name']) === '') {
          $result['facility_name'] = '';
     }
     if (!isset($result['labName']) || trim((string) $result['labName']) === '') {
          $result['labName'] = '';
     }
     //Set Age
     $age = 'Unknown';
     if (isset($result['patient_dob']) && trim((string) $result['patient_dob']) !== '' && $result['patient_dob'] != '0000-00-00') {
          $age = DateUtility::completedYears($result['patient_dob']) ?? _translate('Unknown');
     } elseif (isset($result['patient_age_in_years']) && trim((string) $result['patient_age_in_years']) !== '' && trim((string) $result['patient_age_in_years']) > 0) {
          $age = $result['patient_age_in_years'];
     } elseif (isset($result['patient_age_in_months']) && trim((string) $result['patient_age_in_months']) !== '' && trim((string) $result['patient_age_in_months']) > 0) {
          if ($result['patient_age_in_months'] > 1) {
               $age = $result['patient_age_in_months'] . ' months';
          } else {
               $age = $result['patient_age_in_months'] . ' month';
          }
     }

     if (isset($result['sample_collection_date']) && trim((string) $result['sample_collection_date']) !== '' && $result['sample_collection_date'] != '0000-00-00 00:00:00') {
          $expStr = explode(" ", (string) $result['sample_collection_date']);
          $result['sample_collection_date'] = DateUtility::humanReadableDateFormat($expStr[0]);
          $sampleCollectionTime = $expStr[1];
     } else {
          $result['sample_collection_date'] = '';
          $sampleCollectionTime = '';
     }
     $sampleReceivedDate = '';
     $sampleReceivedTime = '';
     if (isset($result['sample_received_at_lab_datetime']) && trim((string) $result['sample_received_at_lab_datetime']) !== '' && $result['sample_received_at_lab_datetime'] != '0000-00-00 00:00:00') {
          $expStr = explode(" ", (string) $result['sample_received_at_lab_datetime']);
          $sampleReceivedDate = DateUtility::humanReadableDateFormat($expStr[0]);
          $sampleReceivedTime = $expStr[1];
     }

     if (isset($result['sample_tested_datetime']) && trim((string) $result['sample_tested_datetime']) !== '' && $result['sample_tested_datetime'] != '0000-00-00 00:00:00') {
          $expStr = explode(" ", (string) $result['sample_tested_datetime']);
          $result['sample_tested_datetime'] = DateUtility::humanReadableDateFormat($expStr[0]) . " " . $expStr[1];
     } else {
          $result['sample_tested_datetime'] = '';
     }

     if (isset($result['last_cd4_date']) && trim((string) $result['last_cd4_date']) !== '' && $result['last_cd4_date'] != '0000-00-00') {
          $result['last_cd4_date'] = DateUtility::humanReadableDateFormat($result['last_cd4_date']);
     } else {
          $result['last_cd4_date'] = '';
     }
     if (!isset($result['patient_gender']) || trim((string) $result['patient_gender']) === '') {
          $result['patient_gender'] = _translate('Unreported');
     }
     $userRes = [];
     if (isset($result['approvedBy']) && trim((string) $result['approvedBy']) !== '') {
          $resultApprovedBy = ($result['approvedBy']);
          $userRes = $usersService->getUserByID($result['result_approved_by'], 'user_signature');
     } else {
          $resultApprovedBy = null;
     }
     $userSignaturePath = null;

     if (!empty($userRes['user_signature'])) {
          $userSignaturePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature" . DIRECTORY_SEPARATOR . $userRes['user_signature'];
     }

     if (!empty($result['is_encrypted']) && $result['is_encrypted'] == 'yes') {
          $key = (string) $general->getGlobalConfig('key');
          $result['patient_art_no'] = $general->crypto('decrypt', $result['patient_art_no'], $key);
          $result['patient_first_name'] = $general->crypto('decrypt', $result['patient_first_name'], $key);
          $result['patient_last_name'] = $general->crypto('decrypt', $result['patient_last_name'], $key);
     }

     // Every value is escaped where it goes into the page. An entity a value already
     // holds, such as the &lt; the input filter stores for "<", stays as it is.
     $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
     // A row of labels over a row of their values, in three columns, or four.
     // Each label comes translated, so the catalogue's extractor finds it.
     // Empty cells fill a short row, so its columns keep their widths.
     $fields = static function (array $cells, int $columns = 3) use ($e): string {
          $labels = '';
          $values = '';
          foreach ($cells as $label => $value) {
               $labels .= '<td class="label">' . $e($label) . '</td>';
               $values .= '<td>' . $e($value) . '</td>';
          }
          $fill = str_repeat('<td></td>', $columns - count($cells));
          return '<table class="fields columns-' . $columns . '"><tr>' . $labels . $fill . '</tr><tr>'
               . $values . $fill . '</tr></table>';
     };
     // An image prints only when it is a raster file inside the web root.
     $image = static function (string $src, string $class, string $alt) use ($e): string {
          $file = PdfImagePolicy::rasterFile($src);
          return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="' . $alt . '">';
     };
     // A bold label and its value on one line.
     $line = static fn(string $label, $value): string => '<p class="line"><b>' . $e($label)
          . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>' . $e($value) . '</p>';

     $sex = str_replace('_', ' ', (string) $result['patient_gender']);
     $html = $fields([
          _translate('SAMPLE ID') => $result['sample_code'],
          _translate('SAMPLE COLLECTION DATE') => trim($result['sample_collection_date'] . ' ' . $sampleCollectionTime),
          _translate('ART (TRACNET) NO.') => $result['patient_art_no'],
     ]);
     if ($arr['patient_name_pdf'] == 'fullname') {
          $html .= $fields([
               _translate('PATIENT NAME') => $result['patient_first_name'] . ' ' . $result['patient_last_name'],
               _translate('MOBILE NO.') => $result['patient_mobile_number'],
               _translate('AGE') => $age,
          ]);
          $html .= $fields([_translate('SEX') => $sex]);
     } elseif ($arr['patient_name_pdf'] == 'hidename') {
          $html .= $fields([_translate('MOBILE NO.') => $result['patient_mobile_number'], _translate('AGE') => $age, _translate('SEX') => $sex]);
     } else {
          $html .= $fields([
               _translate('PATIENT FIRST NAME') => $result['patient_first_name'] ?? '',
               _translate('MOBILE NO.') => $result['patient_mobile_number'],
          ]);
          $html .= $fields([_translate('AGE') => $age, _translate('SEX') => $sex]);
     }
     $html .= '<hr>';
     $html .= $fields([
          _translate('CLINIC/HEALTH CENTER CODE') => $result['facility_code'],
          _translate('Province/State') => $result['facility_state'],
          _translate('District/County') => $result['facility_district'],
     ]);
     $html .= $fields([
          _translate('CLINIC/HEALTH CENTER NAME') => $result['facility_name'],
          _translate('CLINICIAN NAME') => $result['request_clinician_name'],
     ]);
     $html .= '<hr>';
     $html .= $fields([
          _translate('SAMPLE RECEIPT DATE') => trim($sampleReceivedDate . ' ' . $sampleReceivedTime),
          _translate('SAMPLE TEST DATE') => $result['sample_tested_datetime'],
          _translate('SPECIMEN TYPE') => $result['sample_name'],
          _translate('PLATFORM') => $result['instrument_machine_name'] ?? $result['cd4_test_platform'] ?? '',
     ], 4);

     $resultText = $e(_translate('CD4 RESULT (value)')) . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($result['cd4_result']);
     if (!empty($result['crag_test_results'])) {
          $resultText .= '<br>' . $e(_translate('CrAg Test Result')) . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;'
               . $e(ucfirst((string) $result['crag_test_results']));
     }
     $smiley = '';
     if (($arr['show_smiley'] ?? '') === 'yes' && !empty($result['cd4_result'])) {
          $smiley = $result['cd4_result'] > 200
               ? $image('/assets/img/smiley_smile.png', 'smiley', 'smile_face')
               : $image('/assets/img/smiley_frown.png', 'smiley', 'frown_face');
     }
     $html .= '<table class="result"><tr><td>' . $resultText . '</td><td class="smiley">' . $smiley . '</td></tr></table>';

     if ($userSignaturePath !== null) {
          $html .= $image($userSignaturePath, 'signature', '');
     }
     $html .= $line(_translate('APPROVED BY'), $resultApprovedBy);
     if (trim((string) ($result['lab_tech_comments'] ?? '')) !== '') {
          $html .= $line(_translate('LAB COMMENTS'), $result['lab_tech_comments']);
     }
     $html .= '<hr class="previous">';
     $html .= '<p class="heading">' . $e(_translate('PREVIOUS RESULTS')) . '</p>';
     $html .= $line(_translate('Date of Last CD4 Test'), $result['last_cd4_date']);
     $html .= $line(_translate('Result of previous result value'), $result['last_cd4_result']);
     $html .= '<hr class="end">';

     $generatedAtTestingLab = $general->isLISInstance() && $result['data_sync'] == 0
          ? _translate('Report generated at Testing Lab')
          : '';
     $html .= '<table class="legend">'
          . '<tr><td class="key">' . $image('/assets/img/smiley_smile.png', 'key', 'smile_face') . '</td>'
          . '<td>' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</td></tr>'
          . '<tr><td class="key">' . $image('/assets/img/smiley_frown.png', 'key', 'frown_face') . '</td>'
          . '<td>' . $e($generatedAtTestingLab) . '</td></tr>'
          . '</table>';
     if (!empty($result['cd4_result'])) {
          $qrLink = null;
          if (isset($arr['vl_report_qr_code']) && $arr['vl_report_qr_code'] == 'yes' && !empty($remoteURL)) {
               $viewId = CommonService::encryptViewQRCode($result['unique_id']);
               $qrLink = $remoteURL . '/cd4/results/view.php?q=' . urlencode((string) $viewId);
          }
          $filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
          // The report is the HTML above, and a PdfRenderer prints it.
          $body = $html;
          if ($qrLink !== null) {
               $body .= QrCodeImage::html($qrLink, 150, 170, 30);
          }
          $document = new PrintDocument(
               body: $body,
               header: Cd4ReportHeader::html(
                    $logoPrintInPdf,
                    $arr['header'],
                    $result['labName'],
                    (string) $result['lab_id'],
                    UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . 'drc-logo.png'
               ),
               footer: '<div style="text-align:center;font-size:8pt;">' . htmlspecialchars(_translate('Page'))
                    . ' ' . PrintDocument::PAGE_NUMBER . ' ' . htmlspecialchars(_translate('of')) . ' '
                    . PrintDocument::PAGE_COUNT . '</div>',
               title: 'CD4 Test Result',
               css: $cd4ResultCss,
               marginTop: 27 + 14,
               // TCPDF centred the page number in a 10 mm line 15 mm above the
               // page's bottom edge.
               marginFooter: 7.6,
               watermark: $draftTextShow ? _translate('DRAFT') : null,
          );
          $bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
          if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
               throw new RuntimeException('Could not write the result PDF');
          }
          $pages[] = $filename;
          $page++;
     }
     if (isset($_POST['source']) && trim((string) $_POST['source']) === 'print') {
          // Saved once the PDF is written: see $afterPrint in generate-result-pdf.php.
          // generate-result-pdf.php saves the print dates. This saves the event.
          $afterPrint[] = static function () use ($db, $result, $tableName1): void {
               //Add event log
               $eventType = 'print-result';
               $action = $_SESSION['userName'] . ' printed the test result with Patient ID/Code ' . $result['patient_art_no'];
               $resource = 'print-test-result';
               $data = ['event_type' => $eventType, 'action' => $action, 'resource' => $resource, 'date_time' => DateUtility::getCurrentDateTime()];
               $db->insert($tableName1, $data);
          };
     }
}
