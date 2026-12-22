<?php

// This file is included in /tb/results/generate-result-pdf.php, once per sample.
use App\Helpers\Pdf\BarcodeImage;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$finalResult = trim((string) $result['result']);
if ($finalResult === '' && ($result['result_status'] ?? null) != REJECTED) {
    return;
}
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;

// The page is 190 mm wide between its margins. A table's columns are 38, 57, 38
// and 57 mm: a label, its value, a label and its value.
$tbResultCss = <<<'CSS'
body { font-size: 9pt; }
table { border-collapse: collapse; width: 190mm; }
td { padding: 2.25pt; line-height: 12.75pt; vertical-align: top; text-align: left; }
td.label { width: 38mm; }
td.value { width: 57mm; }
td.section { font-size: 7.5pt; font-weight: bold; line-height: 9.4pt; background-color: #c0c0c0; }
table.sample { margin-top: 3pt; }
table.sample td.code { width: 95mm; font-size: 9.75pt; font-weight: bold; }
table.sample td.barcode { width: 95mm; text-align: right; }
p.title { font-size: 10.5pt; font-weight: bold; text-align: center; text-decoration: underline; margin: 11pt 0 24pt 0; }
table.test { margin-top: 21pt; page-break-inside: avoid; }
table.test td, table.final td { border: 0.75pt solid #000; }
table.final { margin-top: 21pt; page-break-inside: avoid; }
table.final td.result { font-size: 9.75pt; font-weight: bold; background-color: #c0c0c0; }
p.contact { font-size: 8.25pt; font-weight: bold; margin: 21pt 0 0 0; }
table.end { page-break-inside: avoid; }
table.end td { font-size: 8.25pt; padding: 0; }
table.end td.legend { border-top: 0.75pt solid #67b3ff; text-align: justify; }
p.signature { text-align: center; line-height: 12.75pt; margin: 3pt 0 0 0; }
img.signature { width: 37.5pt; }
CSS;

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
// A row of two labels, each with its value. Each label comes translated, so the
// catalogue's extractor finds it.
$fields = static function (array $cells) use ($e): string {
    $row = '';
    foreach ($cells as $label => $value) {
        $row .= '<td class="label">' . $e($label) . '</td><td class="value">' . $e($value) . '</td>';
    }
    return '<tr>' . $row . '</tr>';
};
$section = static fn(string $title): string => '<tr><td class="section" colspan="4">' . $e($title) . '</td></tr>';
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $class) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img class="' . $class . '" src="' . $e($file) . '" alt="">';
};
$date = static fn(?string $value): string => DateUtility::humanReadableDateFormat($value ?? '') ?: '';
$dateAndTime = static fn(?string $value, bool $withSeconds = false): string
    => DateUtility::humanReadableDateFormat($value ?? '', true, withSeconds: $withSeconds) ?: '';

$draft = false;
foreach ($mFieldArray as $field) {
    $value = $result[$field] ?? null;
    if ($value === null || trim((string) $value) === '' || $value == '0000-00-00 00:00:00') {
        $draft = true;
        break;
    }
}

$patientId = (string) $result['patient_id'];
$firstName = (string) $general->crypto('doNothing', $result['patient_name'], $result['patient_id']);
$lastName = (string) $general->crypto('doNothing', $result['patient_surname'], $result['patient_id']);
if (($result['is_encrypted'] ?? '') === 'yes') {
    $key = (string) $general->getGlobalConfig('key');
    $patientId = (string) $general->crypto('decrypt', $patientId, $key);
    $firstName = (string) $general->crypto('decrypt', $firstName, $key);
    $lastName = (string) $general->crypto('decrypt', $lastName, $key);
}

$age = _translate('Unknown');
$ageFromBirth = DateUtility::ageInYearMonthDays($result['patient_dob'] ?? null);
if ($ageFromBirth !== null) {
    $age = $ageFromBirth['year'] . ' ' . _translate('Year(s)') . ' '
        . $ageFromBirth['months'] . ' ' . _translate('Months');
} elseif ((float) ($result['patient_age'] ?? 0) > 0) {
    $age = $result['patient_age'];
}
$sex = match (trim((string) ($result['patient_gender'] ?? ''))) {
    'male' => _translate('Male'),
    'female' => _translate('Female'),
    'other' => _translate('Other'),
    '', 'unreported' => _translate('Unreported'),
    default => ucwords(str_replace('_', ' ', (string) $result['patient_gender'])),
};
$reasonsForTest = implode(', ', (array) json_decode((string) ($result['reason_for_tb_test'] ?? ''), true));

$sampleCode = (string) ($result['sample_code'] ?: $result['remote_sample_code']);
$barcode = BarcodeImage::html(
    _plainText($sampleCode),
    $general->getGlobalConfig('barcode_format') ?? 'C39',
    79.4,
    6.6
);

$html = '<table class="sample"><tr><td class="code">' . $e(_translate('SAMPLE ID')) . ': ' . $e($sampleCode) . '</td>'
    . '<td class="barcode">' . $barcode . '</td></tr></table>';
$html .= '<p class="title">' . $e(_translate('PATIENT RESULT REPORT')) . '</p>';
$html .= '<table>';
$html .= $section(_translate('HEALTH FACILITY INFORMATION'));
$html .= $fields([
    _translate('Health Facility Name:') => $result['facility_name'] ?? '',
    _translate('Source of Funding:') => $result['funding_source_name'] ?? '',
]);
$html .= $fields([
    _translate('Facility Type:') => $result['facilityType'] ?? '',
    _translate('Province:') => $result['province'] ?? '',
]);
$html .= $fields([
    _translate('Facility Code:') => $result['facility_code'] ?? '',
    _translate('District:') => $result['district'] ?? '',
]);
$html .= $section(_translate('PATIENT INFORMATION'));
$html .= $fields([
    _translate('Patient Identifier:') => $patientId,
    _translate('Sex:') => $sex,
]);
$html .= $fields([
    _translate('Full Name:') => $firstName . ' ' . $lastName,
    _translate('Date of Birth:') => $date($result['patient_dob'] ?? null),
]);
$html .= $fields([
    _translate('TRACNET ID:') => $result['etb_tracker_number'] ?? '',
    _translate('Age:') => $age,
]);
$html .= $section(_translate('SPECIMEN INFORMATION'));
$html .= $fields([
    _translate('Collection Date:') => $dateAndTime($result['sample_collection_date'] ?? null, true),
    _translate('Registered Date:') => $dateAndTime($result['request_created_datetime'] ?? null),
]);
$html .= $fields([
    _translate('Purpose of Test:') => $reasonsForTest,
    _translate('Registered By:') => $result['requestedBy'] ?? '',
]);
$html .= '</table>';

// The tests done on the sample, at any lab it was referred to, newest first.
$tests = $db->rawQuery(
    'SELECT tt.*, l.facility_name AS lab_name, tester.user_name AS testedBy, reviewer.user_name AS reviewedBy,
            approver.user_name AS approvedBy, reject.rejection_reason_name AS rejectionReason
       FROM tb_tests AS tt
       LEFT JOIN facility_details AS l ON tt.lab_id = l.facility_id
       LEFT JOIN user_details AS tester ON tt.tested_by = tester.user_id
       LEFT JOIN user_details AS reviewer ON tt.result_reviewed_by = reviewer.user_id
       LEFT JOIN user_details AS approver ON tt.result_approved_by = approver.user_id
       LEFT JOIN r_tb_sample_rejection_reasons AS reject
              ON tt.reason_for_sample_rejection = reject.rejection_reason_id
      WHERE tt.tb_id = ?
      ORDER BY tt.tb_test_id DESC',
    [$result['tb_id']]
);
foreach ($tests as $n => $test) {
    $html .= '<table class="test">';
    $html .= $section(_translate('LABORATORY RESULT') . ' - ' . ($n + 1));
    $html .= $fields([
        _translate('Laboratory:') => $test['lab_name'] ?? '',
        _translate('Date of reception:') => $date($test['sample_received_at_lab_datetime']),
    ]);
    // Tests saved before a rejection covered the whole sample may hold their own.
    $html .= ($test['is_sample_rejected'] ?? '') === 'yes'
        ? $fields([
            _translate('Reason for sample rejection') => $test['rejectionReason'] ?? '',
            _translate('Rejection Date') => $date($test['rejection_on']),
        ])
        : $fields([
            _translate('Type of Test') => $test['test_type'] ?? '',
            _translate('Test Result') => $test['test_result'] ?? '',
        ]);
    $html .= $fields([
        _translate('Tested By:') => $test['testedBy'] ?? '',
        _translate('Date Tested:') => $date($test['sample_tested_datetime']),
    ]);
    $html .= $fields([
        _translate('Reviewed By:') => $test['reviewedBy'] ?? '',
        _translate('Date Reviewed:') => $date($test['result_reviewed_datetime']),
    ]);
    $html .= $fields([
        _translate('Approved By:') => $test['approvedBy'] ?? '',
        _translate('Date Approved:') => $date($test['result_approved_datetime']),
    ]);
    $html .= '<tr><td colspan="4">' . $e(_translate('Interpretation(Review Note):')) . ' '
        . $e($test['comments'] ?? '') . '</td></tr>';
    $html .= '</table>';
}

// A result is stored as its text, or as its id in r_tb_results.
if (is_numeric($finalResult)) {
    $named = $db->rawQueryOne('SELECT result FROM r_tb_results WHERE result_id = ?', [$finalResult]);
    $finalResult = $named['result'] ?? $finalResult;
}
if ($rejected) {
    $finalResult = $finalResult === ''
        ? _translate('Rejected')
        : $finalResult . ' (' . _translate('Rejected') . ')';
}
$html .= '<table class="final"><tr><td class="result" colspan="4">' . $e(_translate('Final Interpretation')) . ' : '
    . $e($finalResult) . '</td></tr>';
if ($rejected) {
    $html .= $fields([
        _translate('Reason for sample rejection') => $result['rejection_reason_name'] ?? '',
        _translate('Rejection Date') => $date($result['rejection_on'] ?? null),
    ]);
}
$html .= '</table>';

if (trim((string) ($result['labPhone'] ?? '')) !== '') {
    $html .= '<p class="contact">'
        . $e(_translate('For questions concerning this report, contact the Laboratory at Telephone Number')) . ' '
        . $e($result['labPhone']) . '</p>';
}

// The approver's own signature: see getSignerSignature().
$signatureFile = $usersService->getSignerSignature($result['result_approved_by'] ?? null);
$signature = $signatureFile === null ? '' : $image(
    UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $signatureFile,
    'signature'
);
$legend = _translate('NP = Not Provided, DST = Drug Susceptibility Testing, LJ = Lowenstein-Jensen, MDR = Multi-Drug Resistant TB Strain, XDR = Extensively Drug Resistant TB Strain, MGIT = Mycobacteria Growth Indicator Tube, NTM = Non-TB Mycobacterium, ZN = Ziehl-Neelsen, 1-100 = Absolute colony counts on solid media, Smear Microscopy Grading 1-9/100 fields = absolute number of AFBs seen per 100 fields, 1+= 1-100/100 fields, 2+=1-9 AFBs/field; 3+=10+AFBs/field, FM = Fluorescent Microscopy, Negative = Zero AFBs/1 Length, Scanty = 1-29 AFB/1 Length, 2+=10-100 AFB/1 Field on average, 3+=>100 AFB/1 Field on average, LPA = Line Probe Assay, FLQ = Fluoroquinolones(Ofloxacin, Moxifloxacin), EMB = Ethambutol, AG/CP = Injectable antibiotics(Kanamycin, Amikacin/Capreomycin, Viomycin), PAS = Para-Aminosalicylic Acid');
$html .= '<p class="signature">' . $signature . '</p>';
$html .= '<table class="end"><tr><td>' . $e(_translate('Print Time')) . ' : ' . $e($printDate . ' ' . $printDateTime) . '</td></tr>'
    . '<tr><td class="legend">' . $e($legend) . '</td></tr></table>';

// A letterhead takes the header's place: the lab's own for TB, the lab's own for
// every test, or the country's for TB.
$letterheads = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'labs' . DIRECTORY_SEPARATOR . 'report-template' . DIRECTORY_SEPARATOR;
$countryFormats = json_decode((string) ($arr['report_format'] ?? ''), true) ?: [];
$letterhead = null;
$marginTop = 15.0;
foreach ([
    ['tb' . DIRECTORY_SEPARATOR . $result['lab_id'], $selectedReportFormats['tb'] ?? null],
    ['default' . DIRECTORY_SEPARATOR . $result['lab_id'], $selectedReportFormats['default'] ?? null],
    ['tb', $countryFormats['tb'] ?? null],
] as [$folder, $format]) {
    $file = is_array($format) ? basename((string) ($format['file'] ?? '')) : '';
    if ($file !== '' && is_file($letterheads . $folder . DIRECTORY_SEPARATOR . $file)) {
        $letterhead = $letterheads . $folder . DIRECTORY_SEPARATOR . $file;
        $marginTop = (float) ($format['mtop'] ?? 0);
        break;
    }
}

$header = '';
if ($letterhead === null) {
    // The lab's own logo, or else the country's.
    $logo = '';
    if (trim((string) ($result['facilityLogo'] ?? '')) !== '') {
        $logo = $image(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $result['lab_id']
            . DIRECTORY_SEPARATOR . $result['facilityLogo'], 'logo');
    }
    if ($logo === '' && trim((string) ($arr['logo'] ?? '')) !== '') {
        $logo = $image(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . $arr['logo'], 'logo');
    }
    // The configured header text keeps its line breaks. Any other tag is dropped, and its text kept.
    $headerText = implode('<br>', array_map(
        static fn(string $line): string => $e(strip_tags($line)),
        preg_split('/<br\s*\/?>/i', (string) ($arr['header'] ?? '')) ?: []
    ));
    $header = '<div style="text-align:center;height:17.6mm;">' . $logo . '</div>'
        . '<div style="text-align:center;font-size:8pt;font-weight:bold;">' . $headerText . '</div>'
        . '<div style="text-align:center;font-size:9pt;text-transform:uppercase;">' . $e($result['labName'] ?? '') . '</div>'
        . '<div style="text-align:center;font-size:14pt;">' . $e(_translate('PATIENT REPORT FOR TB TEST')) . '</div>'
        . '<div style="border-bottom:0.75pt solid #000;margin:1mm 0 0 5mm;"></div>';
}

$document = new PrintDocument(
    body: $html,
    header: $header,
    footer: '<div style="text-align:right;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'RWANDA TB SAMPLES REFERRAL SYSTEM',
    css: $tbResultCss . "\nimg.logo { max-width: 15mm; max-height: 15mm; }",
    marginTop: 27 + $marginTop,
    marginRight: 10,
    marginLeft: 10,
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
$printRecorder->printed(
    $result,
    (($_SESSION['userName'] ?? '') ?: 'System') . ' generated the test result PDF with Patient ID/Code ' . $patientId
);
