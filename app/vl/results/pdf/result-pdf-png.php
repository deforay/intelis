<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\LogoReportHeader;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected. "0" is a result.
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if ((string) ($result['result'] ?? '') === '' && !$rejected) {
    return;
}

// The page is 180 mm wide between its margins: three columns of 60 mm, or four of 45 mm.
$vlResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 1.5pt; vertical-align: top; text-align: left; }
td.label { font-weight: bold; }
table.fields { margin-bottom: 7.5pt; }
table.fields td { line-height: 10pt; }
div.line { border-bottom: 1.5pt solid #d3d3d3; margin: 5pt 0 9pt 0; }
table.result { margin: 5pt 0 12pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; height: 30pt; vertical-align: middle; }
table.result td.value { width: 135mm; padding-left: 6pt; }
img.smiley { width: 37.5pt; }
p { margin: 0 0 7.5pt 1.5pt; }
p.message { font-size: 11.25pt; margin-bottom: 12pt; }
p.previous { margin-bottom: 1pt; }
div.end { border-bottom: 1.5pt solid #d3d3d3; margin: 82pt 0 3pt 0; }
table.key td { font-size: 7.5pt; line-height: 9.4pt; }
table.key td.meaning { width: 108mm; }
img.key { width: 7.5pt; height: 7.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels, and a row of their values below it. Each field is a label, a
// value and a width in mm.
$fields = static function (array $cells, string $class = '') use ($e): string {
    $labels = $values = '';
    foreach ($cells as [$label, $value, $width]) {
        $labels .= '<td class="label" style="width:' . $width . 'mm;">' . $e($label) . '</td>';
        $values .= '<td style="width:' . $width . 'mm;">' . ($e($value) === '' ? '&nbsp;' : $e($value)) . '</td>';
    }
    return '<table class="fields ' . $class . '"><tr>' . $labels . '</tr><tr>' . $values . '</tr></table>';
};
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '', true) ?: '';
// A stored code, such as "not_reported", as words
$words = static fn($value): string => trim((string) $value) === ''
    ? ''
    : _translate(ucwords(str_replace('_', ' ', trim((string) $value))));

$draft = false;
foreach ($mFieldArray as $field) {
    $value = $result[$field] ?? null;
    if ($value === null || trim((string) $value) === '' || $value == '0000-00-00 00:00:00') {
        $draft = true;
        break;
    }
}

$patient = array_map(
    static fn(string $column): string => (string) ($result[$column] ?? ''),
    [
        'id' => 'patient_art_no', 'first' => 'patient_first_name',
        'middle' => 'patient_middle_name', 'last' => 'patient_last_name',
    ]
);
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patient = array_map(
        static fn(string $value): string => (string) $general->crypto('decrypt', $value, $key),
        $patient
    );
}

$age = [_translate('AGE'), DateUtility::patientAgeAtCollection($result), 60];
$sex = [_translate('SEX'), $words($result['patient_gender']) ?: _translate('Unreported'), 60];
$mobile = [_translate('MOBILE NO.'), $result['patient_mobile_number'], 60];

$html = $fields([
    [_translate('LABORATORY ID'), $result['sample_code'], 60],
    [_translate('SAMPLE COLLECTION DATE'), $dateAndTime($result['sample_collection_date']), 60],
    [_translate('CLINIC ID'), $patient['id'], 60],
]);
// The country picks how a patient's name prints: whole, not at all, or in two parts.
$html .= match ($arr['patient_name_pdf'] ?? '') {
    'fullname' => $fields([
        [_translate('PATIENT NAME'), trim($patient['first'] . ' ' . $patient['last']), 60], $mobile, $age,
    ]) . $fields([[$sex[0], $sex[1], 180]]),
    'hidename' => $fields([$mobile, $age, $sex]),
    default => $fields([
        [_translate('PATIENT FIRST NAME'), $patient['first'], 60],
        [_translate('PATIENT LAST NAME'), $patient['last'], 60],
        $mobile,
    ]) . $fields([$age, [$sex[0], $sex[1], 120]]),
};
$html .= '<div class="line"></div>';
$html .= $fields([
    [_translate('CLINIC/HEALTH CENTER CODE'), $result['facility_code'], 60],
    [_translate('Province/State'), $result['facility_state'], 60],
    [_translate('District/County'), $result['facility_district'], 60],
]);
$html .= $fields([
    [_translate('CLINIC/HEALTH CENTER NAME'), $result['facility_name'], 60],
    [_translate('CLINICIAN NAME'), $result['request_clinician_name'], 120],
]);
$html .= '<div class="line"></div>';
$html .= $fields([
    [_translate('SAMPLE RECEIPT DATE'), $dateAndTime($result['sample_received_at_lab_datetime']), 45],
    [_translate('SAMPLE TEST DATE'), $dateAndTime($result['sample_tested_datetime']), 45],
    [_translate('SPECIMEN TYPE'), _translate($result['sample_name'] ?? ''), 45],
    [_translate('PLATFORM'), $result['instrument_machine_name'] ?? $result['vl_test_platform'], 45],
]);

// The result, a face for what it means, and the message the country writes for it
$value = VlResultDisplayUtility::copies($result['result'] ?? '');
if ($rejected) {
    // A rejected sample has no result. Say so, rather than print a blank one.
    $reason = trim((string) $result['rejection_reason_name']);
    $value = _translate('Rejected') . ($reason === '' ? '' : ' (' . _translate($reason) . ')');
}
[$face, $message] = match (true) {
    $rejected => ['cross.png', ''],
    ($result['vl_result_category'] ?? '') === 'suppressed' => ['smiley_smile.png', $arr['l_vl_msg'] ?? ''],
    ($result['vl_result_category'] ?? '') === 'not suppressed' => ['smiley_frown.png', $arr['h_vl_msg'] ?? ''],
    default => [null, ''],
};
$faceImage = $face === null || trim((string) ($arr['show_smiley'] ?? '')) === 'no'
    ? ''
    : $image('/assets/img/' . $face, 'smiley');
$html .= '<table class="result"><tr><td class="value">' . $e(_translate('VIRAL LOAD RESULT (copies/mL)'))
    . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($value) . '</td><td>' . $faceImage
    . '</td></tr></table>';
if (trim((string) $message) !== '') {
    $html .= '<p class="message">' . nl2br($e(trim((string) $message))) . '</p>';
}

// The approver: see getResultSigner()
[, $approvedBy] = $usersService->getResultSigner(
    $result['result_approved_by'],
    $result['approvedBy'],
    $result['defaultApprovedBy'],
    $result['result_approved_datetime']
);
$colon = '&nbsp;&nbsp;:&nbsp;&nbsp;</b>';
$html .= '<p><b>' . $e(_translate('APPROVED BY')) . $colon . $e($approvedBy) . '</p>';
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p><b>' . $e(_translate('LAB COMMENTS')) . $colon . $e($result['lab_tech_comments']) . '</p>';
}
$html .= '<div class="line"></div>'
    . '<p><b>' . $e(_translate('PREVIOUS RESULTS')) . '</b></p>'
    . '<p class="previous"><b>' . $e(_translate('Date of Last VL Test')) . $colon
    . $e($date($result['last_viral_load_date'])) . '</p>'
    . '<p class="previous"><b>' . $e(_translate('Result of previous viral load(copies/mL)')) . $colon
    . $e($result['last_viral_load_result']) . '</p>';

// What each face means, by the limit the country sets
$limit = $vlService->getSuppressionLimit() . ' ' . _translate('copies/mL') . ': ';
$html .= '<div class="end"></div><table class="key">'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_smile.png', 'key') . ' '
    . $e(_translate('VL') . ' < ' . $limit . _translate('Continue on current regimen')) . '</td>'
    . '<td>' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</td></tr>'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . _translate('Clinical and counselling action required'))
    . '</td><td></td></tr></table>';

$labLogo = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $result['lab_id']
    . DIRECTORY_SEPARATOR . $result['facilityLogo'];
$document = new PrintDocument(
    body: $html,
    header: LogoReportHeader::html(
        MiscUtility::isImageValid($labLogo) ? $result['facilityLogo'] : $arr['logo'],
        $arr['header'],
        $result['labName'],
        (string) $result['lab_id']
    ),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'Viral Load Test Result',
    css: $vlResultCss,
    marginTop: 41,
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
