<?php

use App\Services\ApiService;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Services\STS\TokensService;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\ContainerRegistry;

header('Content-Type: application/json');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var TokensService $stsTokensService */
$stsTokensService = ContainerRegistry::get(TokensService::class);

$payload = [];

try {
    /** @var ServerRequestInterface $request */
    $request = AppRegistry::get('request');

    // Throttle token minting per source IP. The mint gate (X-API-KEY) is derivable
    // from the domain, so cap how fast anyone can ask for tokens. Legitimate LIS
    // instances mint rarely (createToken returns a cached token while valid), so
    // this limit is generous and only bites abuse/flooding.
    if (\App\Utilities\RateLimitUtility::exceeded('get-token:' . \App\Utilities\RateLimitUtility::clientIp(), 30, 60)) {
        throw new SystemException('Too many token requests; please retry shortly.', 429);
    }

    $data = $apiService->getJsonFromRequest($request, true);

    $apiRequestId  = $apiService->getHeader($request, 'X-Request-ID');
    $transactionId = $apiRequestId ?? MiscUtility::generateULID();

    $labId = $data['labId'] ?? null;

    if (empty($labId)) {
        throw new SystemException('Lab ID is missing in the request', 400);
    }
    $labId = (int) $labId;

    // The lab's row stays locked from the check to the token handed out, so a
    // setup key connecting the lab meanwhile cannot hand its new token to a
    // request that proved itself with the old one.
    $db->beginTransaction();
    $locked = true;
    $db->rawQueryOne('SELECT facility_id FROM facility_details WHERE facility_id = ? FOR UPDATE', [$labId]);

    // Authorize the mint request, strongest proof first:
    //   1. Possession proof -- the LIS returns its current sts_token in X-STS-Token.
    //      That marks the lab connected (TokensService::CONNECTED_KEY).
    //   2. The X-API-KEY every LIS sends. Anyone who knows the STS address can work
    //      it out, so it gets a token only for a lab that never proved itself: an
    //      older LIS that sends no token. A connected lab without its token needs a
    //      setup key (remote/v2/connect.php).
    $authorized = false;

    $presentedStsToken = trim((string) $request->getHeaderLine('X-STS-Token'));
    if ($presentedStsToken !== '' && $stsTokensService->tokenHeldByFacility($presentedStsToken, $labId)) {
        $authorized = true;
        $stsTokensService->recordTokenShown($labId);
    }

    $apiKey = $request->getHeaderLine('X-API-Key');
    $intelisSyncApiKey = $general->getIntelisSyncAPIKey();
    $apiKeyValid = !empty($apiKey)
        && !empty($intelisSyncApiKey)
        && hash_equals((string) $intelisSyncApiKey, (string) $apiKey);

    if (!$authorized && $stsTokensService->isConnected($labId)) {
        // Every LIS sends the API key. Only such a request is recorded, so a
        // request with nothing at all cannot list a lab as needing a key.
        if ($apiKeyValid) {
            $stsTokensService->recordRefusal($labId);
        }
        $db->commitTransaction();
        $locked = false;
        // 403, not 401: the LIS reads it as "ask for a setup key", also when it
        // holds no token at all.
        throw new SystemException("Lab $labId is connected, and no token of its own was sent. It needs a setup key.", 403);
    }

    if (!$authorized && $apiKeyValid) {
        $authorized = true;
    }

    if (!$authorized) {
        throw new SystemException('Unauthorized: Invalid API Key', 401);
    }

    $token = $stsTokensService->createToken($labId);
    $db->commitTransaction();
    $locked = false;
    if ($token === '') {
        // No lab with this id on this STS. Answer with an error, so the lab
        // keeps the token it holds instead of saving an empty one.
        throw new SystemException("No lab with id $labId on this STS", 404);
    }

    $payload = [
        'status' => 'success',
        'token' => $token
    ];
} catch (Throwable $e) {
    if ($locked ?? false) {
        $db->rollbackTransaction();
    }
    $payload = [
        'status' => 'error',
        'error' => _translate('Unable to process the request')
    ];

    LoggerUtility::logError($e->getFile() . ":" . $e->getLine() . ":" . $e->getMessage(), [
        'last_db_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError(),
        'exception' => $e,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'stacktrace' => $e->getTraceAsString()
    ]);
    throw new SystemException($e->getMessage(), $e->getCode(), $e);
}

// Every lab fetches its token on every sync run, so this is an empty poll. The
// response is never passed in: it is the lab's bearer token, and 'all' capture
// would otherwise write it to disk.
$general->addApiTracking(
    $transactionId,
    'system',
    0,
    'get-token',
    null,
    $_SERVER['REQUEST_URI'],
    JsonUtility::encodeUtf8Json($data),
    null,
    'json',
    $labId,
    emptyPoll: true
);

echo ApiService::generateJsonResponse($payload, $request);
