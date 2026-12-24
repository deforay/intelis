<?php

use App\Exceptions\SystemException;
use App\Helpers\Pdf\PdfJoiner;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\EidService;
use App\Services\ResultPrintRecorder;
use App\Services\ResultQrCodeService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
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

/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);
$eidResults = $eidService->getEidResults();

$arr = $general->getGlobalConfig();
$formId = (int) $general->getGlobalConfig('vl_form');

// When the report prints, as every form shows it
[$printDate, $printDateTime] = explode(' ', DateUtility::getCurrentDateTime());
$printDate = DateUtility::humanReadableDateFormat($printDate);

// Set mandatory field array
$mFieldArray = [];
if (isset($arr['r_mandatory_fields']) && trim((string) $arr['r_mandatory_fields']) !== '') {
    $mFieldArray = explode(',', (string) $arr['r_mandatory_fields']);
}

// The samples picked, or else every sample the print list shows, in its order.
if (isset($_POST['id']) && trim((string) $_POST['id']) !== '') {
    $ids = explode(',', (string) $_POST['id']);
} else {
    $ids = array_column(empty($_SESSION['eidPrintQuery']) ? [] : $db->query($_SESSION['eidPrintQuery']), 'eid_id');
    if (count($ids) > 100) {
        throw new SystemException(_translate('Maximum of 100 results allowed to print at a time'), 400);
    }
}
$searchQuery = "SELECT vl.*,f.*,
                l.facility_name as labName,
                l.report_format as reportFormat,
                l.facility_logo as facilityLogo,
                l.facility_attributes as vl_facility_attributes,
                rip.i_partner_name,
                rst.*,
                rsrr.rejection_reason_name ,
                r_c_a.recommended_corrective_action_name,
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
                JSON_UNQUOTE(JSON_EXTRACT(i.approved_by, '$.eid')) AS defaultApprovedBy,
                JSON_UNQUOTE(JSON_EXTRACT(i.reviewed_by, '$.eid')) AS defaultReviewedBy,
                i.machine_name AS instrument_machine_name
                FROM form_eid as vl
                LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
                LEFT JOIN facility_details as l ON l.facility_id=vl.lab_id
                LEFT JOIN user_details as reviewer_user ON reviewer_user.user_id=vl.result_reviewed_by
                LEFT JOIN user_details as approver_user ON approver_user.user_id=vl.result_approved_by
                LEFT JOIN user_details as reviser_user ON reviser_user.user_id=vl.revised_by
                LEFT JOIN user_details as tester_user ON tester_user.user_id = vl.tested_by
                LEFT JOIN r_eid_sample_type as rst ON rst.sample_id=vl.specimen_type
                LEFT JOIN r_eid_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
                LEFT JOIN r_implementation_partners as rip ON rip.i_partner_id=vl.implementing_partner
                LEFT JOIN instruments as i ON (
                    (vl.instrument_id IS NOT NULL AND vl.instrument_id != '' AND i.instrument_id = vl.instrument_id)
                    OR (
                        (vl.instrument_id IS NULL OR vl.instrument_id = '')
                        AND i.machine_name = vl.eid_test_platform
                    )
                )
                LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action
                WHERE vl.eid_id IN(" . $db->inIntList($ids) . ")";
// Facility isolation: a mapped STS user only gets PDFs for their own
// facilities. No-op on LIS and for unmapped (all-access) users.
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $searchQuery .= " AND vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}
if ($labScope = $general->labScopeWhere('vl')) {
    $searchQuery .= " AND $labScope";
}
$searchQuery .= " GROUP BY vl.eid_id";
$requestResult = ContainerRegistry::get(ResultQrCodeService::class)->forReader($db->query($searchQuery));
$place = array_flip(array_map(intval(...), $ids));
usort($requestResult, static fn(array $a, array $b): int => $place[$a['eid_id']] <=> $place[$b['eid_id']]);

// Report format files by country/form ID
$fileArray = [
    SOUTH_SUDAN => 'pdf/result-pdf-ssudan.php',
    SIERRA_LEONE => 'pdf/result-pdf-sierraleone.php',
    DRC => 'pdf/result-pdf-drc.php',
    CAMEROON => 'pdf/result-pdf-cameroon.php',
    RWANDA => 'pdf/result-pdf-rwanda.php',
    BURKINA_FASO => 'pdf/result-pdf-burkina-faso.php'
];

$pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
MiscUtility::makeDirectory($pathFront);
$pages = [];
$page = 1;
// Saves the print once the PDF is written: see ResultPrintRecorder. A standalone
// install's first print also sets the dispatch date.
$printRecorder = new ResultPrintRecorder(
    $db,
    $general,
    'form_eid',
    'eid_id',
    ['result', 'result_status', 'is_sample_rejected', 'reason_for_sample_rejection', 'lab_tech_comments'],
    isset($_POST['source']) && trim((string) $_POST['source']) === 'print',
    ['result_dispatched_datetime']
);
$resultFilename = 'InteLIS-EID-Test-result-' . date('d-M-Y-H-i-s') . "-" . MiscUtility::generateRandomString(6) . '.pdf';
$resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
// A print that fails, at any step, leaves no report and no pages behind.
try {
    foreach ($requestResult as $result) {
        $pdfPrintCount = $printRecorder->printNumber($result);

        // The lab's own choice of form, or else the country's. A country with no form
        // of its own prints the South Sudan one. A lab's setting may hold its
        // letterhead in place of a form's name.
        $selectedReportFormats = json_decode((string) $result['reportFormat'], true) ?: [];
        $reportFormat = $selectedReportFormats['eid'] ?? null;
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
