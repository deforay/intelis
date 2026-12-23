<?php

// The COVID-19 result for every country without a form of its own, and for a lab
// whose chosen format no longer exists. generate-result-pdf.php includes this file
// once per sample and prints the $document it makes.
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\Pdf\QrCodeImage;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Services\ResultPdfService;
use App\Utilities\MiscUtility;

use const COUNTRY\CAMEROON;

// The page is 180 mm wide between its margins: four columns of 45 mm.
$covidResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 180mm; }
td { padding: 0 1.5pt; vertical-align: top; text-align: left; }
td.label { font-size: 7pt; font-weight: bold; padding-top: 5pt; }
td.value { line-height: 11pt; }
div.line { border-bottom: 0.75pt solid #d3d3d3; margin: 6pt 0 2pt 0; }
table.tests { margin-top: 8pt; }
table.tests th { font-size: 7.5pt; background-color: #ececec; }
table.tests th, table.tests td { border: 0.5pt solid #999; padding: 4pt; text-align: center; }
table.result { margin: 10pt 0 4pt 0; background-color: #dbdbdb; }
table.result td { font-size: 14pt; padding: 14pt 10pt; vertical-align: middle; }
table.result td.smiley { width: 40mm; text-align: center; }
img.smiley { width: 32pt; }
p.reason { font-size: 9pt; font-weight: bold; margin: 5pt 0; }
p.comments { margin: 6pt 1.5pt 0 1.5pt; }
table.signers { margin-top: 8pt; page-break-inside: avoid; }
table.signers td { width: 60mm; }
table.signers td.value { height: 16mm; }
img.signature { max-width: 60pt; max-height: 45pt; }
CSS;

// A block of fields, four in a row. Each is a label and a value. An optional
// field, marked with a third value, prints only when it has a value.
$fields = static function (array $cells) use ($e): string {
    $cells = array_values(array_filter(
        $cells,
        static fn(array $cell): bool => empty($cell[2]) || trim((string) $cell[1]) !== ''
    ));
    $rows = '';
    foreach (array_chunk($cells, 4) as $row) {
        $labels = $values = '';
        foreach (array_pad($row, 4, ['', '']) as $cell) {
            $value = $e($cell[1]);
            $labels .= '<td class="label" style="width:45mm;">' . $e(mb_strtoupper($cell[0], 'UTF-8')) . '</td>';
            $values .= '<td class="value" style="width:45mm;">' . (trim($value) === '' ? '&nbsp;' : $value) . '</td>';
        }
        $rows .= '<tr>' . $labels . '</tr><tr>' . $values . '</tr>';
    }
    return '<table>' . $rows . '</table>';
};

// What the lab set for its own reports. A setting it never saved keeps the default.
$labSettings = json_decode((string) $result['vl_facility_attributes'], true) ?: [];
$topMargin = is_numeric($labSettings['report_top_margin'] ?? null) ? (float) $labSettings['report_top_margin'] : 14.0;

$birthDate = $date($result['patient_dob']);
$html = $fields([
    [_translate('Patient Name'), trim($patient['name'] . ' ' . $patient['surname'])],
    [_translate('Patient ID'), $patient['id']],
    [_translate('Birth Date/Age'), implode(' / ', array_filter([$birthDate, $age], 'strlen'))],
    [_translate('Sex'), trim((string) $result['patient_gender']) === '' ? _translate('Unreported')
        : _translate(ucwords(str_replace('_', ' ', (string) $result['patient_gender'])))],
    [_translate('Nationality'), $result['nationality'], true],
    [_translate('Passport # / NIN'), $result['patient_passport_number'], true],
    [_translate('Phone'), $result['patient_phone_number'], true],
    [_translate('Physical Address'), $result['patient_address'], true],
    [_translate('Health Facility'), $result['facility_name']],
    [_translate('Health Facility Code'), $result['facility_code'], true],
    [_translate('Province/State'), $result['facility_state']],
    [_translate('District/County'), $result['facility_district']],
]);
$labContact = [
    [_translate('Lab Phone'), $result['labPhone'], true],
    [_translate('Lab Email'), $result['labEmail'], true],
    [_translate('Lab Address'), $result['labAddress'], true],
    [_translate('Lab Province/State'), $result['labState'], true],
    [_translate('Lab District/County'), $result['labCounty'], true],
];
if (trim(implode('', array_column($labContact, 1))) !== '') {
    $html .= '<div class="line"></div>' . $fields($labContact);
}
$lastTest = $covid19TestInfo === [] ? [] : end($covid19TestInfo);
$html .= '<div class="line"></div>' . $fields([
    [_translate('Sample ID'), $result['sample_code']],
    [_translate('Sample Collection Date'), $dateAndTime($result['sample_collection_date'])],
    [_translate('Sample Receipt Date'), $dateAndTime($result['sample_received_at_lab_datetime'])],
    [_translate('Sample Test Date'), $dateAndTime($result['sample_tested_datetime'])],
    [_translate('Result Release Date'), $releasedOn],
    [_translate('Sample Type'), _translate($result['sample_name'] ?? ''), true],
    [_translate('Test Method'), $lastTest['test_name'] ?? '', true],
    [_translate('Test Platform'), ($result['instrument_machine_name'] ?? '')
        ?: ($result['covid19_test_platform'] ?? '') ?: ($lastTest['testing_platform'] ?? ''), true],
    [_translate('Reason for Testing'), _translate($result['reasonForTesting'] ?? ''), true],
]) . '<div class="line"></div>';

if (!$rejected && $covid19TestInfo !== [] && ($arr['covid19_tests_table_in_results_pdf'] ?? '') === 'yes') {
    $html .= '<table class="tests"><tr><th style="width:10%;">' . $e(_translate('Test No.')) . '</th>'
        . '<th style="width:35%;">' . $e(_translate('Name of the Testkit (or) Test Method used')) . '</th>'
        . '<th style="width:20%;">' . $e(_translate('Test Platform')) . '</th>'
        . '<th style="width:20%;">' . $e(_translate('Date of Testing')) . '</th>'
        . '<th style="width:15%;">' . $e(_translate('Test Result')) . '</th></tr>';
    foreach (array_values($covid19TestInfo) as $index => $test) {
        $html .= '<tr><td>' . ($index + 1) . '</td><td>' . $e($test['test_name']) . '</td>'
            . '<td>' . $e($test['testing_platform']) . '</td>'
            . '<td>' . $e($date($test['sample_tested_datetime'])) . '</td>'
            . '<td>' . $e(_translate($covid19Results[$test['result']] ?? (string) $test['result'])) . '</td></tr>';
    }
    $html .= '</table>';
}

$face = match (true) {
    trim((string) ($arr['show_smiley'] ?? '')) === 'no' => null,
    $rejected => 'cross.png',
    $result['result'] === 'negative' => 'smiley_smile.png',
    default => null,
};
$html .= '<table class="result"><tr><td>' . $e(_translate('Result')) . ' &nbsp;:&nbsp; <b>'
    . $e($rejected ? _translate('Rejected') : _translate($resultText)) . '</b></td><td class="smiley">'
    . ($face === null ? '' : str_replace('<img ', '<img class="smiley" ', $image('/assets/img/' . $face, '')))
    . '</td></tr></table>';
if ($rejected && trim((string) $result['rejection_reason_name']) !== '') {
    $html .= '<p class="reason">' . $e(_translate('Rejection Reason')) . ' : '
        . $e(_translate($result['rejection_reason_name'])) . '</p>';
}
if (!$rejected && trim((string) $result['other_diseases']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Other Diseases')) . ' :</b> '
        . $e(_translate($result['other_diseases'])) . '</p>';
}
if ($result['result_modified'] === 'yes') {
    $change = MiscUtility::latestResultChangeReason($result['reason_for_changing'] ?? null);
    $previous = (string) ($change['previousResult'] ?? '');
    $html .= $fields([
        [_translate('Was the result modified?'), _translate('Yes')],
        [_translate('Result Modification Date'), $date($change['dtime'] ?? null), true],
        [_translate('Previous Result'), _translate($covid19Results[$previous] ?? $previous), true],
    ]);
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= '<p class="comments"><b>' . $e(_translate('Lab Comments')) . ' :</b> '
        . $e($result['lab_tech_comments']) . '</p>';
}

// The lab's own list of signatories, or else who tested and who approved. A lab may print neither.
$signers = [];
$showSigners = ($labSettings['display_signature_table'] ?? 'yes') === 'yes';
if ($showSigners && $signResults !== []) {
    foreach ($signResults as $signatory) {
        $signers[] = [
            $signatory['designation'],
            $signatory['name_of_signatory'],
            $image(
                UPLOAD_PATH . '/labs/' . $signatory['lab_id'] . '/signatures/' . $signatory['signature'],
                'max-width:60pt;max-height:45pt;'
            ),
            $dateAndTime($currentDateTime),
        ];
    }
} elseif ($showSigners) {
    $tester = empty($result['tested_by']) ? null : $usersService->getUserByID($result['tested_by'], ['user_name']);
    if ($tester) {
        $signers[] = [
            _translate('Tested By'),
            $tester['user_name'],
            $signature($result['tested_by']),
            $date($result['sample_tested_datetime']),
        ];
    }
    if (trim((string) $result['approvedBy']) !== '') {
        $signers[] = [
            _translate('Approved By'),
            $result['approvedBy'],
            $signature($result['result_approved_by']),
            $date($result['result_approved_datetime']),
        ];
    }
}
if ($signers !== []) {
    $html .= '<div class="line"></div>';
    foreach ($signers as [$role, $name, $signatureImage, $signedOn]) {
        $html .= '<table class="signers"><tr><td class="label">' . $e(mb_strtoupper((string) $role, 'UTF-8')) . '</td>'
            . '<td class="label">' . $e(mb_strtoupper(_translate('Signature'), 'UTF-8')) . '</td>'
            . '<td class="label">' . $e(mb_strtoupper(_translate('Date'), 'UTF-8')) . '</td></tr>'
            . '<tr><td class="value">' . $e($name) . '</td><td class="value">' . $signatureImage . '</td>'
            . '<td class="value">' . $e($signedOn) . '</td></tr></table>';
    }
}

// Cameroon numbers each reprint.
$copy = $pdfPrintCount > 1 && $countryFormId === CAMEROON
    ? ' (' . _translate('Duplicata: ') . $pdfPrintCount . ')' : '';
$html .= '<div class="line"></div><div>' . $e(_translate('Printed on')) . ' : '
    . $e($printDate . ' ' . $printDateTime . $generatedAtLab . $copy) . '</div>';
if ($qrLink !== null) {
    $html .= '<div style="text-align:right;margin-top:2mm;">' . QrCodeImage::html($qrLink, 25) . '</div>';
}

// The lab's own letterhead takes the header's place.
$letterhead = ContainerRegistry::get(ResultPdfService::class)->getReportTemplate((string) $result['lab_id']);
$showPageNumber = ($labSettings['display_page_number_in_footer'] ?? 'yes') === 'yes';
$document = new PrintDocument(
    body: $html,
    header: $letterhead !== null
        ? '' : ResultReportHeader::html($result, $arr, _translate('COVID-19 Test - Patient Report')),
    footer: $showPageNumber ? '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>' : '',
    title: 'Covid-19 Patient Report',
    css: $covidResultCss,
    marginTop: 27 + $topMargin,
    marginFooter: 7.6,
    watermark: $draft ? _translate('DRAFT') : null,
    letterhead: $letterhead,
);
