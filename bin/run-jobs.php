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

    $db->where("status = 'pending'");
    $db->where("IFNULL(scheduled_on, now()) <= now() OR IFNULL(run_once, 'no') = 'yes'");
    $scheduledJobs = $db->get('scheduled_jobs');

    if (!empty($scheduledJobs)) {
        $binPath = realpath(BIN_PATH);
        foreach ($scheduledJobs as $job) {
            $db->update('scheduled_jobs', ['status' => "processing"], "job_id = " . $job['job_id']);

            // Resolve and validate the job script stays within BIN_PATH, and pass
            // every argument through escapeshellarg() so a tampered scheduled_jobs
            // row cannot inject shell commands into exec().
            $jobScript = ($binPath !== false) ? realpath($binPath . DIRECTORY_SEPARATOR . $job['job']) : false;
            if ($jobScript === false || !str_starts_with($jobScript, $binPath . DIRECTORY_SEPARATOR) || !is_file($jobScript)) {
                LoggerUtility::logError("Skipping scheduled job with invalid script path: " . ($job['job'] ?? ''));
                continue;
            }
            exec(escapeshellarg($phpPath) . " " . escapeshellarg($jobScript));
            $db->where("job_id = " . $job['job_id']);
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
