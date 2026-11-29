<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\BatchService;
use App\Services\TbPoolService;
use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\SecurityService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Exceptions\RedirectException;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var BatchService $batchService */
$batchService = ContainerRegistry::get(BatchService::class);

$testType = (string) ($_POST['type'] ?? 'vl');
$testTable = TestsService::getTestTableName($testType);
$testTablePrimaryKey = TestsService::getPrimaryColumn($testType);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$instrumentId = $_POST['platform'] ?? ($_POST['machine'] ?? null);

if (!empty($_POST['batchedSamples'])) {
    $_POST['batchedSamples'] = MiscUtility::desqid($_POST['batchedSamples'], returnArray: true);
}

$tableName1 = "batch_details";
try {
    // The sample ids are posted. Every one must be a sample the user may
    // change: their facilities and, in cloud-LIS, their lab. Checked before
    // anything is written.
    $sampleAccess->assertCanChangeAll($testType, array_merge(
        (array) ($_POST['batchedSamples'] ?? []),
        (array) ($_POST['unbatchedSamples'] ?? [])
    ));

    if (isset($_POST['batchCode']) && trim((string) $_POST['batchCode']) !== "") {
        if (!empty($_POST['batchId'])) {
            $id = intval($_POST['batchId']);
            // The batch id is posted too. The save empties the batch and fills it
            // again, so every sample now in it must be the user's to change.
            $ownSampleIds = $sampleAccess->batchSamplesTheUserMayChange($testType, $id);
            $previousBatch = $db->rawQueryOne("SELECT * FROM batch_details WHERE batch_id = ?", [$id]) ?: [];
            $previousBatchCode = trim((string) ($previousBatch['batch_code'] ?? ''));

            // Pool codes carry the batch code, so a TB batch whose pools are fixed keeps
            // its code: the cartridges may already be labelled with it.
            $tbPoolService = null;
            $poolsLocked = false;
            if ($_POST['type'] === 'tb' && $previousBatchCode !== '') {
                /** @var TbPoolService $tbPoolService */
                $tbPoolService = ContainerRegistry::get(TbPoolService::class);
                $poolsLocked = $tbPoolService->isBatchLocked($previousBatch);
                $newBatchCode = trim((string) $_POST['batchCode']);
                if ($newBatchCode !== $previousBatchCode) {
                    if ($poolsLocked) {
                        $_POST['batchCode'] = $previousBatch['batch_code'];
                        $_SESSION['alertMsg'] = _translate("The batch code was not changed. Its GeneXpert pools were printed or have results.", true);
                    } elseif ($tbPoolService->isBatchCodeInUse($newBatchCode, $id)) {
                        // Two batches with one code would share their pool codes.
                        $_POST['batchCode'] = $previousBatch['batch_code'];
                        $_SESSION['alertMsg'] = _translate("The batch code was not changed. Another batch already uses it.", true);
                    }
                }
            }
            $data = [
                'batch_code' => $_POST['batchCode'],
                'position_type' => $_POST['positions'],
                'machine' => $_POST['machine'],
                'lab_assigned_batch_code' => $_POST['labAssignedBatchCode'],
                'last_modified_by' => $_SESSION['userId'],
                'last_modified_datetime' => DateUtility::getCurrentDateTime()
            ];
            $db->where('batch_id', $id);
            $db->update($tableName1, $data);
            if ($id > 0) {
                if ($ownSampleIds !== []) {
                    $db->whereIn($testTablePrimaryKey, $ownSampleIds);
                    $db->update($testTable, ['sample_batch_id' => null]);
                }


                $selectedSamples = $_POST['batchedSamples'] ?? [];
                //Merging disabled samples into existing samples
                if (!empty($_POST['unbatchedSamples'])) {
                    if (!empty($selectedSamples)) {
                        $selectedSamples = array_unique(array_merge($_POST['unbatchedSamples'], $selectedSamples));
                    } else {
                        $selectedSamples = $_POST['unbatchedSamples'];
                    }
                }

                $uniqueSampleIds = array_values(array_unique(array_map('intval', $selectedSamples)));
                if ($uniqueSampleIds !== []) {
                    $db->whereIn($testTablePrimaryKey, $uniqueSampleIds);
                    $db->update($testTable, ['sample_batch_id' => $id]);
                }

                // Pools are named after the batch code, so a new code drops the pools
                // that have no result yet. Saving the positions pools the batch again.
                // Fixed pools keep their samples, even one taken out of the batch.
                if ($tbPoolService !== null && !$poolsLocked) {
                    $tbPoolService->releaseRemovedSamples($id, $previousBatchCode);
                    if ($previousBatchCode !== trim((string) $_POST['batchCode'])) {
                        $tbPoolService->clearPools($previousBatchCode);
                    }
                }
                MiscUtility::redirect("edit-batch-position.php?type=" . $_POST['type'] . "&id=" . base64_encode($id) . "&position=" . $_POST['positions']);
            }
        } elseif ($batchService->doesBatchCodeExist($_POST['batchCode'])) {
            $_SESSION['alertMsg'] = _translate("Something went wrong. Please try again later.", true);
            MiscUtility::redirect("batches.php?type=" . $_POST['type']);
        } else {
            $maxSampleBatchId = $general->getMaxSampleBatchId($testTable);
            $maxBatchId = $general->getMaxBatchId($tableName1);
            $data = [
                'machine' => $_POST['platform'],
                'lab_assigned_batch_code' => $_POST['labAssignedBatchCode'],
                'batch_code' => $_POST['batchCode'],
                'batch_code_key' => $_POST['batchCodeKey'],
                'position_type' => $_POST['positions'],
                'test_type' => $_POST['type'],
                'created_by' => $_SESSION['userId'],
                'last_modified_by' => $_SESSION['userId'],
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
                'request_created_datetime' => DateUtility::getCurrentDateTime()
            ];

            if ($maxBatchId < $maxSampleBatchId) {
                $data['batch_id'] = $maxSampleBatchId + 1;
            }
            $db->insert($tableName1, $data);

            $lastId = $maxBatchId < $maxSampleBatchId ? $maxSampleBatchId + 1 : $db->getInsertId();

            $selectedSamples = $_POST['batchedSamples'] ?? [];
            if ($lastId > 0 && !empty($selectedSamples)) {
                $uniqueSampleIds = array_values(array_unique(array_map('intval', $selectedSamples)));
                $db->whereIn($testTablePrimaryKey, $uniqueSampleIds);
                $db->update($testTable, ['sample_batch_id' => $lastId]);
                MiscUtility::redirect("add-batch-position.php?type=" . $_POST['type'] . "&id=" . base64_encode($lastId) . "&position=" . $_POST['positions']);
            } else {
                MiscUtility::redirect("batches.php?type=" . $_POST['type']);
            }
        }
    }
} catch (Throwable $e) {
    // A redirect above, or a refusal such as a sample of another lab: not an error.
    if ($e instanceof RedirectException || ($e instanceof SystemException && $e->getCode() >= 400 && $e->getCode() < 500)) {
        throw $e;
    }
    LoggerUtility::logError($e->getFile() . ":" . $e->getLine() . ":" . $e->getMessage(), [
        'last_db_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError(),
        'exception' => $e,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'stacktrace' => $e->getTraceAsString()
    ]);
    throw new SystemException($e->getMessage(), 500);
}
