<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\ImportedSampleMatcher;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$tableName = "temp_sample_import";

// A changed test date can change whether the sample's recorded result is kept, so the
// row is matched again with its new date. The screen then says what processing does.
$restage = static function (array $tempSampleIds) use ($db): void {
    $tempSampleIds = array_values(array_filter($tempSampleIds, fn($id): bool => is_numeric(trim((string) $id))));
    if ($tempSampleIds === []) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($tempSampleIds), '?'));
    $rows = $db->rawQuery(
        "SELECT temp_sample_id, module, sample_code, lab_id, sample_tested_datetime
            FROM temp_sample_import
            WHERE temp_sample_id IN ($placeholders) AND imported_by = ? AND LOWER(sample_type) = 's'",
        array_merge($tempSampleIds, [$_SESSION['userId'] ?? ''])
    ) ?: [];
    $matcher = ContainerRegistry::get(ImportedSampleMatcher::class);
    foreach ($rows as $row) {
        $staged = $matcher->stage((string) $row['module'], [
            'sample_code' => $row['sample_code'],
            'lab_id' => $row['lab_id'],
            'sample_tested_datetime' => $row['sample_tested_datetime'],
        ]);
        unset($staged['sample_code'], $staged['lab_id'], $staged['sample_tested_datetime']);
        $db->whereEq('temp_sample_id', $row['temp_sample_id']);
        $db->update('temp_sample_import', $staged);
    }
};

try {
    $result = 0;

    // Handle bulk sample test date updates
    if (isset($_POST['bulkSampleTestDate']) && isset($_POST['tempSampleIds'])) {
        $sampleTestDate = $_POST['bulkSampleTestDate'];
        $tempSampleIds = explode(',', (string) $_POST['tempSampleIds']);

        // Validate all IDs are numeric to prevent injection
        $validIds = array_filter($tempSampleIds, fn($id): bool => is_numeric(trim((string) $id)));

        if ($validIds !== []) {
            $placeholders = str_repeat('?,', count($validIds) - 1) . '?';
            // Only this user's staged rows.
            $updateQuery = "UPDATE temp_sample_import SET sample_tested_datetime = ?
                WHERE temp_sample_id IN ($placeholders) AND imported_by = ?";

            $params = array_merge([$sampleTestDate], array_values($validIds), [$_SESSION['userId'] ?? '']);
            $result = $db->rawQuery($updateQuery, $params);

            if ($result !== false && $db->getLastErrno() === 0) {
                $restage($validIds);
                echo "1"; // Success
            } else {
                echo "0"; // Failed
            }
        } else {
            echo "0"; // No valid IDs
        }
        return;
    }



    // Handle clearing sample test date
    if (isset($_POST['clearSampleTestDate']) && isset($_POST['tempsampleId'])) {
        $tempSampleId = $_POST['tempsampleId'];

        $updateQuery = "UPDATE temp_sample_import SET sample_tested_datetime = NULL
            WHERE temp_sample_id = ? AND imported_by = ?";
        $result = $db->rawQuery($updateQuery, [$tempSampleId, $_SESSION['userId'] ?? '']);

        if ($result !== false && $db->getLastErrno() === 0) {
            $restage([$tempSampleId]);
            echo "1"; // Success
        } else {
            echo "0"; // Failed
        }
        return;
    }

    // Handle single sample test date update
    if (isset($_POST['sampleTestDate']) && isset($_POST['tempsampleId'])) {
        $sampleTestDate = $_POST['sampleTestDate'];
        $tempSampleId = $_POST['tempsampleId'];

        $updateQuery = "UPDATE temp_sample_import SET sample_tested_datetime = ?
            WHERE temp_sample_id = ? AND imported_by = ?";
        $result = $db->rawQuery($updateQuery, [$sampleTestDate, $tempSampleId, $_SESSION['userId'] ?? '']);

        if ($result !== false && $db->getLastErrno() === 0) {
            $restage([$tempSampleId]);
            echo "1"; // Success
        } else {
            echo "0"; // Failed
        }
        return;
    }

    // Handle sample code update
    if (isset($_POST['sampleCode']) && trim((string) $_POST['sampleCode']) !== '') {
        // Matched again, as when the file was read: in the row's own module and lab.
        $staged = $db->rawQueryOne(
            "SELECT module, lab_id, sample_tested_datetime FROM temp_sample_import
                WHERE temp_sample_id = ? AND imported_by = ?",
            [$_POST['tempsampleId'], $_SESSION['userId'] ?? '']
        );
        if (!empty($staged)) {
            $data = ContainerRegistry::get(ImportedSampleMatcher::class)->stage((string) $staged['module'], [
                'sample_code' => trim((string) $_POST['sampleCode']),
                'lab_id' => $staged['lab_id'],
                'sample_tested_datetime' => $staged['sample_tested_datetime'],
                'facility_id' => null,
            ]);
            $db->whereEq('temp_sample_id', (int) $_POST['tempsampleId']);
            $result = $db->update($tableName, $data);
        }
    } elseif (isset($_POST['sampleType']) && trim((string) $_POST['sampleType']) !== '') {
        $db->whereEq('temp_sample_id', (int) $_POST['tempsampleId']);
        $db->whereEq('imported_by', (string) ($_SESSION['userId'] ?? ''));
        $result = $db->update($tableName, ['sample_type' => trim((string) $_POST['sampleType'])]);
    }

    echo $result;
} catch (Exception $e) {
    LoggerUtility::log("error", $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
    echo "0"; // Return failure on exception
}
