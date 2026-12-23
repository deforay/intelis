<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Helpers\BatchWorksheet;
use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

if (empty($_GET['type'])) {
    throw new SystemException(_translate('Invalid test type') . ' - ' . ($_GET['type'] ?? _translate("Unspecified")), 500);
} elseif (empty($_GET['id'])) {
    throw new SystemException(_translate('Invalid Batch'), 500);
}

$id = MiscUtility::desqid((string) $_GET['id']);
// desqid() hands back an empty array when the id in the URL cannot be decoded. Say so
// instead of falling through every branch below and returning a blank page.
if (empty($id) || !is_numeric($id)) {
    throw new SystemException(_translate('Invalid Batch'), 500);
}
// The batch id is in the link: every sample in the batch, or an empty batch, must be the user's.
// Printing marks the batch, and a TB batch's pools, as printed.
$batchSampleIds = ContainerRegistry::get(SampleAccessService::class)
    ->batchSamplesTheUserMayPrint((string) $_GET['type'], (int) $id);

// Only what the worksheet uses. Its header does not name the creator.
$bQuery = "SELECT b_d.batch_code,
                    b_d.lab_assigned_batch_code,
                    b_d.request_created_datetime,
                    b_d.machine,
                    b_d.position_type,
                    b_d.label_order,
                    b_d.control_names,
                    b_d.batch_attributes,
                    b_d.printed_datetime
                FROM batch_details as b_d
                WHERE b_d.batch_id=?";
$bResult = $db->rawQueryOne($bQuery, [$id]);
if (empty($bResult)) {
    throw new SystemException(_translate('Invalid Batch'), 500);
}

$pdf = ContainerRegistry::get(BatchWorksheet::class)->pdf(
    $bResult,
    (int) $id,
    (string) $_GET['type'],
    $batchSampleIds,
    compact: true
);
$filename = MiscUtility::cleanFileName('BATCH-' . trim((string) $bResult['batch_code']) . '-' . date('d-m-Y-h-i-s')
    . '-' . MiscUtility::generateRandomString(5) . '.pdf');
if (!headers_sent()) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    // Patient data: no shared cache keeps a copy
    header('Cache-Control: private, no-store');
}
echo $pdf;

if (empty($bResult['printed_datetime'])) {
    $db->rawQuery(
        'UPDATE batch_details SET printed_datetime = ? WHERE batch_id = ?',
        [DateUtility::getCurrentDateTime(), $id]
    );
}
