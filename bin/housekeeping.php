#!/usr/bin/env php
<?php

// Daily housekeeping: prune old backups, temporary files, logs, and stale DB rows.

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . "/../bootstrap.php";


// only run from command line
$isCli = PHP_SAPI === 'cli';
if ($isCli === false) {
    exit(CLI\ERROR);
}

use App\Utilities\MiscUtility;
use App\Utilities\ApiTrackingStorageUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\ErrorIndexUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Process\Process;

// Files that must never be pruned from a cleaned directory, regardless of age or
// size: directory-protection files (.htaccess / index.php — deleting them would
// expose or re-enable script execution in upload/temp dirs) and VCS marker files
// that keep otherwise-empty dirs tracked. Used by every cleanup path below.
const HOUSEKEEPING_PROTECTED_FILES = ['.htaccess', 'index.php', '.gitkeep', '.hgkeep'];

// Self-fork into the background. Housekeeping walks the whole filesystem under
// the instance scanning for old temp files / logs; on a busy install this can
// take many minutes. Called from `composer post-update` (@housekeeping), so
// blocking it blocks every upgrade. forkToBackground returns immediately in
// the parent (after printing where the log lives); we continue here only as
// the detached child, with output redirected to var/logs/housekeeping-<ts>.log.
MiscUtility::forkToBackground(__FILE__, 'housekeeping');

// Refreshes the lock between steps. Without it a long run's lock looks stale
// after 15 minutes and a second run starts alongside it.
$keepLock = static function (): void {
    $lockFile = MiscUtility::getLockFile(__FILE__);
    if (is_file($lockFile)) {
        @touch($lockFile);
    }
};

// Create output instance
$output = new ConsoleOutput();

// Define custom styles
$output->getFormatter()->setStyle('fire', new OutputFormatterStyle('red', null, ['bold']));
$output->getFormatter()->setStyle('success', new OutputFormatterStyle('green', null, ['bold']));
$output->getFormatter()->setStyle('warning', new OutputFormatterStyle('yellow'));
$output->getFormatter()->setStyle('info', new OutputFormatterStyle('cyan'));

/**
 * Get directory size in bytes
 */
function getDirectorySize(string $path): int
{
    $size = 0;
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }
    } catch (Throwable $e) {
        LoggerUtility::logWarning("Failed to calculate directory size for {$path}: " . $e->getMessage());
    }
    return $size;
}

/**
 * Format bytes to human readable
 */
function formatBytes(int $bytes, int $precision = 2): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= 1024 ** $pow;
    return round($bytes, $precision) . ' ' . $units[$pow];
}

/**
 * Fast directory cleanup using native Linux commands
 *
 * @param string $folder Directory to clean
 * @param int|null $duration Days to keep (null = no age limit)
 * @param int|null $maxSizeBytes Max folder size in bytes (null = no size limit)
 * @param ConsoleOutput $output Console output
 * @return array Stats: files_deleted, dirs_deleted, bytes_freed, errors
 */
function cleanupDirectory(string $folder, ?int $duration, ?int $maxSizeBytes, ConsoleOutput $output): array
{
    $stats = [
        'files_deleted' => 0,
        'dirs_deleted' => 0,   // <-- add this
        'bytes_freed' => 0,
        'errors' => 0,
    ];

    if (!file_exists($folder) || !is_dir($folder)) {
        $output->writeln("<warning>Directory does not exist: {$folder}</warning>");
        return $stats;
    }

    // Get current size with fast du command
    exec("du -sb " . escapeshellarg($folder) . " 2>/dev/null", $duOutput, $exitCode);
    $currentSize = ($exitCode === 0 && (isset($duOutput[0]) && ($duOutput[0] !== '' && $duOutput[0] !== '0')))
        ? (int) explode("\t", $duOutput[0])[0]
        : 0;

    $output->writeln("\n<info>Processing:</info> " . basename($folder));
    $output->writeln("  <comment>Path:</comment> {$folder}");
    $output->writeln("  <comment>Current size:</comment> <info>" . formatBytes($currentSize) . "</info>");

    if ($maxSizeBytes && $currentSize > $maxSizeBytes) {
        $output->writeln("  <fire>⚠ WARNING: Exceeds limit of " . formatBytes($maxSizeBytes) . "</fire>");
    }

    // Determine cleanup strategy
    $needsSizeCleanup = $maxSizeBytes !== null && $currentSize > $maxSizeBytes;
    $needsAgeCleanup = $duration !== null;

    if (!$needsSizeCleanup && !$needsAgeCleanup) {
        $output->writeln("  <info>ℹ No cleanup needed</info>");
        // Still attempt to prune empty directories
        $stats['dirs_deleted'] += pruneEmptyDirs($folder);
        return $stats;
    }

    if ($needsAgeCleanup && !$needsSizeCleanup) {
        $cutoffTimestamp = time() - ($duration * 86400);
        $output->writeln("  <comment>Deleting files older than {$duration} day(s)...</comment>");

        $startTime = microtime(true);
        $deleted = 0;
        $bytesFreed = 0;
        $errors = 0;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $fileInfo) {
                if (in_array($fileInfo->getFilename(), HOUSEKEEPING_PROTECTED_FILES, true)) {
                    continue; // keep protection / marker files
                }
                if (!$fileInfo->isFile()) {
                    continue;
                }

                $mtime = $fileInfo->getMTime();
                if ($mtime >= $cutoffTimestamp) {
                    continue;
                }

                $path = $fileInfo->getPathname();
                $size = $fileInfo->getSize();

                if (MiscUtility::deleteFile($path)) {
                    $deleted++;
                    $bytesFreed += $size;
                } else {
                    $errors++;
                }
            }
        } catch (Throwable $e) {
            $output->writeln("  <fire>✗ Failed while scanning directory: {$e->getMessage()}</fire>");
            $stats['errors']++;
            $GLOBALS['housekeepingStepFailures']++;
        }

        $elapsed = microtime(true) - $startTime;

        if ($deleted > 0) {
            $output->writeln("  <success>✓ Deleted:</success> {$deleted} files in " . round($elapsed, 2) . "s");
            $output->writeln("  <success>✓ Freed:</success> " . formatBytes($bytesFreed));
        } else {
            $output->writeln("  <info>ℹ No files to delete</info>");
        }

        if ($errors > 0) {
            $output->writeln("  <fire>✗ Errors:</fire> {$errors}");
        }

        $stats['files_deleted'] += $deleted;
        $stats['bytes_freed'] += $bytesFreed;
        $stats['errors'] += $errors;
        $stats['dirs_deleted'] += pruneEmptyDirs($folder);

        LoggerUtility::logInfo("Age-based cleanup completed for {$folder}", [
            'files_deleted' => $deleted,
            'bytes_freed' => $bytesFreed,
            'duration_seconds' => round($elapsed, 2),
        ]);

        return $stats;
    }

    $filesToDelete = [];
    $bytesToFree = 0;
    $targetSize = $maxSizeBytes ? (int) ($maxSizeBytes * 0.8) : 0; // Clean to 80% of limit
    $streamingSucceeded = false;

    // Try streaming with find + sort to avoid loading everything into memory.
    // Exclude the protected files (same set as the PHP cleanup paths).
    $findExclusions = implode(' ', array_map(
        static fn(string $name): string => '! -name ' . escapeshellarg($name),
        HOUSEKEEPING_PROTECTED_FILES
    ));
    $findCmd = sprintf(
        'find %s -type f %s -printf \'%%T@|%%p|%%s\n\' 2>/dev/null | sort -n',
        escapeshellarg($folder),
        $findExclusions
    );

    $process = Process::fromShellCommandline($findCmd);
    $process->setTimeout(null);

    $streamingSucceeded = false;
    $errorOutput = '';
    $stopStreaming = false;
    $buffer = '';

    $handleLine = function (string $line) use (&$filesToDelete, &$bytesToFree, &$currentSize, $needsAgeCleanup, $duration, $needsSizeCleanup, $targetSize, &$stopStreaming): void {
        $parts = explode('|', trim($line));
        if (count($parts) !== 3) {
            return;
        }

        $mtime = (float) $parts[0];
        $path = $parts[1];
        $size = (int) $parts[2];
        $ageDays = (time() - (int) $mtime) / 86400;

        $shouldDelete = false;
        if ($needsAgeCleanup && $duration !== null && $ageDays > $duration) {
            $shouldDelete = true;
        }
        if ($needsSizeCleanup && $currentSize > $targetSize) {
            $shouldDelete = true;
        }

        if ($shouldDelete) {
            $filesToDelete[] = $path;
            $bytesToFree += $size;
            $currentSize -= $size;
        }

        if ($needsSizeCleanup && $currentSize <= $targetSize) {
            $stopStreaming = true;
        }
    };

    $process->start();
    while ($process->isRunning() && !$stopStreaming) {
        $buffer .= $process->getIncrementalOutput();
        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = substr($buffer, 0, $pos);
            $buffer = substr($buffer, $pos + 1);
            $handleLine($line);
            if ($stopStreaming) {
                break;
            }
        }

        $errorChunk = $process->getIncrementalErrorOutput();
        if ($errorChunk !== '') {
            $errorOutput .= $errorChunk;
        }

        usleep(10000);
    }

    $buffer .= $process->getIncrementalOutput();
    if ($buffer !== '' && !$stopStreaming) {
        foreach (explode("\n", trim($buffer)) as $line) {
            if ($line === '') {
                continue;
            }
            $handleLine($line);
            if ($stopStreaming) {
                break;
            }
        }
    }

    if ($stopStreaming && $process->isRunning()) {
        $process->stop(1);
    } else {
        $process->wait();
    }

    $errorOutput .= $process->getErrorOutput();
    if ($process->isSuccessful() && trim($errorOutput) === '') {
        $streamingSucceeded = true;
    }

    if (!$streamingSucceeded) {
        $files = [];
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $basename = $file->getFilename();
                if (in_array($basename, HOUSEKEEPING_PROTECTED_FILES, true)) {
                    continue; // keep protection / marker files
                }
                $mtime = $file->getMTime();
                $files[] = [
                    'mtime' => (float) $mtime,
                    'path' => $file->getPathname(),
                    'size' => (int) $file->getSize(),
                    'age_days' => (time() - (int) $mtime) / 86400,
                ];
            }
        } catch (Throwable $e) {
            $output->writeln("  <fire>✗ Failed to enumerate files: {$e->getMessage()}</fire>");
            $GLOBALS['housekeepingStepFailures']++;
        }

        if ($files !== []) {
            usort($files, fn($a, $b): int => $a['mtime'] <=> $b['mtime']);
            foreach ($files as $file) {
                $shouldDelete = false;
                if ($needsAgeCleanup && $file['age_days'] > $duration) {
                    $shouldDelete = true;
                }
                if ($needsSizeCleanup && $currentSize > $targetSize) {
                    $shouldDelete = true;
                }

                if ($shouldDelete) {
                    $filesToDelete[] = $file['path'];
                    $bytesToFree += $file['size'];
                    $currentSize -= $file['size'];
                }

                if ($needsSizeCleanup && $currentSize <= $targetSize) {
                    break;
                }
            }
        }
    }

    if ($filesToDelete === []) {
        $output->writeln("  <info>ℹ No files to delete</info>");
        $stats['dirs_deleted'] += pruneEmptyDirs($folder);
        return $stats;
    }

    $fileCount = count($filesToDelete);
    $output->writeln("  <comment>Deleting {$fileCount} files (" . formatBytes($bytesToFree) . ")...</comment>");

    $startTime = microtime(true);
    $deleted = 0;
    $errors = 0;

    foreach ($filesToDelete as $filePath) {
        if (MiscUtility::deleteFile($filePath)) {
            $deleted++;
        } else {
            $errors++;
        }
    }

    $elapsed = microtime(true) - $startTime;

    $stats['files_deleted'] = $deleted;
    $stats['bytes_freed'] = $bytesToFree;
    $stats['errors'] = $errors;

    $output->writeln("  <success>✓ Deleted:</success> {$deleted} files in " . round($elapsed, 2) . "s");
    $output->writeln("  <success>✓ Freed:</success> " . formatBytes($bytesToFree));

    if ($errors > 0) {
        $output->writeln("  <fire>✗ Errors:</fire> {$errors}");
    }

    // Prune empty directories and count them
    $stats['dirs_deleted'] += pruneEmptyDirs($folder);

    LoggerUtility::logInfo("Cleanup completed for {$folder}", [
        'files_deleted' => $deleted,
        'dirs_deleted' => $stats['dirs_deleted'],
        'bytes_freed' => $bytesToFree,
        'duration_seconds' => round($elapsed, 2),
    ]);

    return $stats;
}

/**
 * Remove empty directories under $folder and return how many were deleted.
 */
function pruneEmptyDirs(string $folder): int
{
    $toDelete = [];
    exec("find " . escapeshellarg($folder) . " -mindepth 1 -type d -empty -print 2>/dev/null", $toDelete);
    $count = is_array($toDelete) ? count($toDelete) : 0;
    if ($count > 0) {
        // Do the actual deletion
        exec("find " . escapeshellarg($folder) . " -mindepth 1 -type d -empty -delete 2>/dev/null");
    }
    return $count;
}

/**
 * Run db-tools clean with retention args and pretty-print its output.
 * Returns the process exit code.
 */
function runDbToolsClean(?int $keep, ?int $days, ConsoleOutput $output): int
{
    $args = ['--all'];
    if ($keep !== null) {
        $args[] = '--keep=' . (int) $keep;
    }
    if ($days !== null) {
        $args[] = '--days=' . (int) $days;
    }

    // Fallback: require at least one policy
    if ($keep === null && $days === null) {
        $args[] = '--days=30';
    }

    $script = VENDOR_BIN . '/db-tools';
    if (!is_file($script)) {
        $output->writeln("<fire>✗ db-tools not found at: {$script}</fire>");
        return 1;
    }

    // Build: /usr/bin/php vendor/bin/db-tools clean --all --days=30 ...
    $cmd = array_merge([PHP_BINARY, $script, 'clean'], $args);

    $process = new Process($cmd, ROOT_PATH);
    $process->setTimeout(null);
    $process->run();

    $stdout = $process->getOutput() ?: '';
    $stderr = $process->getErrorOutput() ?: '';
    $code = $process->getExitCode() ?? 1;

    if ($stdout !== '') {
        foreach (explode("\n", rtrim($stdout)) as $line) {
            $output->writeln('  ' . $line);
        }
    }
    if ($stderr !== '') {
        foreach (explode("\n", rtrim($stderr)) as $line) {
            $output->writeln('  <fire>' . $line . '</fire>');
        }
    }

    return (int) $code;
}

$defaultDuration = (isset($argv[1]) && is_numeric($argv[1])) ? (int) $argv[1] : 30;


// ============================================================================
// MAIN SCRIPT
// ============================================================================

$output->writeln('');
$output->writeln('<success>HOUSEKEEPING STARTED: ' . date('Y-m-d H:i:s') . '</success>');
$output->writeln(str_repeat('=', 80));
$output->writeln('');

$output->writeln("<info>Default retention:</info> <comment>{$defaultDuration} days</comment>\n");

// DB BACKUP CLEANUP
$output->writeln('<info>DB BACKUP CLEANUP</info>');
$output->writeln(str_repeat('-', 80));

// Choose your policy source (env > defaultDuration)
$keepEnv = getenv('INTELIS_DB_BACKUP_KEEP');
$daysEnv = getenv('INTELIS_DB_BACKUP_DAYS');

// Only pass --keep if explicitly provided; otherwise prefer --days
$keepForDbBackups = is_numeric($keepEnv) ? (int) $keepEnv : null;
$daysForDbBackups = ($keepForDbBackups !== null)
    ? null
    : (is_numeric($daysEnv) ? (int) $daysEnv : $defaultDuration);

// Steps that failed as a whole; see the exit at the end. Raised from inside
// cleanupDirectory() through $GLOBALS.
$housekeepingStepFailures = 0;

$exit = runDbToolsClean($keepForDbBackups, $daysForDbBackups, $output);

if ($exit === 0) {
    $output->writeln("<success>✓ db-tools clean completed</success>\n");
} else {
    $housekeepingStepFailures++;
    $output->writeln("<fire>✗ db-tools clean exited with code {$exit}</fire>\n");
}



// Directory configurations
$cleanup = [
    LOG_PATH => [
        'duration' => null,
        'max_size_mb' => 1000
    ],
    TEMP_PATH => [
        'duration' => 3,
        'max_size_mb' => 500
    ],
    // Non-public temp home (manifests, etc.). Same policy as public/temporary,
    // which previously held the manifests under sample-manifests/.
    VAR_TEMP_PATH => [
        'duration' => 3,
        'max_size_mb' => 500
    ],
    // var/track-api is not here: see API TRACKING BODIES below.
];

$totalStats = [
    'files_deleted' => 0,
    'dirs_deleted' => 0,
    'bytes_freed' => 0,
    'errors' => 0
];

// FILE SYSTEM CLEANUP
$keepLock();
$output->writeln('<info>FILE SYSTEM CLEANUP</info>');
$output->writeln(str_repeat('-', 80));


foreach ($cleanup as $folder => $config) {
    $keepLock();
    $duration = $config['duration'] ?? $defaultDuration;
    $maxSize = isset($config['max_size_mb']) ? $config['max_size_mb'] * 1024 * 1024 : null;

    $stats = cleanupDirectory($folder, $duration, $maxSize, $output);

    $totalStats['files_deleted'] += $stats['files_deleted'];
    $totalStats['dirs_deleted'] += $stats['dirs_deleted'];
    $totalStats['bytes_freed'] += $stats['bytes_freed'];
    $totalStats['errors'] += $stats['errors'];
}

// File System Summary Table
$output->writeln("\n<info>File System Summary:</info>");
$table = new Table($output);
$table->setHeaders(['Metric', 'Value']);
$table->setRows([
    ['Files Deleted', $totalStats['files_deleted']],
    ['Directories Deleted', $totalStats['dirs_deleted']],
    ['Space Freed', formatBytes($totalStats['bytes_freed'])],
    ['Errors', $totalStats['errors'] > 0 ? "<fire>{$totalStats['errors']}</fire>" : "<success>0</success>"],
]);
$table->render();

// DATABASE CLEANUP
$keepLock();
$output->writeln("\n<info>DATABASE CLEANUP</info>");
$output->writeln(str_repeat('-', 80));
$output->writeln('');

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

$deleteBatch = 10000;

$tablesToCleanup = [
    'activity_log' => [
        'condition' => 'date_time < NOW() - INTERVAL 365 DAY',
        'description' => 'activity logs older than 365 days'
    ],
    'user_login_history' => [
        'condition' => 'login_attempted_datetime < NOW() - INTERVAL 365 DAY',
        'description' => 'login history older than 365 days'
    ],
    // 90 days, not 365: an STS records every lab's sync calls, about two million
    // rows a month, so a year was over 20 million rows. Sync reads only the newest
    // row per type, and falls back to its default window when none is found.
    'track_api_requests' => [
        'condition' => 'requested_on < NOW() - INTERVAL 90 DAY',
        'description' => 'API requests older than 90 days'
    ],
    'user_page_usage' => [
        'condition' => 'usage_date < CURDATE() - INTERVAL 365 DAY',
        'description' => 'page usage older than 365 days'
    ],
    // Completed work only: anything not yet processed is pending, however old, and
    // deleting it would lose a sample its code. This table was never pruned, so it had
    // grown to sixteen months of finished rows.
    'queue_sample_code_generation' => [
        'condition' => 'processed = 1 AND updated_datetime < NOW() - INTERVAL 90 DAY',
        'description' => 'completed sample code queue entries older than 90 days'
    ],
];

$dbStats = [
    'tables_processed' => 0,
    'rows_deleted' => 0,
    'errors' => 0
];

foreach ($tablesToCleanup as $table => $config) {
    $keepLock();
    $output->write("<info>Processing table:</info> <comment>{$table}</comment>... ");

    try {
        // In batches: a year of activity_log or track_api_requests in one DELETE built
        // an undo log as large as the rows and held the table for the whole of it, on a
        // server where MySQL shares the memory with everything else.
        $deleted = 0;
        $failed = false;
        do {
            $db->whereRaw($config['condition']);
            if (!$db->delete($table, $deleteBatch)) {
                $failed = true;
                break;
            }
            $deleted += (int) $db->count;
        } while ((int) $db->count === $deleteBatch);

        if ($failed) {
            $output->writeln("<fire>✗ ERROR: " . $db->getLastError() . "</fire>");
            $dbStats['errors']++;
            $housekeepingStepFailures++;
            LoggerUtility::logError("Error deleting from {$table}: " . $db->getLastError());
        } elseif ($deleted > 0) {
            $output->writeln("<success>✓ Deleted {$deleted} rows</success>");
            LoggerUtility::logInfo("Deleted {$deleted} rows from {$table}");
        } else {
            $output->writeln("<info>ℹ No rows to delete</info>");
        }
        $dbStats['rows_deleted'] += $deleted;

        $dbStats['tables_processed']++;
    } catch (Throwable $e) {
        $output->writeln("<fire>✗ ERROR: {$e->getMessage()}</fire>");
        $dbStats['errors']++;
        $housekeepingStepFailures++;
        LoggerUtility::logError("Exception cleaning up {$table}: " . $e->getMessage());
    }
}

// Database Summary Table
$output->writeln("\n<info>Database Summary:</info>");
$table = new Table($output);
$table->setHeaders(['Metric', 'Value']);
$table->setRows([
    ['Tables Processed', $dbStats['tables_processed']],
    ['Rows Deleted', $dbStats['rows_deleted']],
    ['Errors', $dbStats['errors'] > 0 ? "<fire>{$dbStats['errors']}</fire>" : "<success>0</success>"],
]);
$table->render();

// IMPORTED RESULT FILES
//
// public/uploads/imported-results keeps the raw file of every result import,
// one per upload, and nothing removed them, so the folder grew for as long as
// the lab ran. Its results are already in the database by then. The file is
// read again only to review a pending import or to download it from the test
// results report, and both check it is still there. Files older than
// INTELIS_IMPORTED_RESULTS_DAYS (365) days go, except any file a pending
// import in temp_sample_import still refers to, however old. If that table
// cannot be read, nothing is deleted. The off-machine backup keeps a deleted
// file for 14 more days in .deleted/.
$keepLock();
$output->writeln("\n<info>IMPORTED RESULT FILES</info>");
$output->writeln(str_repeat('-', 80));
$importDaysEnv = getenv('INTELIS_IMPORTED_RESULTS_DAYS');
$importDays = $importDaysEnv !== false && ctype_digit($importDaysEnv) && (int) $importDaysEnv > 0
    ? (int) $importDaysEnv : 365;
$importDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'imported-results';
try {
    if (is_dir($importDir)) {
        $pendingRows = $db->rawQuery("SELECT DISTINCT import_machine_file_name AS f FROM temp_sample_import
                                       WHERE import_machine_file_name IS NOT NULL AND import_machine_file_name <> ''");
        if (!is_array($pendingRows)) {
            throw new RuntimeException('Could not read the pending imports, so no result file was removed');
        }
        $pending = [];
        foreach ($pendingRows as $row) {
            $pending[basename((string) $row['f'])] = true;
        }
        $cutoff = time() - $importDays * 86400;
        $removed = 0;
        $freed = 0;
        foreach (new DirectoryIterator($importDir) as $file) {
            $name = $file->getFilename();
            if (
                !$file->isFile() || $file->isLink() || in_array($name, HOUSEKEEPING_PROTECTED_FILES, true)
                || isset($pending[$name]) || $file->getMTime() >= $cutoff
            ) {
                continue;
            }
            $size = $file->getSize();
            if (@unlink($file->getPathname())) {
                $removed++;
                $freed += $size;
            } else {
                $totalStats['errors']++;
            }
        }
        $totalStats['files_deleted'] += $removed;
        $totalStats['bytes_freed'] += $freed;
        $output->writeln("  <success>✓ Removed {$removed} result files older than {$importDays} days ("
            . formatBytes($freed) . ")</success>");
    }
} catch (Throwable $e) {
    $totalStats['errors']++;
    $output->writeln("  <fire>✗ {$e->getMessage()}</fire>");
    LoggerUtility::logError('Imported result file cleanup failed: ' . $e->getMessage());
    $housekeepingStepFailures++;
}

// ERROR INDEX
//
// var/logs/errors.sqlite indexes error entries by ID and fingerprint. Rows past
// the retention window go, and the file is compacted once a week. A damaged
// file is deleted and starts again empty: the log files still hold every entry.
$keepLock();
$output->writeln("\n<info>ERROR INDEX</info>");
$output->writeln(str_repeat('-', 80));
try {
    $indexStats = ErrorIndexUtility::prune(compact: date('w') === '0');
    if ($indexStats['rebuilt']) {
        $output->writeln("  <warning>The error index failed its integrity check and was reset</warning>");
        LoggerUtility::logWarning('Error index failed its integrity check and was reset');
    } else {
        $output->writeln("  <success>✓ Removed {$indexStats['deleted']} entries older than " . ErrorIndexUtility::RETENTION_DAYS . " days"
            . ($indexStats['compacted'] ? ' and compacted the file' : '') . "</success>");
    }
} catch (Throwable $e) {
    $totalStats['errors']++;
    $output->writeln("  <fire>✗ {$e->getMessage()}</fire>");
    LoggerUtility::logError('Error index cleanup failed: ' . $e->getMessage());
    $housekeepingStepFailures++;
}

// API TRACKING BODIES
//
// Deliberately not in $cleanup above. That path runs du and a find | sort over
// every file, and on an STS these folders held millions of them; the walk alone
// kept the disk busy for hours, on every night and every upgrade. Bodies are now
// kept in one folder per day, so expiring them is deleting day folders chosen by
// name. A folder still in the old flat layout is renamed aside in one step --
// nothing in it is worth keeping, the database rows are -- and deleted at idle
// I/O priority. This runs last, so a long first purge never holds up the rest.
$keepLock();
$output->writeln("\n<info>API TRACKING BODIES</info>");
$output->writeln(str_repeat('-', 80));

$purgeLockPath = ApiTrackingStorageUtility::root() . DIRECTORY_SEPARATOR . '.purge.lock';
MiscUtility::makeDirectory(ApiTrackingStorageUtility::root());
$purgeLock = @fopen($purgeLockPath, 'c');
if ($purgeLock === false) {
    // The folder cannot be written to, so nothing in it can be cleared either
    $housekeepingStepFailures++;
    $output->writeln('<fire>✗ ' . sprintf(
        _translate('Could not open %s; API tracking bodies not cleared'),
        $purgeLockPath
    ) . '</fire>');
} elseif (!flock($purgeLock, LOCK_EX | LOCK_NB)) {
    fclose($purgeLock);
    $output->writeln("<info>ℹ Another housekeeping run is already clearing API tracking bodies — skipping</info>");
} else {
    try {
        $now = new DateTimeImmutable();
        foreach (ApiTrackingStorageUtility::KINDS as $kind) {
            if (ApiTrackingStorageUtility::hasFlatFiles($kind)) {
                $aside = ApiTrackingStorageUtility::moveAsideFlatFolder($kind, $now);
                $output->writeln($aside !== null
                    ? "  <success>✓ Moved the old flat {$kind} folder aside for deletion</success>"
                    : "  <fire>✗ Could not move the old flat {$kind} folder aside</fire>");
                if ($aside === null) {
                    $totalStats['errors']++;
                    $housekeepingStepFailures++;
                }
            }
        }

        $toDelete = ApiTrackingStorageUtility::pendingPurges();
        foreach (ApiTrackingStorageUtility::KINDS as $kind) {
            $toDelete = [
                ...$toDelete,
                ...ApiTrackingStorageUtility::expiredDayDirectories(
                    $kind,
                    $now,
                    ApiTrackingStorageUtility::RETENTION_DAYS
                ),
            ];
        }

        if ($toDelete === []) {
            $output->writeln("  <info>ℹ Nothing older than " . ApiTrackingStorageUtility::RETENTION_DAYS . " days</info>");
        } else {
            $output->writeln("  <comment>Deleting " . count($toDelete) . " folder(s) at idle I/O priority...</comment>");
            $started = microtime(true);
            $failed = ApiTrackingStorageUtility::deleteAtLowPriority($toDelete);
            foreach (ApiTrackingStorageUtility::KINDS as $kind) {
                ApiTrackingStorageUtility::removeEmptyDateFolders($kind);
            }
            $removed = count($toDelete) - count($failed);
            $totalStats['dirs_deleted'] += $removed;
            $totalStats['errors'] += count($failed);
            // A whole day's folder left behind stays behind every night after
            if ($failed !== []) {
                $housekeepingStepFailures++;
            }
            $output->writeln("  <success>✓ Removed {$removed} folder(s) in " . round(microtime(true) - $started, 1) . "s</success>");
            foreach ($failed as $dir) {
                $output->writeln("  <fire>✗ Could not remove {$dir}</fire>");
            }
            LoggerUtility::logInfo('API tracking bodies cleared', ['removed' => $removed, 'failed' => $failed]);
        }
    } catch (Throwable $e) {
        $totalStats['errors']++;
        $output->writeln("  <fire>✗ {$e->getMessage()}</fire>");
        LoggerUtility::logError('API tracking body cleanup failed: ' . $e->getMessage());
        $housekeepingStepFailures++;
    } finally {
        flock($purgeLock, LOCK_UN);
        fclose($purgeLock);
    }
}

// FINAL SUMMARY
$output->writeln('');
$output->writeln('<success>HOUSEKEEPING COMPLETED: ' . date('Y-m-d H:i:s') . '</success>');
$output->writeln(str_repeat('=', 80));
$output->writeln('');

// Total Summary Table
$output->writeln("<info>Total Summary:</info>");
$table = new Table($output);
$table->setHeaders(['Category', 'Metric', 'Value']);
$table->setRows([
    ['File System', 'Files Deleted', $totalStats['files_deleted']],
    ['File System', 'Directories Deleted', $totalStats['dirs_deleted']],
    ['File System', 'Space Freed', formatBytes($totalStats['bytes_freed'])],
    ['Database', 'Rows Deleted', $dbStats['rows_deleted']],
    [
        'Overall',
        'Total Errors',
        ($totalStats['errors'] + $dbStats['errors']) > 0
        ? "<fire>" . ($totalStats['errors'] + $dbStats['errors']) . "</fire>"
        : "<success>0</success>"
    ],
    [
        'Overall',
        _translate('Failed Steps'),
        $housekeepingStepFailures > 0 ? "<fire>{$housekeepingStepFailures}</fire>" : '<success>0</success>',
    ],
]);
$table->render();
$output->writeln('');

LoggerUtility::logInfo("Cleanup script completed", [
    'files_deleted' => $totalStats['files_deleted'],
    'dirs_deleted' => $totalStats['dirs_deleted'],
    'space_freed_bytes' => $totalStats['bytes_freed'],
    'db_rows_deleted' => $dbStats['rows_deleted'],
    'total_errors' => $totalStats['errors'] + $dbStats['errors'],
    'failed_steps' => $housekeepingStepFailures,
]);


// A step that failed as a whole (a folder that could not be read, a table that
// could not be pruned) exits non-zero, so the scheduler's run record shows it.
// A single file that could not be deleted is counted above but does not: such a
// file, often owned by another user, would fail every night with nothing an
// administrator could do from the application.
exit($housekeepingStepFailures > 0 ? CLI\ERROR : CLI\OK);
