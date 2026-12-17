<?php

declare(strict_types=1);

// Setup wizard: connects this LIS to its STS with a setup key, before the
// first admin is saved. Answers with the result and the lab's name. Without
// a key it only asks the STS whether it takes setup keys.

use App\Registries\AppRegistry;
use App\Services\UsersService;
use App\Services\ConfigService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;
use Psr\Http\Message\ServerRequestInterface;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// Saving the first admin holds this lock while it checks for one, so setup
// cannot close while a connection is saved here. The request's end releases it.
// Only while setup is still open: once an admin exists, this page does nothing.
// The lock's query resets the query builder, so the admin filter comes after it.
$locked = $usersService->lockLoginIds();
$db->whereEq('role_id', 1);
if (!$locked || (int) $db->getValue('user_details', 'count(*)') !== 0) {
    http_response_code(403);
    echo json_encode(['result' => 'closed']);
    exit;
}

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$input = (array) _sanitizeInput($request->getParsedBody());
$stsUrl = rtrim(trim((string) ($input['remoteURL'] ?? '')), '/');
if (filter_var($stsUrl, FILTER_VALIDATE_URL) === false) {
    echo json_encode(['result' => LabConnectService::FAILED]);
    exit;
}

/** @var LabConnectService $labConnect */
$labConnect = ContainerRegistry::get(LabConnectService::class);
$setupKey = trim((string) ($input['setupKey'] ?? ''));
if ($setupKey === '') {
    echo json_encode(['result' => $labConnect->probe($stsUrl)]);
    exit;
}

$connection = $labConnect->connect($stsUrl, $setupKey);
if ($connection['result'] === LabConnectService::CONNECTED) {
    // The token belongs to this STS: keep its address with it, so the lists
    // and every later sync go to the STS that issued the token.
    ContainerRegistry::get(ConfigService::class)->updateConfig(['remoteURL' => $stsUrl]);
}

echo json_encode([
    'result' => $connection['result'],
    'labName' => $connection['labName'] ?? null,
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
