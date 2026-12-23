<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Services\InstrumentsService;
use App\Services\ResultPdfService;
use App\Utilities\DateUtility;
use App\Utilities\InputSanitizer;
use App\Utilities\MiscUtility;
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
td.label { font-weight: bold; }
table.fields { margin-bottom: 2.5pt; }
table.fields td { line-height: 9.5pt; }
table.fields td.label { padding-top: 2pt; padding-bottom: 1pt; }
div.line { border-bottom: 0.75pt solid #d3d3d3; margin: 1pt 0 3pt 0; }
table.result { margin: 4pt 0 3pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; height: 20pt; vertical-align: middle; }
table.result td.name { width: 58mm; padding-left: 6pt; }
table.result td.colon { width: 8mm; }
table.result td.value { width: 54mm; }
table.result td.smiley { width: 60mm; padding-left: 28pt; }
img.smiley { width: 32pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 5pt 0 5pt 6pt; }
p.technique { margin: 4pt 0 4pt 1.5pt; }
p.message { font-size: 11.25pt; margin: 6pt 0 8pt 1.5pt; }
table.modified td { font-weight: bold; width: 60mm; }
p.platform { margin: 4pt 0 3pt 1.5pt; }
div.note { font-size: 7.5pt; margin: 0 1.5pt; }
div.limits { font-size: 7.5pt; color: #808080; margin: 3pt 1.5pt 0 1.5pt; }
div.note p, div.note ul, div.note ol { margin-top: 0; margin-bottom: 2pt; }
table.key td { line-height: 9.4pt; }
img.key { width: 6pt; height: 6pt; }
table.signer { margin-top: 12pt; page-break-inside: avoid; }
table.signer td { font-size: 8.25pt; width: 60mm; line-height: 11pt; }
img.signature { max-width: 60pt; max-height: 45pt; }
p.comments { margin: 8pt 0 0 1.5pt; }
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
// A signer's own signature: see getSignerSignature().
$signature = static function (?string $userId) use ($usersService, $image): string {
    $file = $usersService->getSignerSignature($userId);
    return $file === null ? '' : $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $file,
        'signature'
    );
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '', true) ?: '';
// A stored code, such as "not_reported", as words
$words = static fn($value): string => trim((string) $value) === ''
    ? ''
    : _translate(ucwords(str_replace('_', ' ', trim((string) $value))));

// What the lab set for its own reports. A setting it never saved keeps the default.
$labSettings = json_decode((string) $result['vl_facility_attributes'], true) ?: [];
$showPageNumber = ($labSettings['display_page_number_in_footer'] ?? 'yes') === 'yes';
$showSignatures = ($labSettings['display_signature_table'] ?? 'yes') === 'yes';
$noteAboveFooter = ($labSettings['bottom_text_location'] ?? '') === 'aboveFooter';
$topMargin = is_numeric($labSettings['report_top_margin'] ?? null) ? (float) $labSettings['report_top_margin'] : 17.0;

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
$patientName = trim((string) preg_replace(
    '/\s+/u',
    ' ',
    $patient['first'] . ' ' . $patient['middle'] . ' ' . $patient['last']
));
// The reviewer and the approver: see getResultSigner()
[$reviewerId, $reviewedBy] = $usersService->getResultSigner(
    $result['result_reviewed_by'],
    $result['reviewedBy'],
    $result['defaultReviewedBy'],
    $result['result_reviewed_datetime']
);
[$approverId, $approvedBy] = $usersService->getResultSigner(
    $result['result_approved_by'],
    $result['approvedBy'],
    $result['defaultApprovedBy'],
    $result['result_approved_datetime']
);
$samePerson = $reviewedBy !== '' && $reviewerId === $approverId;

$html = $fields([
    [_translate('FACILITY'), $result['facility_name'], 45],
    [_translate('FACILITY CODE'), $result['facility_code'], 45],
    [_translate('REGION'), $result['facility_state'], 45],
    [_translate('DISTRICT'), $result['facility_district'], 45],
]);
$emails = trim((string) $result['facility_emails']);
$html .= $fields([
    [_translate('PROJECT'), $result['funding_source_name'] ?: '-', 45],
    [_translate('REQUESTING CLINICIAN NAME'), $result['request_clinician_name'] ?: '-', 45],
    [_translate('TEL'), $result['request_clinician_phone_number'] ?: '-', 45],
    [_translate('EMAIL'), $emails === '' || $emails === 'NULL' ? '-' : $emails, 45],
]);
$html .= $fields([
    [_translate('PATIENT NAME'), $patientName, 45],
    [_translate('PATIENT IDENTIFIER'), $patient['id'], 45],
    [_translate('ARV PROTOCOL'), $result['current_regimen'], 45],
    [_translate('AGE'), DateUtility::patientAgeAtCollection($result), 45],
]);
$person = [
    [_translate("PATIENT'S CONTACT"), $result['patient_mobile_number'] ?: '-', 45],
    [_translate('SEX'), $words($result['patient_gender']) ?: _translate('Unreported'), 45],
];
if (strtolower(trim((string) $result['patient_gender'])) === 'female') {
    $person[] = [_translate('BREASTFEEDING?'), $words($result['is_patient_breastfeeding']) ?: '-', 45];
    $person[] = [_translate('PREGNANT?'), $words($result['is_patient_pregnant']) ?: '-', 45];
}
$html .= $fields($person, 'person');
$codes = array_filter([
    [_translate('HEALTH INSURANCE CODE'), $result['health_insurance_code'], 90],
    [_translate('LAB ASSIGNED CODE'), $result['lab_assigned_code'], 90],
], static fn(array $code): bool => trim((string) $code[1]) !== '');
if ($codes !== []) {
    $html .= $fields($codes);
}
$html .= '<div class="line"></div>';
$html .= $fields([
    [_translate('SAMPLE ID'), $result['sample_code'], 60],
    [_translate('SAMPLE COLLECTION DATE'), $dateAndTime($result['sample_collection_date']), 60],
    [_translate('SAMPLE RECEIPT DATE'), $dateAndTime($result['sample_received_at_lab_datetime']), 60],
]);
$html .= $fields([
    [_translate('SAMPLE REJECTED?'), $rejected ? _translate('Rejected') : _translate('Not Rejected'), 60],
    [_translate('SAMPLE TEST DATE'), $dateAndTime($result['sample_tested_datetime']), 60],
    // A reprint keeps the date the result was first released.
    [_translate('RESULT RELEASE DATE'), $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ), 60],
]);
$html .= $fields([
    [_translate('SAMPLE TYPE'), _translate($result['sample_name'] ?? ''), 60],
    [_translate('TESTED BY'), $result['testedBy'], 60],
    // One who also approved the result is named with the approval below.
    [$samePerson ? '' : _translate('REVIEWED BY'), $samePerson ? '' : $reviewedBy, 60],
]);

// The result, its log when the country prints it, and a face for what it means.
// A country with no faces prints no message either.
$showFaces = trim((string) ($arr['show_smiley'] ?? '')) !== 'no';
$rows = [[
    _translate('Viral Load Result (copies/mL)'),
    $rejected ? _translate('Rejected') : VlResultDisplayUtility::copies($result['result'] ?? ''),
]];
[$face, $message] = match (true) {
    !$showFaces => [null, ''],
    $rejected => ['cross.png', ''],
    ($result['vl_result_category'] ?? '') === 'suppressed' => ['smiley_smile.png', $arr['l_vl_msg'] ?? ''],
    ($result['vl_result_category'] ?? '') === 'not suppressed' => ['smiley_frown.png', $arr['h_vl_msg'] ?? ''],
    default => [null, ''],
};
if (!$rejected && trim((string) ($arr['vl_display_log_result'] ?? '')) === 'yes') {
    $logValue = VlResultDisplayUtility::log($result['result'] ?? '', $result['result_value_log'] ?? null);
    if ($logValue !== '') {
        $rows[] = [_translate('Log Value'), round((float) $logValue, 2)];
    }
}
$faceCell = '<td class="smiley" rowspan="' . count($rows) . '">'
    . ($face === null ? '' : $image('/assets/img/' . $face, 'smiley')) . '</td>';
$html .= '<table class="result">';
foreach ($rows as [$label, $value]) {
    $html .= '<tr><td class="name">' . $e($label) . '</td><td class="colon">:</td><td class="value">' . $e($value)
        . '</td>' . $faceCell . '</tr>';
    $faceCell = '';
}
$html .= '</table>';
if ($rejected && trim((string) $result['rejection_reason_name']) !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason')) . '&nbsp;&nbsp;:&nbsp;&nbsp;'
        . $e(_translate($result['rejection_reason_name'])) . '</p>';
}
$platform = (string) ($result['instrument_machine_name'] ?? $result['vl_test_platform']);
if (str_contains(strtolower($platform), 'm2000')) {
    // One literal, so a catalogue refresh finds it
    // phpcs:ignore Generic.Files.LineLength.TooLong
    $html .= '<p class="technique">' . $e(_translate('Technique: Quantification of circulating HIV RNA by Abbott Real-Time RT-PCR (Sensitivity threshold 40 copies/mL for Plasma and 839 copies/mL for DBS)')) . '</p>';
}
if (trim((string) $message) !== '') {
    $html .= '<p class="message">' . nl2br($e(trim((string) $message))) . '</p>';
}
$html .= '<div class="line"></div>';

// The latest change of the result, when it was changed
$modified = $result['result_modified'] === 'yes';
$change = $modified ? MiscUtility::latestResultChangeReason($result['reason_for_result_changes']) : [];
$changes = [_translate('Was the result modified?') . ' : ' . ($modified ? _translate('Yes') : _translate('No'))];
if (!empty($change['dtime'])) {
    $changes[] = _translate('Result Modification Date') . ' : ' . $date($change['dtime']);
    $changes[] = _translate('Previous Result') . ' : ' . ($change['previousResult'] ?? '') . ' cp/mL';
}
$html .= '<table class="modified"><tr>' . implode('', array_map(
    static fn(string $text): string => '<td>' . $e($text) . '</td>',
    $changes
)) . '</tr></table>';
$html .= '<p class="platform"><b>' . $e(_translate('TEST PLATFORM')) . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>'
    . $e($platform) . '</p><div class="line"></div>';

// The instrument's own text, or else the usual note, above what each face means.
// Both hold formatting: richText() keeps that and drops any other tag.
$instrument = empty($result['instrument_id']) ? null : ContainerRegistry::get(InstrumentsService::class)
    ->getSingleInstrument((string) $result['instrument_id'], ['additional_text']);
$note = InputSanitizer::richText($instrument['additional_text'] ?? '');
if ($note !== '') {
    $note = '<div class="note">' . $note . '</div>';
} else {
    // phpcs:disable Generic.Files.LineLength.TooLong
    $note = '<div class="note"><b><u>NB</u></b> : '
        . _translate('For a variation in Viral Load to be significant, the difference between two measurements must be at least 0.5 Log<sub>10</sub> or a reduction or increase of a factor of 3 in the number of copies/mL')
        . '</div><div class="limits">(*)&nbsp;<b><u>' . $e(_translate('Detection Limit (DL)')) . '</u></b> : '
        . _translate('&lt; 40 (1.60 Log<sub>10</sub>) copies/mL  for Plasma and 839 (2.92 Log<sub>10</sub>) copies/mL for DBS')
        . '<br><b><u>' . $e(_translate('Quantification Limits (QL)')) . '</u></b> : '
        . _translate('Between 40 and 10,000000 (1.60 and 7.0 Log<sub>10</sub>) copies/mL for Plasma and 839 and 10,000000 (2.92 and 7.0 Log<sub>10</sub>) copies/mL for DBS')
        . '</div>';
    // phpcs:enable
}
$limit = $vlService->getSuppressionLimit() . ' ' . _translate('copies/mL') . ': ';
$note .= '<div class="line"></div><table class="key">'
    . '<tr><td style="width:115mm;">' . $image('/assets/img/smiley_smile.png', 'key') . ' '
    . $e(_translate('VL') . ' < ' . $limit . _translate('Continue on current regimen')) . '</td>'
    . '<td style="width:65mm;text-align:right;">' . $e(_translate('Printed on')) . ' : ' . $e($printDate)
    . ($pdfPrintCount > 1 ? ' (' . $e(_translate('Duplicata: ') . $pdfPrintCount) . ')' : '') . '</td></tr>'
    . '<tr><td colspan="2">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . _translate('Clinical and counselling action required'))
    . '</td></tr></table>';
if (!$noteAboveFooter) {
    $html .= $note;
}

if ($showSignatures && $approvedBy !== '') {
    $title = $samePerson ? _translate('REVIEWED AND APPROVED BY') : _translate('APPROVED BY');
    // An approval with no date of its own prints the test date.
    $approvedOn = $dateAndTime($result['result_approved_datetime']) ?: $dateAndTime($result['sample_tested_datetime']);
    $html .= '<table class="signer"><tr><td class="label">' . $e($title) . '</td>'
        . '<td class="label">' . $e(_translate('SIGNATURE')) . '</td>'
        . '<td class="label">' . $e(_translate('DATE')) . '</td></tr>'
        . '<tr><td>' . $e($approvedBy) . '</td><td>' . $signature($approverId) . '</td>'
        . '<td>' . $e($approvedOn) . '</td></tr></table>';
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Lab Comments')) . ':</b> '
        . $e($result['lab_tech_comments']) . '</p>';
}

// The lab's own letterhead takes the header's place.
$letterhead = ContainerRegistry::get(ResultPdfService::class)->getReportTemplate((string) $result['lab_id']);

$document = new PrintDocument(
    body: $html,
    header: $letterhead !== null
        ? ''
        : ResultReportHeader::html($result, $arr, _translate('HIV VIRAL LOAD PATIENT REPORT')),
    footer: ($noteAboveFooter ? $note . '<div style="font-size:12pt;">&nbsp;</div>' : '')
        . (!$showPageNumber ? '' : '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
            . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>'),
    title: 'HIV Viral Load Patient Report',
    css: $vlResultCss,
    marginTop: 27 + $topMargin,
    marginFooter: 7.6,
    watermark: $draft ? _translate('DRAFT') : null,
    letterhead: $letterhead,
);
$filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
$bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Could not write the result PDF');
}
$pages[] = $filename;
$page++;
