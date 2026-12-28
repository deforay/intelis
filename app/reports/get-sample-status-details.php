<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\SpreadsheetUtility;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\SampleStatusDetailsService;
use App\Utilities\ExportJobUtility;

// The page asked for a background export: queue it and answer at once, so the
// user can move on while bin/export-worker.php runs this same script.
if (ExportJobUtility::queueRequested(__FILE__)) {
	return;
}

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

try {
    /** @var SampleStatusDetailsService $details */
    $details = ContainerRegistry::get(SampleStatusDetailsService::class);

    // The test type and status are checked against known values before
    // anything else, and AJAX requests bypass the access control layer, so the
    // privilege is checked here once the test type is known.
    $req = $details->resolveRequest($_POST);
    if (!SampleStatusDetailsService::canView($req['testType'])) {
        throw new SystemException(_translate('You do not have permission to perform this action.'), 403);
    }

    // This only reads the session. Letting it go keeps the user's other pages from waiting.
    session_write_close();

    $columns = SampleStatusDetailsService::columns($req['status'], $req['testType']);
    $columnKeys = array_keys($columns);

    if (($_POST['section'] ?? '') === 'export') {
        $filePath = TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Sample-Status-' . $req['testType'] . '-' . $req['status']
            . '-'
            . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';
        $writer = new XlsxWriter();
        $writer->openToFile($filePath);
        $writer->addRow(SpreadsheetUtility::row(array_values($columns)));
        foreach ($details->streamSamples($req) as $row) {
            ExportJobUtility::tick();
            $writer->addRow(SpreadsheetUtility::row(array_map('_plainText', array_values($row))));
        }
        $writer->close();
        echo _downloadToken($filePath);
    } else {
        // DataTables server-side request. The sort column is an index into this
        // status's own column list, never a name taken from the request.
        $offset = max(0, (int) ($_POST['start'] ?? 0));
        $limit = (int) ($_POST['length'] ?? 25);
        if ($limit <= 0 || $limit > 1000) {
            $limit = 25;
        }
        $order = $_POST['order'][0] ?? [];
        $orderKey = null;
        if (is_array($order) && isset($order['column'])) {
            $orderKey = $columnKeys[(int) $order['column']] ?? null;
        }
        $orderDir = is_array($order) ? (string) ($order['dir'] ?? 'asc') : 'asc';
        $search = is_array($_POST['search'] ?? null) ? (string) ($_POST['search']['value'] ?? '') : '';

        $result = $details->getSamples($req, $offset, $limit, $search, $orderKey, $orderDir);

        $escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $data = [];
        foreach ($result['rows'] as $row) {
            $data[] = array_map($escape, array_values($row));
        }
        echo JsonUtility::encodeUtf8Json([
            'draw' => (int) ($_POST['draw'] ?? 0),
            'recordsTotal' => $result['total'],
            'recordsFiltered' => $result['filtered'],
            'data' => $data,
        ]);
    }
} catch (Throwable $e) {
    LoggerUtility::logError($e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery()
    ]);
    echo JsonUtility::encodeUtf8Json(['error' => _translate('Unable to load the samples right now')]);
}
