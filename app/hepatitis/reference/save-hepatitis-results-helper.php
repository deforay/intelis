<?php

use App\Utilities\DateUtility;
use App\Services\ActivityLogService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;




/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

$tableName = "r_hepatitis_results";
$primaryKey = "result_id";
// print_r(base64_decode($_POST['resultId']));die;
// Read before the save, so the activity log lists what changed.
/** @var ActivityLogService $activityLog */
$activityLog = ContainerRegistry::get(ActivityLogService::class);
$activityId = (int) base64_decode((string) ($_POST['resultId'] ?? ''));
$activityBefore = $activityLog->row('r_hepatitis_results', 'result_id', $activityId);

try {
	if (isset($_POST['resultName']) && trim((string) $_POST['resultName']) !== "") {
		$data = ['result' 		=> ($_POST['resultName']), 'status' 	    => $_POST['resultStatus'], 'updated_datetime' 	=> DateUtility::getCurrentDateTime()];
		if (isset($_POST['resultId']) && $_POST['resultId'] != "") {
			$db->whereEq($primaryKey, (string) base64_decode((string) $_POST['resultId']));
			$lastId = $db->update($tableName, $data);
		} else {
			$db->insert($tableName, $data);
			$lastId = $db->getInsertId();
		}

		if ($lastId > 0) {
			$_SESSION['alertMsg'] = _translate("Hepatitis Results details saved successfully");
			$activityLog->recordRowSave(
			    'hepatitis-result-save',
			    ($activityBefore === null ? 'Added ' : 'Updated ') . 'Hepatitis result ' . $_POST['resultName'],
			    'hepatitis-result',
			    'r_hepatitis_results',
			    'result_id',
			    $activityBefore === null ? (int) $db->getInsertId() : $activityId,
			    'result',
			    $activityBefore, [], ['result', 'status']
			);
		}
	}
	header("Location:hepatitis-results.php");
} catch (Exception $e) {
	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	throw $e;
}
