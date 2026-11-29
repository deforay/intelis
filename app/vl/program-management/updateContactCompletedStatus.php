<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;
use App\Services\SampleAccessService;
use App\Services\DatabaseService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$tableName = "form_vl";
try {
    // Read as a number, as the check reads it: anything else matches no sample.
    $id = is_scalar($_POST['id'] ?? null) ? (int) $_POST['id'] : 0;
    // The id is posted: the user's facilities and, in cloud-LIS, the user's lab.
    ContainerRegistry::get(SampleAccessService::class)->assertCanChange('vl', $id);
    $status = ['contact_complete_status' => $_POST['value']];
    $db->whereEq('vl_sample_id', $id);
    $db->update($tableName, $status);
    $result = $id;
} catch (Throwable $exc) {
    // A refusal, such as a sample of another lab, is answered as one, not as a failure.
    if ($exc instanceof SystemException && $exc->getCode() >= 400 && $exc->getCode() < 500) {
        throw $exc;
    }
    LoggerUtility::log("error", $exc->getMessage(), [
        'file' => $exc->getFile(),
        'line' => $exc->getLine(),
        'trace' => $exc->getTraceAsString(),
    ]);
}
echo htmlspecialchars((string) $result);
