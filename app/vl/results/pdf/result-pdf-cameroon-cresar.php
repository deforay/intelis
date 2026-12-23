<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Registries\ContainerRegistry;
use App\Services\ResultPdfService;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected. "0" is a result.
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if ((string) ($result['result'] ?? '') === '' && !$rejected) {
    return;
}

// The lab keeps this layout as it is: a test holds each line in its place. The
// sheet is 16 mm from the left edge, and its last box ends 197.6 mm from it.
$vlResultCss = <<<'CSS'
body { font-size: 7.5pt; }
table { border-collapse: collapse; }
td { text-align: left; vertical-align: middle; padding: 0; line-height: 9pt; }
h1 { font-size: 15.5pt; font-weight: normal; text-decoration: underline; text-align: center; line-height: 5mm;
    width: 176mm; margin: 1.4mm 0 7.8mm 0; }
h2 { font-size: 15.5pt; font-weight: normal; text-decoration: underline; line-height: 6mm; margin: 0 0 7.8mm -1mm; }
table.patient { width: 178mm; margin-bottom: 7.2mm; }
table.patient td { border: 0.75pt solid #000; width: 89mm; height: 6.35mm; padding: 0 2mm; }
table.wide { margin-bottom: 6.6mm; }
table.test td { height: 5mm; }
table.test td.box { border: 0.75pt solid #000; padding: 0 0.8mm; }
table.test td.right { text-align: right; padding-right: 0.7mm; }
table.last td { height: 4.1mm; }
p { margin: 0; }
p.reason { margin-top: 7.4mm; line-height: 3.4mm; }
p.note { font-size: 7.3pt; line-height: 4.5mm; margin: 8.4mm 0 4.2mm 0; }
table.signers { margin-top: 3.6mm; }
table.signers td { width: 71.2mm; vertical-align: top; }
table.signers td.right { text-align: right; }
table.signers td.name { height: 7.8mm; }
img.signature { width: 13.2mm; vertical-align: top; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A cell with a label and its value
$cell = static fn(string $label, $value): string => '<td>' . $e($label) . ' : ' . $e($value) . '</td>';
// A row of labels, each with its value in a box. Each field is a label, its width
// in mm, a value and the box's width.
$boxes = static function (string $class, array $cells) use ($e): string {
    $row = '';
    foreach ($cells as $i => [$label, $labelWidth, $value, $boxWidth]) {
        $row .= '<td class="' . ($i === 0 ? 'left' : 'right') . '" style="width:' . $labelWidth . 'mm;">'
            . $e($label) . ' :</td><td class="box" style="width:' . $boxWidth . 'mm;">' . $e($value) . '</td>';
    }
    return '<table class="test ' . $class . '"><tr>' . $row . '</tr></table>';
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


$rows = [
    [
        $cell(_translate('Patient ART Code'), $patient['id']),
        $cell(_translate('Region'), $result['facility_state']),
    ],
    [
        $cell(_translate('Patient Name'), $patientName),
        '<td>' . $e(_translate('Age')) . ' : ' . $e(DateUtility::calculatePatientAge($result))
            . '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' . $e(_translate('Sex : '))
            . $e($words($result['patient_gender']) ?: _translate('Unreported')) . '</td>',
    ],
];
if (trim((string) $result['health_insurance_code']) !== '') {
    $rows[] = [$cell(_translate('Health Insurance Code'), $result['health_insurance_code']), '<td>&nbsp;</td>'];
}
array_push($rows, [
    $cell(_translate('Type of Sample'), _translate($result['sample_name'] ?? '')),
    $cell(_translate('Contact'), $result['patient_mobile_number']),
], [
    $cell(_translate('Date of Sample Collection'), $date($result['sample_collection_date'])),
    $cell(_translate('Collected By'), $result['facility_name']),
], [
    $cell(_translate('Name of Requester'), $result['request_clinician_name']),
    $cell(_translate('Contact of Requester'), $result['request_clinician_phone_number']),
], [
    $cell(_translate('Treatment center'), $result['facility_name']),
    $cell(_translate('ARV initiation date'), $result['treatment_initiated_date']),
]);
if ($result['result_modified'] === 'yes') {
    $rows[] = [
        $cell(_translate('Modified'), _translate('Yes')),
        $cell(_translate('Modification date'), $date($result['last_modified_datetime'])),
    ];
}
$html = '<h1>' . $e(_translate('HIV VIRAL LOAD RESULT SHEET')) . '</h1>'
    . '<h2>' . $e(_translate('Patient Information')) . '</h2><table class="patient">';
foreach ($rows as $cells) {
    $html .= '<tr>' . implode('', $cells) . '</tr>';
}
$html .= '</table>';

$html .= $boxes('wide', [
    [_translate('Sample Received Date'), 32, $date($result['sample_received_at_lab_datetime']), 53.6],
    [_translate('CV Number'), 35.3, $result['cv_number'], 53.6],
]);
$html .= $boxes('wide', [
    [_translate('Test Name'), 17.8, $result['instrument_machine_name'] ?? $result['vl_test_platform'], 89.1],
    [_translate('Test Date'), 17.6, $date($result['sample_tested_datetime']), 53.5],
]);
// A rejected sample has no result: its box stays empty, and the reason prints
// below. With no reason recorded, the line still says the sample is rejected.
$value = $rejected ? '' : VlResultDisplayUtility::copies($result['result'] ?? '');
$logValue = $rejected
    ? ''
    : VlResultDisplayUtility::log($result['result'] ?? '', $result['result_value_log'] ?? null);
$html .= $boxes('last', [
    [_translate('Result (copies/mL)'), 26.7, $value, 44.7],
    [_translate('Results (log)'), 21.1, $logValue, 18],
    [_translate('Tested By'), 22.9, $result['labName'], 44.6],
]);
if ($rejected) {
    $reason = trim((string) $result['rejection_reason_name']);
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason')) . ' : '
        . $e($reason === '' ? _translate('Rejected') : _translate($reason)) . '</p>';
}
$html .= '<p class="note">N.B : Le test Abbott 0.6ml a une limite inférieure de quantification de 40 copies/mL '
    . 'et une limite supérieure de quantification de 10.000.000 copies/mL.<br>'
    . 'Pour tout résultat entre ces limites, le nombre de copies par ml est signalé. Lorsque le virus est détecté '
    . 'au dessus ou en dessous des limites de<br>'
    . "quantification, ceci est signalé. Si le test est réussi et qu'aucun virus n'est détecté, le résultat est "
    . "signalé comme cible non détectée. Pour qu'une<br>"
    . "variation de la charge virale soit significative, il faut que la différence entre deux mesures soit d'au "
    . 'moins 0.5 Log10 soit une réduction ou une<br>'
    . "augmentation d'un facteur de 3 du nombre de copies/mL</p>";
// The sheet is dated the day after the test. A sample with no test date, such as
// a rejected one, has none.
$tested = $date($result['sample_tested_datetime']);
$html .= $boxes('comment', [
    [_translate('Comment, if applicable'), 35.6, $result['lab_tech_comments'], 106.9],
    [_translate('Date'), 17.5, $tested === '' ? '' : date('d-m-Y', strtotime($tested . ' +1 day')), 21.6],
]);

// Each signer, with their own signature below. One for both, when the same person did both
$signers = $samePerson || $reviewedBy . $approvedBy === ''
    ? [[_translate('Authorized and Validated by'), $reviewedBy, $reviewerId]]
    : [
        [_translate('Validated by'), $reviewedBy, $reviewerId],
        [_translate('Authorized by'), $approvedBy, $approverId],
    ];
$names = $signatures = '';
foreach ($signers as $i => [$title, $name, $userId]) {
    $side = $i === 0 ? 'left' : 'right';
    $mark = $name === '' ? '' : $signature($userId);
    $names .= '<td class="name ' . $side . '">' . $e($title) . ' : ' . $e($name) . '</td>';
    $signatures .= '<td class="' . $side . '">'
        . ($mark === '' ? '' : $e(_translate('Signature')) . ' : ' . $mark) . '</td>';
}
$html .= '<table class="signers"><tr>' . $names . '</tr><tr>' . $signatures . '</tr></table>';

// The lab's letterhead has the header and the footer of this sheet.
$document = new PrintDocument(
    body: $html,
    title: 'HIV Viral Load Result Sheet',
    css: $vlResultCss,
    marginTop: 55,
    marginRight: 12,
    marginLeft: 16,
    watermark: $draft ? _translate('DRAFT') : null,
    letterhead: ContainerRegistry::get(ResultPdfService::class)->getReportTemplate((string) $result['lab_id']),
);
$filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
$bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Could not write the result PDF');
}
$pages[] = $filename;
$page++;
