<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\LogoReportHeader;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected. "0" is a result.
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if ((string) ($result['result'] ?? '') === '' && !$rejected) {
    return;
}

// The page is 180 mm wide between its margins: three 60 mm columns, or four of 45 mm.
$vlResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; }
table.fields { width: 180mm; margin-bottom: 9pt; }
table.fields td { padding: 0 1.5pt; line-height: 9.6pt; vertical-align: top; text-align: left; }
table.fields td.label { font-weight: bold; }
table.columns-3 td { width: 60mm; }
table.columns-4 td { width: 45mm; }
hr { color: #d3d3d3; height: 1.5pt; margin: 3pt 0 9pt 0; }
table.result { width: 180mm; margin: 44pt 0 24pt 0; }
table.result td { font-size: 9pt; font-weight: bold; padding: 8pt 6pt; vertical-align: middle; }
table.result td.value { background-color: #dbdbdb; }
table.result td.smiley { width: 45mm; padding: 0 12pt; }
img.smiley { width: 37.5pt; }
p { margin: 0 0 9pt 1.5pt; line-height: 9.6pt; }
p.message { font-size: 11.25pt; line-height: 13pt; margin-bottom: 24pt; }
img.signature { width: 52.5pt; }
table.previous { width: 180mm; }
table.previous td { padding: 0 1.5pt; line-height: 9.6pt; vertical-align: top; }
table.previous td.heading { font-weight: bold; padding-bottom: 7.5pt; }
table.previous td.last { height: 27mm; }
table.previous td.qr { width: 45mm; padding: 0; }
hr.end { margin: 19pt 0 3pt 0; }
table.key { width: 180mm; font-size: 7.5pt; }
table.key td { padding-left: 3pt; line-height: 9.6pt; }
table.key td.meaning { width: 108mm; }
img.key { width: 7.5pt; height: 7.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of labels over a row of their values. Empty cells fill a short row, so
// its columns keep their widths. Each label comes translated, so the
// catalogue's extractor finds it.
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
// A bold label and its value on one line.
$line = static fn(string $label, $value): string => '<b>' . $e($label) . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>' . $e($value);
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

$patient = [
    'id' => (string) ($result['patient_art_no'] ?? ''),
    'first' => (string) ($result['patient_first_name'] ?? ''),
    'last' => (string) ($result['patient_last_name'] ?? ''),
];
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patient = array_map(
        static fn(string $value): string => (string) $general->crypto('decrypt', $value, $key),
        $patient
    );
}
$mobile = $result['patient_mobile_number'] ?? '';
$age = DateUtility::patientAgeAtCollection($result);
$sex = match (strtolower(trim((string) ($result['patient_gender'] ?? '')))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => _translate(ucwords(str_replace('_', ' ', (string) $result['patient_gender']))),
};

$html = $fields([
    _translate('SAMPLE ID') => $result['sample_code'],
    _translate('SAMPLE COLLECTION DATE') => $dateAndTime($result['sample_collection_date'] ?? null),
    _translate('ART (TRACNET) NO.') => $patient['id'],
]);
$html .= match ($arr['patient_name_pdf'] ?? '') {
    'fullname' => $fields([
        _translate('PATIENT NAME') => trim($patient['first'] . ' ' . $patient['last']),
        _translate('MOBILE NO.') => $mobile,
        _translate('AGE') => $age,
    ]) . $fields([_translate('SEX') => $sex]),
    'hidename' => $fields([
        _translate('MOBILE NO.') => $mobile,
        _translate('AGE') => $age,
        _translate('SEX') => $sex,
    ]),
    default => $fields([
        _translate('PATIENT FIRST NAME') => $patient['first'],
        _translate('MOBILE NO.') => $mobile,
    ]) . $fields([_translate('AGE') => $age, _translate('SEX') => $sex]),
};
$html .= '<hr>';
$html .= $fields([
    _translate('CLINIC/HEALTH CENTER CODE') => $result['facility_code'] ?? '',
    _translate('Province/State') => $result['facility_state'] ?? '',
    _translate('District/County') => $result['facility_district'] ?? '',
]);
$html .= $fields([
    _translate('CLINIC/HEALTH CENTER NAME') => $result['facility_name'] ?? '',
    _translate('CLINICIAN NAME') => $result['request_clinician_name'] ?? '',
]);
$html .= '<hr>';
$html .= $fields([
    _translate('SAMPLE RECEIPT DATE') => $dateAndTime($result['sample_received_at_lab_datetime'] ?? null),
    _translate('SAMPLE TEST DATE') => $dateAndTime($result['sample_tested_datetime'] ?? null),
    _translate('SPECIMEN TYPE') => $result['sample_name'] ?? '',
    _translate('PLATFORM') => $result['instrument_machine_name'] ?? $result['vl_test_platform'] ?? '',
], 4);

// A rejected sample has no result. Say so, and why.
if ($rejected) {
    $reason = (string) ($result['rejection_reason_name'] ?? '');
    $resultText = _translate('Rejected') . ($reason === '' ? '' : " ($reason)");
    $smiley = 'cross.png';
    $message = '';
} else {
    $resultText = VlResultDisplayUtility::copies($result['result'] ?? '');
    // The message each country writes for a suppressed result, and for one that is not
    [$smiley, $message] = match ($result['vl_result_category'] ?? '') {
        'suppressed' => ['smiley_smile.png', (string) ($arr['l_vl_msg'] ?? '')],
        'not suppressed' => ['smiley_frown.png', (string) ($arr['h_vl_msg'] ?? '')],
        default => [null, ''],
    };
}
$smileyImage = $smiley === null || trim((string) ($arr['show_smiley'] ?? '')) === 'no'
    ? ''
    : $image('/assets/img/' . $smiley, 'smiley');
$html .= '<table class="result"><tr><td class="value">' . $e(_translate('VIRAL LOAD RESULT (copies/mL)'))
    . '&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;' . $e($resultText) . '</td>'
    . '<td class="smiley">' . $smileyImage . '</td></tr></table>';
if (trim($message) !== '') {
    $html .= '<p class="message">' . nl2br($e(trim($message))) . '</p>';
}

// The previous test. The API saves it in fields of its own. The request form saves
// it under the reasons for testing. The form can fill in every reason, and the user
// sees and corrects only the chosen one, so that one counts first. Then the latest.
$previousDate = $date($result['last_viral_load_date'] ?? null);
$previousResult = trim((string) ($result['last_viral_load_result'] ?? ''));
if ($previousDate === '' && $previousResult === '') {
    $chosen = strtolower(trim((string) ($result['test_reason_name'] ?? '')));
    $previousTests = [];
    $fieldsByReason = ['routine' => 'routine', 'failure' => 'failure_ac', 'suspect' => 'failure', 'recency' => 'recency'];
    foreach ($fieldsByReason as $reason => $field) {
        $testedOn = $date($result["last_vl_date_$field"] ?? null);
        $value = trim((string) ($result["last_vl_result_$field"] ?? ''));
        if ($testedOn !== '' || $value !== '') {
            $order = [$reason === $chosen, $testedOn === '' ? '' : $result["last_vl_date_$field"]];
            $previousTests[] = [$order, $testedOn, $value];
        }
    }
    if ($previousTests !== []) {
        [, $previousDate, $previousResult] = max($previousTests);
    }
}
if ($previousResult === 'tnd') {
    $previousResult = _translate('Target Not Detected');
}

// The approver, or else the one the instrument names. A signature is the
// signer's own: see getSignerSignature().
[$approverId, $approvedBy] = $usersService->getResultSigner(
    $result['result_approved_by'],
    $result['approvedBy'],
    $result['defaultApprovedBy'],
    $result['result_approved_datetime']
);
$signatureFile = $usersService->getSignerSignature($approverId);
if ($signatureFile !== null) {
    $html .= $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $signatureFile,
        'signature'
    );
}
$html .= '<p>' . $line(_translate('APPROVED BY'), $approvedBy) . '</p>';
if (trim((string) ($result['lab_tech_comments'] ?? '')) !== '') {
    $html .= '<p>' . $line(_translate('LAB COMMENTS'), $result['lab_tech_comments']) . '</p>';
}
$html .= '<hr>';
// The QR code has the space beside the previous results, so no text can reach it.
// A sample with no unique ID has no view link, and prints without a QR code.
$qrLink = ($arr['vl_report_qr_code'] ?? '') === 'yes'
    ? $general->getResultViewLink('vl', $result['unique_id'])
    : null;
$qrCode = $qrLink === null ? '' : QrCodeImage::html($qrLink, 30);
$html .= '<table class="previous">'
    . '<tr><td class="heading">' . $e(_translate('PREVIOUS RESULTS')) . '</td>'
    . '<td class="qr" rowspan="3">' . $qrCode . '</td></tr>'
    . '<tr><td>' . $line(_translate('Date of Last VL Test'), $previousDate) . '</td></tr>'
    . '<tr><td class="last">'
    . $line(_translate('Result of previous viral load(copies/mL)'), $previousResult)
    . '</td></tr></table>';

// What each face means, by the limit the country sets
$limit = $vlService->getSuppressionLimit() . ' ' . _translate('copies/mL') . ': ';
$generatedAtTestingLab = $general->isLISInstance() && $result['data_sync'] == 0
    ? _translate('Report generated at Testing Lab')
    : '';
$html .= '<hr class="end"><table class="key">'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_smile.png', 'key') . ' '
    . $e(_translate('VL') . ' < ' . $limit . _translate('Continue on current regimen')) . '</td>'
    . '<td>' . $e(_translate('Printed on')) . ' : ' . $e($printDate) . '</td></tr>'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . _translate('Clinical and counselling action required')) . '</td>'
    . '<td>' . $e($generatedAtTestingLab) . '</td></tr></table>';

$labLogo = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $result['lab_id']
    . DIRECTORY_SEPARATOR . $result['facilityLogo'];
$document = new PrintDocument(
    body: $html,
    header: LogoReportHeader::html(
        MiscUtility::isImageValid($labLogo) ? $result['facilityLogo'] : $arr['logo'],
        $arr['header'],
        $result['labName'],
        (string) $result['lab_id'],
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . 'drc-logo.png'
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
