<?php

use App\Services\EidService;
use App\Utilities\MiscUtility;
use App\Utilities\SpreadsheetUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;


ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

try {
    $fileName = preg_replace('/[^A-Za-z0-9.]/', '-', (string) $_FILES['requestFile']['name']);
    $fileName = str_replace(" ", "-", $fileName);
    $ranNumber = MiscUtility::generateRandomString(12);
    $extension = MiscUtility::getFileExtension($fileName);
    $fileName = $ranNumber . "." . $extension;

    MiscUtility::makeDirectory(TEMP_PATH . DIRECTORY_SEPARATOR . "import-request", 0777, true);

    if (move_uploaded_file($_FILES['requestFile']['tmp_name'], TEMP_PATH . DIRECTORY_SEPARATOR . "import-request" . DIRECTORY_SEPARATOR . $fileName)) {

        try {
            $resultArray = SpreadsheetUtility::readRowsByColumnLetter(TEMP_PATH . DIRECTORY_SEPARATOR . "import-request" . DIRECTORY_SEPARATOR . $fileName);
        } catch (InvalidArgumentException $notXlsx) {
            // Nothing imported yet, so send them back to upload it again
            $_SESSION['alertMsg'] = $notXlsx->getMessage();
            header("Location:/eid/requests/eid-bulk-import-request.php");
            exit;
        }

        /** @var EidService $eidService */
        $eidService = ContainerRegistry::get(EidService::class);
        foreach ($resultArray as $rowData) {
            if (!empty($rowData['B'])) {
                $eidService->saveBulkImportRow($rowData);
            }
        }
        $_SESSION['alertMsg'] = "Data imported successfully";
    }
    header("Location:/eid/requests/eid-requests.php");
} catch (Exception $e) {
    LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ":" . $db->getLastError());
    LoggerUtility::logError($e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
    throw $e;
}
