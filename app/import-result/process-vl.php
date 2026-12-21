<?php

// this file is included in /import-result/process-imported-results.php
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\ACCEPTED;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\TestResultsService;

use App\Registries\ContainerRegistry;
use App\Services\TestAttemptService;
use App\Services\ImportedSampleMatcher;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// A signer this session's lab may not name is not saved: see dropPostedSignersOutOfScope().
ContainerRegistry::get(\App\Services\UsersService::class)->dropPostedSignersOutOfScope(['appBy', 'reviewedBy', 'testBy']);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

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
    $printSampleCode = [];

    $importNonMatching = !(isset($arr['import_non_matching_sample']) && $arr['import_non_matching_sample'] == 'no');

    $instanceId = $general->getInstanceId();

    $id = explode(",", (string) $_POST['value']);
    $totalIds = count($id);
    $status = explode(",", (string) $_POST['status']);
    $rejectedReasonId = explode(",", (string) $_POST['rejectReasonId']);
    if ($_POST['value'] != '' && !empty($_POST['value'])) {
        for ($i = 0; $i < $totalIds; $i++) {
            // Written in this pass only: a stale id from the row before is no sample of this one.
            $vlSampleId = null;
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

                $data = [
                    'control_code' => $rResult['sample_code'],
                    'lab_id' => $rResult['lab_id'],
                    'control_type' => $rResult['sample_type'],
                    'lot_number' => $rResult['lot_number'],
                    'lot_expiration_date' => $rResult['lot_expiration_date'],
                    'sample_tested_datetime' => $rResult['sample_tested_datetime'],
                    'result_value_log' => $rResult['result_value_log'],
                    'result_value_absolute' => $rResult['result_value_absolute'],
                    'result_value_text' => $rResult['result_value_text'],
                    'result_value_absolute_decimal' => $rResult['result_value_absolute_decimal'],
                    'result' => $rResult['result'],
                    'tested_by' => $_POST['testBy'],
                    'lab_tech_comments' => $comments,
                    'result_reviewed_by' => $rResult['result_reviewed_by'],
                    'result_reviewed_datetime' => DateUtility::getCurrentDateTime(),
                    'result_approved_by' => $_POST['appBy'],
                    'result_approved_datetime' => DateUtility::getCurrentDateTime(),
                    'vlsm_country_id' => $arr['vl_form'],
                    'file_name' => $rResult['import_machine_file_name'],
                    'imported_date_time' => $rResult['result_imported_datetime'],
                    'is_sample_rejected' => 'no'
                ];

                if ($status[$i] == REJECTED) {
                    $data['is_sample_rejected'] = 'yes';
                    $data['reason_for_sample_rejection'] = $rejectedReasonId[$i];
                    $data['result_value_log'] = null;
                    $data['result_value_absolute'] = null;
                    $data['result_value_text'] = null;
                    $data['result_value_absolute_decimal'] = null;
                    $data['result'] = null;
                }

                $data['status'] = $status[$i];

                // Controls carry the same derived columns from the same parsers, so they
                // are checked on the same terms as a patient sample.
                $data = $vlService->sanitizeResultColumnsForWrite($data, 'import-result-vl-control');

                $db->insert('vl_imported_controls', $data);
            } else {

                $data = [
                    'result_reviewed_datetime' => $rResult['result_reviewed_datetime'],
                    'result_reviewed_by' => $_POST['reviewedBy'],
                    'lab_tech_comments' => $comments,
                    'lot_number' => $rResult['lot_number'],
                    'lot_expiration_date' => $rResult['lot_expiration_date'],
                    'result_value_log' => $rResult['result_value_log'],
                    'result_value_absolute' => $rResult['result_value_absolute'],
                    'result_value_text' => $rResult['result_value_text'],
                    'result_value_absolute_decimal' => $rResult['result_value_absolute_decimal'],
                    'result' => $rResult['result'],
                    'sample_tested_datetime' => $rResult['sample_tested_datetime'] ?? DateUtility::getCurrentDateTime(),
                    'lab_id' => $rResult['lab_id'],
                    'import_machine_file_name' => $rResult['import_machine_file_name'],
                    'manual_result_entry' => 'no',
                    'instrument_id' => $rResult['import_machine_name'],
                    'vl_test_platform' => $rResult['vl_test_platform'],
                    'import_machine_name' => $rResult['import_machine_name']
                ];

                if ($status[$i] == ON_HOLD) {
                    $data['result_reviewed_by'] = $_POST['reviewedBy'];
                    $data['facility_id'] = $rResult['facility_id'];
                    $data['sample_code'] = $rResult['sample_code'];
                    $data['sample_type'] = $rResult['sample_type'];
                    $data['import_machine_file_name'] = $rResult['import_machine_file_name'];
                    $data['vl_test_platform'] = $rResult['vl_test_platform'];
                    $data['status'] = $status[$i];
                    $db->insert('hold_sample_import', $data);
                } else {
                    $data['vl_test_platform'] = $rResult['vl_test_platform'];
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
                    // The reviewer chosen on the screen; a status change from the list sends none.
                    $data['result_reviewed_by'] = ($_POST['reviewedBy'] ?? '') ?: $rResult['result_reviewed_by'];
                    $data['result_reviewed_datetime'] = DateUtility::getCurrentDateTime();
                    // A replaced result is a new one to print and dispatch.
                    $data['result_printed_datetime'] = null;
                    $data['result_dispatched_datetime'] = null;
                    $data['last_modified_by'] = $rResult['result_reviewed_by'];
                    $data['last_modified_datetime'] = DateUtility::getCurrentDateTime();
                    $data['result_approved_by'] = $_POST['appBy'];
                    $data['result_approved_datetime'] = DateUtility::getCurrentDateTime();
                    $sampleVal = $rResult['sample_code'];

                    if ($status[$i] == REJECTED) {
                        $data['is_sample_rejected'] = 'yes';
                        $data['reason_for_sample_rejection'] = $rejectedReasonId[$i];
                        $data['result_value_log'] = null;
                        $data['result_value_absolute'] = null;
                        $data['result_value_text'] = null;
                        $data['result_value_absolute_decimal'] = null;
                        $data['result'] = null;
                        $data['result_status'] = REJECTED;
                    } else {
                        $data['is_sample_rejected'] = 'no';
                        $data['reason_for_sample_rejection'] = null;
                    }

                    // The sample in the lab the file was imported for; a code can be shared.
                    $match = $sampleMatcher->findForWrite('vl', $sampleVal, $rResult['lab_id'], $rResult['sample_tested_datetime'] ?? null);
                    if (!ImportedSampleMatcher::writable($match, $importNonMatching)) {
                        continue;
                    }

                    $data['result_status'] = $status[$i];
                    if (in_array(strtolower((string) $data['result']), ['fail', 'failed', 'err', 'error'])) {
                        $data['result_status'] = TEST_FAILED;
                    }

                    // Staging holds whatever the parser produced, so a reviewer can see
                    // it on the import screen, and these columns are copied across
                    // verbatim. Fourteen of the twenty VL parsers do their own
                    // arithmetic and never pass through interpretation, so this
                    // promotion into form_vl is where their values are checked.
                    $data = $vlService->sanitizeResultColumnsForWrite($data, 'import-result-vl');

                    $data['vl_result_category'] = $vlService->getVLResultCategory($data['result_status'], $data['result']);
                    // As the accepted rows below: an invalid run is a failed test, whatever was chosen.
                    if ($data['vl_result_category'] == 'failed' || $data['vl_result_category'] == 'invalid') {
                        $data['result_status'] = TEST_FAILED;
                    } elseif ($data['vl_result_category'] == 'rejected') {
                        $data['result_status'] = REJECTED;
                    }

                    $data['cv_number'] = $rResult['cv_number'];
                    $data['sample_code'] = $rResult['sample_code'];
                    if ($match['id'] !== null) {
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['data_sync'] = 0;

                        // Retain the outgoing result before the import overwrites it. This path
                        // has no "already has a result" guard, so re-importing a file replaces
                        // whatever was there, including a failure.
                        // Nothing is written when there is no prior result to keep.
                        $attempts->archive('vl', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

                        $db->whereEq('vl_sample_id', $match['id']);
                        $db->update('form_vl', $data);

                        $vlSampleId = $match['id'];
                    } else {
                        $data['unique_id'] = MiscUtility::generateULID();
                        $data['sample_code'] = $rResult['sample_code'];
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['vlsm_instance_id'] = $instanceId;
                        $vlSampleId = $db->insert('form_vl', $data);
                    }

                    $printSampleCode[] = "'" . $rResult['sample_code'] . "'";
                    // Counted here too: rows written by this pass are not written again below.
                    $numberOfResults++;
                }
            }
            if (isset($vlSampleId) && $vlSampleId != "") {
                $db->insert(
                    'log_result_updates',
                    [
                        "user_id" => $_SESSION['userId'],
                        "vl_sample_id" => $vlSampleId,
                        "test_type" => "vl",
                        "result_method" => "import",
                        "file_name" => $rResult['import_machine_file_name'],
                        "updated_datetime" => DateUtility::getCurrentDateTime()
                    ]
                );
            }
            $db->whereEq('temp_sample_id', (int) $id[$i]);
            $db->update('temp_sample_import', [
                'temp_sample_status' => 1,
            ] + ($vlSampleId !== null ? ['matched_sample_id' => (int) $vlSampleId] : []));
        }
        if (!empty($rResult) && MiscUtility::fileExists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name'])) {
            copy(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name'], UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $rResult['import_machine_file_name']);
        }
    }
    // Map the per-row status the user submitted, keyed by temp_sample_id. The
    // POST `status` array is aligned to the POST `value` (temp_sample_id) array,
    // so we must look up by id here — indexing it by the accepted-loop counter
    // below would leak a neighbouring row's status (e.g. a genuine "Failed")
    // onto an unrelated valid result.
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

    // Accepted rows the loop above did not already write. Only the staged columns: a
    // join to form_vl here once let the sample's own columns, of the same names,
    // stand in for the imported ones.
    $accQuery = "SELECT tsr.* FROM temp_sample_import as tsr
                        WHERE imported_by =? AND tsr.temp_sample_status = 0 AND tsr.result_status= " . ACCEPTED;
    $accResult = $db->rawQuery($accQuery, [$importedBy]);
    if ($accResult) {
        $resultCount = count($accResult);
        for ($i = 0; $i < $resultCount; $i++) {
            $match = $sampleMatcher->findForWrite(
                'vl',
                $accResult[$i]['sample_code'],
                $accResult[$i]['lab_id'],
                $accResult[$i]['sample_tested_datetime'] ?? null
            );
            if ($match['id'] === null) {
                continue;
            }
            $data = [
                'result_reviewed_by' => $_POST['reviewedBy'],
                'lab_tech_comments' => $_POST['comments'],
                'lot_number' => $accResult[$i]['lot_number'],
                'lot_expiration_date' => $accResult[$i]['lot_expiration_date'],
                'result_value_log' => $accResult[$i]['result_value_log'],
                'result_value_absolute' => $accResult[$i]['result_value_absolute'],
                'result_value_text' => $accResult[$i]['result_value_text'],
                'result_value_absolute_decimal' => $accResult[$i]['result_value_absolute_decimal'],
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
                'result_printed_datetime' => null,
                'result_dispatched_datetime' => null,
                'vl_test_platform' => $accResult[$i]['vl_test_platform'],
                'assay_name' => $accResult[$i]['test_type'] ?? null,
                'instrument_model' => null,
                'instrument_serial' => null,
                'analyzer_run_id' => null,
                'analyzer_message' => null,
                'analyzer_readings' => null,
                'import_machine_name' => $accResult[$i]['import_machine_name'],
                'cv_number' => $accResult[$i]['cv_number'],
            ];

            $tempId = (string) ($accResult[$i]['temp_sample_id'] ?? '');
            if ($accResult[$i]['result_status'] == REJECTED) {
                $data['is_sample_rejected'] = 'yes';
                $data['reason_for_sample_rejection'] = $submittedRejectReasonByTempId[$tempId] ?? null;
                $data['result_value_log'] = null;
                $data['result_value_absolute'] = null;
                $data['result_value_text'] = null;
                $data['result_value_absolute_decimal'] = null;
                $data['result'] = null;
            } else {
                // These rows were selected because temp_sample_import marked them
                // ACCEPTED. Honour an explicit per-row status the user submitted
                // for this exact sample (looked up by temp_sample_id, never by the
                // loop index), otherwise default to ACCEPTED.
                $data['result_status'] = $submittedStatusByTempId[$tempId] ?? ACCEPTED;
                $data['is_sample_rejected'] = 'no';
                $data['reason_for_sample_rejection'] = null;
            }

            // Same promotion out of staging as above: the parser's arithmetic is checked
            // here, on the way into form_vl.
            $data = $vlService->sanitizeResultColumnsForWrite($data, 'import-result-vl-accepted');

            $data['vl_result_category'] = $vlService->getVLResultCategory($data['result_status'], $data['result']);

            if ($data['vl_result_category'] == 'failed' || $data['vl_result_category'] == 'invalid') {
                $data['result_status'] = TEST_FAILED;
            } elseif ($data['vl_result_category'] == 'rejected') {
                $data['result_status'] = REJECTED;
            }
            $data['data_sync'] = 0;

            // Retain the outgoing result before the import overwrites it.
            $attempts->archive('vl', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

            $db->whereEq('vl_sample_id', $match['id']);
            $db->update('form_vl', $data);

            $numberOfResults++;

            $printSampleCode[] = "'" . $accResult[$i]['sample_code'] . "'";

            MiscUtility::makeDirectory(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results", 0777, true);

            if (MiscUtility::fileExists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name']) && !is_dir(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'])) {
                copy(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'], UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name']);
            }
            $db->whereEq('temp_sample_id', $accResult[$i]['temp_sample_id']);
            $db->update('temp_sample_import', ['temp_sample_status' => 1, 'matched_sample_id' => $match['id']]);
        }
    }
    if ($numberOfResults > 0) {
        $importedBy = $_SESSION['userId'] ?? 'AUTO';
        $testResultsService->resultImportStats($numberOfResults, $fileName, $importedBy);
    }
} catch (Throwable $e) {
    LoggerUtility::logError(
        "Error in processing VL results import: " . $e->getMessage(),
        [
            'exception' => $e,
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'last_db_error' => $db->getLastError(),
            'last_db_query' => $db->getLastQuery(),
            'trace' => $e->getTraceAsString()
        ]
    );
}

echo "imported-statistics.php";
