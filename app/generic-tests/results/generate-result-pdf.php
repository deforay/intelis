<?php

use App\Utilities\CollectionArea;
use App\Helpers\Pdf\PdfJoiner;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\ResultPDFHelpers\CustomTestResultReport;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\GenericTestsService;
use App\Services\ResultPrintRecorder;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\ListingFilterClauseBuilder;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

// Sanitized values from $request object

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$arr = $general->getGlobalConfig();

$requestResult = null;
$sampleIds = trim((string) ($_POST['id'] ?? ''));
$sampleCodes = trim((string) ($_POST['sampleCodes'] ?? ''));
if (!in_array($sampleIds, ['', '0'], true) || !in_array($sampleCodes, ['', '0'], true)) {
    // An Outreach sample has its own province, district and place.
    $area = CollectionArea::columns();
    $searchQuery = "SELECT vl.*,
                    f.*,
                    {$area['facility']} AS facility_name,
                    {$area['province']} AS facility_state,
                    {$area['district']} AS facility_district,
                    vl.test_type as testType,
                    imp.i_partner_name,
                    rst.*,
                    vltr.test_reason,
                    l.facility_name as labName,
                    u_d.user_name as reviewedBy,
                    a_u_d.user_name as approvedBy,
                    r_r_b.user_name as revised,
                    l.facility_logo as facilityLogo,
                    rsrr.rejection_reason_name,
                    rtt.test_standard_name,
                    rtt.test_loinc_code
                    FROM form_generic as vl
                    INNER JOIN r_test_types as rtt ON rtt.test_type_id = vl.test_type
                    LEFT JOIN r_generic_test_reasons as vltr ON vl.reason_for_testing = vltr.test_reason_id
                    LEFT JOIN facility_details as f ON vl.facility_id = f.facility_id
                    LEFT JOIN r_generic_sample_types as rst ON rst.sample_type_id = vl.specimen_type
                    LEFT JOIN user_details as u_d ON u_d.user_id = vl.result_reviewed_by
                    LEFT JOIN user_details as a_u_d ON a_u_d.user_id = vl.result_approved_by
                    LEFT JOIN user_details as r_r_b ON r_r_b.user_id = vl.revised_by
                    LEFT JOIN facility_details as l ON l.facility_id = vl.lab_id
                    LEFT JOIN r_implementation_partners as imp ON imp.i_partner_id = vl.implementing_partner
                    LEFT JOIN r_generic_sample_rejection_reasons as rsrr
                        ON rsrr.rejection_reason_id = vl.reason_for_sample_rejection
                    LEFT JOIN instruments as i ON (
                        (vl.instrument_id IS NOT NULL AND vl.instrument_id != '' AND i.instrument_id = vl.instrument_id)
                        OR (
                            (vl.instrument_id IS NULL OR vl.instrument_id = '')
                            AND i.machine_name = vl.test_platform
                        )
                    )";

    $searchQueryWhere = [];
    if (!in_array($sampleIds, ['', '0'], true)) {
        $searchQueryWhere[] = " vl.sample_id IN(" . $db->inIntList($_POST['id']) . ") ";
    }

    if (!in_array($sampleCodes, ['', '0'], true)) {
        // Callers send a quoted list ('A', 'B'); a code may contain a comma.
        $codeList = ListingFilterClauseBuilder::quotedTextList($db, $sampleCodes);
        $searchQueryWhere[] = " vl.sample_code IN(" . $codeList . ") ";
    }
    // Facility isolation: a mapped STS user only gets PDFs for their own
    // facilities. No-op on LIS and for unmapped (all-access) users.
    if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
        $searchQueryWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
    }
    if ($labScope = $general->labScopeWhere('vl')) {
        $searchQueryWhere[] = $labScope;
    }
    if ($searchQueryWhere !== []) {
        $searchQuery .= " WHERE " . implode(" AND ", $searchQueryWhere);
    }
    $searchQuery .= " GROUP BY vl.sample_id";
    // One page per sample, in the order they were picked. MySQL keeps no order by itself.
    $searchQuery .= !in_array($sampleIds, ['', '0'], true)
        ? " ORDER BY FIELD(vl.sample_id, " . $db->inIntList($_POST['id']) . ")"
        : " ORDER BY FIELD(vl.sample_code, " . $codeList . ")";
    $requestResult = $db->query($searchQuery);
}
if (empty($requestResult) || !$requestResult) {
    return null;
}

//set print time
$printedTime = date('Y-m-d H:i:s');
$expStr = explode(" ", $printedTime);
$printDate = DateUtility::humanReadableDateFormat($expStr[0]);
$printDateTime = $expStr[1];

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var GenericTestsService $genericTestsService */
$genericTestsService = ContainerRegistry::get(GenericTestsService::class);

// The date and time on the report, or '' for a missing one and MySQL's zero date.
$dateTime = static fn($value, string $format = 'd/M/Y H:i:s'): string => DateUtility::isDateValid($value)
    ? date($format, (int) strtotime((string) $value)) : '';

// A signer's name and signature image, or null when no user is recorded.
$signer = static function ($userId) use ($usersService): ?array {
    $user = empty($userId) ? null : $usersService->getUserByID($userId, ['user_name', 'user_signature']);
    if (empty($user) || trim((string) $user['user_name']) === '') {
        return null;
    }
    return [
        'name' => (string) $user['user_name'],
        'signaturePath' => empty($user['user_signature']) ? null
            : UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $user['user_signature'],
    ];
};

// Stored text as typed: a saved value may carry HTML entities.
$decode = static fn($v): string => html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');

if (!empty($requestResult)) {
    $showResultsTable = $general->getGlobalConfig('generic_tests_table_in_results_pdf') === 'yes';
    $pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
    MiscUtility::makeDirectory($pathFront);
    $pages = [];
    $renderer = ContainerRegistry::get(PdfRenderer::class);
    $reportLayout = new CustomTestResultReport();
    $page = 1;
    // Saves the print once the PDF is written: see ResultPrintRecorder. A standalone
    // install's first print also sets the dispatch date. Each test's result is in
    // generic_test_results.
    $printRecorder = new ResultPrintRecorder(
        $db,
        $general,
        'form_generic',
        'sample_id',
        ['result', 'result_status', 'is_sample_rejected', 'reason_for_sample_rejection', 'lab_tech_comments'],
        isset($_POST['source']) && trim((string) $_POST['source']) === 'print',
        ['result_dispatched_datetime'],
        resultsInOtherRows: true
    );
    $resultFilename = 'InteLIS-LAB-TESTS-RESULT-' . date('d-M-Y-H-i-s') . '-'
        . MiscUtility::generateRandomString(6) . '.pdf';
    $resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
    // A print that fails, at any step, leaves no report and no pages behind.
    try {
        foreach ($requestResult as $result) {
            $finalResult = trim((string) $result['result']);
            $isRejected = $result['result_status'] == REJECTED;
            // A sample with neither a result nor a rejection gets no page, and is not printed.
            if ($finalResult === '' && !$isRejected) {
                continue;
            }

            $testUnits = array_column(
                $genericTestsService->getTestResultUnit($result['testType']) ?: [],
                'unit_name',
                'unit_id'
            );

            $testTypeQuery = "SELECT * FROM r_test_types WHERE test_type_id= ?";
            $testTypeResult = $db->rawQueryOne($testTypeQuery, [$result['testType']]);
            $testResultsAttribute = json_decode((string) $testTypeResult['test_results_config'], true);

            // The request-form field config drives this PDF too: fields the test type hides on the form
            // must not print here, and the Patient ID label must match whatever the form renamed it to.
            $advancedFormConfig = $testResultsAttribute['advancedFormConfig'] ?? [];
            $advancedFormConfig = is_array($advancedFormConfig) ? $advancedFormConfig : [];
            // Shown unless explicitly "no", as the form's own switches work.
            $advShown = static fn(string $key): bool => ($advancedFormConfig[$key] ?? '') !== 'no';
            $showPatientName      = $advShown('showPatientName');
            $showLaboratoryNumber = $advShown('showLaboratoryNumber');
            $showPregnancy        = $advShown('showPregnancy');
            $showBreastfeeding    = $advShown('showBreastfeeding');
            $patientIdLabel = (!empty($advancedFormConfig['patientIdLabel']))
                ? trim((string) $advancedFormConfig['patientIdLabel']) : _translate('EPID Number');
            // Interpretation note the test type prints under the result (empty prints nothing).
            $resultPdfNote = trim((string) ($advancedFormConfig['resultPdfNote'] ?? ''));

            // Critical answers, per result group and for the test as a whole. A test result
            // is critical when it equals an answer its group marks critical. Compared
            // decoded and case-insensitively: stored values may carry HTML entities.
            $multiTestConfig = $genericTestsService->getMultiTestConfig((int) $result['testType']);
            $normResult = static fn($v): string => mb_strtolower(trim($decode($v)), 'UTF-8');
            $criticalOf = static fn(array $group): array => array_map($normResult, (array) ($group['critical'] ?? []));
            $allCritical = [];
            // The same per group, under the group's name, which a legacy sub-test row carries.
            $criticalBySubTest = [];
            foreach ((array) ($testResultsAttribute['result_type'] ?? []) as $groupKey => $groupType) {
                $groupCritical = [];
                // A group changed to quantitative keeps its old answers in the config: the form only
                // hides them. Read the type as getMultiTestConfig() does.
                if ($groupType !== 'quantitative') {
                    $answers = $testResultsAttribute['qualitative']['expectedResult'][$groupKey] ?? [];
                    $flags = (array) ($testResultsAttribute['qualitative']['critical'][$groupKey] ?? []);
                    foreach ($flags as $optKey => $flag) {
                        $answer = $normResult($answers[$optKey] ?? '');
                        if ($flag === 'yes' && $answer !== '') {
                            $groupCritical[] = $answer;
                        }
                    }
                }
                $allCritical = array_merge($allCritical, $groupCritical);
                $subTestName = $normResult($testResultsAttribute['sub_test_name'][$groupKey] ?? '');
                $criticalBySubTest[$subTestName] = array_merge($criticalBySubTest[$subTestName] ?? [], $groupCritical);
            }
            // The value a test row is judged by, and prints when it is critical: a sub-test's
            // final result, else the test's own result, or its final one when it has none.
            $valueOfRow = static function (array $row): string {
                $result = empty($row['sub_test_name']) ? trim((string) ($row['result'] ?? '')) : '';
                return $result !== '' ? $result : trim((string) ($row['final_result'] ?? ''));
            };
            // A card's result is judged against its method's group, else the first group.
            $isCriticalRow = static function (array $row) use (
                $multiTestConfig,
                $criticalOf,
                $normResult,
                $valueOfRow
            ): bool {
                if (($row['is_sample_rejected'] ?? '') === 'yes') {
                    return false;
                }
                $group = $multiTestConfig['methodGroups'][trim((string) ($row['test_name'] ?? ''))]
                    ?? $multiTestConfig['defaultGroup'];
                $value = $normResult($valueOfRow($row));
                return $value !== '' && in_array($value, $criticalOf($group), true);
            };

            // Each quantitative sub-test's range, under the name its saved row carries.
            $rangeBySubTest = [];
            foreach ((array) ($testResultsAttribute['result_type'] ?? []) as $groupKey => $groupType) {
                $range = [];
                foreach (['high_range', 'threshold_range', 'low_range'] as $end) {
                    $range[] = trim((string) ($testResultsAttribute['quantitative'][$end][$groupKey] ?? ''));
                }
                if ($groupType === 'quantitative' && implode('', $range) !== '') {
                    $groupName = $normResult($testResultsAttribute['sub_test_name'][$groupKey] ?? '');
                    $rangeBySubTest[$groupName] = implode(' - ', $range);
                }
            }

            // Per-test rows. JOIN the lab / tested-reviewed-approved users / rejection reason so
            // the multi-test (TB-style) layout can name them without per-row lookups. The extra
            // aliased columns are additive — the legacy sub_test path below still reads res.*.
            $genericTestQuery = "SELECT res.*,
                            l.facility_name as lab_name,
                            u_test.user_name as testedByName,
                            u_review.user_name as reviewedByName,
                            u_approve.user_name as approvedByName,
                            rsrr.rejection_reason_name as rejectionReasonName
                            FROM generic_test_results as res
                            LEFT JOIN facility_details as l ON res.lab_id = l.facility_id
                            LEFT JOIN user_details as u_test ON u_test.user_id = res.tested_by
                            LEFT JOIN user_details as u_review ON u_review.user_id = res.result_reviewed_by
                            LEFT JOIN user_details as u_approve ON u_approve.user_id = res.result_approved_by
                            LEFT JOIN r_generic_sample_rejection_reasons as rsrr
                                ON rsrr.rejection_reason_id = res.reason_for_sample_rejection
                            WHERE res.generic_id=? ORDER BY res.test_id ASC";
            $genericTestInfo = $db->rawQuery($genericTestQuery, [$result['sample_id']]);

            // Genuine multi-test = more than one test card, none of which is a legacy
            // quantitative sub-test row (those carry sub_test_name and use the table layout).
            $isMultiTest = is_array($genericTestInfo) && count($genericTestInfo) > 1;
            if ($isMultiTest) {
                foreach ($genericTestInfo as $gtRow) {
                    if (!empty($gtRow['sub_test_name'])) {
                        $isMultiTest = false;
                        break;
                    }
                }
            }
            $labLogo = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $result['lab_id']
                . DIRECTORY_SEPARATOR . $result['facilityLogo'];
            $logoPath = MiscUtility::isImageValid($labLogo)
                ? $labLogo : UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . $arr['logo'];

            $ageInMonths = (float) ($result['patient_age_in_months'] ?? 0);
            if (DateUtility::isDateValid($result['patient_dob'])) {
                $age = DateUtility::completedYears($result['patient_dob']) ?? _translate('Unknown');
            } elseif ((float) ($result['patient_age_in_years'] ?? 0) > 0) {
                $age = $result['patient_age_in_years'];
            } elseif ($ageInMonths > 0) {
                $age = $result['patient_age_in_months'] . ' '
                    . ($ageInMonths > 1 ? _translate('months') : _translate('month'));
            } else {
                $age = _translate('Unknown');
            }

            if (!isset($result['patient_gender']) || trim((string) $result['patient_gender']) === '') {
                $result['patient_gender'] = _translate('Unreported');
            }

            $f = static fn(string $label, $value, bool $strong = false): array => [
                'label' => $label, 'value' => trim((string) $value), 'strong' => $strong,
            ];
            $notices = $sections = [];
            $section = static function (string $title, array $fields, string $comment = '') use (&$sections): void {
                $sections[] = [
                    'title' => $title,
                    'fields' => array_values(array_filter($fields, static fn($field): bool => $field !== null)),
                    'comment' => trim($comment),
                ];
            };

            // ISO 15189 7.4.1.6: mark a result that is not yet approved as preliminary, and
            // make a critical result impossible to miss.
            $isPreliminary = $finalResult !== ''
                && !in_array((int) $result['result_status'], [ACCEPTED, REJECTED], true);
            $criticalRows = [];
            // Whether the sample's own result is critical, as the tests it was taken from say.
            // Null while no test with that result has a known group.
            $criticalAsTested = null;
            foreach (($genericTestInfo ?: []) as $rowIndex => $row) {
                $rowRejected = ($row['is_sample_rejected'] ?? '') === 'yes';
                if (!empty($row['sub_test_name'])) {
                    // Legacy sub-test rows name their group by sub-test, not by method. One whose
                    // sub-test was renamed since has no group to ask: unless it was saved as a
                    // number, judge it against every critical answer of the test.
                    $subTestCritical = $criticalBySubTest[$normResult($row['sub_test_name'])] ?? null;
                    $groupKnown = $subTestCritical !== null;
                    $subTestCritical ??= ($row['result_type'] ?? '') === 'quantitative' ? [] : $allCritical;
                    $rowValue = $normResult($row['final_result'] ?? '');
                    $criticalRows[$rowIndex] = !$rowRejected && in_array($rowValue, $subTestCritical, true);
                } else {
                    $groupKnown = isset($multiTestConfig['methodGroups'][trim((string) ($row['test_name'] ?? ''))]);
                    $rowValue = $normResult($row['result'] ?? '');
                    $criticalRows[$rowIndex] = $isCriticalRow($row);
                }
                if ($groupKnown && !$rowRejected && $rowValue !== '' && $rowValue === $normResult($finalResult)) {
                    $criticalAsTested = $criticalAsTested || $criticalRows[$rowIndex];
                }
            }
            $sampleResultCritical = $finalResult !== ''
                && ($criticalAsTested ?? in_array($normResult($finalResult), $allCritical, true));
            $hasCriticalResult = !$isRejected && ($sampleResultCritical || in_array(true, $criticalRows, true));
            $criticalMark = ' (' . _translate('Critical') . ')';

            $patientName = implode(' ', array_filter(
                [$result['patient_first_name'], $result['patient_middle_name'], $result['patient_last_name']],
                static fn($part): bool => trim((string) $part) !== ''
            ));

            // Section 1 - requesting facility & patient
            $sec1 = [
                $f(_translate('Requesting Health Facility'), $result['facility_name']),
                $f(_translate('Facility Code'), $result['facility_code']),
                $f(_translate('State'), $result['facility_state']),
                $f(_translate('County'), $result['facility_district']),
                $showPatientName ? $f(_translate('Patient Name'), $patientName) : null,
                $f($patientIdLabel, $result['patient_id']),
                $f(_translate('Reason for Testing'), $result['test_reason']),
                $f(_translate('Age'), $age),
                $f(_translate('Sex'), ucwords(str_replace('_', ' ', (string) $result['patient_gender']))),
            ];
            if ($result['patient_gender'] == 'female') {
                $answer = static fn(string $column): string => str_replace('_', ' ', (string) $result[$column]);
                $sec1[] = $showPregnancy
                    ? $f(_translate('Pregnancy Status'), $answer('is_patient_pregnant')) : null;
                $sec1[] = $showBreastfeeding
                    ? $f(_translate('Breast Feeding'), $answer('is_patient_breastfeeding')) : null;
            }
            if (!empty($result['request_clinician_name'])) {
                $sec1[] = $f(_translate('Requesting Clinician'), ucwords((string) $result['request_clinician_name']));
            }
            if (!empty($result['request_clinician_phone_number'])) {
                $sec1[] = $f(_translate('Tel'), $result['request_clinician_phone_number']);
            }
            if (!empty($result['facility_emails'])) {
                $sec1[] = $f(_translate('Email'), $result['facility_emails']);
            }

            // Section 2 - sample
            $rejectedStatus = $result['is_sample_rejected'] === 'yes'
                ? _translate('Rejected') : _translate('Not Rejected');
            $releasedOn = $dateTime($result['result_printed_datetime']) ?: $dateTime(DateUtility::getCurrentDateTime());
            $sec2 = [
                $f(_translate('Sample ID'), $result['sample_code']),
                $showLaboratoryNumber ? $f(_translate('Lab Assigned Code'), $result['laboratory_number']) : null,
                $f(_translate('Sample Type'), $result['sample_type_name']),
                $f(_translate('Collection Date'), $dateTime($result['sample_collection_date'])),
                $f(_translate('Receipt Date'), $dateTime($result['sample_received_at_lab_datetime'])),
                $f(_translate('Test Date'), $dateTime($result['sample_tested_datetime'])),
                $f(_translate('Rejection Status'), $rejectedStatus),
                $f(_translate('Result Release Date'), $releasedOn),
            ];

            if ($isPreliminary) {
                $notices[] = [
                    'title' => _translate('Preliminary report'),
                    'text' => _translate('This result is not approved yet. A final report will follow.'),
                ];
            }
            if ($hasCriticalResult) {
                $notices[] = [
                    'title' => _translate('Critical result'),
                    'text' => _translate('This report contains a result marked as critical.'),
                ];
            }
            $section(_translate('Requesting Facility & Patient Information'), $sec1);
            $section(_translate('Sample Information'), $sec2);

            // --- Opt-in custom (dynamic) fields ---
            // A dynamic field appears here only when the admin flagged it show_on_report = 'yes' on the
            // test-type form builder (default off). Fields render grouped by their form section, reusing
            // the same section styling; values come from form_generic.test_type_form. Enabled-but-empty
            // fields are skipped so the report doesn't fill with blanks.
            $testFormConfig = json_decode((string) ($testTypeResult['test_form_config'] ?? ''), true);
            $dynamicValues = json_decode((string) ($result['test_type_form'] ?? ''), true);
            if (is_array($testFormConfig) && is_array($dynamicValues) && $dynamicValues !== []) {
                $sectionTitles = [
                    'facilitySection' => _translate('Facility Information'),
                    'patientSection'  => _translate('Patient Information'),
                    'caseInformation' => _translate('Case Information'),
                    'specimenSection' => _translate('Specimen Information'),
                    'labSection'      => _translate('Laboratory Information'),
                ];
                $fmtDynamic = static function (array $def, $val): string {
                    $val = trim((string) ($val ?? ''));
                    if ($val === '') {
                        return '';
                    }
                    if (($def['field_type'] ?? '') === 'date') {
                        return DateUtility::humanReadableDateFormat($val);
                    }
                    if (($def['field_type'] ?? '') === 'multiple') {
                        return trim(str_replace(['##', ','], ', ', $val), ', ');
                    }
                    return $val;
                };
                // Keep only enabled + filled fields for a section, ordered by field_order.
                $buildDynamicFields = static function (array $defs) use ($dynamicValues, $fmtDynamic, $f): array {
                    $order = static fn($def): int => (int) ($def['field_order'] ?? 0);
                    uasort($defs, static fn($a, $b): int => $order($a) <=> $order($b));
                    $fields = [];
                    foreach ($defs as $fieldId => $def) {
                        if (!is_array($def) || ($def['show_on_report'] ?? 'no') !== 'yes') {
                            continue;
                        }
                        $value = $fmtDynamic($def, $dynamicValues[$fieldId] ?? null);
                        if ($value === '') {
                            continue;
                        }
                        $fields[] = $f($def['field_name'] ?? '', $value);
                    }
                    return $fields;
                };
                foreach ($sectionTitles as $sectionKey => $sectionTitle) {
                    if (empty($testFormConfig[$sectionKey]) || !is_array($testFormConfig[$sectionKey])) {
                        continue;
                    }
                    $section($sectionTitle, $buildDynamicFields($testFormConfig[$sectionKey]));
                }
                // otherSection holds custom-named groups: {sectionName: {fieldId: def}}
                if (!empty($testFormConfig['otherSection']) && is_array($testFormConfig['otherSection'])) {
                    foreach ($testFormConfig['otherSection'] as $otherName => $defs) {
                        if (is_array($defs)) {
                            $section((string) $otherName, $buildDynamicFields($defs));
                        }
                    }
                }
            }
            if ($isMultiTest) {
                // One card per test, harmonised with the sections above: a grey heading bar, then
                // grey-label / black-value fields (4 per row, empty fields reflow out). Rejected tests
                // show the rejection reason in place of the result; the result value stays bold.
                $gtFmt = static fn($d): string => (string) DateUtility::humanReadableDateFormat($d, true);
                $n = 1;
                foreach ($genericTestInfo as $rowIndex => $row) {
                    $card = [
                        $f(_translate('Laboratory'), $row['lab_name'] ?? ''),
                        $f(_translate('Date of Reception'), $gtFmt($row['sample_received_at_lab_datetime'])),
                    ];
                    if (isset($row['is_sample_rejected']) && $row['is_sample_rejected'] === 'yes') {
                        $card[] = $f(_translate('Reason for Sample Rejection'), $row['rejectionReasonName'] ?? '');
                        $card[] = $f(_translate('Rejection Date'), $gtFmt($row['rejection_on']));
                    } else {
                        $unitName = $testUnits[$row['result_unit'] ?? ''] ?? '';
                        $resultUnitName = $unitName === '' ? '' : ' ' . $unitName;
                        $card[] = $f(_translate('Test'), $row['test_name'] ?? '');
                        $cardResult = ucwords((string) $row['result']) . $resultUnitName
                            . (!empty($criticalRows[$rowIndex]) ? $criticalMark : '');
                        $card[] = $f(_translate('Result'), $cardResult, true);
                    }
                    $card[] = $f(_translate('Tested By'), $row['testedByName'] ?? '');
                    $card[] = $f(_translate('Date Tested'), $gtFmt($row['sample_tested_datetime']));
                    if (!empty($row['reviewedByName']) || !empty($row['result_reviewed_datetime'])) {
                        $card[] = $f(_translate('Reviewed By'), $row['reviewedByName'] ?? '');
                        $card[] = $f(_translate('Date Reviewed'), $gtFmt($row['result_reviewed_datetime']));
                    }
                    if (!empty($row['approvedByName']) || !empty($row['result_approved_datetime'])) {
                        $card[] = $f(_translate('Approved By'), $row['approvedByName'] ?? '');
                        $card[] = $f(_translate('Date Approved'), $gtFmt($row['result_approved_datetime']));
                    }
                    $section(_translate('Laboratory Result') . ' ' . $n, $card, (string) ($row['comments'] ?? ''));
                    $n++;
                }
            }
            $report = [
                'logoPath' => $logoPath,
                // The configured header is HTML: a <br> in it is a line break.
                'headerText' => trim(strip_tags((string) preg_replace('/<br\s*\/?>/i', "\n", (string) $arr['header']))),
                'labName' => (string) $result['labName'],
                'title' => $result['test_standard_name'] . ' ' . _translate('Patient Report'),
                'notices' => $notices,
                'sections' => $sections,
                'finalResult' => $finalResult,
                'rejected' => $isRejected,
                'finalCritical' => $sampleResultCritical && !$isRejected,
                'criticalTests' => [],
                'signatures' => [],
                'labComments' => (string) $result['lab_tech_comments'],
                'printedOn' => $printDate . '  ' . $printDateTime,
            ];
            $subTestNames = array_values(array_filter(
                array_map('trim', explode('##', (string) ($result['sub_tests'] ?? ''))),
                static fn(string $name): bool => $name !== ''
            ));

            if (!$isMultiTest && !empty($genericTestInfo) && $showResultsTable) {
                $marked = static fn($value, int|string $rowIndex): string => trim((string) $value) === '' ? ''
                    : ucwords((string) $value) . (empty($criticalRows[$rowIndex]) ? '' : $criticalMark);
                $tableRows = [];
                if ($subTestNames !== []) {
                    // One row per sub-test ordered, with or without a result.
                    foreach ($subTestNames as $subTestName) {
                        $subTestResult = '';
                        $subTestUnit = '';
                        foreach ($genericTestInfo as $rowIndex => $row) {
                            if ($normResult($row['sub_test_name'] ?? '') === $normResult($subTestName)) {
                                $subTestResult = $marked($row['final_result'], $rowIndex);
                                $subTestUnit = $testUnits[$row['final_result_unit'] ?? ''] ?? '';
                            }
                        }
                        $tableRows[] = [
                            $subTestName,
                            $subTestResult,
                            $rangeBySubTest[$normResult($subTestName)] ?? '-',
                            $subTestUnit === '' ? '-' : $subTestUnit,
                        ];
                    }
                } else {
                    foreach ($genericTestInfo as $rowIndex => $row) {
                        $tableRows[] = [
                            (string) $row['test_name'],
                            $marked($row['result'], $rowIndex),
                            ucwords((string) $row['testing_platform']),
                            $testUnits[$row['result_unit'] ?? ''] ?? '',
                        ];
                    }
                }
                $report['resultsTable'] = [
                    'headings' => [
                        _translate('Test Name'),
                        _translate('Result'),
                        $subTestNames !== [] ? _translate('Range') : _translate('Platform'),
                        _translate('Unit'),
                    ],
                    'rows' => $tableRows,
                ];
            }

            // With no cards and no table, the page shows only the sample's result. When a
            // test result is critical and that one is not, the critical one prints below
            // it, so the page shows the result its notice speaks of.
            if ($hasCriticalResult && !$report['finalCritical'] && !$isMultiTest && !isset($report['resultsTable'])) {
                $subTestLabels = [];
                foreach ($subTestNames as $listedName) {
                    $subTestLabels[$normResult($listedName)] = $listedName;
                }
                $listedSubTests = [];
                foreach (($genericTestInfo ?: []) as $rowIndex => $row) {
                    if (empty($criticalRows[$rowIndex])) {
                        continue;
                    }
                    $isSubTest = !empty($row['sub_test_name']);
                    if ($isSubTest) {
                        // One row per kit, each with the sub-test's one final result: list it once.
                        $subTestKey = $normResult($row['sub_test_name']);
                        if (isset($listedSubTests[$subTestKey])) {
                            continue;
                        }
                        $listedSubTests[$subTestKey] = true;
                    }
                    $testName = $isSubTest
                        ? ($subTestLabels[$normResult($row['sub_test_name'])] ?? (string) $row['sub_test_name'])
                        : (string) ($row['test_name'] ?? '');
                    $report['criticalTests'][] = [
                        'test' => $decode($testName),
                        'result' => ucwords($decode($valueOfRow($row))),
                    ];
                }
            }
            if ($result['reason_for_sample_rejection'] != '') {
                $report['rejectionReason'] = (string) $result['rejection_reason_name'];
            } elseif ($resultPdfNote !== '') {
                // The test type's interpretation note (ISO 15189 7.4.1.6 item 9).
                $report['interpretation'] = $resultPdfNote;
            }

            // Only on a single-test report: each card of a multi-test report names its own signers.
            if (!$isMultiTest) {
                if ($reviewer = $signer($result['result_reviewed_by'])) {
                    $report['signatures'][] = ['role' => _translate('Reviewed By')] + $reviewer + [
                        'date' => $dateTime($result['result_reviewed_datetime'])
                            ?: $dateTime($result['sample_tested_datetime']),
                    ];
                }
                if ($reviser = $signer($result['revised_by'])) {
                    $report['signatures'][] = ['role' => _translate('Report Revised By')] + $reviser + [
                        'date' => $dateTime($result['revised_on'], 'd/M/Y'),
                    ];
                }
                $approvedOn = $dateTime($result['result_approved_datetime']);
                if ($approvedOn !== '' && ($approver = $signer($result['result_approved_by']))) {
                    $report['signatures'][] = ['role' => _translate('Approved By')] + $approver
                        + ['date' => $approvedOn];
                }
            }

            $filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
            $bytes = $renderer->render($reportLayout->document($report));
            if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Could not write the result PDF');
            }
            $pages[] = $filename;
            $page++;
            $printRecorder->printed($result, ResultPrintRecorder::event('Custom Test', $result));
        }
        if ($pages !== []) {
            ContainerRegistry::get(PdfJoiner::class)->joinFiles($pages, $resultFile);
        }
        $printRecorder->save(($_POST['answer'] ?? '') === 'json');
    } catch (Throwable $e) {
        if (is_file($resultFile)) {
            unlink($resultFile);
        }
        throw $e;
    } finally {
        MiscUtility::removeDirectory($pathFront);
    }
    if ($pages !== []) {
        // A download token for download.php, or the details the print page asks for.
        echo $printRecorder->answer($resultFile, ($_POST['answer'] ?? '') === 'json');
    }
}
