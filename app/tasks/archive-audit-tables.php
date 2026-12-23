<?php
// app/tasks/archive-audit-tables.php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

use App\Utilities\FileLock;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\AuditArchiveService;
use App\Services\AuditBundleService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var AuditArchiveService $auditArchiveService */
$auditArchiveService = ContainerRegistry::get(AuditArchiveService::class);

$cliMode  = php_sapi_name() === 'cli';

// Held until this run ends, however long it takes. The lock before this one ran
// out after 15 minutes, so a lab with a long queue had several runs at once.
$runLock = FileLock::take(VAR_PATH . DIRECTORY_SEPARATOR . 'archive-audit-tables.lock');
if ($runLock === null) {
    if ($cliMode) {
        echo "Another instance of the script is already running." . PHP_EOL;
    }
    exit;
}

// Keep original echo style for CLI, silent otherwise
$progress = static function (string $msg) use ($cliMode): void {
    if ($cliMode) {
        echo $msg . PHP_EOL;
    }
};

// A failed run exits non-zero, so the scheduler's run record shows it.
$exitCode = CLI\OK;

try {
    // The legacy audit_form_* tables are no longer read here. They were, first,
    // and one that could not be read stopped the run before the drain below: a lab
    // whose audit_form_vl had crashed drained nothing for five months and built up
    // 1.7 million rows in audit_log. run-once/prune-legacy-audit-tables.php moves
    // what is left of them into audit_log, which this drains like any other row.

    // v2 path: drain audit_log → files (precision keying + self-prune). Safe to
    // call even pre-cutover — it no-ops if audit_log doesn't exist yet
    // (instances that haven't reached the 5.5.3 migration). The outer script
    // lock above covers both calls; no second internal lock needed.
    AuditBundleService::withBundlesOpen(fn () => $auditArchiveService->runFromAuditLog(progress: $progress, useLock: false));

    if ($cliMode) {
        echo "Archiving process completed." . PHP_EOL;
    }
} catch (Throwable $e) {
    $exitCode = CLI\ERROR;
    if ($cliMode) {
        echo "Some or all data could not be archived" . PHP_EOL;
        echo "An internal error occurred. Please check the logs." . PHP_EOL;
    }
    LoggerUtility::logError($e->getMessage(), [
        'file'           => $e->getFile(),
        'line'           => $e->getLine(),
        'last_db_error'  => $db?->getLastError(),
        'last_db_query'  => $db?->getLastQuery(),
        'trace'          => $e->getTraceAsString(),
    ]);
}

exit($exitCode);
