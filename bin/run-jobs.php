#!/usr/bin/env php
<?php

// Dispatch pending rows from the scheduled_jobs queue (one process per job).

use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once(__DIR__ . "/../bootstrap.php");

try {
    $phpPath = SYSTEM_CONFIG['system']['php_path'] ?? PHP_BINARY;

    /** @var DatabaseService $db */
    $db = ContainerRegistry::get(DatabaseService::class);

    // In parentheses: without them the OR matched a run-once job of any status,
    // so a job still running was started again.
    $db->whereEq('status', 'pending');
    $db->whereRaw("IFNULL(scheduled_on, now()) <= now() OR IFNULL(run_once, 'no') = 'yes'");
    $scheduledJobs = $db->get('scheduled_jobs');

    if (!empty($scheduledJobs)) {
        $binPath = realpath(BIN_PATH);
        foreach ($scheduledJobs as $job) {
            $jobId = (int) $job['job_id'];
            // Marked first, so the next run does not start it again while it runs.
            // update()'s third argument is a row limit: given "job_id = N" it
            // became LIMIT 0, and no job was ever marked.
            $db->whereEq('job_id', $jobId);
            $db->update('scheduled_jobs', ['status' => "processing"]);

            // Resolve and validate the job script stays within BIN_PATH, and pass
            // every argument through escapeshellarg() so a tampered scheduled_jobs
            // row cannot inject shell commands into exec().
            $jobScript = ($binPath !== false) ? realpath($binPath . DIRECTORY_SEPARATOR . $job['job']) : false;
            if ($jobScript === false || !str_starts_with($jobScript, $binPath . DIRECTORY_SEPARATOR) || !is_file($jobScript)) {
                LoggerUtility::logError("Skipping scheduled job with invalid script path: " . ($job['job'] ?? ''));
                $db->whereEq('job_id', $jobId);
                $db->update('scheduled_jobs', ['status' => 'failed']);
                continue;
            }
            exec(escapeshellarg($phpPath) . " " . escapeshellarg($jobScript));
            $db->whereEq('job_id', $jobId);
            $db->update('scheduled_jobs', [
                "completed_on" => DateUtility::getCurrentDateTime(),
                'run_once' => 'no',
                "status" => "completed"
            ]);
        }
    }
} catch (Exception $e) {
    LoggerUtility::logError($e->getFile() . ':' . $e->getLine() . ":" . $db->getLastError());
    LoggerUtility::logError($e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
}
