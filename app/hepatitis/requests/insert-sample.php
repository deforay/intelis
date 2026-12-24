<?php

use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\HepatitisService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Services\TestRequestsService;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);
$response = "0";
try {
    // Start transaction
    $db->beginTransaction();
    $_POST['insertOperation'] = true;
    // The lab the add save will keep: on a LIS, the operator's own lab, not a posted one.
    $_POST['labId'] = ContainerRegistry::get(CommonService::class)->resolveRequestLabId($_POST['labId'] ?? null);
    // The add save fills in this row and no other one. A save tried again gets the same row.
    $inserted = ContainerRegistry::get(SampleAccessService::class)->reserveOnce(
        'hepatitis',
        $_POST,
        fn(): mixed => $hepatitisService->insertSample($_POST, true)
    );
    $response = $inserted['id'];
    // Commit transaction
    $db->commitTransaction();
    // Assign the code now, not at the next cron run (see assignCodeNow)
    ContainerRegistry::get(TestRequestsService::class)->assignCodeNow($inserted);
} catch (Throwable $exception) {
    // Rollback transaction in case of error
    $db->rollbackTransaction();
    LoggerUtility::logError($exception->getMessage(), [
        'exception' => $exception,
        'file' => $exception->getFile(), // File where the error occurred
        'line' => $exception->getLine(), // Line number of the error
        'stacktrace' => $exception->getTraceAsString()
    ]);
}

echo $response;
