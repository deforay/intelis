<?php

// This file is included in /hepatitis/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\PdfImagePolicy;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$hasResult = trim((string) $result['hcv_vl_count']) !== '' || trim((string) $result['hbv_vl_count']) !== '';
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if (!$hasResult && ($result['result_status'] ?? null) != REJECTED) {
    return;
}

// The page is 180 mm wide between its margins: four 45 mm columns.
$hepatitisResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; }
td { padding: 0 1.5pt; vertical-align: top; text-align: left; }
p.section { font-size: 9.75pt; text-decoration: underline; margin: 4pt 0 6pt 1.5pt; }
table.fields { width: 180mm; }
table.fields td { width: 45mm; line-height: 11pt; padding-top: 4.6pt; }
table.fields td.label { font-weight: bold; }
hr { color: #d3d3d3; height: 0.75pt; margin: 2pt 0 5.7pt 0; }
p.requested { font-size: 10.5pt; margin: 12.3pt 0 19pt 6pt; }
table.result { width: 180mm; margin-top: 0.3pt; background-color: #dbdbdb; }
table.result td { font-weight: bold; padding: 13pt 6pt; }
table.result td.single { font-size: 12pt; }
table.result td.half { width: 90mm; font-size: 10.5pt; }
p.reason { font-size: 9pt; margin: 6pt 0 0 6pt; }
p.comments { margin: 6pt 0 0 1.5pt; }
hr.signatures { margin: 20pt 0 22pt 0; }
table.signatures { width: 180mm; }
table.signatures td { width: 60mm; line-height: 11pt; }
table.signatures tr.gap td { height: 16pt; }
img.signature { width: 52.5pt; }
hr.end { height: 1.5pt; margin: 8pt 0 6pt 0; }
p.printed { font-size: 7.5pt; margin-left: 1.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels over a row of their values. Each label comes translated, so
// the catalogue's extractor finds it. Empty cells fill a short row, so its
// columns keep their widths.
$fields = static function (array $cells) use ($e): string {
    $labels = '';
    $values = '';
    foreach ($cells as $label => $value) {
        $labels .= '<td class="label">' . $e($label) . '</td>';
        $values .= '<td>' . $e($value) . '</td>';
    }
    $fill = str_repeat('<td></td>', 4 - count($cells));
    return '<table class="fields"><tr>' . $labels . $fill . '</tr><tr>' . $values . $fill . '</tr></table>';
};
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class, string $alt) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="' . $alt . '">';
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
// "2026-09-21 10:00:00" as its date and its time, or two empty strings.
$dateAndTime = static function (?string $value) use ($date): array {
    if (!DateUtility::isDateValid($value)) {
        return ['', ''];
    }
    [$day, $time] = explode(' ', (string) $value) + [1 => ''];
    return [$date($day), $time];
};

$draft = false;
foreach ($mFieldArray as $field) {
    $value = $result[$field] ?? null;
    if ($value === null || trim((string) $value) === '' || $value == '0000-00-00 00:00:00') {
        $draft = true;
        break;
    }
}

$age = _translate('Unknown');
if (DateUtility::isDateValid($result['patient_dob'] ?? null)) {
    $age = DateUtility::completedYears($result['patient_dob']) ?? _translate('Unknown');
} elseif (trim((string) ($result['patient_age'] ?? '')) !== '' && (float) $result['patient_age'] > 0) {
    $age = $result['patient_age'];
}

$patientId = (string) $result['patient_id'];
$firstName = (string) $general->crypto('doNothing', $result['patient_name'], $result['patient_id']);
$lastName = (string) $general->crypto('doNothing', $result['patient_surname'], $result['patient_id']);
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patientId = (string) $general->crypto('decrypt', $patientId, $key);
    $firstName = (string) $general->crypto('decrypt', $firstName, $key);
    $lastName = (string) $general->crypto('decrypt', $lastName, $key);
}

[$collectionDate, $collectionTime] = $dateAndTime($result['sample_collection_date'] ?? null);
[$receivedDate, $receivedTime] = $dateAndTime($result['sample_received_at_lab_datetime'] ?? null);
$sex = trim((string) ($result['patient_gender'] ?? '')) !== ''
    ? str_replace('_', ' ', (string) $result['patient_gender'])
    : _translate('Unreported');

$html = '<p class="section">' . $e(_translate('SITE INFORMATION')) . '</p>';
$html .= $fields([
    _translate('DISTRICT NAME') => $result['facility_district'] ?? '',
    _translate('SOURCE OF FUNDING') => $result['funding_source_name'] ?? '',
    _translate('HEALTH FACILITY') => $result['facility_name'] ?? '',
    _translate('HEALTH FACILITY CODE') => $result['facility_code'] ?? '',
]);
$html .= $fields([
    _translate('SITE CONTACT') => $result['vl_testing_site'] ?? '',
    _translate('COUNTRY') => 'RWANDA',
]);
$html .= '<hr>';
$html .= '<p class="section">' . $e(_translate('PATIENT INFORMATION')) . '</p>';
$html .= $fields([
    _translate('TRACNET ID') => $patientId,
    _translate('NAME') => trim($firstName . ' ' . $lastName),
    _translate('SEX') => $sex,
    _translate('BIRTH DATE / AGE') => $date($result['patient_dob'] ?? null) . ' / ' . $age,
]);
$html .= '<hr>';
$html .= '<p class="section">' . $e(_translate('SPECIMEN INFORMATION')) . '</p>';
$html .= $fields([
    _translate('SAMPLE ID') => $result['sample_code'],
    _translate('COLLECTION DATE') => trim($collectionDate . ' ' . $collectionTime),
    _translate('PURPOSE OF TEST') => $result['reason_for_vl_test'] ?? '',
    _translate('SPECIMEN TYPE') => $result['sample_name'] ?? '',
]);
$html .= $fields([
    _translate('DATE OF RECEPTION') => $receivedDate,
    _translate('TIME OF RECEPTION') => $receivedTime,
    _translate('Testing Lab') => $result['labName'] ?? '',
    _translate('Testing Platform') => $result['instrument_machine_name'] ?? $result['hepatitis_test_platform'] ?? '',
]);
$html .= '<hr>';

$requested = '<b>' . $e(_translate('TEST REQUESTED')) . ' : </b>' . $e(strtoupper((string) $result['hepatitis_test_type']));
$hcv = trim((string) $result['hcv_vl_count']);
$hbv = trim((string) $result['hbv_vl_count']);
if ($rejected) {
    $html .= '<table class="result"><tr><td class="single">' . $e(_translate('RESULT')) . ' : '
        . $e(_translate('Rejected')) . '</td></tr></table>';
} elseif ($hcv !== '' && $hbv !== '') {
    $html .= '<p class="requested">' . $requested . '</p>';
    $html .= '<table class="result"><tr>'
        . '<td class="half">' . $e(_translate('HCV VL RESULTS')) . ' : ' . $e(VlResultDisplayUtility::iuPerMl($hcv)) . '</td>'
        . '<td class="half">' . $e(_translate('HBV VL RESULTS')) . ' : ' . $e(VlResultDisplayUtility::iuPerMl($hbv)) . '</td>'
        . '</tr></table>';
} else {
    [$resultLabel, $resultValue] = $hcv !== ''
        ? [_translate('HCV VL RESULT'), VlResultDisplayUtility::iuPerMl($hcv)]
        : [_translate('HBV VL RESULT'), VlResultDisplayUtility::iuPerMl($hbv)];
    $html .= '<table class="result"><tr><td class="single">' . $requested
        . '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; ' . $e($resultLabel) . ' : ' . $e($resultValue) . '</td></tr></table>';
}
if (trim((string) ($result['reason_for_sample_rejection'] ?? '')) !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason'))
        . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($result['rejection_reason_name'] ?? '') . '</p>';
}
if (trim((string) ($result['lab_tech_comments'] ?? '')) !== '') {
    $html .= '<p class="comments">' . $e(_translate('LAB COMMENTS')) . '&nbsp;&nbsp;:&nbsp;&nbsp;'
        . $e($result['lab_tech_comments']) . '</p>';
}

// The approver's own signature, next to their name: see getSignerSignature().
$signature = '';
$signatureFile = $usersService->getSignerSignature($result['result_approved_by'] ?? null);
if ($signatureFile !== null) {
    $signature = $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $signatureFile,
        'signature',
        ''
    );
}
$html .= '<hr class="signatures"><table class="signatures">';
if (($result['is_sample_rejected'] ?? '') === 'no') {
    $html .= '<tr><td>' . $e(_translate('TESTED BY')) . '</td><td>' . $e(_translate('SIGNATURE')) . '</td><td>'
        . $e(_translate('DATE')) . '</td></tr>'
        . '<tr class="gap"><td></td><td></td><td></td></tr>';
}
$html .= '<tr><td>' . $e(_translate('APPROVED BY')) . '</td><td>' . $e(_translate('SIGNATURE')) . '</td><td>'
    . $e(_translate('DATE')) . '</td></tr>'
    . '<tr><td>' . $e($result['approvedBy'] ?? '') . '</td><td>' . $signature . '</td><td>'
    . $e($date($result['result_approved_datetime'] ?? null)) . '</td></tr>'
    . '</table>';
$html .= '<hr class="end">';
$generatedAtTestingLab = $general->isLISInstance() && $result['data_sync'] == 0
    ? ' | ' . _translate('Report generated at Testing Lab')
    : '';
$html .= '<p class="printed">' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '&nbsp;&nbsp;'
    . $e($printDateTime . $generatedAtTestingLab) . '</p>';

// A sample with no unique ID has no view link, and prints without a QR code.
if (($arr['hepatitis_report_qr_code'] ?? '') === 'yes' && !empty($general->getRemoteURL()) && !empty($result['unique_id'])) {
    // The link view.php opens: see _view-result-by-qr.php.
    $viewId = CommonService::encryptViewQRCode($result['unique_id']);
    $html .= QrCodeImage::html(
        $general->getRemoteURL() . '/hepatitis/results/view.php?q=' . urlencode((string) $viewId),
        150,
        200,
        30
    );
}

$logo = '';
if (trim((string) ($arr['logo'] ?? '')) !== '') {
    $logo = $image(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . $arr['logo'], 'logo', '');
}
// The configured header text keeps its line breaks. Any other tag is dropped, and its text kept.
$headerText = implode('<br>', array_map(
    static fn(string $line): string => $e(strip_tags($line)),
    preg_split('/<br\s*\/?>/i', (string) ($arr['header'] ?? '')) ?: []
));
$header = '<div style="text-align:center;padding-top:8mm;">' . $logo . '</div>'
    . '<div style="text-align:center;font-size:16pt;font-weight:bold;">' . $headerText . '</div>'
    . '<div style="text-align:center;font-size:10pt;text-transform:uppercase;">' . $e($result['labName'] ?? '') . '</div>'
    . '<div style="text-align:center;font-size:12pt;">' . $e(_translate('Hepatitis Viral Load Results Report')) . '</div>'
    . '<div style="border-bottom:0.75pt solid #000;margin-top:2mm;"></div>';

$document = new PrintDocument(
    body: $html,
    header: $header,
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'Hepatitis Patient Report',
    css: $hepatitisResultCss . "\nimg.logo { width: 15mm; }",
    marginTop: 43.8,
    marginFooter: 7.6,
    watermark: $draft ? _translate('DRAFT') : null,
);
$filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
$bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Could not write the result PDF');
}
$pages[] = $filename;
$page++;
$printRecorder->printed(
    $result,
    (($_SESSION['userName'] ?? '') ?: 'System') . ' generated the test result PDF with Patient ID/Code ' . $patientId
);
