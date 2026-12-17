<?php

declare(strict_types=1);

// Setup wizard: connects this LIS to its STS with a setup key, before the
// first admin is saved. Answers with the result and the lab's name.

use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;
use Psr\Http\Message\ServerRequestInterface;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Only while setup is still open: once an admin exists, this page does nothing.
$db->whereEq('role_id', 1);
if ((int) $db->getValue('user_details', 'count(*)') !== 0) {
    http_response_code(403);
    echo json_encode(['result' => 'closed']);
    exit;
}

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$input = (array) _sanitizeInput($request->getParsedBody());
$stsUrl = trim((string) ($input['remoteURL'] ?? ''));
if (filter_var($stsUrl, FILTER_VALIDATE_URL) === false) {
    echo json_encode(['result' => LabConnectService::FAILED]);
    exit;
}

$connection = ContainerRegistry::get(LabConnectService::class)
    ->connect($stsUrl, (string) ($input['setupKey'] ?? ''));

echo json_encode([
    'result' => $connection['result'],
    'labName' => $connection['labName'] ?? null,
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
