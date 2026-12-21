<?php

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
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$tableName1 = "activity_log";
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
	$requestResult = $db->query($searchQuery);
}

if (empty($requestResult) || !$requestResult) {
	return null;
}

$currentDateTime = DateUtility::getCurrentDateTime();

//set print time
$printDate = DateUtility::humanReadableDateFormat($currentDateTime, true);

$currentDateTime = DateUtility::getCurrentDateTime();

$fileArray = [RWANDA => 'pdf/result-pdf-rwanda.php'];

$pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
MiscUtility::makeDirectory($pathFront);

$resultFilename = '';

$pages = [];
// What a print saves: stamps, counts and the event log. Each runs only once the
// lab's PDF is written, and only for a sample that printed a page, so a print
// that fails records nothing.
$afterPrint = [];
// The saves write only to the operator's lab's samples, as the samples were read,
// and only while a sample still holds the results its page printed: a result
// changed meanwhile has not been printed.
$printScope = $general->labScopeWhere('');
$savePrint = static function (array $sample, array $data, ?string $condition = null) use ($db, $printScope): void {
	$db->whereEq('cd4_id', $sample['cd4_id']);
	$db->whereEq('cd4_result', $sample['cd4_result']);
	$db->whereRaw('crag_test_results <=> ?', [$sample['crag_test_results'] ?? null]);
	if ($condition !== null) {
		$db->whereRaw($condition);
	}
	if ($printScope !== '') {
		$db->whereRaw($printScope);
	}
	$db->update('form_cd4', $data);
};
/**
 * The print stamps for the LIS ('lis') or the STS ('sts'), worked out from the
 * row as it is when they are saved, not as it was read: a print saved by
 * someone else meanwhile still counts. The first print sets the first-print
 * date and starts the count at 1, and each reprint adds 1. $firstPrintOnly are
 * set before the first-print date: MySQL sets columns left to right, so they
 * still see the date as it was.
 *
 * @param array<string, mixed> $firstPrintOnly
 * @return array<string, mixed>
 */
$printStamps = static function (string $place, array $firstPrintOnly) use ($db, $currentDateTime): array {
	$printedOn = "result_printed_on_{$place}_datetime";
	$count = "'$.result_printed_{$place}_count'";
	return $firstPrintOnly + [
		'form_attributes' => $db->func(
			"JSON_SET(COALESCE(form_attributes, JSON_OBJECT()), $count, IF($printedOn IS NULL, 1,"
			. " COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(form_attributes, $count)) AS UNSIGNED), 0) + 1))"
		),
		$printedOn => $db->func("COALESCE($printedOn, ?)", [$currentDateTime]),
		// A print saved meanwhile is newer, and keeps its time.
		'result_printed_datetime' => $db->func(
			'GREATEST(COALESCE(result_printed_datetime, ?), ?)',
			[$currentDateTime, $currentDateTime]
		),
	];
};
$page = 1;
$_SESSION['aliasPage'] = 1;
$pdfPrintCount = 0;
$resultFilename = 'InteLIS-CD4-Test-result-' . date('d-M-Y-H-i-s') . "-" . MiscUtility::generateRandomString(6) . '.pdf';
$resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
// A print that fails, at any step, leaves no report and no pages behind.
try {
	foreach ($requestResult as $result) {
		$savesBefore = count($afterPrint);
		$pagesBefore = count($pages);
		$existingAttributes = !empty($result['form_attributes']) ? json_decode($result['form_attributes'], true) : [];
		if ($general->isLISInstance()) {
			$pdfPrintCount = (int) ($existingAttributes['result_printed_lis_count'] ?? 0) + 1;
			// First print only: results-sender.php sends rows with data_sync = 0, so
			// without this the STS never receives the date its turnaround report
			// needs. A reprint is not a change the STS has to hear about again.
			$afterPrint[] = static fn () => $savePrint($result, $printStamps('lis', [
				'data_sync' => $db->func('IF(result_printed_on_lis_datetime IS NULL, 0, data_sync)'),
			]));
		} elseif ($general->isSTSInstance()) {
			$pdfPrintCount = (int) ($existingAttributes['result_printed_sts_count'] ?? 0) + 1;
			// First print only: the lab learns of an STS print only while the row is
			// still inside the request sync window, and that window is measured on
			// last_modified_datetime. A reprint carries nothing the lab has not
			// already had, and must not move a turnaround milestone. An edit saved while
			// the print ran is newer, and keeps its time.
			$afterPrint[] = static fn () => $savePrint($result, $printStamps('sts', [
				'last_modified_datetime' => $db->func(
					'IF(result_printed_on_sts_datetime IS NULL,'
					. ' GREATEST(COALESCE(last_modified_datetime, ?), ?), last_modified_datetime)',
					[$currentDateTime, $currentDateTime]
				),
			]));
		} else {
			// A standalone install keeps only the first print's date.
			$afterPrint[] = static fn () => $savePrint(
				$result,
				['result_printed_datetime' => $currentDateTime],
				"(result_printed_datetime IS NULL OR result_printed_datetime = '0000-00-00 00:00:00')"
			);
		}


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

		require($fileToInclude);
		// A sample with no result prints no page, and so saves nothing.
		if (count($pages) === $pagesBefore) {
			array_splice($afterPrint, $savesBefore);
		}
	}


	if ($pages !== []) {
		ContainerRegistry::get(PdfJoiner::class)->joinFiles($pages, $resultFile);
	}
	// All of the print's saves, or none of them.
	$db->beginTransaction();
	try {
		foreach ($afterPrint as $save) {
			$save();
		}
		$db->commitTransaction();
	} catch (Throwable $e) {
		$db->rollbackTransaction();
		throw $e;
	}
} catch (Throwable $e) {
	if (is_file($resultFile)) {
		unlink($resultFile);
	}
	throw $e;
} finally {
	MiscUtility::removeDirectory($pathFront);
}
echo _downloadToken(TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename);
