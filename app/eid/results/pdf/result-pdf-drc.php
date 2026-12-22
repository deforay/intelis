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

// This country's report is in French. The page is 180 mm wide between its
// margins, in three columns of 60 mm.
$eidResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 6pt 0 1.5pt; line-height: 10pt; vertical-align: top; text-align: left; }
table.fields { margin-bottom: 9pt; }
table.fields td { width: 60mm; }
td.label { font-weight: bold; }
div.line { border-bottom: 1.5pt solid #d3d3d3; margin: 0 0 9pt 0; }
table.result { margin: 32pt 0 34pt 0; background-color: #dbdbdb; }
table.result td { font-size: 13.5pt; height: 53pt; vertical-align: middle; padding: 0 6pt; }
p { margin: 0 0 9pt 1.5pt; }
table.signers { margin: 10pt 0 12pt 0; }
table.signers td { line-height: 13pt; padding: 3pt; border-bottom: 0.75pt solid #d3d3d3; }
table.signers td.label { font-size: 9.75pt; border-bottom: 0.75pt solid #808080; }
div.end { border-bottom: 1.5pt solid #d3d3d3; margin: 58pt 0 9pt 0; }
p.printed { font-size: 7.5pt; }
img.signature { width: 52.5pt; }
img.signatory { width: 30pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of three labels, and a row of their values below it
$fields = static function (array $cells) use ($e): string {
    $labels = $values = '';
    foreach ($cells as $label => $value) {
        $labels .= '<td class="label">' . $e($label) . '</td>';
        $values .= '<td>' . ($e($value) === '' ? '&nbsp;' : $e($value)) . '</td>';
    }
    $rest = str_repeat('<td></td>', 3 - count($cells));
    return '<table class="fields"><tr>' . $labels . $rest . '</tr><tr>' . $values . $rest . '</tr></table>';
};
$line = static fn(string $label, ?string $value): string
    => '<p><b>' . $e($label) . '&nbsp;&nbsp;:&nbsp;&nbsp;</b>' . $e($value) . '</p>';
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
};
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
if (($result['is_encrypted'] ?? '') === 'yes') {
    $childId = (string) $general->crypto('decrypt', $childId, (string) $general->getGlobalConfig('key'));
}
$sex = match (strtolower(trim((string) ($result['child_gender'] ?? '')))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => _translate(ucwords(str_replace('_', ' ', (string) $result['child_gender']))),
};

$html = $fields([
    'Échantillon id' => $result['sample_code'],
    'Date du prélèvement' => $dateAndTime($result['sample_collection_date']),
    'Code de l’enfant (Patient)' => $childId,
]);
$html .= $fields([
    'Âge' => EidService::ageAtCollection($result),
    'Sexe' => $sex,
    "Partenaire d'appui" => $result['i_partner_name'],
]);
$html .= '<div class="line"></div>';
$html .= $fields([
    'Code Clinique' => $result['facility_code'],
    'Province' => $result['facility_state'],
    'Zone de santé' => $result['facility_district'],
]);
$html .= $fields(['POINT DE COLLECTE' => $result['facility_name']]);
$html .= '<div class="line"></div>';
$html .= $fields([
    "Date de réception de l'échantillon" => $dateAndTime($result['sample_received_at_lab_datetime']),
    // A reprint keeps the date the result was first released.
    'Date de remise du résultat' => $dateAndTime(
        $result['result_printed_datetime'] ?? DateUtility::getCurrentDateTime()
    ),
    'Date de réalisation du test' => $dateAndTime($result['sample_tested_datetime']),
]);

$resultText = _translate(EidService::resultLabel($eidResults, $finalResult));
if ($rejected) {
    $resultText = $resultText === '' ? 'Rejeté' : $resultText . ' (Rejeté)';
}
$html .= '<table class="result"><tr><td>Résultat&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp;&nbsp;&nbsp;&nbsp;'
    . $e($resultText) . '</td></tr></table>';
$rejectionReason = trim((string) ($result['rejection_reason_name'] ?? ''));
if ($rejected && $rejectionReason !== '') {
    $html .= $line('Motif du rejet', _translate($rejectionReason));
}

// The approver, or else the one the instrument names
$approverId = $result['result_approved_by'];
$approvedBy = $result['approvedBy'];
if (empty($approvedBy)) {
    $approverId = $result['defaultApprovedBy'];
    $approvedBy = $usersService->getUserNameAndSignature($approverId)['user_name'];
}
// A lab that lists its signatories prints them in place of the approver.
$signatories = $db->rawQuery(
    "SELECT designation, name_of_signatory, signature FROM lab_report_signatories
        WHERE lab_id = ? AND test_types LIKE '%eid%' AND signatory_status = 'active'
        ORDER BY display_order + 0, signatory_id",
    [$result['lab_id']]
);
if ($signatories === []) {
    $file = $usersService->getSignerSignature($approverId);
    if ($file !== null && !empty($approvedBy)) {
        $html .= '<p>' . $image(
            UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $file,
            'signature'
        ) . '</p>';
    }
    $html .= $line('Approuvé par', $approvedBy);
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= $line('Commentaires du laboratoire', $result['lab_tech_comments']);
}
if ($signatories !== []) {
    $approvedOn = $dateAndTime($result['result_approved_datetime']);
    $html .= '<table class="signers"><tr><td class="label">AUTORISÉ PAR</td><td class="label">NOM</td>'
        . '<td class="label">SIGNATURE</td><td class="label">DATE &amp; HEURE</td></tr>';
    foreach ($signatories as $signatory) {
        $signature = $image(
            UPLOAD_PATH . "/labs/{$result['lab_id']}/signatures/{$signatory['signature']}",
            'signatory'
        );
        $html .= '<tr><td><b>' . $e($signatory['designation']) . '</b></td>'
            . '<td>' . $e($signatory['name_of_signatory']) . '</td>'
            . '<td>' . $signature . '</td><td>' . $e($approvedOn) . '</td></tr>';
    }
    $html .= '</table>';
}
$html .= '<div class="end"></div><p class="printed">Imprimé le : ' . $e($printDate)
    . '&nbsp;&nbsp;' . $e($printDateTime) . '</p>';

// The logo sits left of the ministry, the configured header text, the lab and the title.
$headerText = trim(strip_tags((string) ($arr['header'] ?? '')));
$heading = static fn(string $text, string $size, string $height): string
    => '<td style="width:130mm;text-align:center;font-size:' . $size . ';line-height:' . $height . ';">'
    . $e($text) . '</td>';
$headings = [$heading('MINISTERE DE LA SANTE PUBLIQUE', '14pt', '19pt')];
if ($headerText !== '') {
    $headings[] = $heading(mb_strtoupper($headerText, 'UTF-8'), '12pt', '19pt');
}
$headings[] = $heading(mb_strtoupper((string) ($result['labName'] ?? ''), 'UTF-8'), '9pt', '15pt');
$headings[] = $heading('DIAGNOSTIC PRÉCOCE DU NOURRISSON', '12pt', '20pt');
$rows = count($headings);
$headings[0] = '<td rowspan="' . $rows . '" style="width:25mm;padding:4mm 0 0 5mm;">'
    . ResultReportHeader::logo($result, $arr) . '</td>' . $headings[0]
    . '<td rowspan="' . $rows . '" style="width:25mm;"></td>';
$header = '<div style="height:3.5mm;"></div><table><tr>' . implode('</tr><tr>', $headings) . '</tr></table>'
    . '<div style="border-bottom:0.75pt solid #000;margin-top:1mm;"></div>';

$document = new PrintDocument(
    body: $html,
    header: $header,
    footer: '<div style="text-align:center;font-size:8pt;">Page ' . PrintDocument::PAGE_NUMBER . ' sur '
        . PrintDocument::PAGE_COUNT . '</div>',
    title: 'Diagnostic précoce du nourrisson',
    css: $eidResultCss,
    marginTop: $headerText === '' ? 34 : 41,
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
