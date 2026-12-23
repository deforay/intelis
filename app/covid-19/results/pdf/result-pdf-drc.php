<?php

// The DRC COVID-19 result, in French with English below. generate-result-pdf.php
// includes this file once per sample and prints the $document it makes. A lab's own
// lines come from the result-pdf-drc-<n>.php file it chose, in $labLines.
// A lab with no format chosen prints none of them.
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;

$labLines = ($labLines ?? []) + [
    'authority' => [],
    'lab' => $result['labName'],
    'department' => '',
    'referenceLab' => false,
    'city' => '',
    'chief' => 'Chef de laboratoire',
];

$covidResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; }
td { padding: 0; vertical-align: top; text-align: left; }
div.head { text-align: center; }
table.fields { width: 135mm; margin-top: 2mm; }
table.fields td { padding-bottom: 6pt; line-height: 9pt; }
table.fields td.label { width: 42mm; font-weight: bold; }
table.fields td.colon { width: 8mm; }
span.english { font-size: 6pt; font-weight: normal; }
table.result { width: 190mm; margin-top: 3mm; background-color: #ececec; }
table.result td { padding: 9pt 6pt; line-height: 11pt; width: 95mm; vertical-align: middle; }
table.result td.value { font-size: 11pt; font-weight: bold; }
p.reason { margin: 6pt 0 0 6pt; }
div.done { text-align: center; margin-top: 7mm; }
div.manager { text-align: center; margin-top: 7mm; font-size: 9pt; }
img.signature { width: 18.5mm; }
CSS;

// The first of these files under uploads/ that prints, or ''
$upload = static function (array $files, string $style) use ($image): string {
    foreach ($files as $file) {
        $tag = trim((string) $file) === '' ? '' : $image(UPLOAD_PATH . '/' . $file, $style);
        if ($tag !== '') {
            return $tag;
        }
    }
    return '';
};
$labFolder = 'facility-logo/' . $result['lab_id'] . '/';
$labLogo = empty($result['facilityLogo']) ? null : $labFolder . $result['facilityLogo'];
$countryLogo = empty($arr['logo']) ? null : 'logo/' . $arr['logo'];
$logo = $upload([$labLogo, $countryLogo], 'max-width:25mm;max-height:22mm;');

$line = static fn(string $text, string $style): string => trim($text) === ''
    ? '' : '<div style="' . $style . '">' . $e($text) . '</div>';
$titles = '<div style="font-size:12pt;font-weight:bold;">REPUBLIQUE DEMOCRATIQUE DU CONGO</div>'
    . '<div style="font-size:10pt;font-weight:bold;">' . ResultReportHeader::text($arr) . '</div>'
    . implode('', array_map(
        static fn(string $text): string => $line($text, 'font-size:10pt;font-weight:bold;'),
        $labLines['authority']
    ))
    . $line((string) $labLines['lab'], 'font-size:11pt;font-weight:bold;')
    . $line($labLines['department'], 'font-size:10pt;font-style:italic;color:#0000fa;')
    . ($labLines['referenceLab'] ? $line(
        'Laboratoire National de Référence pour la Grippe et les Virus Respiratoires',
        'font-size:9pt;text-decoration:underline;'
    ) : '')
    . $line(
        'RÉSULTATS DES LABORATOIRES DES ECHANTILLONS RESPIRATOIRES',
        'font-size:9pt;font-weight:bold;margin-top:2mm;'
    )
    . $line('TEST AU nCOV-19 PAR RT-PCR en temps réel', 'font-size:9.5pt;text-decoration:underline;');
$header = '<table style="width:190mm;"><tr>'
    . '<td style="width:26mm;">' . $logo . '</td>'
    . '<td style="width:138mm;text-align:center;">' . $titles . '</td>'
    . '<td style="width:26mm;text-align:right;">' . $logo . '</td>'
    . '</tr></table><div style="border-bottom:0.75pt solid #000;margin-top:2mm;"></div>';

// Behind the text: the lab's logo, faint, and its stamp when it has one
$place = static fn(string $tag, float $left, float $top, float $width): string => $tag === ''
    ? '' : '<div style="position:absolute;left:' . $left . 'mm;top:' . $top . 'mm;width:' . $width . 'mm;">'
        . $tag . '</div>';
$html = $place($upload(
    [empty($result['facilityLogo']) ? null : $labFolder . 'actual-' . $result['facilityLogo'], $countryLogo],
    'width:140mm;opacity:0.1;'
), 35, 85, 140);
$stamp = $upload([$labFolder . 'stamps/stamp-1.png'], 'width:45mm;opacity:0.6;');
$html .= $place($stamp, 30, 200, 45) . $place($stamp, 135, 200, 45);
if ($qrLink !== null) {
    $html .= $place(QrCodeImage::html($qrLink, 28), 165, 62, 28);
}

$html .= '<table class="fields">';
foreach (
    [
        ['Labid', 'Lab ID', $result['sample_code']],
        ['Province', 'Province/State', $result['patient_province']],
        ['Zone de santé', 'County/District', $result['patient_district']],
        ['Nom de Malade', 'Patient Name', trim($patient['surname'] . ' ' . $patient['name'])],
        ['Age', 'Age', $age === '' ? '' : $age . ' ans'],
        ['Sexe', 'Sex', str_replace('_', ' ', (string) $result['patient_gender'])],
        ['Adresse', 'Address', $result['patient_address']],
        ['Commune', 'Patient District', $result['patient_zone']],
        ['Téléphone', 'Phone Number', $result['patient_phone_number']],
        ['Structure Sanitaire', 'Facility Name', $result['facility_name']],
        ['Date de Prélèvement', 'Sample Collection Date', $dateAndTime($result['sample_collection_date'])],
        ['Date de Réception', 'Sample Received Date', $dateAndTime($result['sample_received_at_lab_datetime'])],
    ] as [$french, $english, $value]
) {
    $html .= '<tr><td class="label">' . $french . '<br><span class="english">(' . $english . ')</span></td>'
        . '<td class="colon">:</td><td>' . $e($value) . '</td></tr>';
}
$html .= '</table>';
$html .= '<table class="result"><tr><td class="value">Résultats SARS-CoV-2 : '
    . ($rejected ? 'Rejeté' : $e($resultText))
    . '<br><span class="english">(' . ($rejected ? 'Result: Rejected' : 'Result') . ')</span></td>'
    . '<td><b>Date de Sortie Résultats :</b> ' . $e($releasedOn)
    . '<br><span class="english">(Result Returned On)</span></td></tr></table>';
if ($rejected && trim((string) $result['rejection_reason_name']) !== '') {
    $html .= '<p class="reason"><b>Motif de rejet :</b> ' . $e($result['rejection_reason_name'])
        . '<br><span class="english">(Rejection Reason)</span></p>';
}
if (!$rejected && trim((string) $result['other_diseases']) !== '') {
    $html .= '<p class="reason"><b>Autres maladies :</b> ' . $e($result['other_diseases'])
        . '<br><span class="english">(Other Diseases)</span></p>';
}

$city = $labLines['city'];
$html .= '<div class="done"><b>' . ($city === '' ? 'Fait le' : 'Fait à ' . $e($city) . ', le') . ' :</b> '
    . $e($date($result['result_approved_datetime'])) . '<br><span class="english">('
    . ($city === '' ? 'Done on' : 'Done in ' . $e($city) . ', on') . ')</span></div>';

// The sample's lab manager, or else the lab's contact person
$managerId = $result['lab_manager'];
if (empty($managerId) && !empty($result['lab_id'])) {
    $lab = ContainerRegistry::get(FacilitiesService::class)->getFacilityById($result['lab_id']);
    $managerId = $lab['contact_person'] ?? null;
}
$manager = empty($managerId) ? null : $usersService->getUserByID($managerId, ['user_name']);
$html .= '<div class="manager">' . $signature($manager ? $managerId : null)
    . '<div><b>' . $e($manager['user_name'] ?? '') . '</b></div>' . $e($labLines['chief'])
    . '<br><span class="english">(Lab Manager)</span></div>';

$longDate = new IntlDateFormatter(
    'fr_FR',
    IntlDateFormatter::LONG,
    IntlDateFormatter::NONE,
    $_SESSION['APP_TIMEZONE'] ?? date_default_timezone_get(),
    IntlDateFormatter::GREGORIAN,
    'EEEE dd MMMM y'
);
$document = new PrintDocument(
    body: $html,
    header: $header,
    footer: '<table style="width:190mm;border-top:0.75pt solid #000;font-size:7pt;font-style:italic;"><tr>'
        . '<td style="width:95mm;padding-top:1mm;">' . $e($longDate->format(strtotime($currentDateTime)))
        . $e($generatedAtLab) . '</td>'
        . '<td style="width:95mm;padding-top:1mm;text-align:right;">' . $e($labLines['department']) . '</td>'
        . '</tr></table>',
    title: 'Covid-19 Rapport du patient',
    css: $covidResultCss,
    marginTop: 45,
    marginRight: 10,
    marginLeft: 10,
    marginFooter: 7.6,
    watermark: $draft ? _translate('DRAFT') : null,
);
// The next sample may be from another lab
unset($labLines);
