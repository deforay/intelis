#!/usr/bin/env php
<?php

// Replay rows from the local SQLite interface DB into the central MySQL
// interface DB (recovers from offline / lossy lab connectivity).

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . "/../bootstrap.php";

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    exit(0);
}

use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Connect to MySQL "interface" DB


$mysqlConnected = false;
$sqliteConnected = false;

if (!empty(SYSTEM_CONFIG['interfacing']['database']['host']) && !empty(SYSTEM_CONFIG['interfacing']['database']['username'])) {
    $mysqlConnected = true;
    $db->addConnection('interface', SYSTEM_CONFIG['interfacing']['database']);
}

if (!$mysqlConnected) {
    echo "❌ MySQL interface connection not configured.\n";
    exit(CLI\ERROR);
}

// Get SQLite path from config
if (empty(SYSTEM_CONFIG['interfacing']['sqlite3Path'])) {
    echo "❌ SQLite path not set in SYSTEM_CONFIG.\n";
    exit(CLI\ERROR);
}

$sqlitePath = SYSTEM_CONFIG['interfacing']['sqlite3Path'];
if (!file_exists($sqlitePath)) {
    echo "❌ SQLite database not found at: $sqlitePath\n";
    exit(CLI\ERROR);
}

// Without write access no row could be marked as copied, and every run would copy
// them all again.
if (!is_writable($sqlitePath) || !is_writable(dirname($sqlitePath))) {
    $reason = sprintf(_translate('This account cannot write to the database of the Interface Tool: %s'), $sqlitePath);
    LoggerUtility::logError($reason);
    MiscUtility::consoleError($reason);
    exit(CLI\ERROR);
}

try {
    $sqlite = new PDO("sqlite:$sqlitePath");
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    LoggerUtility::logError("❌ Failed to connect to SQLite: " . $e->getMessage(), [
        'sqlitePath' => $sqlitePath,
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString()
    ]);
    exit(CLI\ERROR);
}

// Fetch unsynced orders
try {
    $stmt = $sqlite->query("SELECT * FROM orders WHERE mysql_inserted = 0");
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    LoggerUtility::logError("❌ Failed to fetch records from SQLite: " . $e->getMessage(), [
        'sqlitePath' => $sqlitePath,
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString()
    ]);
    exit(CLI\ERROR);
}

if (empty($records)) {
    echo "ℹ️ No records to resync.\n";
    exit(CLI\OK);
}

// Insert into MySQL and update SQLite. A record that fails stays unsynced for
// the next run; the run still exits non-zero, so the scheduler's record shows it.
$failedRecords = 0;
foreach ($records as $record) {
    $mysqlRecord = $record;
    unset($mysqlRecord['mysql_inserted'], $mysqlRecord['id']);

    try {
        // An earlier run may have copied the row and stopped before marking it.
        $ingestionId = (string) ($record['ingestion_id'] ?? '');
        $inserted = $ingestionId !== '' && $db->connection('interface')
            ->whereEq('ingestion_id', $ingestionId)->getValue('orders', 'id') !== null;
        $inserted = $inserted || $db->connection('interface')->insert('orders', $mysqlRecord);

        if ($inserted) {
            $update = $sqlite->prepare("UPDATE orders SET mysql_inserted = 1 WHERE id = :id");
            $update->bindValue(':id', $record['id'], PDO::PARAM_INT);
            $update->execute();

            echo "✔ Synced record ID {$record['id']}\n";
        }
    } catch (Throwable $e) {
        $failedRecords++;
        LoggerUtility::logError("❌ Failed to sync record ID {$record['id']}: " . $e->getMessage(), [
            'sqlitePath' => $sqlitePath,
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'trace' => $e->getTraceAsString()
        ]);
    }
}

if ($failedRecords > 0) {
    MiscUtility::consoleError(sprintf(
        _translate('Resync finished. %d record(s) could not be synced; see the application log.'),
        $failedRecords
    ));
    exit(CLI\ERROR);
}
MiscUtility::consoleSuccess('Resync process completed.');
exit(CLI\OK);
