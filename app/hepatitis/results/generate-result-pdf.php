<?php

use const COUNTRY\DRC;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;
use const COUNTRY\CAMEROON;
use App\Exceptions\SystemException;
use App\Services\ResultQrCodeService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use const COUNTRY\SOUTH_SUDAN;
use App\Services\CommonService;
use const COUNTRY\SIERRA_LEONE;
use App\Services\DatabaseService;
use App\Helpers\Pdf\PdfJoiner;
use App\Services\ResultPrintRecorder;
use App\Registries\ContainerRegistry;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$arr = $general->getGlobalConfig();
$formId = (int) $general->getGlobalConfig('vl_form');

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

//set print time
$printedTime = date('Y-m-d H:i:s');
$expStr = explode(" ", $printedTime);
$printDate = DateUtility::humanReadableDateFormat($expStr[0]);
$printDateTime = $expStr[1];
$mFieldArray = [];
if (isset($arr['r_mandatory_fields']) && trim((string) $arr['r_mandatory_fields']) !== '') {
	$mFieldArray = explode(',', (string) $arr['r_mandatory_fields']);
}
//set query
$allQuery = $_SESSION['hepatitisPrintQuery'] ?? '';
if (isset($_POST['id']) && trim((string) $_POST['id']) !== '') {

	$searchQuery = "SELECT vl.*,f.*,
				l.facility_name as labName,
				l.facility_state as labState,
				l.facility_district as labCounty,
				l.facility_logo as facilityLogo,
				rip.i_partner_name,
				rsrr.rejection_reason_name ,
				u_d.user_name as reviewedBy,
				a_u_d.user_name as approvedBy,
				rfs.funding_source_name,
				c.iso_name as nationality,
				rst.sample_name,
				testres.test_reason_name as reasonForTesting,
				i.machine_name AS instrument_machine_name
				FROM form_hepatitis as vl
				LEFT JOIN r_countries as c ON vl.patient_nationality=c.id
				LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
				LEFT JOIN facility_details as l ON l.facility_id=vl.lab_id
				LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
				LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
				LEFT JOIN r_hepatitis_test_reasons as testres ON testres.test_reason_id=vl.reason_for_hepatitis_test
				LEFT JOIN r_hepatitis_sample_rejection_reasons as rsrr ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
				LEFT JOIN r_implementation_partners as rip ON rip.i_partner_id=vl.implementing_partner
				LEFT JOIN r_funding_sources as rfs ON rfs.funding_source_id=vl.funding_source
				LEFT JOIN r_hepatitis_sample_type as rst ON rst.sample_id=vl.specimen_type
				LEFT JOIN instruments as i ON (
					(vl.instrument_id IS NOT NULL AND vl.instrument_id != '' AND i.instrument_id = vl.instrument_id)
					OR (
						(vl.instrument_id IS NULL OR vl.instrument_id = '')
						AND i.machine_name = vl.hepatitis_test_platform
					)
				)
				WHERE vl.hepatitis_id IN(" . $db->inIntList($_POST['id']) . ")";

	// Facility isolation: a mapped STS user only gets PDFs for their own
	// facilities. No-op on LIS and for unmapped (all-access) users.
	if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
		$searchQuery .= " AND vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
	}
	if ($labScope = $general->labScopeWhere('vl')) {
		$searchQuery .= " AND $labScope";
	}

	$searchQuery .= " GROUP BY vl.hepatitis_id";
	// One page per sample, in the order they were picked. MySQL keeps no order by itself.
	$searchQuery .= " ORDER BY FIELD(vl.hepatitis_id, " . $db->inIntList($_POST['id']) . ")";
} else {
	$searchQuery = $allQuery;
}
// echo($searchQuery);die;
$requestResult = ContainerRegistry::get(ResultQrCodeService::class)->forReader($db->query($searchQuery));
if (trim((string) ($_POST['id'] ?? '')) === '' && count($requestResult) > 100) {
    throw new SystemException(_translate('Maximum of 100 results allowed to print at a time'), 400);
}

$fileArray = [RWANDA => 'pdf/result-pdf-rwanda.php'];

$pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
MiscUtility::makeDirectory($pathFront);
$pages = [];
$page = 1;
// Saves the print once the PDF is written: see ResultPrintRecorder. A standalone
// install's first print also sets the dispatch date.
$printRecorder = new ResultPrintRecorder(
	$db,
	$general,
	'form_hepatitis',
	'hepatitis_id',
	[
		'hcv_vl_count', 'hbv_vl_count', 'result_status', 'is_sample_rejected', 'reason_for_sample_rejection',
		'lab_tech_comments',
	],
	isset($_POST['source']) && trim((string) $_POST['source']) === 'print',
	['result_dispatched_datetime']
);
$resultFilename = 'InteLIS-Hepatitis-Test-result-' . date('d-M-Y-H-i-s') . "-" . MiscUtility::generateRandomString(6) . '.pdf';
$resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
// A print that fails, at any step, leaves no report and no pages behind.
try {
	foreach ($requestResult as $result) {
		// The page prints the sample, or returns when it gets no page, and calls
		// $printRecorder->printed() once it writes the sample's page.
		require($fileArray[$formId]);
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
