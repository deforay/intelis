<?php

use App\Services\ResultQrCodeService;
use App\Utilities\ListingFilterClauseBuilder;

use Psr\Http\Message\ServerRequestInterface;
use const COUNTRY\SOUTH_SUDAN;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\DRC;
use const COUNTRY\CAMEROON;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Helpers\Pdf\PdfJoiner;
use App\Services\ResultPrintRecorder;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

$tableName2 = "form_cd4";

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$arr = $general->getGlobalConfig();
//set mField Array
$mFieldArray = [];
if (isset($arr['r_mandatory_fields']) && trim((string) $arr['r_mandatory_fields']) !== '') {
	$mFieldArray = explode(',', (string) $arr['r_mandatory_fields']);
}

$requestResult = null;
if ((!empty($_POST['id'])) || !empty($_POST['sampleCodes'])) {

	$searchQuery = "SELECT vl.*,
					f.*,
					imp.i_partner_name,
					rst.sample_name,
					vltr.test_reason_name,
					vl.sample_code,
					l.facility_name as labName,
					l.report_format as reportFormat,
					f.facility_attributes as vl_facility_attributes,
					l.facility_attributes,
					reviewer_user.user_name as reviewedBy,
					approver_user.user_name as approvedBy,
					vl.last_modified_by as modifiedBy,
					reviser_user.user_name as revised,
					l.facility_logo as facilityLogo,
					rsrr.rejection_reason_name,
					funding.funding_source_name as funding_source_name,
					r_c_a.recommended_corrective_action_name,
					i.machine_name AS instrument_machine_name
					FROM form_cd4 as vl
					LEFT JOIN r_cd4_test_reasons as vltr ON vl.reason_for_cd4_testing = vltr.test_reason_id
					LEFT JOIN facility_details as f ON vl.facility_id = f.facility_id
					LEFT JOIN r_cd4_sample_types as rst ON rst.sample_id = vl.specimen_type
					LEFT JOIN user_details as reviewer_user ON reviewer_user.user_id = vl.result_reviewed_by
					LEFT JOIN user_details as approver_user ON approver_user.user_id = vl.result_approved_by
					LEFT JOIN user_details as reviser_user ON reviser_user.user_id = vl.revised_by
					LEFT JOIN facility_details as l ON l.facility_id = vl.lab_id
					LEFT JOIN r_implementation_partners as imp ON imp.i_partner_id = vl.implementing_partner
					LEFT JOIN r_funding_sources as funding ON funding.funding_source_id = vl.funding_source
					LEFT JOIN r_cd4_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id = vl.reason_for_sample_rejection
					LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action
					LEFT JOIN instruments as i ON (
					(vl.instrument_id IS NOT NULL AND vl.instrument_id != '' AND i.instrument_id = vl.instrument_id)
					OR (
						(vl.instrument_id IS NULL OR vl.instrument_id = '')
						AND i.machine_name = vl.cd4_test_platform
					)
				)";

	$searchQueryWhere = [];
	if (!empty($_POST['id'])) {
		$searchQueryWhere[] = " vl.cd4_id IN(" . $db->inIntList($_POST['id']) . ") ";
	}
	if (!empty($_POST['sampleCodes'])) {
		// Callers send a quoted list ('A', 'B'); a code may contain a comma.
		$searchQueryWhere[] = " vl.sample_code IN(" . ListingFilterClauseBuilder::quotedTextList($db, (string) $_POST['sampleCodes']) . ") ";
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
	$searchQuery .= " GROUP BY vl.cd4_id";
	// One page per sample, in the order they were picked. MySQL keeps no order by itself.
	$searchQuery .= !empty($_POST['id'])
		? " ORDER BY FIELD(vl.cd4_id, " . $db->inIntList($_POST['id']) . ")"
		: " ORDER BY FIELD(vl.sample_code, " . ListingFilterClauseBuilder::quotedTextList($db, (string) $_POST['sampleCodes']) . ")";
	$requestResult = ContainerRegistry::get(ResultQrCodeService::class)->forReader($db->query($searchQuery));
}

if (empty($requestResult) || !$requestResult) {
	return null;
}

$currentDateTime = DateUtility::getCurrentDateTime();

//set print time
$printDate = DateUtility::humanReadableDateFormat($currentDateTime, true);

$fileArray = [RWANDA => 'pdf/result-pdf-rwanda.php'];

$pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
MiscUtility::makeDirectory($pathFront);

$pages = [];
// Saves the print once the PDF is written: see ResultPrintRecorder.
$printRecorder = new ResultPrintRecorder(
	$db,
	$general,
	'form_cd4',
	'cd4_id',
	[
		'cd4_result', 'cd4_result_percentage', 'crag_test_results', 'result_status', 'is_sample_rejected',
		'reason_for_sample_rejection', 'lab_tech_comments',
	],
	isset($_POST['source']) && trim((string) $_POST['source']) === 'print'
);
$page = 1;
$resultFilename = 'InteLIS-CD4-Test-result-' . date('d-M-Y-H-i-s') . "-" . MiscUtility::generateRandomString(6) . '.pdf';
$resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
// A print that fails, at any step, leaves no report and no pages behind.
try {
	foreach ($requestResult as $result) {
		$selectedReportFormats = [];
		if (!empty($result['reportFormat'])) {
			$selectedReportFormats = json_decode((string) $result['reportFormat'], true);
		}

		$fileToInclude = $fileArray[$arr['vl_form']];
		if (!empty($selectedReportFormats) && !empty($selectedReportFormats['cd4'])) {
			$includedFile = realpath(__DIR__ . DIRECTORY_SEPARATOR . $selectedReportFormats['cd4']);
			if ($includedFile !== false && file_exists($includedFile) && is_file($includedFile)) {
				$fileToInclude = $includedFile;
			}
		}

		// The page calls $printRecorder->printed() once it writes the sample's page.
		require($fileToInclude);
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
echo $printRecorder->answer($resultFile, ($_POST['answer'] ?? '') === 'json');
