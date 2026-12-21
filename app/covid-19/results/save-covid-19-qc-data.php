<?php

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;




/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$tableName = "qc_covid19";
$tableName1 = "qc_covid19_tests";
$primaryKey = "qc_id";
$primaryKey1 = "qc_test_id";

//var_dump($_POST);

try {
    // A cloud-LIS operator, or a LIS user with a lab, saves QC data only for
    // their own lab, and changes only their own lab's QC records. Checked
    // before the record's test rows are deleted.
    // Decoded once, so every write is to the record checked
    $qcId = (int) base64_decode((string) ($_POST['qcDataId'] ?? ''));
    $inLab = $general->labAdminScopeWhere('lab_id');
    if ($inLab !== '') {
        $ownLab = (int) ($_SESSION['labId'] ?? 0);
        // Compared as sent: MySQL would store "5.9" as lab 6
        if ($ownLab <= 0 || (string) ($_POST['labName'] ?? '') !== (string) $ownLab) {
            throw new SystemException(_translate('You can save QC data only for your own lab'), 403);
        }
        if (!empty($_POST['qcDataId'])) {
            $own = $db->rawQueryOne(
                "SELECT qc_id FROM $tableName WHERE qc_id = ? AND $inLab",
                [$qcId]
            );
            if (empty($own)) {
                throw new SystemException(_translate('This QC record was not found'), 404);
            }
        }
    }

    // A tester this session's lab may not name is not saved: see dropPostedSignersOutOfScope().
    // The tester a record holds stays, though they may have moved lab since.
    $held = $qcId > 0 ? $db->rawQueryOne("SELECT tested_by FROM $tableName WHERE qc_id = ?", [$qcId]) : null;
    ContainerRegistry::get(\App\Services\UsersService::class)
        ->dropPostedSignersOutOfScope(['testerName'], ['testerName' => $held['tested_by'] ?? null]);

    if (isset($_POST['qcCode']) && trim((string) $_POST['qcCode']) !== "") {

        // Stored as the request forms store it, through the input purifier,
        // so every page reads the column the same way
        $sent = $_POST['testingPoint'] ?? '';
        $testingPoint = is_scalar($sent) && (string) $sent !== '' ? _sanitizeInput((string) $sent) : null;
        $data = ['unique_id'             => MiscUtility::generateULID(), 'qc_code'               => $_POST['qcCode'], 'testkit'               => base64_decode((string) $_POST['testKit']), 'lot_no'                => $_POST['lotNo'], 'expiry_date'           => DateUtility::isoDateFormat($_POST['expiryDate']), 'lab_id'                => $_POST['labName'], 'testing_point'                => $testingPoint, 'tested_by'             => $_POST['testerName'], 'qc_received_datetime'    => date("Y-m-d H:i:00", strtotime((string) $_POST['receivedOn'])), 'qc_tested_datetime'    => date("Y-m-d H:i:00", strtotime((string) $_POST['testedOn'])), 'created_on'            => DateUtility::getCurrentDateTime(), 'updated_datetime'            => DateUtility::getCurrentDateTime()];
        $exist = false;
        if (isset($_POST['qcDataId']) && $_POST['qcDataId'] != "") {
            /* Suppose while edit they can change the testkit means prev data not needed so we can rease it from DB */
            $exist = $db->rawQueryOne("SELECT qc_id FROM $tableName1 WHERE qc_id = ?", [$qcId]);
            if (isset($exist) && !empty($exist['qc_id'])) {
                $db->whereEq("qc_id", $exist['qc_id']);
                $db->delete($tableName1);
            }

            unset($data['unique_id']);
            unset($data['created_on']);

            $db->whereEq($primaryKey, $qcId);
            $db->update($tableName, $data);
            $lastId = $qcId;
        } else {
            if (!empty($_POST['qcKey'])) {
                $data['qc_code_key'] = $_POST['qcKey'];
            }
            $lastId = $db->insert($tableName, $data);
        }

        //var_dump($lastId);die;
        if ($lastId > 0) {
            foreach ($_POST['testLabel'] as $key => $row) {
                if (isset($_POST['testResults'][$key]) && $_POST['testResults'][$key] != "") {
                    $subData = ["qc_id"         => $lastId, "test_label"    => $row, "test_result"   => $_POST['testResults'][$key]];

                    $db->insert($tableName1, $subData);
                }
            }

            $_SESSION['alertMsg'] = _translate("Covid-19 QC test kit saved successfully");
            $general->activityLog('Covid-19 qc data', $_SESSION['userName'] . ' added new qc data for ' . $_POST['qcCode'], 'covid19-results');
        }
    }
    header("Location:covid-19-qc-data.php");
} catch (Exception $exc) {
    error_log($exc->getMessage());
    throw $exc;
}
