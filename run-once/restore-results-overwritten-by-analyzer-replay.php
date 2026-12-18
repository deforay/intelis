<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Registries\ContainerRegistry;
use App\Services\AnalyzerReplayRepairService;
use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;
use App\Utilities\RunOnceUtility;
use App\Utilities\SpreadsheetUtility;

/*
 * @run-once-background
 *
 * Puts back results that an analyzer replay overwrote.
 *
 * Analyzer runs offered a second time (a days-back run of bin/interface.php, a
 * reset sync marker, a rebuilt Interface Tool database) used to be written over
 * the sample as new. Results the lab had corrected went back to the analyzer's
 * reading, and approvals and print dates were wiped. The import now refuses those
 * writes; this restores the ones already made. AnalyzerReplayRepairService says
 * exactly which samples it touches and which it leaves for a person.
 *
 * Runs on labs only. On an STS it changes nothing: analyzers write to the lab's
 * database, and the STS gets the restored results from the lab's next send. On a
 * lab that never had a replay there is nothing to restore and this does no writes.
 * Backgrounded because a lab can hold tens of thousands of saved attempts.
 *
 * To see what it would change without changing anything:
 *   php run-once/restore-results-overwritten-by-analyzer-replay.php --dry-run
 */

$dryRun = in_array('--dry-run', $_SERVER['argv'] ?? [], true);

$work = static function (DatabaseService $db) use ($dryRun): void {
    ini_set('memory_limit', '1G');

    MiscUtility::safeCliEcho(
        ($dryRun ? 'Checking' : 'Restoring') . ' results that an analyzer replay overwrote…' . PHP_EOL
    );

    /** @var AnalyzerReplayRepairService $repair */
    $repair = ContainerRegistry::get(AnalyzerReplayRepairService::class);
    $report = $repair->repair(!$dryRun);

    $restoredTotal = array_sum($report['restored']);
    foreach ($report['restored'] as $testType => $count) {
        if ($count > 0) {
            MiscUtility::safeCliEcho(
                '  ' . TestsService::getTestName($testType) . ': ' . $count . ' samples '
                    . ($dryRun ? 'would be restored' : 'restored') . PHP_EOL
            );
        }
    }

    $review = $report['review'];
    if ($restoredTotal === 0 && $review === []) {
        MiscUtility::safeCliEcho('  Nothing to restore.' . PHP_EOL);
        return;
    }

    if ($review !== []) {
        $file = LOG_PATH . '/replayed-results-to-check-' . date('Ymd-His') . '.csv';
        $handle = fopen($file, 'w');
        if ($handle !== false) {
            SpreadsheetUtility::putCsv(
                $handle,
                ['Test', 'Sample code', 'Why it was left', 'Result before the overwrite', 'Result now'],
                escape: ''
            );
            foreach ($review as $row) {
                SpreadsheetUtility::putCsv($handle, [
                    TestsService::getTestName($row['testType']),
                    $row['sampleCode'],
                    $row['why'],
                    $row['before'],
                    $row['now'],
                ], escape: '');
            }
            fclose($handle);
        }
        MiscUtility::safeCliEcho(
            '  ' . count($review) . ' samples were worked on after the overwrite and were left as they are.' . PHP_EOL
                . '  Check each one by hand. The list is in ' . $file . PHP_EOL
        );
    }

    LoggerUtility::logInfo('restore-results-overwritten-by-analyzer-replay', [
        'dryRun' => $dryRun,
        'restored' => $report['restored'],
        'toCheck' => count($review),
        'at' => DateUtility::getCurrentDateTime(),
    ]);
};

if ($dryRun) {
    // A preview is not the run: nothing is recorded, so the real run still happens.
    $work(ContainerRegistry::get(DatabaseService::class));
    exit(0);
}

RunOnceUtility::run(__FILE__, $work);
