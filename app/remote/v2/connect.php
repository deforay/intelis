<?php

// A LIS connects to this STS with a setup key from an STS admin. The key
// names the lab, so the answer is the lab's id, its name and a new token.
// An STS older than this page answers 404, and the LIS then falls back to
// its lab picker.

use App\Services\ApiService;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\RateLimitUtility;
use App\Exceptions\SystemException;
use App\Services\STS\TokensService;
use App\Services\STS\SetupKeyService;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;

header('Content-Type: application/json');
header('Cache-Control: no-store');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

// A key is 16 digits. This limit, with keys that last 7 days, keeps guessing
// one out of reach.
if (RateLimitUtility::exceeded('sts-connect:' . RateLimitUtility::clientIp(), 10, 60)) {
    throw new SystemException('Too many setup key attempts; please retry shortly.', 429);
}

if (!$general->isSTSInstance()) {
    throw new SystemException('This server is not an STS', 404);
}

$data = $apiService->getJsonFromRequest($request, true);
$transactionId = $apiService->getHeader($request, 'X-Request-ID') ?? MiscUtility::generateULID();

$labId = ContainerRegistry::get(SetupKeyService::class)->redeem((string) ($data['setupKey'] ?? ''));
$lab = $labId === null ? null : $db->rawQueryOne(
    "SELECT facility_id, facility_name FROM facility_details
        WHERE facility_id = ? AND facility_type = 2 AND status = 'active'",
    [$labId]
);
if ($lab === null) {
    // 401, never 404: the LIS reads 404 as an STS without setup keys.
    LoggerUtility::logInfo('A setup key was refused', ['labId' => $labId]);
    throw new SystemException('This setup key is wrong, used, replaced or expired', 401);
}

$token = ContainerRegistry::get(TokensService::class)->connectLab($labId);

$general->activityLog(
    'sts-lab-connected',
    "Lab {$lab['facility_name']} (id $labId) connected with a setup key",
    'facility'
);
// The answer holds the lab's token, so it is never passed in.
$general->addApiTracking(
    $transactionId,
    'system',
    1,
    'sts-connect',
    null,
    $_SERVER['REQUEST_URI'] ?? '',
    null,
    null,
    'json',
    $labId
);

echo ApiService::generateJsonResponse([
    'status' => 'success',
    'labId' => $labId,
    'labName' => $lab['facility_name'],
    'token' => $token,
], $request);
