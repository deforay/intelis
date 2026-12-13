<?php

// this file is included in /import-result/process-imported-results.php
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ON_HOLD;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\TestResultsService;
use App\Services\TestAttemptService;
use App\Services\ImportedSampleMatcher;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var TestResultsService $testResultsService */
$testResultsService = ContainerRegistry::get(TestResultsService::class);

/** @var TestAttemptService $attempts */
$attempts = ContainerRegistry::get(TestAttemptService::class);

/** @var ImportedSampleMatcher $sampleMatcher */
$sampleMatcher = ContainerRegistry::get(ImportedSampleMatcher::class);

$fileName = null;
$importedBy = $_SESSION['userId'];


try {
    $numberOfResults = 0;
    $arr = $general->getGlobalConfig();

    $importNonMatching = !(isset($arr['import_non_matching_sample']) && $arr['import_non_matching_sample'] == 'no');

    $instanceQuery = "SELECT * FROM s_vlsm_instance";
    $instanceResult = $db->query($instanceQuery);
    $result = '';
    $id = explode(",", (string) $_POST['value']);
    $totalIds = count($id);
    $status = explode(",", (string) $_POST['status']);
    $rejectedReasonId = explode(",", (string) $_POST['rejectReasonId']);
    if ($_POST['value'] != '' && !empty($_POST['value'])) {
        for ($i = 0; $i < $totalIds; $i++) {
            // Written in this pass only: a stale id from the row before is no sample of this one.
            $eidId = null;
            $sQuery = "SELECT * FROM temp_sample_import WHERE imported_by =? AND temp_sample_id= ?";
            $rResult = $db->rawQueryOne($sQuery, [$importedBy, (int) $id[$i]]);
            // An id that is not one of this user's staged rows is not processed.
            if (empty($rResult)) {
                continue;
            }
            $fileName = $rResult['import_machine_file_name'];

            if (isset($rResult['lab_tech_comments']) && $rResult['lab_tech_comments'] != "") {
                $comments = $rResult['lab_tech_comments']; //
                if ($_POST['comments'] != "") {
                    $comments .= " - " . $_POST['comments'];
                }
            } else {
                $comments = $_POST['comments'];
            }

            if (strtolower((string) $rResult['sample_type']) !== 's') {
                $data = ['control_code' => $rResult['sample_code'], 'lab_id' => $rResult['lab_id'], 'control_type' => $rResult['sample_type'], 'lot_number' => $rResult['lot_number'], 'lot_expiration_date' => $rResult['lot_expiration_date'], 'sample_tested_datetime' => $rResult['sample_tested_datetime'] ?? DateUtility::getCurrentDateTime(), 'result' => $rResult['result'], 'tested_by' => $_POST['testBy'], 'lab_tech_comments' => $comments, 'result_reviewed_by' => $rResult['result_reviewed_by'], 'result_reviewed_datetime' => DateUtility::getCurrentDateTime(), 'result_approved_by' => $_POST['appBy'], 'result_approved_datetime' => DateUtility::getCurrentDateTime(), 'vlsm_country_id' => $arr['vl_form'], 'file_name' => $rResult['import_machine_file_name'], 'imported_date_time' => $rResult['result_imported_datetime']];
                if ($status[$i] == REJECTED) {
                    $data['is_sample_rejected'] = 'yes';
                    $data['reason_for_sample_rejection'] = $rejectedReasonId[$i];
                    $data['result'] = null;
                } else {
                    $data['is_sample_rejected'] = 'no';
                    $data['reason_for_sample_rejection'] = null;
                }
                $data['status'] = $status[$i];


                $db->insert('eid_imported_controls', $data);
            } else {

                $data = [
                    'result_reviewed_by' => $_POST['reviewedBy'],
                    'lab_tech_comments' => $comments,
                    'lot_number' => $rResult['lot_number'],
                    'lot_expiration_date' => $rResult['lot_expiration_date'],
                    'result' => $rResult['result'],
                    'sample_tested_datetime' => $rResult['sample_tested_datetime'] ?? DateUtility::getCurrentDateTime(),
                    'lab_id' => $rResult['lab_id'],
                    'import_machine_file_name' => $rResult['import_machine_file_name'],
                    'manual_result_entry' => 'no',
                    'result_printed_datetime' => null,
                    'instrument_id' => $rResult['import_machine_name'],
                    'import_machine_name' => $rResult['import_machine_name']
                ];
                if ($status[$i] == ON_HOLD) {
                    $data['result_reviewed_by'] = $_POST['reviewedBy'];
                    $data['facility_id'] = $rResult['facility_id'];
                    $data['sample_code'] = $rResult['sample_code'];
                    $data['sample_type'] = $rResult['sample_type'];
                    $data['vl_test_platform'] = $rResult['vl_test_platform'];
                    $data['status'] = $status[$i];
                    $result = $db->insert('hold_sample_import', $data);
                } else {
                    $data['eid_test_platform'] = $rResult['vl_test_platform'];
                    // The assay the file named (staged in test_type); hold_sample_import has no column for it.
                    $data['assay_name'] = $rResult['test_type'] ?? null;
                    // A file result is a run of its own: nothing of an earlier analyzer run stays.
                    $data['instrument_model'] = null;
                    $data['instrument_serial'] = null;
                    $data['analyzer_run_id'] = null;
                    $data['analyzer_message'] = null;
                    $data['analyzer_readings'] = null;
                    $data['tested_by'] = $_POST['testBy'];
                    $data['sample_tested_datetime'] = $rResult['sample_tested_datetime'];
                    $data['last_modified_by'] = $rResult['result_reviewed_by'];
                    $data['last_modified_datetime'] = DateUtility::getCurrentDateTime();
                    $data['result_approved_by'] = $_POST['appBy'];
                    $data['result_approved_datetime'] = DateUtility::getCurrentDateTime();
                    $sampleVal = $rResult['sample_code'];

                    if ($status[$i] == REJECTED) {
                        $data['is_sample_rejected'] = 'yes';
                        $data['reason_for_sample_rejection'] = $rejectedReasonId[$i];
                        $data['result'] = null;
                    } else {
                        $data['is_sample_rejected'] = 'no';
                        $data['reason_for_sample_rejection'] = null;
                        $data['result'] = $rResult['result'];
                    }

                    // The sample in the lab the file was imported for; a code can be shared.
                    $match = $sampleMatcher->findForWrite('eid', $sampleVal, $rResult['lab_id'], $rResult['sample_tested_datetime'] ?? null);
                    if (!ImportedSampleMatcher::writable($match, $importNonMatching)) {
                        continue;
                    }
                    $data['result_status'] = $status[$i];
                    $data['sample_code'] = $rResult['sample_code'];

                    if ($match['id'] !== null) {
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['data_sync'] = 0;

                        // Retain the outgoing result before the import overwrites it. This path
                        // has no "already has a result" guard, so re-importing a file replaces
                        // whatever was there, including a failure.
                        $attempts->archive('eid', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

                        $db->whereEq('eid_id', $match['id']);
                        $result = $db->update("form_eid", $data);
                        $eidId = $match['id'];
                    } else {
                        $data['sample_code'] = $rResult['sample_code'];
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['vlsm_instance_id'] = $instanceResult[0]['vlsm_instance_id'];
                        // Created here, so this is its creation; an update above is not.
                        $data['request_created_datetime'] = DateUtility::getCurrentDateTime();
                        $eidId = $db->insert("form_eid", $data);
                    }
                    // Counted here too: rows written by this pass are not written again below.
                    $numberOfResults++;
                }
            }
            if (isset($eidId) && $eidId != "") {
                $db->insert('log_result_updates', ["user_id" => $_SESSION['userId'], "vl_sample_id" => $eidId, "test_type" => "eid", "result_method" => "import", "file_name" => $rResult['import_machine_file_name'], "updated_datetime" => DateUtility::getCurrentDateTime()]);
            }
            $db->whereEq('temp_sample_id', (int) $id[$i]);
            $result = $db->update("temp_sample_import", [
                'temp_sample_status' => 1,
            ] + ($eidId !== null ? ['matched_sample_id' => (int) $eidId] : []));
        }
        if (!empty($rResult) && MiscUtility::fileExists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name'])) {
            copy(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name'], UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name']);
        }
    }
    // Look up the per-row status/reject-reason the user submitted, keyed by
    // temp_sample_id. The POST arrays are aligned to the POST `value`
    // (temp_sample_id) array, so indexing them by the accepted-loop counter
    // below leaks a neighbouring row's status onto an unrelated valid result.
    $submittedStatusByTempId = [];
    $submittedRejectReasonByTempId = [];
    foreach ($id as $idx => $tempId) {
        $tempId = trim((string) $tempId);
        if ($tempId === '') {
            continue;
        }
        if (isset($status[$idx]) && $status[$idx] !== '') {
            $submittedStatusByTempId[$tempId] = $status[$idx];
        }
        if (isset($rejectedReasonId[$idx]) && $rejectedReasonId[$idx] !== '') {
            $submittedRejectReasonByTempId[$tempId] = $rejectedReasonId[$idx];
        }
    }

    // Accepted rows the loop above did not already write.
    $accQuery = "SELECT tsr.*
                    FROM temp_sample_import as tsr
                    WHERE imported_by = ? AND tsr.temp_sample_status = 0 AND tsr.result_status=7";
    $accResult = $db->rawQuery($accQuery, [$importedBy]);
    if ($accResult) {
        $counter = count($accResult);
        for ($i = 0; $i < $counter; $i++) {
            $match = $sampleMatcher->findForWrite(
                'eid',
                $accResult[$i]['sample_code'],
                $accResult[$i]['lab_id'],
                $accResult[$i]['sample_tested_datetime'] ?? null
            );
            if ($match['id'] === null) {
                continue;
            }
            $data = [
                'result_reviewed_datetime' => $accResult[$i]['result_reviewed_datetime'],
                'result_reviewed_by' => $_POST['reviewedBy'],
                'lab_tech_comments' => $_POST['comments'],
                'lot_number' => $accResult[$i]['lot_number'],
                'lot_expiration_date' => $accResult[$i]['lot_expiration_date'],
                'result' => $accResult[$i]['result'],
                'sample_tested_datetime' => $accResult[$i]['sample_tested_datetime'],
                'lab_id' => $accResult[$i]['lab_id'],
                'tested_by' => $_POST['testBy'],
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
                'last_modified_by' => $_SESSION['userId'] ?? null,
                'result_approved_by' => $_POST['appBy'],
                'result_approved_datetime' => DateUtility::getCurrentDateTime(),
                'import_machine_file_name' => $accResult[$i]['import_machine_file_name'],
                'manual_result_entry' => 'no',
                //'result_status'=>'7',
                'eid_test_platform' => $accResult[$i]['vl_test_platform'],
                'assay_name' => $accResult[$i]['test_type'] ?? null,
                'instrument_model' => null,
                'instrument_serial' => null,
                'analyzer_run_id' => null,
                'analyzer_message' => null,
                'analyzer_readings' => null,
                'import_machine_name' => $accResult[$i]['import_machine_name'],
            ];

            $tempId = (string) ($accResult[$i]['temp_sample_id'] ?? '');
            if ($accResult[$i]['result_status'] == REJECTED) {
                $data['is_sample_rejected'] = 'yes';
                $data['reason_for_sample_rejection'] = $submittedRejectReasonByTempId[$tempId] ?? null;
                $data['result'] = null;
            } else {
                $data['is_sample_rejected'] = 'no';
                $data['reason_for_sample_rejection'] = null;
                $data['result_status'] = $submittedStatusByTempId[$tempId] ?? 7;
            }

            $data['data_sync'] = 0;

            // Retain the outgoing result before the import overwrites it.
            $attempts->archive('eid', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

            $db->whereEq('eid_id', $match['id']);
            $result = $db->update("form_eid", $data);

            $numberOfResults++;

            if (MiscUtility::fileExists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'])) {
                copy(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'], UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name']);
            }
            $db->whereEq('temp_sample_id', $accResult[$i]['temp_sample_id']);
            $result = $db->update("temp_sample_import", ['temp_sample_status' => 1, 'matched_sample_id' => $match['id']]);
        }
    }

    if ($numberOfResults > 0) {
        $importedBy = $_SESSION['userId'] ?? 'AUTO';
        $testResultsService->resultImportStats($numberOfResults, $fileName, $importedBy);
    }

    echo "imported-statistics.php";
} catch (Exception $e) {
    LoggerUtility::logError($e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString()
    ]);
    throw $e;
}
