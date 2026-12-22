<?php

// This file is included in /eid/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\PdfImagePolicy;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\EidService;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$finalResult = trim((string) $result['result']);
if ($finalResult === '' && ($result['result_status'] ?? null) != REJECTED) {
    return;
}
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;

// The page is 180 mm wide between its margins: three 60 mm columns, or four of 45 mm.
$eidResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 6pt 0 1.5pt; line-height: 9.6pt; vertical-align: top; text-align: left; }
td.label { font-weight: bold; }
table.columns-4 { margin-bottom: 9pt; }
table.columns-4 td { width: 45mm; }
table.columns-3 { margin-bottom: 9pt; }
table.columns-3 td { width: 60mm; }
hr { color: #d3d3d3; height: 0.75pt; margin: 0 0 9pt 0; }
p.result { font-size: 13.5pt; background-color: #dbdbdb; margin: 12pt 0 0 0; padding: 22pt 6pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 9pt 0 0 6pt; }
p.comments { margin: 30pt 0 0 1.5pt; }
hr.signatures { margin: 54pt 0 18pt 0; }
hr.below-comments { margin: 27pt 0 18pt 0; }
img.signature { width: 52.5pt; }
hr.end { height: 1.5pt; margin: 7pt 0 6pt 0; }
p.printed { font-size: 7.5pt; margin: 0 0 0 1.5pt; }
img.logo { max-width: 15mm; max-height: 15mm; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels over a row of their values. A value that is HTML already, such
// as a signature, goes in $html by its label. Each label comes translated, so the
// catalogue's extractor finds it.
$fields = static function (array $cells, array $html = []) use ($e): string {
    $labels = '';
    $values = '';
    foreach ($cells as $label => $value) {
        $labels .= '<td class="label">' . $e($label) . '</td>';
        $values .= '<td>' . ($html[$label] ?? $e($value)) . '</td>';
    }
    return '<table class="columns-' . count($cells) . '"><tr>' . $labels . '</tr><tr>' . $values . '</tr></table>';
};
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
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
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $childId = (string) $general->crypto('decrypt', $childId, $key);
    $childName = (string) $general->crypto('decrypt', $childName, $key);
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
    _translate('REQUESTING HEALTH CENTER NAME') => $result['facility_name'] ?? '',
    _translate('HEALTH FACILITY CODE') => $result['facility_code'] ?? '',
    _translate('Province/State') => $result['facility_state'] ?? '',
    _translate('District/County') => $result['facility_district'] ?? '',
]);
$html .= $fields([
    _translate('PATIENT NAME') => $childName,
    _translate('CHILD ID') => $childId,
    _translate('AGE') => $age,
    _translate('SEX') => $sex,
]);
$html .= '<hr>';
$html .= $fields([
    _translate('SAMPLE ID') => $result['sample_code'],
    _translate('SAMPLE COLLECTION DATE') => $dateAndTime($result['sample_collection_date'] ?? null),
    _translate('SAMPLE RECEIPT DATE') => $dateAndTime($result['sample_received_at_lab_datetime'] ?? null),
]);
$html .= $fields([
    _translate('SAMPLE TEST DATE') => $dateAndTime($result['sample_tested_datetime'] ?? null),
    // A reprint keeps the date the result was first released.
    _translate('RESULT RELEASE DATE') => $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ),
    _translate('TEST PLATFORM') => $result['eid_test_platform'] ?? '',
]);

$resultText = _translate(EidService::resultLabel($eidResults, $finalResult));
if ($rejected) {
    $resultText = $resultText === ''
        ? _translate('Rejected')
        : $resultText . ' (' . _translate('Rejected') . ')';
}
$html .= '<p class="result">' . $e(_translate('Result')) . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;'
    . $e($resultText) . '</p>';
if (trim((string) ($result['reason_for_sample_rejection'] ?? '')) !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason'))
        . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($result['rejection_reason_name'] ?? '') . '</p>';
}
$hasComments = trim((string) ($result['lab_tech_comments'] ?? '')) !== '';
if ($hasComments) {
    $html .= '<p class="comments"><b>' . $e(_translate('LAB COMMENTS')) . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>'
        . $e($result['lab_tech_comments']) . '</p>';
}

// The approver, or else the one the instrument names. A signature is the
// signer's own: see getSignerSignature().
$approvedBy = $result['approvedBy'] ?? null;
$approverId = $result['result_approved_by'] ?? null;
if (empty($approvedBy)) {
    $approverId = $result['defaultApprovedBy'] ?? null;
    $approvedBy = $usersService->getUserNameAndSignature($approverId)['user_name'];
}
$signatureFile = $usersService->getSignerSignature($approverId);
$signature = $signatureFile === null ? '' : $image(
    UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $signatureFile,
    'signature'
);
$html .= '<hr class="' . ($hasComments ? 'below-comments' : 'signatures') . '">';
if (!$rejected) {
    $html .= $fields([
        _translate('TESTED BY') => $result['testedBy'] ?? '',
        // Left blank to sign by hand
        _translate('SIGNATURE') => '',
        _translate('DATE') => $date($result['sample_tested_datetime'] ?? null),
    ]);
}
$html .= $fields([
    _translate('APPROVED BY') => $approvedBy,
    _translate('SIGNATURE') => '',
    _translate('DATE') => $date(($result['result_approved_datetime'] ?? null) ?: ($result['sample_tested_datetime'] ?? null)),
], [_translate('SIGNATURE') => $signature]);

$generatedAtTestingLab = $general->isLISInstance() && $result['data_sync'] == 0
    ? ' | ' . _translate('Report generated at Testing Lab')
    : '';
$html .= '<hr class="end"><p class="printed">' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '&nbsp;&nbsp;'
    . $e($printDateTime . $generatedAtTestingLab) . '</p>';

// A sample with no unique ID has no view link, and prints without a QR code.
// The code sits low enough that a rejection reason and comments do not reach it.
if (($arr['eid_report_qr_code'] ?? '') === 'yes' && !empty($general->getRemoteURL()) && !empty($result['unique_id'])) {
    // The link view.php opens: see _view-result-by-qr.php.
    $viewId = CommonService::encryptViewQRCode($result['unique_id']);
    $html .= QrCodeImage::html(
        $general->getRemoteURL() . '/eid/results/view.php?q=' . urlencode($viewId),
        150,
        200,
        30
    );
}

// The lab's own logo, or else the country's
$logo = '';
foreach ([
    'facility-logo' . DIRECTORY_SEPARATOR . $result['lab_id'] => $result['facilityLogo'] ?? '',
    'logo' => $arr['logo'] ?? '',
] as $folder => $name) {
    if ($logo === '' && trim((string) $name) !== '') {
        $logo = $image(UPLOAD_PATH . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $name, 'logo');
    }
}
// The configured header text keeps its line breaks. Any other tag is dropped, and its text kept.
$headerText = implode('<br>', array_map(
    static fn(string $line): string => $e(strip_tags($line)),
    preg_split('/<br\s*\/?>/i', (string) ($arr['header'] ?? '')) ?: []
));
$header = '<div style="text-align:center;height:17.6mm;">' . $logo . '</div>'
    . '<div style="text-align:center;font-size:8pt;font-weight:bold;">' . $headerText . '</div>'
    . '<div style="text-align:center;font-size:9pt;text-transform:uppercase;">' . $e($result['labName'] ?? '') . '</div>'
    . '<div style="text-align:center;font-size:14pt;">'
    . $e(_translate('EARLY INFANT DIAGNOSIS TEST - PATIENT REPORT')) . '</div>'
    . '<div style="border-bottom:0.75pt solid #000;margin-top:1mm;"></div>';

$document = new PrintDocument(
    body: $html,
    header: $header,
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
$printRecorder->printed(
    $result,
    // The activity log names the sample, and never the child.
    (($_SESSION['userName'] ?? '') ?: 'System') . ' printed the EID result of sample '
        . ($result['sample_code'] ?: $result['remote_sample_code'])
);
