<?php

declare(strict_types=1);

// Setup wizard: connects this LIS to its STS with a setup key, before the
// first admin is saved. Answers with the result and the lab's name. Without
// a key it only asks the STS whether it takes setup keys.

use App\Registries\AppRegistry;
use App\Services\UsersService;
use App\Services\ConfigService;
use App\Services\DatabaseService;
use App\Utilities\LoggerUtility;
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

/** @var ConfigService $configService */
$configService = ContainerRegistry::get(ConfigService::class);

$savedUrl = static fn(): string => (string) ($configService->getSavedConfig()['remoteURL'] ?? '');

// The STS takes a key only once: never use one when its address could not be saved.
// An address already saved needs no write.
if (!LabConnectService::sameSts($savedUrl(), $stsUrl) && !$configService->canSave()) {
    LoggerUtility::logError('Setup did not use the setup key: the configuration file cannot be written.', [
        'file' => $configService->getConfigFile(),
    ]);
    echo json_encode(['result' => LabConnectService::FAILED]);
    exit;
}

// Saves the address, just before the token, once the STS took the key. Until then the
// earlier STS, its address and its token stay in use: a refused key, a slow STS or
// a stopped request changes nothing. Returns what puts the earlier address back.
$saveAddress = static function () use ($configService, $labConnect, $savedUrl, $stsUrl): ?callable {
    // Read again: sts-setup may have changed it while the STS was asked.
    $earlier = $savedUrl();
    if (LabConnectService::sameSts($earlier, $stsUrl)) {
        return null;
    }
    return $labConnect->changeAddress(
        static fn() => $configService->updateConfig(['remoteURL' => $stsUrl]),
        static fn() => $configService->updateConfig(['remoteURL' => $earlier])
    );
};

try {
    $connection = $labConnect->connect($stsUrl, $setupKey, $saveAddress);
} catch (Throwable $e) {
    LoggerUtility::logError('Setup could not save the connection to the STS: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    $connection = ['result' => LabConnectService::FAILED];
}

echo json_encode([
    'result' => $connection['result'],
    'labName' => $connection['labName'] ?? null,
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
