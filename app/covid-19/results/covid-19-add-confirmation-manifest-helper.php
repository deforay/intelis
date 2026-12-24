<?php

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;

$module = 'C19';
/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$tableName1 = "covid19_positive_confirmation_manifest";
$tableName2 = "form_covid19";

$sampleIds = MiscUtility::postedIds($_POST['sampleCode'] ?? null);

if (count($sampleIds) > 0 && ($_POST['packageCode'] ?? '') != '') {
    $db->beginTransaction();
    try {
        // The ids are posted. The user must be allowed to change each sample:
        // the user's facilities and, in cloud-LIS, the user's lab. All are
        // checked before the manifest is made, so a refused save leaves no
        // empty manifest behind.
        ContainerRegistry::get(SampleAccessService::class)->assertCanChangeAll('covid19', $sampleIds);

        $packageNo = $_POST['packageCode'];
        $data = ['manifest_code'             =>  $packageNo, 'manifest_status'           =>  'pending', 'module'                    =>  $module, 'added_by'                  =>  $_SESSION['userId'], 'request_created_datetime'  =>  DateUtility::getCurrentDateTime()];

        $db->insert($tableName1, $data);
        $lastConfirmationManifestId = $db->getInsertId();

        foreach ($sampleIds as $sample) {
            $sampleQuery = "SELECT covid19_id, sample_collection_date, sample_package_code, province_id, sample_code, positive_test_manifest_code FROM form_covid19 where covid19_id IN (" . $db->inIntList($sample) . ") ORDER BY covid19_id";
            $sampleResult = $db->rawQueryOne($sampleQuery);
            if (isset($sampleResult['covid19_id']) && $sampleResult['covid19_id'] != '' && ($sampleResult['positive_test_manifest_code'] == null || $sampleResult['positive_test_manifest_code'] == '' || $sampleResult['positive_test_manifest_code'] == 'null')) {
                $covid19Data = [];
                $covid19Data['positive_test_manifest_id']   = $lastConfirmationManifestId;
                $covid19Data['positive_test_manifest_code'] = $packageNo;
                $db->whereEq('covid19_id', $sampleResult['covid19_id']);
                $db->update($tableName2, $covid19Data);
            }
        }
        $db->commitTransaction();
    } catch (Throwable $exc) {
        $db->rollbackTransaction();
        throw $exc;
    }
    $_SESSION['alertMsg'] = "Manifest details added successfully";
    header("Location:/covid-19/results/covid-19-confirmation-manifest.php");
} else {
    $_SESSION['alertMsg'] = "Please select the sample id to processed";
    header("Location:/covid-19/results/covid-19-add-confirmation-manifest.php");
}
