<?php

declare(strict_types=1);

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\STS\MetadataTokenGate;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// AJAX routes bypass the ACL middleware. The global CSRF middleware still
// protects this POST, and this explicit privilege check protects direct calls.
_requirePrivilege('/facilities/edit-facility.php');

/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
/** @var MetadataTokenGate $tokenGate */
$tokenGate = ContainerRegistry::get(MetadataTokenGate::class);

$fail = static function (int $code, string $message): never {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
};

if (strtoupper($request->getMethod()) !== 'POST') {
    $fail(405, _translate('This action requires POST.'));
}
if (!$general->isSTSInstance() || (int) ($_SESSION['roleId'] ?? 0) !== 1) {
    $fail(403, _translate('Only an STS admin can reset a lab\'s STS token.'));
}

$input = _sanitizeInput((array) $request->getParsedBody());
$labId = (int) ($input['facilityId'] ?? 0);
if (!$tokenGate->isLab($labId)) {
    $fail(404, _translate('This facility is not a testing lab.'));
}

$tokenGate->reset($labId);
$general->activityLog(
    'sts-token-reset',
    "Reset the STS token of lab {$labId}, and that it sends one",
    'facility'
);
echo json_encode([
    'status' => 'success',
    'message' => _translate('The STS token was reset. The lab gets a new one on its next sync.'),
]);
