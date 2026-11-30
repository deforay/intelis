<?php

use App\Services\Covid19Service;
use App\Utilities\MiscUtility;
use App\Utilities\SpreadsheetUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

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

    MiscUtility::makeDirectory(TEMP_PATH . DIRECTORY_SEPARATOR . "import-request");

    if (move_uploaded_file($_FILES['requestFile']['tmp_name'], TEMP_PATH . DIRECTORY_SEPARATOR . "import-request" . DIRECTORY_SEPARATOR . $fileName)) {

        try {
            $resultArray = SpreadsheetUtility::readRowsByColumnLetter(TEMP_PATH . DIRECTORY_SEPARATOR . "import-request" . DIRECTORY_SEPARATOR . $fileName);
        } catch (InvalidArgumentException $notXlsx) {
            // Nothing imported yet, so send them back to upload it again
            $_SESSION['alertMsg'] = $notXlsx->getMessage();
            header("Location:/covid-19/requests/covid-19-bulk-import-request.php");
            exit;
        }

        /** @var Covid19Service $covid19Service */
        $covid19Service = ContainerRegistry::get(Covid19Service::class);
        foreach ($resultArray as $rowData) {
            if (!empty($rowData['A'])) {
                $covid19Service->saveBulkImportRow($rowData);
            }
        }
        $_SESSION['alertMsg'] = "Data imported successfully";
    }
    header("Location:/covid-19/requests/covid-19-requests.php");
} catch (Exception $exc) {
    error_log($exc->getMessage());
    throw $exc;
}
