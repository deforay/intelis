<?php

use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;
use App\Services\SampleAccessService;
use App\Services\CommonService;
use App\Services\BulkResultStatusService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var BulkResultStatusService $bulkResultStatusService */
$bulkResultStatusService = ContainerRegistry::get(BulkResultStatusService::class);
$tableName = "form_generic";
try {


    // Sanitized values from $request object
    /** @var ServerRequestInterface $request */
    $request = AppRegistry::get('request');
    $_POST = _sanitizeInput($request->getParsedBody());

    $id = explode(",", (string) $_POST['id']);

    // The ids are posted. The user must be allowed to change each sample: the
    // user's facilities and, in cloud-LIS, the user's lab. All are checked
    // before any is changed.
    ContainerRegistry::get(SampleAccessService::class)->assertCanChangeAll('generic-tests', $id);
    $counter = count($id);
    for ($i = 0; $i < $counter; $i++) {
        $db->where('sample_id', $id[$i]);
        $currentRow = $db->getOne($tableName, ['result_approved_by', 'tested_by', 'result_reviewed_by']);

        $status = [];
        if (!empty($_POST['status'])) {
            $status = [
                'result_status' => $_POST['status'],
                'result_approved_datetime' => DateUtility::getCurrentDateTime(),
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
                'data_sync' => 0
            ];
            if ($_POST['status'] == REJECTED) {
                $status['result'] = '';
                $status['is_sample_rejected'] = 'yes';
                $status['reason_for_sample_rejection'] = $_POST['rejectedReason'];
            } else {
                $status['is_sample_rejected'] = 'no';
                $status['reason_for_sample_rejection'] = null;
            }

            $db->where('sample_id', $id[$i]);
            $db->update($tableName, $status);
        }
        $result = $id[$i];

        $userData = $bulkResultStatusService->getBulkUserData($currentRow, $_POST);
        if ($userData !== []) {
            $userData['last_modified_datetime'] = DateUtility::getCurrentDateTime();
            $userData['data_sync'] = 0;

            $db->where('sample_id', $id[$i]);
            $db->update($tableName, $userData);
        }


        //Add event log
        $eventType = 'update-sample-status';
        $action = $_SESSION['userName'] . ' updated VL samples status';
        $resource = 'generic-results';
        $general->activityLog($eventType, $action, $resource);
    }
} catch (Exception $exc) {
    // A refusal, such as a sample of another lab, is answered as one, not as a failure.
    if ($exc instanceof SystemException && $exc->getCode() >= 400 && $exc->getCode() < 500) {
        throw $exc;
    }
    error_log($exc->getMessage());
}
echo _escapeRequestValue($result);
