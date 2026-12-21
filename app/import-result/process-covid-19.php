<?php

// this file is included in /import-result/process-imported-results.php
use Psr\Http\Message\ServerRequestInterface;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ON_HOLD;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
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

// A signer this session's lab may not name is not saved: see dropPostedSignersOutOfScope().
ContainerRegistry::get(\App\Services\UsersService::class)->dropPostedSignersOutOfScope(['appBy', 'reviewedBy', 'testBy']);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var TestResultsService $testResultsService */
$testResultsService = ContainerRegistry::get(TestResultsService::class);

/** @var TestAttemptService $attempts */
$attempts = ContainerRegistry::get(TestAttemptService::class);

/** @var ImportedSampleMatcher $sampleMatcher */
$sampleMatcher = ContainerRegistry::get(ImportedSampleMatcher::class);

$tableName = "temp_sample_import";
$tableName1 = "form_covid19";
$fileName = null;
$importedBy = $_SESSION['userId'];

try {
    $numberOfResults = 0;
    $printSampleIds = [];
    $arr = $general->getGlobalConfig();

    $importNonMatching = !(isset($arr['import_non_matching_sample']) && $arr['import_non_matching_sample'] == 'no');

    $instanceQuery = "SELECT * FROM s_vlsm_instance";
    $instanceResult = $db->query($instanceQuery);
    $result = '';
    $id = explode(",", (string) $_POST['value']);
    $status = explode(",", (string) $_POST['status']);
    $rejectedReasonId = explode(",", (string) $_POST['rejectReasonId']);
    if ($_POST['value'] != '' && !empty($_POST['value'])) {
        $counter = count($id);
        for ($i = 0; $i < $counter; $i++) {
            // Written in this pass only: a stale id from the row before is no sample of this one.
            $covid19Id = null;
            $sQuery = "SELECT * FROM temp_sample_import
                        WHERE  imported_by = ? AND temp_sample_id= ?";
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
                if (!empty($data['lab_id'])) {
                    $facility = $facilitiesService->getFacilityById($data['lab_id']);
                    if (isset($facility['contact_person']) && $facility['contact_person'] != "") {
                        $data['lab_manager'] = $facility['contact_person'];
                    }
                }
                if ($status[$i] == REJECTED) {
                    $data['is_sample_rejected'] = 'yes';
                    $data['reason_for_sample_rejection'] = $rejectedReasonId[$i];
                    $data['result'] = null;
                } else {
                    $data['is_sample_rejected'] = 'no';
                    $data['reason_for_sample_rejection'] = null;
                }
                $data['status'] = $status[$i];


                $db->insert('covid19_imported_controls', $data);
            } else {
                $data = [
                    'result_reviewed_by' => $_POST['reviewedBy'],
                    'instrument_id' => $rResult['import_machine_name'],
                    'import_machine_name' => $rResult['import_machine_name'],
                    'lab_tech_comments' => $comments,
                    'lot_number' => $rResult['lot_number'],
                    'lot_expiration_date' => $rResult['lot_expiration_date'],
                    'result' => $rResult['result'],
                    'sample_tested_datetime' => $rResult['sample_tested_datetime'] ?? DateUtility::getCurrentDateTime(),
                    'lab_id' => $rResult['lab_id'],
                    'import_machine_file_name' => $rResult['import_machine_file_name'],
                    'manual_result_entry' => 'no',
                ];
                if (!empty($data['lab_id'])) {
                    $facility = $facilitiesService->getFacilityById($data['lab_id']);
                    if (isset($facility['contact_person']) && $facility['contact_person'] != "") {
                        $data['lab_manager'] = $facility['contact_person'];
                    }
                }
                if ($status[$i] == ON_HOLD) {
                    $data['result_reviewed_by'] = $_POST['reviewedBy'];
                    $data['facility_id'] = $rResult['facility_id'];
                    $data['sample_code'] = $rResult['sample_code'];
                    $data['sample_type'] = $rResult['sample_type'];
                    $data['vl_test_platform'] = $rResult['vl_test_platform'];
                    $data['status'] = $status[$i];
                    $result = $db->insert('hold_sample_import', $data);
                } else {
                    $data['covid19_test_platform'] = $rResult['vl_test_platform'];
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
                    // The status chosen on the screen, as the other modules save it here.
                    $data['result_status'] = $status[$i];


                    // The sample in the lab the file was imported for; a code can be shared.
                    $match = $sampleMatcher->findForWrite('covid19', $sampleVal, $rResult['lab_id'], $rResult['sample_tested_datetime'] ?? null);
                    if (!ImportedSampleMatcher::writable($match, $importNonMatching)) {
                        continue;
                    }



                    $data['sample_code'] = $rResult['sample_code'];

                    if ($match['id'] !== null) {
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['data_sync'] = 0;

                        // Retain the outgoing result before the import overwrites it. This path
                        // has no "already has a result" guard, so re-importing a file replaces
                        // whatever was there, including a failure.
                        $attempts->archive('covid19', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

                        $db->whereEq('covid19_id', $match['id']);

                        $result = $db->update($tableName1, $data);
                        $covid19Id = $match['id'];
                    } else {
                        $data['sample_code'] = $rResult['sample_code'];
                        $data['vlsm_country_id'] = $arr['vl_form'];
                        $data['vlsm_instance_id'] = $instanceResult[0]['vlsm_instance_id'];
                        // Created here, so this is its creation; an update above is not.
                        $data['request_created_datetime'] = DateUtility::getCurrentDateTime();
                        $covid19Id = $db->insert($tableName1, $data);
                    }
                    // covid19_tests.test_name is required, and the result page saves no test
                    // row without one. The file gives only the lot number as the test name, so
                    // a file without it adds no test row, the same as the page.
                    if (trim((string) ($rResult['lot_number'] ?? '')) !== '') {
                        $covid19Service->insertCovid19Tests($covid19Id, $rResult['lot_number'], $rResult['lab_id'], $rResult['sample_tested_datetime'], $rResult['result']);
                    }
                    $printSampleIds[] = (int) $covid19Id;
                    // Counted here too: rows written by this pass are not written again below.
                    $numberOfResults++;
                }
            }
            if (isset($covid19Id) && $covid19Id != "") {
                $db->insert('log_result_updates', ["user_id" => $_SESSION['userId'], "vl_sample_id" => $covid19Id, "test_type" => "covid19", "result_method" => "import", "file_name" => $rResult['import_machine_file_name'], "updated_datetime" => DateUtility::getCurrentDateTime()]);
            }
            $db->whereEq('temp_sample_id', (int) $id[$i]);
            $result = $db->update($tableName, [
                'temp_sample_status' => 1,
            ] + ($covid19Id !== null ? ['matched_sample_id' => (int) $covid19Id] : []));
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
                    WHERE imported_by =? AND tsr.temp_sample_status = 0 AND tsr.result_status=7";
    $accResult = $db->rawQuery($accQuery, [$importedBy]);
    if ($accResult) {
        $counter = count($accResult);
        for ($i = 0; $i < $counter; $i++) {
            $match = $sampleMatcher->findForWrite(
                'covid19',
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
                'covid19_test_platform' => $accResult[$i]['vl_test_platform'],
                'import_machine_name' => $accResult[$i]['import_machine_name'],
            ];

            if (!empty($data['lab_id'])) {
                $facility = $facilitiesService->getFacilityById($data['lab_id']);
                if (isset($facility['contact_person']) && $facility['contact_person'] != "") {
                    $data['lab_manager'] = $facility['contact_person'];
                }
            }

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
            $attempts->archive('covid19', $match['id'], TestAttemptService::BY_IMPORT, incomingTestedAt: $data['sample_tested_datetime'] ?? null);

            $db->whereEq('covid19_id', $match['id']);
            $result = $db->update($tableName1, $data);

            $numberOfResults++;

            $printSampleIds[] = $match['id'];
            if (MiscUtility::fileExists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'])) {
                copy(UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name'], UPLOAD_PATH . DIRECTORY_SEPARATOR . "imported-results" . DIRECTORY_SEPARATOR . $accResult[$i]['import_machine_file_name']);
            }
            $db->whereEq('temp_sample_id', $accResult[$i]['temp_sample_id']);
            $result = $db->update($tableName, ['temp_sample_status' => 1, 'matched_sample_id' => $match['id']]);
        }
    }
    // The samples just written, by id: a code alone can name other labs' samples too.
    $printIds = implode(', ', $printSampleIds ?: [0]);
    $samplePrintQuery = "SELECT vl.*,
                            ts.*,
                            s.sample_name,
                            f.facility_name,
                            l_f.facility_name as labName,
                            f.facility_code,
                            f.facility_state,
                            f.facility_district,
                            u_d.user_name as reviewedBy,
                            a_u_d.user_name as approvedBy,
                            rs.rejection_reason_name
                            FROM form_covid19 as vl
                            LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
                            LEFT JOIN facility_details as l_f ON vl.lab_id=l_f.facility_id
                            LEFT JOIN r_covid19_sample_type as s ON s.sample_id=vl.specimen_type
                            LEFT JOIN r_sample_status as ts ON ts.status_id=vl.result_status
                            LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
                            LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
                            LEFT JOIN r_covid19_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection";

    $samplePrintQuery .= ' WHERE vl.covid19_id IN ( ' . $printIds . ')';

    $_SESSION['covid19PrintQuery'] = $samplePrintQuery;

    // A query joining form_eid -- the wrong module's table -- ran here on every Covid-19
    // import and its result was never read. Removed.

    if ($numberOfResults > 0) {
        $importedBy = $_SESSION['userId'] ?? 'AUTO';
        $testResultsService->resultImportStats($numberOfResults, $fileName, $importedBy);
    }

    echo "imported-statistics.php";
} catch (Exception $exc) {
    error_log($exc->getMessage());
    throw $exc;
}
