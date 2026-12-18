#!/usr/bin/env php
<?php

// Refresh sample statuses (expired / on-hold / accepted / rejected / failed,
// etc.) across all test types. Cron-invoked.

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . "/../bootstrap.php";

use App\Services\TestsService;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleStatusRepairService;
use App\Services\LabReceiptService;
use App\Services\SampleStatusSweepService;


// only run from command line
$isCli = PHP_SAPI === 'cli';
if ($isCli === false) {
    exit(CLI\ERROR);
}


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var SampleStatusRepairService $statusRepair */
$statusRepair = ContainerRegistry::get(SampleStatusRepairService::class);

/** @var LabReceiptService $labReceipt */
$labReceipt = ContainerRegistry::get(LabReceiptService::class);

/** @var SampleStatusSweepService $sweeps */
$sweeps = ContainerRegistry::get(SampleStatusSweepService::class);

// How far back the nightly status repair looks. Older rows are the one-time
// pass in run-once/reconcile-accepted-without-result.php, not this job's work.
const REPAIR_WINDOW_MONTHS = 6;

// How far back the reception-date sweep looks. Older rows are the one-time pass
// in run-once/fill-lab-receipt-from-collection.php.
const RECEIPT_WINDOW_DAYS = 3;

$lockTargetFile = __FILE__;

// Runs one sweep and reports its count. A failure is logged, and the next
// sweep still runs: tomorrow's run covers what this one missed.
$sweepFailed = false;
$sweepStep = static function (string $name, callable $sweep) use ($isCli, $lockTargetFile, &$sweepFailed): void {
    try {
        $count = $sweep();
        if ($isCli) {
            echo "$count sample(s) changed by the $name sweep." . PHP_EOL;
        }
    } catch (Throwable $e) {
        $sweepFailed = true;
        LoggerUtility::logError("update-sample-status: the $name sweep failed: " . $e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    }
    MiscUtility::touchLockFile($lockTargetFile);
};

if (!MiscUtility::isLockFileExpired($lockTargetFile)) {
    LoggerUtility::log('warning', 'update-sample-status is already running; exiting.');
    if ($isCli) {
        echo "Another instance is already running. Exiting." . PHP_EOL;
    }
    exit(CLI\ERROR);
}

MiscUtility::touchLockFile($lockTargetFile);
MiscUtility::setupSignalHandler($lockTargetFile);

$exitCode = 0;

try {
    foreach (SYSTEM_CONFIG['modules'] as $module => $isModuleEnabled) {
        if ($isModuleEnabled === false) {
            continue;
        }

        if ($isCli) {
            echo PHP_EOL . "------------------" . PHP_EOL;
            echo "PROCESSING " . strtoupper((string) $module) . PHP_EOL;
            echo "------------------" . PHP_EOL;
        }
        $tableName = $isModuleEnabled ? TestsService::getTestTableName($module) : null;
        if ($tableName !== null && $tableName !== '' && $tableName !== '0') {
            $primaryKey = TestsService::getPrimaryColumn($module);

            // BLOCK 1: LOCKING SAMPLES
            if ($isCli) {
                echo "Processing locking samples for $module" . PHP_EOL;
            }
            $sweepStep('lock', static fn(): int => $sweeps->lockSettled(
                $tableName,
                $primaryKey,
                (int) ($general->getGlobalConfig('sample_lock_after_days') ?? 0)
            ));

            // BLOCK 2: FAILED SAMPLES (ONLY FOR VL)
            if ($module === 'vl') {
                if ($isCli) {
                    echo "Processing failed samples for $module" . PHP_EOL;
                }
                $sweepStep('failed', static fn(): int => $sweeps->markFailedResults($tableName, $primaryKey));
            }

            // BLOCK 3: STATUS THAT CONTRADICTS THE RECORD
            //
            // A sample marked Accepted or Awaiting Approval that holds no result
            // at all. Neither status can be true of a row with nothing to show.
            // SampleStatusRepairService carries the reasoning and the repair;
            // see it for what is put back and what is left alone.
            //
            // Kept to a recent window on purpose. This runs nightly on a server
            // the labs are using, and re-scanning years of settled history every
            // night to find nothing is not what a nightly job is for. Anything
            // older is the one-time pass in
            // run-once/reconcile-accepted-without-result.php, which does the
            // same repair over everything. What is left here is the ongoing
            // guard: whatever the write paths produce between now and their
            // fixes landing, caught within months rather than never.
            if ($isCli) {
                echo "Processing accepted-without-result samples for $module" . PHP_EOL;
            }

            $repair = $statusRepair->repairAcceptedWithoutResult(
                $module,
                REPAIR_WINDOW_MONTHS,
                // The lock file has to keep being touched or a long sweep looks
                // to the next invocation like a crashed one.
                static function () use ($lockTargetFile): void {
                    MiscUtility::touchLockFile($lockTargetFile);
                }
            );

            if ($isCli && $repair['repaired'] > 0) {
                echo $repair['repaired'] . " sample(s) put back to what the record proves ("
                    . $repair['datesCleared'] . " copied test date(s) cleared)." . PHP_EOL;
            }
            MiscUtility::touchLockFile($lockTargetFile);

            // BLOCK 3b: RECEPTION DATE FALLBACK
            // The receipt triggers fill this at write time. They are dropped and
            // reinstalled around every upgrade, so a sample saved in that window
            // misses them; this closes the gap over the last few days only.
            // Caught here so a lock timeout on this sweep cannot stop the expiry
            // and other blocks below from running; tomorrow's sweep covers it.
            try {
                $receiptsFilled = $labReceipt->stampMissing($tableName, $primaryKey, RECEIPT_WINDOW_DAYS);
                if ($isCli && $receiptsFilled > 0) {
                    echo "$receiptsFilled lab-registered sample(s) given their collection date as reception date." . PHP_EOL;
                }
            } catch (Throwable $e) {
                $sweepFailed = true;
                LoggerUtility::logError('Reception date sweep failed for ' . $tableName . ': ' . $e->getMessage());
            }
            MiscUtility::touchLockFile($lockTargetFile);

            // BLOCK 4: EXPIRING SAMPLES
            if ($isCli) {
                echo "Processing expired samples for $module" . PHP_EOL;
            }
            $sweepStep('expire', static fn(): int => $sweeps->expireWaiting(
                $tableName,
                $primaryKey,
                (int) ($general->getGlobalConfig('sample_expiry_after_days') ?? 0)
            ));
        }
    }
} catch (Throwable $e) {
    $exitCode = 1;
    LoggerUtility::logError("Sample status update script failed critically: " . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery(),
        'trace' => $e->getTraceAsString(),
    ]);
} finally {
    MiscUtility::deleteLockFile($lockTargetFile);
}

// A sweep that failed leaves the others done, and the run exits non-zero so
// the scheduler's run record shows it.
exit($sweepFailed && $exitCode === 0 ? 1 : $exitCode);
