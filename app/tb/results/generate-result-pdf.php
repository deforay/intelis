<?php

use App\Exceptions\SystemException;
use App\Helpers\Pdf\PdfJoiner;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\GeoLocationsService;
use App\Services\ResultPrintRecorder;
use App\Services\TbService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;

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

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);

/** @var TbService $tbService */
$tbService = ContainerRegistry::get(TbService::class);

$arr = $general->getGlobalConfig();
$formId = (int) $general->getGlobalConfig('vl_form');

// The samples picked, or else every sample the print list shows, in its order.
if (isset($_POST['id']) && trim((string) $_POST['id']) !== '') {
    $ids = explode(',', (string) $_POST['id']);
} else {
    $ids = array_column(empty($_SESSION['tbPrintQuery']) ? [] : $db->query($_SESSION['tbPrintQuery']), 'tb_id');
    if (count($ids) > 100) {
        throw new SystemException(_translate('Maximum of 100 results allowed to print at a time'), 400);
    }
}
$searchQuery = "SELECT tb.*, f.*,
        ft.facility_type_name as facilityType,
        g_d_s.geo_name as province,
        g_d_d.geo_name as district,
        l.facility_name as labName,
        l.facility_emails as labEmail,
        l.address as labAddress,
        l.facility_mobile_numbers as labPhone,
        l.facility_state as labState,
        l.facility_district as labCounty,
        l.facility_logo as facilityLogo,
        l.report_format as reportFormat,
        l.facility_attributes,
        rip.i_partner_name,
        rsrr.rejection_reason_name,
        requestor_user.user_name as requestedBy,
        reviewer_user.user_name as reviewedBy,
        reviewer_user.user_id as reviewedByUserId,
        reviewer_user.user_signature as reviewedBySignature,
        approver_user.user_name as approvedBy,
        approver_user.user_id as approvedByUserId,
        approver_user.user_signature as approvedBySignature,
        reviser_user.user_name as revisedBy,
        reviser_user.user_id as revisedByUserId,
        reviser_user.user_signature as revisedBySignature,
        tester_user.user_name as testedBy,
        tester_user.user_id as testedByUserId,
        tester_user.user_signature as testedBySignature,
        rfs.funding_source_name,
        rst.sample_name,
        testres.test_reason_name as reasonForTesting,
        r_c_a.recommended_corrective_action_name

    FROM form_tb as tb
    LEFT JOIN facility_details as f ON tb.facility_id=f.facility_id
    LEFT JOIN facility_type as ft ON f.facility_type=ft.facility_type_id
    LEFT JOIN facility_details as l ON l.facility_id=tb.lab_id
    LEFT JOIN geographical_divisions as g_d_s ON g_d_s.geo_id = f.facility_state_id
    LEFT JOIN geographical_divisions as g_d_d ON g_d_d.geo_id = f.facility_district_id
    LEFT JOIN user_details as reviewer_user ON reviewer_user.user_id=tb.result_reviewed_by
    LEFT JOIN user_details as approver_user ON approver_user.user_id=tb.result_approved_by
    LEFT JOIN user_details as reviser_user ON reviser_user.user_id=tb.revised_by
    LEFT JOIN user_details as tester_user ON tester_user.user_id = tb.tested_by
    LEFT JOIN user_details as requestor_user ON requestor_user.user_id=tb.request_created_by
    LEFT JOIN r_tb_test_reasons as testres ON testres.test_reason_id=tb.reason_for_tb_test
    LEFT JOIN r_tb_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=tb.reason_for_sample_rejection
    LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=tb.recommended_corrective_action
    LEFT JOIN r_implementation_partners as rip ON rip.i_partner_id=tb.implementing_partner
    LEFT JOIN r_funding_sources as rfs ON rfs.funding_source_id=tb.funding_source
    LEFT JOIN r_tb_sample_type as rst ON rst.sample_id=tb.specimen_type
    WHERE tb.tb_id IN(" . $db->inIntList($ids) . ")";
// Facility isolation: a mapped STS user only gets PDFs for their own
// facilities. No-op on LIS and for unmapped (all-access) users.
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $searchQuery .= " AND tb.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}
if ($labScope = $general->labScopeWhere('tb')) {
    $searchQuery .= " AND $labScope";
}
$requestResult = $db->query($searchQuery);
$place = array_flip(array_map(intval(...), $ids));
usort($requestResult, static fn(array $a, array $b): int => $place[$a['tb_id']] <=> $place[$b['tb_id']]);

// Track QR page views if applicable
if (isset($_POST['type']) && $_POST['type'] == "qr" && !empty($requestResult)) {
    try {
        $general->trackQRPageViews('tb', $requestResult[0]['tb_id'], $requestResult[0]['sample_code']);
    } catch (Throwable $e) {
        // The result still opens when its view cannot be counted
        LoggerUtility::logError('Could not record a QR page view: ' . $e->getMessage());
    }
}

// Set mandatory field array
$mFieldArray = [];
if (isset($arr['r_mandatory_fields']) && trim((string) $arr['r_mandatory_fields']) !== '') {
    $mFieldArray = explode(',', (string) $arr['r_mandatory_fields']);
}

// Report format files by country/form ID
$fileArray = [
    SOUTH_SUDAN => 'pdf/result-pdf-ssudan.php',
    SIERRA_LEONE => 'pdf/result-pdf-sierraleone.php',
    RWANDA => 'pdf/result-pdf-rwanda.php',
    BURKINA_FASO => 'pdf/result-pdf-burkina-faso.php'
];

$pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
MiscUtility::makeDirectory($pathFront);
$pages = [];
$page = 1;
// Saves the print once the PDF is written: see ResultPrintRecorder. A standalone
// install's first print also sets the dispatch date. Each test's result is in
// tb_tests.
$printRecorder = new ResultPrintRecorder(
    $db,
    $general,
    'form_tb',
    'tb_id',
    [
        'result', 'xpert_mtb_result', 'tb_lam_result', 'result_status', 'is_sample_rejected',
        'reason_for_sample_rejection', 'lab_tech_comments',
    ],
    isset($_POST['source']) && trim((string) $_POST['source']) === 'print',
    ['result_dispatched_datetime'],
    resultsInOtherRows: true
);
$resultFilename = 'InteLIS-TB-Test-result-' . date('d-M-Y-H-i-s') . "-" . MiscUtility::generateRandomString(6) . '.pdf';
$resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
// A print that fails, at any step, leaves no report and no pages behind.
try {
    foreach ($requestResult as $result) {
        // A reprint shows when the result was last printed
        $printedTime = DateUtility::isDateValid($result['result_printed_datetime'])
            ? $result['result_printed_datetime']
            : DateUtility::getCurrentDateTime();
        [$printDate, $printDateTime] = explode(' ', (string) $printedTime);
        $printDate = DateUtility::humanReadableDateFormat($printDate);

        // The lab's own choice of form, or else the country's. A country with no form
        // of its own prints the South Sudan one. A lab's setting may hold its
        // letterhead in place of a form's name.
        $selectedReportFormats = json_decode((string) $result['reportFormat'], true) ?: [];
        $reportFormat = $selectedReportFormats['tb'] ?? null;
        if (!in_array($reportFormat, $fileArray, true)) {
            $reportFormat = $fileArray[$formId] ?? $fileArray[SOUTH_SUDAN];
        }
        // The form prints the sample, or skips it when it gets no page, and calls
        // $printRecorder->printed() once it writes the sample's page.
        include __DIR__ . DIRECTORY_SEPARATOR . $reportFormat;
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
