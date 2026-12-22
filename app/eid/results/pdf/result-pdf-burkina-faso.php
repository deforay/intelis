<?php

// This file is included in /eid/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Services\ResultPrintRecorder;
use App\Services\EidService;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$finalResult = trim((string) $result['result']);
if ($finalResult === '' && ($result['result_status'] ?? null) != REJECTED) {
    return;
}
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;

// The page is 180 mm wide between its margins: four columns of 45 mm, or three of 60 mm.
$eidResultCss = <<<'CSS'
body { font-size: 7.5pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 6pt 0 1.5pt; vertical-align: top; text-align: left; }
td.label { font-size: 8.25pt; font-weight: bold; }
table.fields { margin-bottom: 5pt; }
table.fields td { line-height: 13pt; }
div.line { border-bottom: 0.75pt solid #d3d3d3; margin: 0 0 5pt 0; }
table.result { margin: 13pt 0 0 0; background-color: #dbdbdb; }
table.result td { font-size: 13.5pt; height: 38pt; vertical-align: middle; padding: 0 6pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 7pt 0 0 6pt; }
table.platform { margin: 10pt 0 5pt 0; }
table.signer { margin-top: 20pt; page-break-inside: avoid; }
table.signer td { font-size: 8.25pt; line-height: 10pt; }
p.comments { font-size: 8.25pt; margin: 20pt 0 0 1.5pt; }
div.end { border-bottom: 1.5pt solid #d3d3d3; margin: 16pt 0 4pt 0; }
p.printed { margin: 0 0 0 1.5pt; }
img.signature { width: 37.5pt; }
img.smiley { width: 32pt; }
img.cross { width: 18.75pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels, and a row of their values below it. The last cell takes the
// rest of the row. Each label comes translated, so the catalogue's extractor
// finds it.
$fields = static function (array $cells, int $columns, string $class = 'fields') use ($e): string {
    $labels = $values = '';
    $last = array_key_last($cells);
    foreach ($cells as $label => $value) {
        $span = $label === $last ? $columns - count($cells) + 1 : 1;
        $cell = ' colspan="' . $span . '" style="width:' . (180 / $columns * $span) . 'mm;"';
        $labels .= '<td class="label"' . $cell . '>' . $e($label) . '</td>';
        $values .= '<td' . $cell . '>' . ($e($value) ?: '&nbsp;') . '</td>';
    }
    return '<table class="' . $class . '"><tr>' . $labels . '</tr><tr>' . $values . '</tr></table>';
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
        . '<tr><td>' . $e($name) . '</td><td>' . $signature . '</td><td>' . $e($date) . '</td></tr></table>';
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '', true) ?: '';

$draft = false;
foreach ($mFieldArray as $field) {
    $value = $result[$field] ?? null;
    if ($value === null || trim((string) $value) === '' || $value == '0000-00-00 00:00:00') {
        $draft = true;
        break;
    }
}

$childId = (string) $result['child_id'];
$childName = (string) $general->crypto('doNothing', $result['child_name'], $result['child_id']);
$motherId = (string) $result['mother_id'];
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $childId = (string) $general->crypto('decrypt', $childId, $key);
    $childName = (string) $general->crypto('decrypt', $childName, $key);
    $motherId = (string) $general->crypto('decrypt', $motherId, $key);
}

// The age in months, as the request form records it, or in days under one month
$age = _translate('Unknown');
$ageFromBirth = DateUtility::ageInYearMonthDays($result['child_dob'] ?? null);
if ($ageFromBirth !== null) {
    $months = $ageFromBirth['year'] * 12 + $ageFromBirth['months'];
    $age = $months > 0 ? $months . ' ' . _translate('Months') : $ageFromBirth['days'] . ' ' . _translate('Days');
} elseif ((int) ($result['child_age'] ?? 0) > 0) {
    $age = $result['child_age'] . ' ' . _translate('Months');
}
$sex = match (trim((string) ($result['child_gender'] ?? ''))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => ucwords(str_replace('_', ' ', (string) $result['child_gender'])),
};

$html = $fields([
    _translate('HEALTH FACILITY/POE') => $result['facility_name'],
    _translate('FACILITY/POE CODE') => $result['facility_code'],
    _translate('FACILITY/POE STATE') => $result['facility_state'],
    _translate('FACILITY/POE COUNTY') => $result['facility_district'],
], 4);
$html .= $fields([
    _translate('TESTING LAB NAME') => $result['labName'],
    _translate('PATIENT NAME') => $childName,
    _translate('MOTHER ART NUMBER') => $motherId,
    _translate('CHILD ID') => $childId,
], 4);
$html .= $fields([
    _translate('AGE') => $age,
    _translate('SEX') => $sex,
    _translate('REQUESTING CLINICIAN NAME') => $result['sample_requestor_name'],
], 4);
$html .= '<div class="line"></div>';
$html .= $fields([
    _translate('SAMPLE ID') => $result['sample_code'],
    _translate('SAMPLE COLLECTION DATE') => $dateAndTime($result['sample_collection_date']),
    _translate('SAMPLE RECEIPT DATE') => $dateAndTime($result['sample_received_at_lab_datetime']),
], 3);
$html .= $fields([
    _translate('SAMPLE TYPE') => _translate($result['sample_name']),
    _translate('SAMPLE TEST DATE') => $dateAndTime($result['sample_tested_datetime']) ?: '-',
    // A reprint keeps the date the result was first released.
    _translate('RESULT RELEASE DATE') => $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ),
], 3);

$resultText = _translate(EidService::resultLabel($eidResults, $finalResult));
if ($rejected) {
    $resultText = $resultText === ''
        ? _translate('Rejected')
        : $resultText . ' (' . _translate('Rejected') . ')';
}
$icon = '';
if ($rejected) {
    $icon = $image('/assets/img/cross.png', 'cross');
} elseif (($arr['show_smiley'] ?? '') !== 'no') {
    $icon = match (strtolower($finalResult)) {
        'positive' => $image('/assets/img/smiley_frown.png', 'smiley'),
        'negative' => $image('/assets/img/smiley_smile.png', 'smiley'),
        default => '',
    };
}
$html .= '<table class="result"><tr><td style="width:120mm;">' . $e(_translate('Result'))
    . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($resultText) . '</td>'
    . '<td style="width:60mm;">' . $icon . '</td></tr></table>';
$rejectionReason = trim((string) ($result['rejection_reason_name'] ?? ''));
if ($rejectionReason !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason'))
        . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e(_translate($rejectionReason)) . '</p>';
}
$html .= $fields([
    _translate('TEST PLATFORM') => $result['instrument_machine_name'] ?? $result['eid_test_platform'],
], 3, 'platform');
$html .= '<div class="line"></div>';

if (!$rejected && !empty($result['testedBy']) && $dateAndTime($result['sample_tested_datetime']) !== '') {
    $html .= $signer(
        _translate('TESTED BY'),
        $result['testedBy'],
        $result['tested_by'],
        $dateAndTime($result['sample_tested_datetime'])
    );
}
// The reviewer and the approver, or else the ones the instrument names
$reviewerId = $result['result_reviewed_by'];
$reviewedBy = $result['reviewedBy'];
if (empty($reviewedBy)) {
    $reviewerId = $result['defaultReviewedBy'];
    $reviewedBy = $usersService->getUserNameAndSignature($reviewerId)['user_name'];
}
if (!empty($reviewedBy)) {
    $html .= $signer(
        _translate('REVIEWED BY'),
        $reviewedBy,
        $reviewerId,
        $date($result['result_reviewed_datetime'] ?: $result['sample_tested_datetime'])
    );
}
$approverId = $result['result_approved_by'];
$approvedBy = $result['approvedBy'];
if (empty($approvedBy)) {
    $approverId = $result['defaultApprovedBy'];
    $approvedBy = $usersService->getUserNameAndSignature($approverId)['user_name'];
}
$approvedOn = $date($result['result_approved_datetime'] ?: $result['sample_tested_datetime']);
if (!empty($approvedBy) && $approvedOn !== '') {
    $html .= $signer(_translate('APPROVED BY'), $approvedBy, $approverId, $approvedOn);
}
if (!empty($result['revisedBy'])) {
    $html .= $signer(
        _translate('REPORT REVISED BY'),
        $result['revisedBy'],
        $result['revised_by'],
        $date($result['revised_on'])
    );
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Lab Comments')) . ':</b> '
        . $e($result['lab_tech_comments']) . '</p>';
}
$html .= '<div class="end"></div><p class="printed">' . $e(_translate('Printed on')) . ' : ' . $e($printDate)
    . '&nbsp;&nbsp;' . $e($printDateTime) . '</p>';

$document = new PrintDocument(
    body: $html,
    header: ResultReportHeader::html(
        $result,
        $arr,
        _translate('EARLY INFANT DIAGNOSIS TEST - PATIENT REPORT')
    ),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'Early Infant Diagnosis Patient Report',
    css: $eidResultCss,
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
$printRecorder->printed($result, ResultPrintRecorder::event('EID', $result));
