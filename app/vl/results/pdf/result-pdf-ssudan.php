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
table.patient { margin-bottom: 9pt; }
table.sample { margin-bottom: 1pt; }
div.space { height: 31pt; }
table.platform { margin-bottom: 2pt; }
div.line { border-bottom: 0.75pt solid #d3d3d3; margin: 0; }
table.result { margin: 8pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; line-height: 19.5pt; padding: 0; }
table.result tr.first td { padding-top: 5pt; }
table.result tr.last td { padding-bottom: 5pt; }
table.result tr.only td { height: 51pt; vertical-align: middle; }
table.result td.name { width: 53mm; padding-left: 6pt; }
table.result td.colon { width: 4mm; }
table.result td.smiley { width: 60mm; padding: 5pt 0 5pt 28pt; vertical-align: middle; }
img.smiley { width: 37.5pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 6pt 0 10pt 6pt; }
p.message { font-size: 11.25pt; line-height: 13pt; margin: 0 0 16pt 1.5pt; }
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
p.approved { margin: 5pt 0 0 0; text-align: center; }
img.approved { width: 135pt; }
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
$patientName = (string) ($result['patient_first_name'] ?? '');
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patientId = (string) $general->crypto('decrypt', $patientId, $key);
    $patientName = (string) $general->crypto('decrypt', $patientName, $key);
}

$html = $fields([
    _translate('REQUESTING HEALTH FACILITY NAME') => $result['facility_name'],
    _translate('HEALTH FACILITY CODE') => $result['facility_code'],
    _translate('STATE') => $result['facility_state'],
    _translate('COUNTY') => $result['facility_district'],
], [45, 45, 45, 45]);
$html .= $fields([
    _translate('PATIENT NAME') => $patientName,
    _translate('UNIQUE ART (TRACNET) NO.') => $patientId,
    _translate('REASON FOR VL TESTING') => _translate($result['test_reason_name'] ?? ''),
], [45, 45, 90], 'patient');
$patient = [
    _translate('AGE') => DateUtility::patientAgeAtCollection($result),
    _translate('SEX') => $words($result['patient_gender'] ?? '') ?: _translate('Unreported'),
];
if (strtolower(trim((string) ($result['patient_gender'] ?? ''))) === 'female') {
    $patient[_translate('BREAST FEEDING')] = $words($result['is_patient_breastfeeding'] ?? '');
    $patient[_translate('PREGNANCY STATUS')] = $words($result['is_patient_pregnant'] ?? '');
    $html .= $fields($patient, [45, 45, 45, 45]);
} else {
    $html .= $fields($patient, [45, 135]);
}
$html .= $fields([
    _translate('REQUESTING CLINICIAN NAME') => $result['request_clinician_name'],
    _translate('TEL') => $result['request_clinician_phone_number'],
    _translate('EMAIL') => $result['facility_emails'],
], [90, 45, 45]);
$html .= '<div class="space"></div><div class="line"></div>';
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

// The result, its log and what it means. A rejected sample has none of them.
$rows = [_translate('Viral Load Result (copies/mL)') => _translate('Rejected')];
$face = 'cross.png';
$message = '';
if (!$rejected) {
    $rows = [_translate('Viral Load Result (copies/mL)') => VlResultDisplayUtility::copies($result['result'] ?? '')];
    $logValue = VlResultDisplayUtility::log($result['result'] ?? '', $result['result_value_log'] ?? null);
    // The country reports an Alinity result below the detection range in these words, with a log of 0.
    // A lab may name the instrument only "Abbott"; its import file then says which one it is.
    // Without an instrument ID the instrument was matched by name, and may be another lab's.
    $platformName = ($result['instrument_machine_name'] ?? $result['vl_test_platform']) . ' '
        . (empty($result['instrument_id']) ? '' : $result['instrument_import_file'] ?? '');
    if (
        stripos($platformName, 'alinity') !== false
        && VlResultDisplayUtility::isBelowDetection($result['result'], $result['instrument_lower_limit'] ?? null)
    ) {
        $rows = [_translate('Viral Load Result (copies/mL)') => _translate('Below Detection Level')];
        $logValue = '0';
    }
    if ($logValue !== '') {
        $rows[_translate('Log Value')] = $logValue;
    }
    // The message the country writes for a suppressed result, and for one that is not
    [$face, $message, $meaning] = match ($result['vl_result_category'] ?? '') {
        'suppressed' => ['smiley_smile.png', (string) ($arr['l_vl_msg'] ?? ''), _translate('Low Viral Load')],
        'not suppressed' => ['smiley_frown.png', (string) ($arr['h_vl_msg'] ?? ''), _translate('High Viral Load')],
        default => [null, '', ''],
    };
    if ($meaning !== '') {
        $rows[_translate('Clinical Interpretation')] = $meaning;
    }
}
$faceImage = $face === null || trim((string) ($arr['show_smiley'] ?? '')) === 'no'
    ? ''
    : $image('/assets/img/' . $face, 'smiley');
$faceCell = '<td class="smiley" rowspan="' . count($rows) . '">' . $faceImage . '</td>';
$html .= '<table class="result">';
foreach ($rows as $label => $value) {
    $class = match (true) {
        count($rows) === 1 => 'only',
        $label === array_key_first($rows) => 'first',
        $label === array_key_last($rows) => 'last',
        default => '',
    };
    $html .= '<tr class="' . $class . '"><td class="name">' . $e($label) . '</td><td class="colon">:</td>'
        . '<td>' . $e($value) . '</td>' . $faceCell . '</tr>';
    $faceCell = '';
}
$html .= '</table>';
$rejectionReason = trim((string) ($result['rejection_reason_name'] ?? ''));
if ($rejected && $rejectionReason !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason'))
        . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e(_translate($rejectionReason)) . '</p>';
}
if (trim($message) !== '') {
    $html .= '<p class="message">' . nl2br($e(trim($message))) . '</p>';
}
$html .= '<div class="line"></div>';

$platform = [
    _translate('TEST PLATFORM') => $result['instrument_machine_name'] ?? $result['vl_test_platform'],
];
if (!empty($result['instrument_lower_limit']) && !empty($result['instrument_higher_limit'])) {
    $platform[_translate('LINEAR DETECTION RANGE')] = $result['instrument_lower_limit'] . ' - '
        . $result['instrument_higher_limit'] . ' ' . _translate('copies/mL');
}
$html .= $fields($platform, count($platform) === 1 ? [180] : [60, 120], 'platform');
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
    . $e(_translate('VL') . ' < ' . $limit . _translate('Continue on current regimen')) . '</td>'
    . '<td>' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</td></tr>'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . _translate('Clinical and counselling action required'))
    . '</td><td></td></tr></table>';

// A GeneXpert result carries the approved stamp once somebody approved it.
$testPlatform = strtolower((string) preg_replace('/[^a-z]/i', '', (string) $result['vl_test_platform']));
if ($testPlatform === 'genexpert' && !empty($approvedBy) && $date($result['result_approved_datetime']) !== '') {
    $html .= '<p class="approved">' . $image('/assets/img/approved.png', 'approved') . '</p>';
}
// The laboratory's own stamp prints behind the signers, where the server holds one.
$stamp = $image(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'stamps' . DIRECTORY_SEPARATOR . 'hrl-stamp.png', 'stamp');
if ($stamp !== '') {
    $html = '<div style="position:absolute;left:95mm;top:155mm;width:100mm;">' . $stamp . '</div>' . $html;
}

$document = new PrintDocument(
    body: $html,
    header: ResultReportHeader::html($result, $arr, _translate('HIV VIRAL LOAD PATIENT REPORT')),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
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
