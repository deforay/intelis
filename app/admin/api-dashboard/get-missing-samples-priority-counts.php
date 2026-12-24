<?php
// get-missing-samples-priority-counts.php
use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

require_once __DIR__ . '/_missing-samples-query.php';

try {
    // The totals of the list below them, so they follow the same filters.
    ['from' => $from, 'params' => $params] = _missingSamplesQuery($_POST);

    $priorityQuery = "
        SELECT
            SUM(CASE WHEN DATEDIFF(NOW(), t.request_created_datetime) > 7 THEN 1 ELSE 0 END) as high,
            SUM(CASE WHEN DATEDIFF(NOW(), t.request_created_datetime) BETWEEN 4 AND 7 THEN 1 ELSE 0 END) as medium,
            SUM(CASE WHEN DATEDIFF(NOW(), t.request_created_datetime) <= 3 THEN 1 ELSE 0 END) as low,
            COUNT(*) as total
        $from";

    $counts = $db->rawQueryOne($priorityQuery, $params);

    echo JsonUtility::encodeUtf8Json($counts);

} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);
    echo JsonUtility::encodeUtf8Json(['error' => 'Failed to load priority counts']);
}
