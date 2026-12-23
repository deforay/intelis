<?php

// This file is included in /vl/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\CountrySpecificHelpers\DrcReportHeader;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\VlResultDisplayUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected. "0" is a result.
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;
if ((string) ($result['result'] ?? '') === '' && !$rejected) {
    return;
}

// This country's report is in French. The page is 180 mm wide between its
// margins: three 60 mm columns, or four of 45 mm.
$vlResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 1.5pt; line-height: 9.6pt; vertical-align: top; text-align: left; }
td.label { font-weight: bold; }
table.fields { margin-bottom: 9pt; }
table.columns-3 td { width: 60mm; }
table.columns-4 td { width: 45mm; }
div.line { border-bottom: 1.5pt solid #d3d3d3; margin: 0 0 9pt 0; padding-top: 2pt; }
div.space { height: 9pt; }
table.result { margin: 22pt 0 18pt 0; background-color: #dbdbdb; }
table.result td { font-size: 9pt; font-weight: bold; line-height: 19.5pt; padding: 0; }
table.result tr.first td { padding-top: 6pt; }
table.result tr.last td { padding-bottom: 6pt; }
table.result tr.only td { height: 51pt; vertical-align: middle; }
table.result td.name { width: 38mm; padding-left: 6pt; }
table.result td.colon { width: 4mm; }
table.result td.smiley { width: 45mm; padding: 6pt 0; text-align: center; vertical-align: middle; }
img.smiley { width: 37.5pt; }
p { margin: 0 0 9pt 1.5pt; line-height: 9.6pt; }
p.message { font-size: 11.25pt; line-height: 13pt; margin-bottom: 24pt; }
p.heading { font-weight: bold; margin-bottom: 7.5pt; }
p.previous { margin-bottom: 0; }
img.signature { width: 75pt; }
div.end { border-bottom: 1.5pt solid #d3d3d3; margin: 66pt 0 7pt 0; }
div.short { margin-top: 64pt; }
table.key { font-size: 7.5pt; }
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
$line = static fn(string $label, $value, string $class = ''): string => '<p class="' . $class . '"><b>' . $e($label)
    . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>' . $e($value) . '</p>';
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '', true) ?: '';

$patientId = (string) ($result['patient_art_no'] ?? '');
if (($result['is_encrypted'] ?? '') === 'yes') {
    $patientId = (string) $general->crypto('decrypt', $patientId, (string) $general->getGlobalConfig('key'));
}
$sex = match (strtolower(trim((string) ($result['patient_gender'] ?? '')))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => _translate(ucwords(str_replace('_', ' ', (string) $result['patient_gender']))),
};

$html = $fields([
    'Échantillon id' => $result['sample_code'],
    'Date du prélèvement' => $dateAndTime($result['sample_collection_date'] ?? null),
    'Code du patient' => $patientId,
]);
$html .= $fields([
    'Âge' => DateUtility::patientAgeAtCollection($result),
    'Sexe' => $sex,
    "Partenaire d'appui" => $result['i_partner_name'] ?? '',
]);
$html .= '<div class="line"></div>';
$html .= $fields([
    'Code Clinique' => $result['facility_code'] ?? '',
    'Province' => $result['facility_state'] ?? '',
    'Zone de santé' => $result['facility_district'] ?? '',
]);
$html .= $fields([
    'POINT DE COLLECTE' => $result['facility_name'] ?? '',
    'Nom clinicien' => $result['request_clinician_name'] ?? '',
]);
$html .= '<div class="line"></div>';
$html .= $fields([
    "Date de réception de l'échantillon" => $dateAndTime($result['sample_received_at_lab_datetime'] ?? null),
    // A reprint keeps the date the result was first released.
    'Date de remise du résultat' => $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ),
    "Type d'échantillon" => $result['sample_name'] ?? '',
    'Technique utilisée' => $result['instrument_machine_name'] ?? $result['vl_test_platform'] ?? '',
], 4);
$html .= '<div class="space"></div>';
$html .= $fields([
    'Date de réalisation de la charge virale' => $dateAndTime($result['sample_tested_datetime'] ?? null),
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
$logValue = $rejected ? '' : VlResultDisplayUtility::log($result['result'] ?? '', $result['result_value_log'] ?? null);
// One line in the middle of the box, or the result above its log
$rows = ['Résultat(copies/mL)' => $resultText];
if ($logValue !== '') {
    $rows[_translate('Log Value')] = $logValue;
}
$smileyCell = '<td class="smiley" rowspan="' . count($rows) . '">' . $smileyImage . '</td>';
$classes = count($rows) === 1 ? ['only'] : ['first', 'last'];
$html .= '<table class="result">';
foreach ($rows as $label => $value) {
    $html .= '<tr class="' . array_shift($classes) . '"><td class="name">' . $e($label) . '</td>'
        . '<td class="colon">:</td><td>' . $e($value) . '</td>' . $smileyCell . '</tr>';
    $smileyCell = '';
}
$html .= '</table>';
if (trim($message) !== '') {
    $html .= '<p class="message">' . nl2br($e(trim($message))) . '</p>';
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
if ($signatureFile !== null) {
    $html .= $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $signatureFile,
        'signature'
    );
}
$html .= $line('Approuvé par', $approvedBy);

$lastDate = $date($result['last_viral_load_date'] ?? null);
$lastResult = trim((string) ($result['last_viral_load_result'] ?? ''));
$hasPrevious = $lastDate !== '' || $lastResult !== '';
if ($hasPrevious) {
    $html .= '<div class="line"></div><p class="heading">Résultats précédents</p>'
        . $line('Date dernière charge virale (demande)', $lastDate, 'previous')
        . $line('Résultat dernière charge virale(copies/mL)', $lastResult, 'previous');
}

// What each face means, by the limit the country sets
$limit = $vlService->getSuppressionLimit() . ' copies/mL: ';
$html .= '<div class="end' . ($hasPrevious ? '' : ' short') . '"></div><table class="key">'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_smile.png', 'key') . ' '
    . $e(_translate('VL') . ' < ' . $limit . 'Continuer le régime de traitement actuel') . '</td>'
    . '<td>Imprimé le : ' . $e($printDate) . '</td></tr>'
    . '<tr><td class="meaning">' . $image('/assets/img/smiley_frown.png', 'key') . ' '
    . $e(_translate('VL') . ' >= ' . $limit . 'Action clinique et counseling nécessaire, '
        . 'Différence significative entre 2 mesures : <= à 0,5 log copies/mL') . '</td><td></td></tr></table>';

$document = new PrintDocument(
    body: $html,
    header: DrcReportHeader::html(
        $result,
        $arr,
        'RESULTATS CHARGE VIRALE',
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . 'drc-logo.png'
    ),
    footer: '<div style="text-align:center;font-size:8pt;">Page ' . PrintDocument::PAGE_NUMBER . ' sur '
        . PrintDocument::PAGE_COUNT . '</div>',
    title: 'PROGRAMME NATIONAL DE LUTTE CONTRE LE SIDA ET IST',
    css: $vlResultCss,
    marginTop: DrcReportHeader::height($arr),
    marginFooter: 7.6,
);
$filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
$bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Could not write the result PDF');
}
$pages[] = $filename;
$page++;
