<?php

// api/v1.1/result-pdf.php
// The report of one approved or rejected sample, for a user who reads it in the app.

use App\Exceptions\SystemException;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\ApiService;
use App\Services\ApiUserScope;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\ResultPdfService;
use App\Services\ResultQrCodeService;
use App\Services\TestsService;
use App\Services\UsersService;
use App\Utilities\JsonUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;
use Slim\Psr7\Request;

// The token decides who asks. A web session sent with the request stays as saved, and
// neither narrows nor widens what the report page finds.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$_SESSION = [];

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var Request $request */
$request = AppRegistry::get('request');

// The page that makes each report, and the web page whose privilege it needs.
$reports = [
    'vl' => ['VL', '/vl/results/generate-result-pdf.php', '/vl/results/vl-print-results.php'],
    'eid' => ['EID', '/eid/results/generate-result-pdf.php', '/eid/results/eid-print-results.php'],
];

$transactionId = MiscUtility::generateULID();
$authToken = ApiService::extractBearerToken($request);
$user = $usersService->findUserByApiToken($authToken);
$userId = (string) ($user['user_id'] ?? '');
$origJson = $apiService->getJsonFromRequest($request);
$testType = null;
$pdf = null;

$answer = ['status' => 'failed', 'timestamp' => time(), 'transactionId' => $transactionId];
try {
    $input = JsonUtility::isJSON($origJson) ? JsonUtility::decodeJson($origJson, true) : [];
    $testType = $input['testType'] ?? null;
    $uniqueId = $input['uniqueId'] ?? null;
    if (!is_string($testType) || !isset($reports[$testType]) || !is_string($uniqueId) || trim($uniqueId) === '') {
        throw new SystemException(_translate('Invalid request'), 400);
    }
    [$testName, $reportPage, $printPage] = $reports[$testType];
    if (!$usersService->roleMayOpen((int) ($user['role_id'] ?? 0), $printPage)) {
        throw new SystemException(_translate('You do not have permission to perform this action.'), 403);
    }

    $table = TestsService::getTestTableName($testType);
    $primaryKey = TestsService::getPrimaryColumn($testType);
    // The samples that fetch-results gives this user.
    [$scopeSql, $scopeParams] = ApiUserScope::of($user, $facilitiesService->getStoredFacilityMap($userId))
        ->requestsAndResults();
    $readSample = static function (string $column, int|string $value) use (
        $db,
        $table,
        $primaryKey,
        $scopeSql,
        $scopeParams
    ): array {
        $samples = $db->rawQuery(
            "SELECT vl.$primaryKey AS id, vl.sample_code, vl.remote_sample_code, vl.result_status
                FROM $table AS vl WHERE vl.$column = ? AND $scopeSql",
            [$value, ...$scopeParams]
        );
        // Nothing in form_eid keeps unique_id unique. Two samples with one ID could show another patient.
        if (count($samples ?: []) !== 1) {
            throw new SystemException(_translate('Sample not found'), 404);
        }
        $sample = $samples[0];
        if (!ResultQrCodeService::isReleased($sample)) {
            throw new SystemException(_translate('This result has no approved report now. Ask the laboratory.'), 409);
        }
        return $sample;
    };
    $sample = $readSample('unique_id', trim($uniqueId));
    $report = ContainerRegistry::get(ResultPdfService::class)->view($reportPage, (int) $sample['id'], masked: false);
    // The sample can move to another clinic, or lose its approval, while the report is made.
    $readSample($primaryKey, (int) $sample['id']);
    if ($report === null) {
        throw new SystemException(_translate('Unable to generate result PDF'), 404);
    }

    $codes = array_unique(array_filter([$sample['sample_code'], $sample['remote_sample_code']]));
    // Names the sample and never the patient, as a print does.
    $general->activityLog(
        'view-result',
        sprintf(
            _translate('%1$s opened the %2$s report of sample %3$s in the app'),
            $user['user_name'] ?? $userId,
            _translate($testName),
            implode(' / ', $codes)
        ),
        'view-test-result',
        $userId
    );
    $pdf = $report;
    $answer['status'] = 'success';
} catch (SystemException $e) {
    // As in every endpoint, a refusal is HTTP 200 and the outcome is in status.
    $refused = $e->getCode() >= 400 && $e->getCode() < 500;
    $answer['error'] = $refused ? $e->getMessage() : _translate('Unable to generate result PDF');
    if (!$refused) {
        LoggerUtility::logError($e->getMessage(), ['transactionId' => $transactionId, 'trace' => $e->getTraceAsString()]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    $answer['error'] = _translate('Unable to generate result PDF');
    LoggerUtility::logError($e->getMessage(), ['transactionId' => $transactionId, 'trace' => $e->getTraceAsString()]);
}

// The log of API calls keeps the answer without the report.
$general->addApiTracking(
    $transactionId,
    $userId,
    $pdf === null ? 0 : 1,
    'result-pdf',
    is_string($testType) && isset($reports[$testType]) ? $testType : null,
    $_SERVER['REQUEST_URI'],
    $origJson,
    JsonUtility::encodeUtf8Json($answer),
    'json',
    null,
    null,
    $authToken
);

if ($pdf !== null) {
    $answer['data'] = ['uniqueId' => trim((string) $uniqueId), 'pdf' => base64_encode($pdf)];
}
echo ApiService::generateJsonResponse($answer, $request, ['Cache-Control' => 'no-store']);
