<?php

// This file is included in /tb/results/generate-result-pdf.php, once per sample.
use App\Services\TbTestsService;
use App\Services\ResultPrintRecorder;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\REJECTED;

// A sample prints a page when it has a result, or when it is rejected.
$finalResult = trim((string) $result['result']);
if ($finalResult === '' && ($result['result_status'] ?? null) != REJECTED) {
    return;
}
$rejected = ($result['is_sample_rejected'] ?? '') === 'yes' || ($result['result_status'] ?? null) == REJECTED;

// The page is 190 mm wide between its margins. A table of details has four equal
// columns: a label, its value, a label and its value.
$tbResultCss = <<<'CSS'
body { font-size: 8.25pt; }
table { border-collapse: collapse; width: 190mm; }
td { padding: 2.25pt; line-height: 15pt; vertical-align: top; text-align: left; }
table.facility td { font-size: 9pt; line-height: 12.75pt; }
table.facility td.name { font-weight: bold; }
table.details { margin-top: 7.4mm; }
table.details td { width: 47.5mm; }
table.details td.label { font-weight: bold; }
table.details td.section { font-size: 9.75pt; font-weight: bold; line-height: 12pt; padding-top: 3.75pt; }
table.details td.section { width: 190mm; border-bottom: 0.75pt solid #67b3ff; }
table.details td.wide { width: 190mm; }
table.details td.result { font-size: 11.25pt; line-height: 14pt; }
table.microscopy { width: 188mm; margin-top: 1.5mm; }
table.details table.microscopy td { border-bottom: 0.75pt solid #ddd; line-height: 13.4pt; text-align: center; width: auto; }
table.end { margin-top: 6mm; page-break-inside: avoid; }
table.end td { width: 63.3mm; padding: 0; line-height: 12.75pt; }
table.end td.contact { font-weight: bold; }
table.end td.signature { height: 7.9mm; }
table.end td.legend { border-top: 0.75pt solid #67b3ff; text-align: justify; }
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
        $row .= '<td class="label">' . $e($label) . '</td><td>' . $e($value) . '</td>';
    }
    return '<tr>' . $row . str_repeat('<td></td>', 4 - 2 * count($cells)) . '</tr>';
};
$section = static fn(string $title): string => '<tr><td class="section" colspan="4">' . $e($title) . '</td></tr>';
$wide = static fn(string $label, string $value): string
    => '<tr><td class="wide" colspan="4"><b>' . $e($label) . ' :</b> ' . $e($value) . '</td></tr>';
$testResult = static fn(string $label, string $value): string
    => '<tr><td class="wide result" colspan="4">' . $e($label) . ' : <b>' . $e($value) . '</b></td></tr>';
// A signer's own signature: see getSignerSignature(). It prints only when it is a
// raster file inside the web root.
$signature = static function (?string $userId) use ($usersService, $e): string {
    $name = $usersService->getSignerSignature($userId);
    $file = $name === null ? null : PdfImagePolicy::rasterFile(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $name
    );
    return $file === null ? '' : '<img class="signature" src="' . $e($file) . '" alt="">';
};
$dateAndTime = static fn(?string $value): string
    => DateUtility::humanReadableDateFormat($value ?? '', true, withSeconds: true) ?: '';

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
// A result is stored as its text, or as its id in r_tb_results. Samples saved before
// TB LAM had its own column hold the LAM result's id as their result.
$tbResults = array_column($db->rawQuery(
    'SELECT result_id, result, result_type FROM r_tb_results WHERE result_id IN (?, ?, ?)',
    [(int) $result['xpert_mtb_result'], (int) $result['tb_lam_result'], (int) $finalResult]
), null, 'result_id');
$lamResult = (string) $result['tb_lam_result'];
if ($lamResult === '' && ($tbResults[$finalResult]['result_type'] ?? '') === 'lam') {
    $lamResult = $finalResult;
    $finalResult = '';
}
$nameOf = static fn($stored): string => (string) ($tbResults[(string) $stored]['result'] ?? $stored);
$finalResult = $nameOf($finalResult);
if ($rejected) {
    $finalResult = $finalResult === ''
        ? _translate('Rejected')
        : $finalResult . ' (' . _translate('Rejected') . ')';
}

// Why the test was asked for: the reason, and what the request form ticked or typed under it.
$request = json_decode((string) ($result['reason_for_tb_test'] ?? ''), true);
$request = is_array($request) ? $request : [];
$reason = match (array_key_first((array) ($request['reason'] ?? []))) {
    'diagnosis' => _translate('Diagnosis'),
    'followup', 'follow-up' => _translate('Follow Up'),
    default => '',
};
$details = array_map(static fn($ticked): string => match ($ticked) {
    'Presumptive TB' => _translate('Presumptive TB'),
    'Rifampicin-resistant TB' => _translate('Rifampicin-resistant TB'),
    'MDR-TB' => _translate('MDR-TB'),
    default => (string) $ticked,
}, array_keys((array) ($request['elaboration']['diagnosis'] ?? []), 'yes', true));
if ($details !== []) {
    $reason .= ' (' . implode(', ', $details) . ')';
}

$region = $result['facility_state'] ?: $result['province'];
$district = $result['facility_district'] ?: $result['district'];
$patientType = ucwords(str_replace('-', ' ', implode(', ', (array) json_decode((string) $result['patient_type'], true))));

$html = '<table class="facility"><tr><td style="width:76mm;">' . $e(_translate('HEALTH FACILITY')) . '</td>'
    . '<td style="width:57mm;">' . $e(_translate('REGION')) . '</td>'
    . '<td style="width:57mm;">' . $e(_translate('DISTRICT')) . '</td></tr>'
    . '<tr><td class="name">' . $e($result['facility_name']) . '</td>'
    . '<td class="name">' . $e($region) . '</td><td class="name">' . $e($district) . '</td></tr></table>';

$html .= '<table class="details">';
$html .= $section(_translate('PATIENT DETAILS'));
$html .= $fields([
    _translate('PATIENT NAME') => $firstName . ' ' . $lastName,
    _translate('NATIONAL ID NO') => $patientId,
]);
$html .= $fields([
    _translate('MDR TB NO') => $request['elaboration']['follow-up']['patient-mdr-no'] ?? '',
    _translate('REASON FOR REQUEST') => $reason,
]);
$html .= $fields([
    _translate('TB PATIENT CATEGORY') => $patientType,
    _translate('REGION') => $region,
]);
$html .= $fields([
    _translate('AGE') => $age,
    _translate('RESIDENCE ADDRESS') => $result['patient_address'],
]);
$html .= $fields([_translate('SEX') => $sex]);
$html .= $section(_translate('CLINICAL DETAILS'));
$html .= $fields([
    _translate("CLINICIAN'S NAME") => $result['requesting_clinician'],
    _translate('FACILITY') => $result['facility_name'],
]);
$html .= $section(_translate('SPECIMEN DETAILS'));
$html .= $fields([
    _translate('SPECIMEN TYPE') => $result['sample_name'],
    _translate('COLLECTED') => $dateAndTime($result['sample_collection_date']),
]);
$html .= $fields([
    _translate('TESTS REQUESTED') => implode(', ', TbTestsService::requestedTests($result['tests_requested'])),
    _translate('REASON FOR TEST') => $reason,
]);
// InteLIS does not store the appearance or the volume: the lab writes them in.
$html .= $fields([
    _translate('APPEARANCE') => '',
    _translate('RECEIVED') => $dateAndTime($result['sample_received_at_lab_datetime']),
]);
$html .= $fields([
    _translate('VOLUME') => '',
    _translate('REQUESTED BY') => $result['requestedBy'],
]);
$html .= $section(_translate('SUSCEPTIBILITY RESULTS'));
$html .= $fields([
    _translate('TESTING LAB') => $result['labName'],
    _translate('SAMPLE TESTED DATE TIME') => $dateAndTime($result['sample_tested_datetime']),
]);

$tests = $db->rawQuery(
    'SELECT test_result, actual_no FROM tb_tests WHERE tb_id = ? ORDER BY tb_test_id DESC',
    [$result['tb_id']]
);
if ($tests !== []) {
    $html .= '<tr><td class="wide" colspan="4"><table class="microscopy">'
        . '<tr><td colspan="3"><b>' . $e(_translate('Microscopy Test Results')) . '</b></td></tr>'
        . '<tr><td style="width:19mm;"><b>' . $e(_translate('No AFB')) . '</b></td>'
        . '<td style="width:94mm;"><b>' . $e(_translate('Result')) . '</b></td>'
        . '<td style="width:75mm;"><b>' . $e(_translate('Actual Number')) . '</b></td></tr>';
    foreach ($tests as $n => $test) {
        $html .= '<tr><td>' . ($n + 1) . '</td><td>' . $e($test['test_result']) . '</td>'
            . '<td>' . $e($test['actual_no']) . '</td></tr>';
    }
    $html .= '</table></td></tr>';
}
$html .= $testResult(_translate('XPERT MTB RESULT'), $nameOf($result['xpert_mtb_result']));
$html .= $testResult(_translate('TB LAM RESULT'), $nameOf($lamResult));
if ($finalResult !== '') {
    $html .= $testResult(_translate('FINAL INTERPRETATION'), $finalResult);
}
if ($rejected) {
    $html .= $wide(_translate('REJECTION REASON'), (string) $result['rejection_reason_name']);
    if (trim((string) $result['recommended_corrective_action_name']) !== '') {
        $html .= $wide(_translate('RECOMMENDED CORRECTIVE ACTION'), $result['recommended_corrective_action_name']);
    }
}
if (trim((string) $result['lab_tech_comments']) !== '') {
    $html .= $wide(_translate('COMMENTS'), $result['lab_tech_comments']);
}
$html .= '</table>';

$legend = _translate('NP = Not Provided, DST = Drug Susceptibility Testing, LJ = Lowenstein-Jensen, MDR = Multi-Drug Resistant TB Strain, XDR = Extensively Drug Resistant TB Strain, MGIT = Mycobacteria Growth Indicator Tube, NTM = Non-TB Mycobacterium, ZN = Ziehl-Neelsen, 1-100 = Absolute colony counts on solid media, Smear Microscopy Grading 1-9/100 fields = absolute number of AFBs seen per 100 fields, 1+= 1-100/100 fields, 2+=1-9 AFBs/field; 3+=10+AFBs/field, FM = Fluorescent Microscopy, Negative = Zero AFBs/1 Length, Scanty = 1-29 AFB/1 Length, 2+=10-100 AFB/1 Field on average, 3+=>100 AFB/1 Field on average, LPA = Line Probe Assay, FLQ = Fluoroquinolones(Ofloxacin, Moxifloxacin), EMB = Ethambutol, AG/CP = Injectable antibiotics(Kanamycin, Amikacin/Capreomycin, Viomycin), PAS = Para-Aminosalicylic Acid');
// Only a result with its approval date is approved.
$approvedOn = $dateAndTime($result['result_approved_datetime']);
$approver = $approvedOn === '' ? '' : (string) $result['approvedBy'];
$approverSignature = $approvedOn === '' ? '' : $signature($result['result_approved_by']);
$html .= '<table class="end">';
if (trim((string) $result['labPhone']) !== '') {
    $html .= '<tr><td class="contact" colspan="3">'
        . $e(_translate('For questions concerning this report, contact the Laboratory at Telephone Number')) . ' '
        . $e($result['labPhone']) . '</td></tr>';
}
$html .= '<tr><td></td><td class="signature">' . $approverSignature . '</td><td></td></tr>'
    . '<tr><td>' . $e(_translate('Print Time')) . ' : ' . $e($printDate . ' ' . $printDateTime) . '</td>'
    . '<td>' . $e(_translate('Result Approved')) . ' : ' . $e($approver) . '</td>'
    . '<td>' . $e(_translate('Date')) . ' : ' . $e($approvedOn) . '</td></tr>'
    . '<tr><td class="legend" colspan="3">' . $e($legend) . '</td></tr></table>';

$document = new PrintDocument(
    body: $html,
    header: ResultReportHeader::html($result, $arr, _translate('PATIENT REPORT FOR TB TEST'), 5),
    footer: '<div style="text-align:center;font-size:8pt;">' . $e(_translate('Page')) . ' '
        . PrintDocument::PAGE_NUMBER . ' ' . $e(_translate('of')) . ' ' . PrintDocument::PAGE_COUNT . '</div>',
    title: 'SIERRA LEONE TB SAMPLES REFERRAL SYSTEM',
    css: $tbResultCss,
    marginTop: 49.5,
    marginRight: 10,
    marginLeft: 10,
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
$printRecorder->printed($result, ResultPrintRecorder::event('TB', $result));
