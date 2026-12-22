<?php

// This file is included in /tb/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\TbReportHeader;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$finalResult = trim((string) $result['result']);
if ($finalResult === '' && ($result['result_status'] ?? null) != REJECTED) {
    return;
}
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;

// The page is 180 mm wide between its margins: four columns of 45 mm, or three of 60 mm.
$tbResultCss = <<<'CSS'
body { font-size: 7.5pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0.75pt 1.5pt; line-height: 10.9pt; vertical-align: top; text-align: left; }
table.fields { margin-bottom: 2mm; }
table.fields.three { margin-bottom: 0; }
td.label { font-size: 8.25pt; font-weight: bold; }
div.line { border-bottom: 1.5pt solid #d3d3d3; margin: 1mm 0 1mm 0; }
table.microscopy { margin: 6.7mm 0 2.7mm 0; }
table.microscopy td { font-size: 8.25pt; line-height: 15.7pt; border: 0.75pt solid #ddd; text-align: center; }
table.results td { font-size: 9pt; font-weight: bold; line-height: 21.4pt; padding: 5pt 6pt; }
table.results tr.shaded td { background-color: #dbdbdb; }
table.signer { margin-top: 5mm; page-break-inside: avoid; }
table.signer td { font-size: 8.25pt; }
p.comments { font-size: 8.25pt; margin: 7mm 0 4mm 0; }
p.printed { text-align: center; margin: 0; }
img.signature { width: 37.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels, and a row of their values below it. Each label comes
// translated, so the catalogue's extractor finds it.
$fields = static function (array $cells, int $columns) use ($e): string {
    $width = 'width:' . (180 / $columns) . 'mm;';
    $labels = $values = '';
    foreach ($cells as $label => $value) {
        $labels .= '<td class="label" style="' . $width . '">' . $e($label) . '</td>';
        $values .= '<td style="' . $width . '">' . $e($value) . '</td>';
    }
    $rest = str_repeat('<td style="' . $width . '"></td>', $columns - count($cells));
    return '<table class="fields' . ($columns === 3 ? ' three' : '') . '"><tr>' . $labels . $rest . '</tr>'
        . '<tr>' . $values . $rest . '</tr></table>';
};
$resultRow = static fn(string $label, string $value, bool $shaded = true): string
    => '<tr' . ($shaded ? ' class="shaded"' : '') . '><td>' . $e($label) . ' &nbsp; : &nbsp; ' . $e($value) . '</td></tr>';
// A signer's own signature: see getSignerSignature(). It prints only when it is a
// raster file inside the web root.
$signature = static function (?string $userId) use ($usersService, $e): string {
    $name = $usersService->getSignerSignature($userId);
    $file = $name === null ? null : PdfImagePolicy::rasterFile(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $name
    );
    return $file === null ? '' : '<img class="signature" src="' . $e($file) . '" alt="">';
};
$signer = static fn(string $title, string $name, string $image, string $date): string
    => '<table class="signer"><tr><td class="label" style="width:60mm;">' . $e($title) . '</td>'
    . '<td class="label" style="width:60mm;">' . $e(_translate('SIGNATURE')) . '</td>'
    . '<td class="label" style="width:60mm;">' . $e(_translate('DATE')) . '</td></tr>'
    . '<tr><td>' . $e($name) . '</td><td>' . $image . '</td><td>' . $e($date) . '</td></tr></table>';
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '', true) ?: '';

$yesOrNo = static fn(?string $value): string => match ($value) {
    'yes' => _translate('Yes'),
    'no' => _translate('No'),
    default => ucwords((string) $value),
};

$draft = false;
foreach ($mFieldArray as $field) {
    $value = $result[$field] ?? null;
    if ($value === null || trim((string) $value) === '' || $value == '0000-00-00 00:00:00') {
        $draft = true;
        break;
    }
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

// The form prints the age in whole years.
$age = DateUtility::completedYears($result['patient_dob'])
    ?? ((float) $result['patient_age'] > 0 ? $result['patient_age'] : _translate('Unknown'));
$sex = match (trim((string) ($result['patient_gender'] ?? ''))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => ucwords(str_replace('_', ' ', (string) $result['patient_gender'])),
};
// A result is stored as its text, or as its id in r_tb_results.
$tbResults = array_column($db->rawQuery(
    'SELECT result_id, result FROM r_tb_results WHERE result_id IN (?, ?)',
    [(int) $result['xpert_mtb_result'], (int) $finalResult]
), null, 'result_id');
$nameOf = static fn($stored): string => (string) ($tbResults[(string) $stored]['result'] ?? $stored);
$finalResult = $nameOf($finalResult);
if ($rejected) {
    $finalResult = $finalResult === ''
        ? _translate('Rejected')
        : $finalResult . ' (' . _translate('Rejected') . ')';
}

$sampleCode = (string) ($result['sample_code'] ?: $result['remote_sample_code']);
$html = $fields([
    _translate('REQUESTING HEALTH FACILITY NAME') => $result['facility_name'],
    _translate('HEALTH FACILITY CODE') => $result['facility_code'],
    _translate('REGION') => $result['facility_state'] ?: $result['province'],
    _translate('DISTRICT') => $result['facility_district'] ?: $result['district'],
], 4);
$html .= $fields([
    _translate('PATIENT NAME') => $firstName . ' ' . $lastName,
    _translate('PATIENT ID') => $patientId,
    _translate('DOB') => $date($result['patient_dob']),
    _translate('AGE') => $age,
], 4);
$html .= $fields([
    _translate('SEX') => $sex,
    _translate('WEIGHT(kg)') => $result['patient_weight'],
    _translate('DISPLACED POPULATION') => $yesOrNo($result['is_displaced_population']),
    _translate('COMMUNITY ACTOR') => $yesOrNo($result['is_referred_by_community_actor']),
], 4);
$html .= '<div class="line"></div>';
$html .= $fields([
    _translate('SAMPLE ID') => $sampleCode,
    _translate('SAMPLE COLLECTION DATE') => $dateAndTime($result['sample_collection_date']),
    _translate('SAMPLE RECEIPT DATE') => $dateAndTime($result['sample_received_at_lab_datetime']),
], 3);
$html .= $fields([
    _translate('SAMPLE REJECTION STATUS') => $rejected ? _translate('Rejected') : _translate('Not Rejected'),
    _translate('SAMPLE TEST DATE') => $dateAndTime($result['sample_tested_datetime']),
    _translate('RESULT RELEASE DATE') => $dateAndTime($printedTime),
], 3);
$html .= $fields([_translate('SAMPLE TYPE') => $result['sample_name']], 3);

$tests = $db->rawQuery(
    'SELECT test_result, actual_no FROM tb_tests WHERE tb_id = ? ORDER BY tb_test_id ASC',
    [$result['tb_id']]
);
if ($tests !== []) {
    $html .= '<table class="microscopy">'
        . '<tr><td colspan="3"><b>' . $e(_translate('Microscopy Test Results')) . '</b></td></tr>'
        . '<tr><td style="width:18mm;"><b>' . $e(_translate('No AFB')) . '</b></td>'
        . '<td style="width:90mm;"><b>' . $e(_translate('Result')) . '</b></td>'
        . '<td style="width:72mm;"><b>' . $e(_translate('Actual Number')) . '</b></td></tr>';
    foreach ($tests as $n => $test) {
        $html .= '<tr><td>' . ($n + 1) . '</td><td>' . $e($test['test_result']) . '</td>'
            . '<td>' . $e($test['actual_no']) . '</td></tr>';
    }
    $html .= '</table>';
}

$html .= '<table class="results">';
$html .= $resultRow(_translate('XPERT MTB Result'), ucwords($nameOf($result['xpert_mtb_result'])));
$html .= $resultRow(_translate('Final Interpretation'), $finalResult);
if ($rejected) {
    $html .= $resultRow(_translate('Rejection Reason'), (string) $result['rejection_reason_name'], false);
}
$html .= '</table><div class="line"></div>';

if (!$rejected && !empty($result['testedBy']) && $dateAndTime($result['sample_tested_datetime']) !== '') {
    $html .= $signer(
        _translate('TESTED BY'),
        $result['testedBy'],
        $signature($result['tested_by']),
        $dateAndTime($result['sample_tested_datetime'])
    );
}
if (!empty($result['reviewedBy'])) {
    $html .= $signer(
        _translate('REVIEWED BY'),
        $result['reviewedBy'],
        $signature($result['result_reviewed_by']),
        $dateAndTime($result['result_reviewed_datetime'])
    );
}
if (!empty($result['revisedBy'])) {
    $html .= $signer(
        _translate('REPORT REVISED BY'),
        $result['revisedBy'],
        $signature($result['revised_by']),
        $date($result['revised_on'])
    );
}
if (!empty($result['approvedBy']) && $dateAndTime($result['result_approved_datetime']) !== '') {
    $html .= $signer(
        _translate('APPROVED BY'),
        $result['approvedBy'],
        $signature($result['result_approved_by']),
        $dateAndTime($result['result_approved_datetime'])
    );
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Lab Comments')) . ':</b> '
        . $e($result['lab_tech_comments']) . '</p>';
}
$html .= '<div class="line"></div>'
    . '<p class="printed">' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</p>';

$document = new PrintDocument(
    body: $html,
    header: TbReportHeader::html($result, $arr),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'BURKINA FASO TB SAMPLES REFERRAL SYSTEM',
    css: $tbResultCss,
    marginTop: 42,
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
// The log names a sample the STS registered by its STS code.
$loggedCode = $general->isSTSInstance() && ($result['remote_sample'] ?? '') === 'yes'
    ? ($result['remote_sample_code'] ?: $sampleCode)
    : $sampleCode;
$printRecorder->printed(
    $result,
    (($_SESSION['userName'] ?? '') ?: 'System') . ' ' . _translate('generated the test result PDF with') . ' '
        . _translate('Sample ID') . ' ' . $loggedCode . ', ' . _translate('Patient ID') . ' ' . $patientId
);
