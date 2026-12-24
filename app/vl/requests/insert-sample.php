<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\VlService;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Services\TestRequestsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
$response = "0";
try {
    // Start transaction
    $db->beginTransaction();
    $_POST['insertOperation'] = true;
    // The lab the add save will keep: on a LIS, the operator's own lab, not a posted one.
    $_POST['labId'] = ContainerRegistry::get(CommonService::class)->resolveRequestLabId($_POST['labId'] ?? null);
    // The add save fills in this row and no other one. A save tried again gets the same row.
    $inserted = ContainerRegistry::get(SampleAccessService::class)->reserveOnce(
        'vl',
        $_POST,
        fn(): mixed => $vlService->insertSample($_POST, true)
    );
    $response = $inserted['id'];
    // Commit transaction
    $db->commitTransaction();
    // Assign the code now, not at the next cron run (see assignCodeNow)
    ContainerRegistry::get(TestRequestsService::class)->assignCodeNow($inserted);
} catch (Throwable $e) {
    // Rollback transaction in case of error
    $db->rollbackTransaction();
    if (!empty($db->getLastError())) {
        LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ":" . $db->getLastErrno() . ":" . $db->getLastError());
        LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ":" . $db->getLastQuery());
    }
    LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ':' . $e->getMessage(), [
        'exception' => $e,
        'file' => $e->getFile(), // File where the error occurred
        'line' => $e->getLine(), // Line number of the error
        'stacktrace' => $e->getTraceAsString()
    ]);
}

echo $response;
