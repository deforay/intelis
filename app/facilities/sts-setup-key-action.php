<?php

declare(strict_types=1);

// Creates or cancels a lab's setup key, from the lab edit page on the STS.

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\STS\SetupKeyService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// AJAX routes bypass the ACL middleware. The global CSRF middleware still
// protects this POST, and this explicit privilege check protects direct calls.
_requirePrivilege('/facilities/edit-facility.php');

/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$input = (array) _sanitizeInput($request->getParsedBody());
$action = (string) ($input['action'] ?? '');
$labId = (int) ($input['facilityId'] ?? 0);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
/** @var SetupKeyService $setupKeys */
$setupKeys = ContainerRegistry::get(SetupKeyService::class);

$fail = static function (int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['status' => 'error', 'error' => ['message' => $message]], JSON_THROW_ON_ERROR);
    exit;
};

if (strtoupper($request->getMethod()) !== 'POST') {
    $fail(405, _translate('This action requires POST.'));
}
// A setup key gets a lab's token, so only an STS admin makes one.
if (!$general->isSTSInstance() || (int) ($_SESSION['roleId'] ?? 0) !== 1) {
    $fail(403, _translate('Only an STS admin can manage setup keys.'));
}
$lab = ContainerRegistry::get(DatabaseService::class)->rawQueryOne(
    'SELECT facility_name FROM facility_details WHERE facility_id = ? AND facility_type = 2',
    [$labId]
);
if (empty($lab)) {
    $fail(404, _translate('No testing lab with this id.'));
}
$labName = (string) $lab['facility_name'];

switch ($action) {
    case 'create':
        $key = $setupKeys->create($labId, 'user:' . (string) ($_SESSION['userId'] ?? ''));
        $general->activityLog('sts-setup-key-created', "Created a setup key for lab $labName (id $labId)", 'facility');
        echo json_encode([
            'status' => 'success',
            'setupKey' => $key,
            'expiresAt' => $setupKeys->waitingKeyExpiry($labId),
        ], JSON_THROW_ON_ERROR);
        break;

    case 'cancel':
        $setupKeys->revoke($labId);
        $general->activityLog(
            'sts-setup-key-cancelled',
            "Cancelled the setup key for lab $labName (id $labId)",
            'facility'
        );
        echo json_encode(['status' => 'success'], JSON_THROW_ON_ERROR);
        break;

    default:
        $fail(422, _translate('The requested action is invalid.'));
}
