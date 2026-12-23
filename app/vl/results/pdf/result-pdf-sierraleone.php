<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected. "0" is a result.
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if ((string) ($result['result'] ?? '') === '' && !$rejected) {
    return;
}

// The page is 180 mm wide between its margins: four columns of 45 mm, or three of 60 mm.
$vlResultCss = <<<'CSS'
body { font-size: 7.5pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 1.5pt; vertical-align: top; text-align: left; }
td.label { font-size: 8.25pt; font-weight: bold; }
table.fields { margin-bottom: 4pt; }
table.fields td { line-height: 10pt; }
table.fields td.label { line-height: 9pt; padding-top: 3pt; padding-bottom: 2pt; }
table.person { margin-top: 5pt; }
table.person td.label { padding-bottom: 5.5pt; }
table.sample { margin-bottom: 1pt; }
p.platform { font-size: 8.25pt; line-height: 11.25pt; margin: 3pt 0 3pt 1.5pt; }
div.line { border-bottom: 0.75pt solid #d3d3d3; margin: 0; }
table.result { margin: 7pt 0 3pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; line-height: 19.5pt; padding: 0; }
table.result td.value { width: 120mm; height: 38pt; padding-left: 6pt; vertical-align: middle; }
table.result td.smiley { width: 60mm; padding: 5pt 0 5pt 28pt; vertical-align: middle; }
img.smiley { width: 37.5pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 6pt 0 10pt 6pt; }
table.signer { margin: 5pt 0 12.5pt 0; page-break-inside: avoid; }
table.signer td { font-size: 8.25pt; line-height: 10pt; }
table.signer td.label { padding-bottom: 2pt; }
table.signer td.value { height: 19pt; }
img.signature { max-width: 37.5pt; max-height: 37.5pt; }
div.close table.signer { margin: 3pt 0 1pt 0; }
div.close img.signature { max-height: 27pt; }
p.comments { font-size: 8.25pt; margin: 10pt 0 9pt 1.5pt; }
div.end { border-bottom: 0.75pt solid #d3d3d3; margin: 0 0 3pt 0; }
table.key td { line-height: 9.4pt; }
table.key td.meaning { width: 107mm; }
img.key { width: 7.5pt; height: 7.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels, and a row of their values below it, in cells of the given
// widths in mm. Each label comes translated, so the catalogue's extractor finds it.
$fields = static function (array $cells, array $widths, string $class = '') use ($e): string {
    $labels = $values = '';
    foreach ($cells as $label => $value) {
        $width = ' style="width:' . array_shift($widths) . 'mm;"';
        $labels .= '<td class="label"' . $width . '>' . $e($label) . '</td>';
        $values .= '<td' . $width . '>' . ($e($value) === '' ? '&nbsp;' : $e($value)) . '</td>';
    }
    return '<table class="fields ' . $class . '"><tr>' . $labels . '</tr><tr>' . $values . '</tr></table>';
};
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
};
// A signer's row, with their own signature: see getSignerSignature().
$signer = static function (string $title, ?string $name, ?string $userId, string $date) use (
    $usersService,
    $image,
    $e
): string {
    $file = $usersService->getSignerSignature($userId);
    $signature = $file === null ? '' : $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $file,
        'signature'
    );
    return '<table class="signer"><tr><td class="label" style="width:60mm;">' . $e($title) . '</td>'
        . '<td class="label" style="width:60mm;">' . $e(_translate('SIGNATURE')) . '</td>'
        . '<td class="label" style="width:60mm;">' . $e(_translate('DATE')) . '</td></tr>'
        . '<tr><td class="value">' . $e($name) . '</td><td class="value">' . $signature . '</td>'
        . '<td class="value">' . $e($date) . '</td></tr></table>';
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

$patientId = (string) ($result['patient_art_no'] ?? '');
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patientId = (string) $general->crypto('decrypt', $patientId, $key);
}

$html = $fields([
    _translate('REQUESTING HEALTH FACILITY NAME') => $result['facility_name'],
    _translate('HEALTH FACILITY CODE') => $result['facility_code'],
    _translate('REGION') => $result['facility_state'],
    _translate('DISTRICT') => $result['facility_district'],
], [45, 45, 45, 45]);
$html .= $fields([
    _translate('UNIQUE ART (TRACNET) NO.') => $patientId,
    _translate('REASON FOR VL TESTING') => _translate($result['test_reason_name'] ?? ''),
    _translate('AGE') => DateUtility::patientAgeAtCollection($result),
    _translate('DATE OF BIRTH') => $date($result['patient_dob']) ?: '-',
], [45, 45, 45, 45]);
$patient = [_translate('SEX') => $words($result['patient_gender'] ?? '') ?: _translate('Unreported')];
if (strtolower(trim((string) ($result['patient_gender'] ?? ''))) === 'female') {
    $patient[_translate('BREAST FEEDING')] = $words($result['is_patient_breastfeeding'] ?? '') ?: '-';
    $patient[_translate('PREGNANCY STATUS')] = $words($result['is_patient_pregnant'] ?? '') ?: '-';
    $html .= $fields($patient, [45, 45, 90], 'person');
} else {
    $html .= $fields($patient, [180], 'person');
}
$html .= $fields([
    _translate('REQUESTING CLINICIAN NAME') => $result['request_clinician_name'] ?: '-',
    _translate('REQUESTING FACILITY PHONE') => $result['request_clinician_phone_number'] ?: '-',
    _translate('REQUESTING FACILITY EMAIL') => $result['facility_emails'] ?: '-',
], [45, 45, 90], 'person');
$html .= '<div class="line"></div>';
$html .= $fields([
    _translate('SAMPLE ID') => $result['sample_code'],
    _translate('SAMPLE COLLECTION DATE') => $dateAndTime($result['sample_collection_date']),
    _translate('SAMPLE RECEIPT DATE') => $dateAndTime($result['sample_received_at_lab_datetime']),
], [60, 60, 60], 'sample');
$html .= $fields([
    _translate('SAMPLE REJECTION STATUS') => $rejected ? _translate('Rejected') : _translate('Not Rejected'),
    _translate('SAMPLE TEST DATE') => $dateAndTime($result['sample_tested_datetime']),
    // A reprint keeps the date the result was first released.
    _translate('RESULT RELEASE DATE') => $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ),
], [60, 60, 60], 'sample');
$html .= $fields([_translate('SAMPLE TYPE') => _translate($result['sample_name'] ?? '')], [180], 'sample');

// The result, with a face for what it means
$value = $rejected ? _translate('Rejected') : VlResultDisplayUtility::copies($result['result'] ?? '');
$face = match (true) {
    $rejected => 'cross.png',
    ($result['vl_result_category'] ?? '') === 'suppressed' => 'smiley_smile.png',
    ($result['vl_result_category'] ?? '') === 'not suppressed' => 'smiley_frown.png',
    default => null,
};
$faceImage = $face === null || trim((string) ($arr['show_smiley'] ?? '')) === 'no'
    ? ''
    : $image('/assets/img/' . $face, 'smiley');
$gap = '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;';
$colon = '&nbsp;&nbsp;:&nbsp;&nbsp;';
$html .= '<table class="result"><tr><td class="value">' . $e(_translate('Viral Load Result (copies/mL)')) . $gap
    . $e($value) . '</td><td class="smiley">' . $faceImage . '</td></tr></table>';
$reasons = !$rejected ? [] : [
    _translate('Rejection Reason') => $result['rejection_reason_name'],
    _translate('Recommended Corrective Action') => $result['recommended_corrective_action_name'],
];
foreach ($reasons as $label => $reason) {
    if (trim((string) $reason) !== '') {
        $html .= '<p class="reason">' . $e($label) . $gap . $e(_translate($reason)) . '</p>';
    }
}
$html .= '<div class="line"></div>';

$platform = '<b>' . $e(_translate('TEST PLATFORM')) . $colon . '</b>'
    . $e($result['instrument_machine_name'] ?? $result['vl_test_platform']);
if (!empty($result['instrument_lower_limit']) && !empty($result['instrument_higher_limit'])) {
    $platform .= '<br><b>' . $e(_translate('LINEAR DETECTION RANGE')) . $colon . '</b>' . $e(
        $result['instrument_lower_limit'] . ' - ' . $result['instrument_higher_limit'] . ' ' . _translate('copies/mL')
    );
}
$html .= '<p class="platform">' . $platform . '</p>';
$html .= '<div class="line"></div>';

// A revised report has four signers, set closer to fit the page.
$html .= empty($result['revisedBy']) ? '<div>' : '<div class="close">';
if (!$rejected && !empty($result['testedBy']) && !empty($result['sample_tested_datetime'])) {
    $html .= $signer(
        _translate('TESTED BY'),
        $result['testedBy'],
        $result['tested_by'],
        $dateAndTime($result['sample_tested_datetime'])
    );
}
// The reviewer and the approver: see getResultSigner(). A date nobody recorded
// prints blank.
[$reviewerId, $reviewedBy] = $usersService->getResultSigner(
    $result['result_reviewed_by'],
    $result['reviewedBy'],
    $result['defaultReviewedBy'],
    $result['result_reviewed_datetime']
);
if (!empty($reviewedBy)) {
    $html .= $signer(
        _translate('REVIEWED BY'),
        $reviewedBy,
        $reviewerId,
        $dateAndTime($result['result_reviewed_datetime'])
    );
}
if (!empty($result['revisedBy'])) {
    $html .= $signer(
        _translate('REPORT REVISED BY'),
        $result['revisedBy'],
        $result['revised_by'],
        $date($result['revised_on'])
    );
}
[$approverId, $approvedBy] = $usersService->getResultSigner(
    $result['result_approved_by'],
    $result['approvedBy'],
    $result['defaultApprovedBy'],
    $result['result_approved_datetime']
);
if (!empty($approvedBy)) {
    $html .= $signer(
        _translate('APPROVED BY'),
        $approvedBy,
        $approverId,
        $dateAndTime($result['result_approved_datetime'])
    );
}
$html .= '</div>';
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Lab Comments')) . ':</b> '
        . $e($result['lab_tech_comments']) . '</p>';
}

// What each face means, by the limit the country sets
$limit = $vlService->getSuppressionLimit() . ' ' . _translate('copies/mL') . ': ';
$html .= '<div class="end"></div><table class="key">'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_smile.png', 'key') . ' '
    . $e(_translate('VL') . ' < ' . $limit . _translate('Good!! continue to liaise with your clinician for advice'))
    . '</td>'
    . '<td>' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</td></tr>'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . _translate('Engage your clinician for clinical care'))
    . '</td><td></td></tr></table>';

// Training mode prints its text in red below the page number.
$trainingText = ($arr['training_mode'] ?? '') === 'yes' ? trim((string) ($arr['training_mode_text'] ?? '')) : '';

$document = new PrintDocument(
    body: $html,
    header: ResultReportHeader::html($result, $arr, _translate('HIV VIRAL LOAD PATIENT REPORT')),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>'
        . ($trainingText === '' ? '' : '<div style="color:red;font-size:8pt;text-transform:uppercase;">'
            . $e($trainingText) . '</div>'),
    title: 'HIV Viral Load Patient Report',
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
