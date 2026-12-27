#!/usr/bin/env php
<?php

// Run pending database migrations.
//
// Usage:
//   php bin/migrate.php                  run pending migrations
//   php bin/migrate.php -y               auto-continue on error
//   php bin/migrate.php -q               quiet mode
//   php bin/migrate.php --status         show current version and pending files, exit
//   php bin/migrate.php --dry-run        preview statements without executing
//   php bin/migrate.php --version=4.5.0  replay from a specific version (ignores DB version)
//   php bin/migrate.php -v 4.5.0        short form of --version
//
//   MIGRATE_DB_NAME=<name> migrates that database instead of the configured one.

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . "/../bootstrap.php";

// only run from command line
$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    exit(CLI\ERROR);
}

// Handle Ctrl+C gracefully (if pcntl extension is available)
if ($isCli && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, function (): void {
        echo PHP_EOL . PHP_EOL;
        echo "⚠️  Migration cancelled by user." . PHP_EOL;
        exit(CLI\SIGINT); // Standard exit code for SIGINT
    });
}

use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use PhpMyAdmin\SqlParser\Parser;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

$io = new SymfonyStyle(new ArgvInput(), new ConsoleOutput());

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$currentMajorVersion = $general->getAppVersion();

// Ensure the script only runs for VLSM APP VERSION >= 4.4.3
if (version_compare($currentMajorVersion, '4.4.3', '<')) {
    $io->error("This script requires VERSION 4.4.3 or higher. Current version: " . htmlspecialchars((string) $currentMajorVersion));
    exit(CLI\ERROR);
}

// Define the logs directory path
$logsDir = LOG_PATH;

const MIG_NOT_HANDLED = 0;
const MIG_EXECUTED = 1;
const MIG_SKIPPED = 2;

// Initialize a flag to determine if logging is possible
$canLog = false;

// Check if the directory exists
if (!file_exists($logsDir)) {
    if (!MiscUtility::makeDirectory($logsDir)) {
        $io->error("Failed to create directory: $logsDir");
    } else {
        $io->success("Directory created: $logsDir");
        $canLog = file_exists($logsDir) && is_writable($logsDir);
    }
} else {
    $canLog = file_exists($logsDir) && is_writable($logsDir);
}

// MIGRATE_DB_NAME=<name> migrates that database, on the same server and with the
// same login, instead of the one config.production.php names.
// bin/dev/regenerate-init-sql.php uses it to migrate a throwaway database.
$dbOverride = getenv('MIGRATE_DB_NAME');
if (is_string($dbOverride) && $dbOverride !== '') {
    $dbConfig = ContainerRegistry::get('applicationConfig')['database'] ?? [];
    $dbConfig['db'] = $dbOverride;
    /** @var DatabaseService $db */
    $db = new DatabaseService($dbConfig);
} else {
    /** @var DatabaseService $db */
    $db = ContainerRegistry::get(DatabaseService::class);
}

// Check if connection was successful
if ($db->isConnected() === false) {
    $io->error("Database connection failed. Please check your database settings");
    exit(CLI\ERROR);
}

/* ---------------------- Local helpers (idempotent DDL) ---------------------- */

function current_db(DatabaseService $db): string
{
    static $dbName = null;
    if ($dbName === null) {
        $dbName = $db->rawQueryOne('SELECT DATABASE() AS db')['db'] ?? '';
    }
    return $dbName;
}

/** Common handler for both ADD PRIMARY KEY syntaxes. */
function _apply_add_primary_key(DatabaseService $db, SymfonyStyle $io, string $table, string $colsList, string $originalSql): int
{
    $wantedCols = parse_cols_list($colsList);
    $haveCols = table_primary_key($db, $table);

    if ($haveCols === []) {
        $db->rawQuery($originalSql);
        assert_no_errno($db, $originalSql);
        return MIG_EXECUTED;
    }
    if ($haveCols === $wantedCols) {
        return MIG_SKIPPED;
    }

    if (getenv('MIG_REPLACE_PK')) {
        $sql = "ALTER TABLE `{$table}` DROP PRIMARY KEY";
        $db->rawQuery($sql);
        assert_no_errno($db, $sql);

        $colsSql = implode(',', array_map(static fn($c): string => "`$c`", $wantedCols));
        $sql = "ALTER TABLE `{$table}` ADD PRIMARY KEY ($colsSql)";
        $db->rawQuery($sql);
        assert_no_errno($db, $sql);
        return MIG_EXECUTED;
    }

    if (getenv('MIG_VERBOSE')) {
        $io->comment("NOTE: Skipping PK change on {$table} (have: "
            . implode(',', $haveCols) . " want: "
            . implode(',', $wantedCols)
            . "). Set MIG_REPLACE_PK=1 to force.");
    }
    return MIG_SKIPPED;
}

/**
 * Whether any action of a multi-action ALTER has already been applied.
 *
 * Asked by reading the schema, never by executing anything, because the answer
 * decides whether it is safe to execute the actions separately at all.
 *
 * An action this cannot classify counts as not-applied. Erring that way keeps
 * an untouched statement atomic, which is the direction where the mistake is
 * recoverable: the migration stops and someone looks, rather than the statement
 * being taken apart and half of it committed.
 *
 * @param list<string> $actions
 */
function some_action_already_applied(DatabaseService $db, string $table, array $actions): bool
{
    $table = trim($table, '`');

    foreach ($actions as $action) {
        $action = trim((string) $action);

        // CHANGE `old` `new`: applied when the old name has gone and the new
        // one is there.
        if (preg_match('/^CHANGE\s+(?:COLUMN\s+)?`?([a-z0-9_$]+)`?\s+`?([a-z0-9_$]+)`?\s+\S/i', $action, $m)) {
            if (
                strcasecmp($m[1], $m[2]) !== 0
                && !column_exists($db, $table, $m[1])
                && column_exists($db, $table, $m[2])
            ) {
                return true;
            }
            continue;
        }

        // ADD PRIMARY KEY (...): applied when the table already has one.
        if (preg_match('/^ADD\s+PRIMARY\s+KEY\b/i', $action)) {
            if (table_primary_key($db, $table) !== []) {
                return true;
            }
            continue;
        }

        // ADD CONSTRAINT `name` ...: applied when that constraint is there.
        if (preg_match('/^ADD\s+CONSTRAINT\s+`?([a-z0-9_$]+)`?\s/i', $action, $m)) {
            if (foreign_key_exists($db, $table, $m[1])) {
                return true;
            }
            continue;
        }

        // ADD [COLUMN] `col`: applied when the column is there.
        if (preg_match('/^ADD\s+(?:COLUMN\s+)?`?([a-z0-9_$]+)`?\s+\S/i', $action, $m)) {
            if (in_array(strtolower($m[1]), ['index', 'key', 'primary', 'constraint', 'unique', 'fulltext', 'spatial', 'foreign'], true)) {
                $declared = parse_unnamed_index_statement("ALTER TABLE `$table` " . $action);
                if (
                    $declared !== null && $declared[1] !== null
                    && equivalent_index_exists($db, $table, $declared[1], $declared[2])
                ) {
                    return true;
                }
                if (
                    preg_match('/^ADD\s+(?:(?:UNIQUE|FULLTEXT|SPATIAL)\s+)?(?:INDEX|KEY)\s+`?([a-z0-9_$]+)`?\s*\(/i', $action, $n)
                    && index_exists($db, $table, $n[1])
                ) {
                    return true;
                }
                continue;
            }
            if (column_exists($db, $table, $m[1])) {
                return true;
            }
        }

        // A DROP whose column is absent is NOT evidence, deliberately. It
        // cannot be told from a DROP of a column that never existed on this
        // installation, and reading it as evidence opens the splitting path for
        // a statement where nothing has been applied at all: 5.2.7 drops
        // fifteen form_vl columns at once, and one bad name at the end would
        // then take the other fourteen apart and commit them. Declining to
        // repair a part-applied multi-drop costs a migration that stops on a
        // benign 1091 with columns still present. Getting it wrong costs the
        // columns.
    }

    return false;
}

/**
 * Put sc_version back to what it was when the run started.
 *
 * A migration file may write its own sc_version part way through -- 5.2.6 does,
 * well before the rename it exists for -- and any DDL after that implicitly
 * commits it. So a rollback does not take the version back with it: the file
 * reads as applied while the work it was supposed to do never happened, and the
 * next run skips it for good.
 *
 * Restoring the snapshot rather than skipping the file's own UPDATE keeps every
 * migration working standalone, and does not care whether an older file calls
 * the key 'version' or 'sc_version'. Nothing to restore on a first-ever install
 * that had no value to begin with.
 */
function restore_sc_version(DatabaseService $db, ?string $scVersionBefore): bool
{
    if ($scVersionBefore === null || $scVersionBefore === '') {
        return false;
    }

    $db->whereEq('name', 'sc_version');
    $db->update('system_config', ['value' => $scVersionBefore]);

    return true;
}

/**
 * Codes that mean "this DDL was already applied" rather than "this DDL failed".
 *
 * 1050 table exists, 1060 duplicate column, 1061 duplicate key name, 1068
 * multiple primary keys, 1091 nothing to drop, 1826 duplicate foreign key. The
 * same list the migration loop treats as benign, named once so a caller that
 * has to keep going after one can ask.
 */
function is_benign_ddl_error(Throwable $e, DatabaseService $db): bool
{
    $code = (int) $e->getCode();

    // assert_no_errno() raises a RuntimeException carrying the number in its
    // message rather than its code.
    if ($code === 0 && preg_match('/DB error \((\d+)\)/', $e->getMessage(), $m)) {
        $code = (int) $m[1];
    }
    if ($code === 0) {
        $code = (int) $db->getLastErrno();
    }

    return in_array($code, [1050, 1060, 1061, 1068, 1091, 1826], true);
}

/**
 * Run a statement; a table DDL that fails 1118 is tried once more with
 * innodb_strict_mode off for this session.
 *
 * 1118 "Row size too large" is InnoDB's worst-case sum over the clustered row:
 * fixed-width columns and every VARCHAR of 255 bytes or less counted in full.
 * form_vl sits right at the 8126-byte line, so the next ADD COLUMN fails on some
 * servers and not others (a lab on MySQL 8.0 stopped at 5.7.82 on a plain
 * VARCHAR(255) that MySQL 8.4 took), and the lab stays on the old version until
 * somebody runs the ALTER by hand.
 *
 * With strict mode off, InnoDB adds the column and only warns. A real row is a
 * fraction of the worst case, and an INSERT whose row really did not fit would
 * still fail on its own, so nothing is stored that could not be. Only table
 * DDL is retried: a 1118 on anything else is about the data and is left alone.
 */
function run_tolerating_wide_rows(DatabaseService $db, string $sql): void
{
    $isTableDdl = preg_match('/^\s*(alter|create)\s+table\b/i', $sql) === 1;
    try {
        $db->rawQuery($sql);
        if ($db->getLastErrno() !== 1118 || !$isTableDdl) {
            return;
        }
    } catch (Throwable $e) {
        if ((int) $e->getCode() !== 1118 || !$isTableDdl) {
            throw $e;
        }
    }

    $strictBefore = (int) ($db->rawQueryOne('SELECT @@SESSION.innodb_strict_mode AS m')['m'] ?? 1);
    $db->rawQuery('SET SESSION innodb_strict_mode = OFF');
    try {
        $db->rawQuery($sql);
    } finally {
        $db->rawQuery('SET SESSION innodb_strict_mode = ' . ($strictBefore === 1 ? 'ON' : 'OFF'));
    }
}

function assert_no_errno(DatabaseService $db, string $sql): void
{
    $errno = $db->getLastErrno();
    if ($errno > 0) {
        throw new RuntimeException("DB error ($errno): " . $db->getLastError() . "\n$sql");
    }
}

/** Return ordered primary-key columns for a table (lowercased, no backticks). */
function table_primary_key(DatabaseService $db, string $table): array
{
    $sql = "SELECT k.COLUMN_NAME
                FROM information_schema.TABLE_CONSTRAINTS t
                JOIN information_schema.KEY_COLUMN_USAGE k
                    ON t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                AND t.TABLE_SCHEMA = k.TABLE_SCHEMA
                AND t.TABLE_NAME   = k.TABLE_NAME
                WHERE t.TABLE_SCHEMA = ?
                AND t.TABLE_NAME   = ?
                AND t.CONSTRAINT_TYPE = 'PRIMARY KEY'
                ORDER BY k.ORDINAL_POSITION";
    $rows = $db->rawQuery($sql, [current_db($db), $table]) ?? [];
    if (!$rows) {
        return [];
    }
    return array_map(static fn($r) => strtolower(trim($r['COLUMN_NAME'] ?? '')), $rows);
}

/** Parse a column list like "`a`,`b`" into ['a','b'] (normalized). */
function parse_cols_list(string $list): array
{
    $parts = preg_split('/\s*,\s*/', trim($list));
    return array_map(static function ($c) {
        $c = trim($c, " \t\r\n`");
        // drop optional length like (10) or (10,2)
        $c = preg_replace('/\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\)\s*/', '', $c);
        // drop ASC/DESC if present
        $c = preg_replace('/\s+(ASC|DESC)\b/i', '', $c);
        return strtolower($c);
    }, $parts);
}

/** Add column only if absent (portable across MySQL 5.x/8.x). */
function add_column_if_missing(DatabaseService $db, string $table, string $column, string $ddl): int
{
    $dbName = current_db($db);
    $exists = (int) ($db->rawQueryOne(
        "SELECT COUNT(*) c FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?",
        [$dbName, $table, $column]
    )['c'] ?? 0);

    if ($exists === 0) {
        // Schema drifts across installs: if the column is positioned `AFTER <anchor>`
        // and that anchor column doesn't exist here, drop the AFTER clause so the ADD
        // still lands (column order is cosmetic). Prevents a 1054 "Unknown column" on
        // `AFTER <missing>` — the failure mode when an earlier migration that should
        // have created the anchor never landed on this install.
        if (preg_match('/\bafter\s+`?([a-z0-9_]+)`?\s*;?\s*$/i', $ddl, $am) && !column_exists($db, $table, $am[1])) {
            $ddl = preg_replace('/\s+after\s+`?[a-z0-9_]+`?(\s*;?\s*)$/i', '$1', $ddl);
        }
        run_tolerating_wide_rows($db, $ddl);
        assert_no_errno($db, $ddl);
        return MIG_EXECUTED;
    }
    return MIG_SKIPPED;
}

/** Does an index exist on table (by name)? */
function index_exists(DatabaseService $db, string $table, string $index): bool
{
    $dbName = current_db($db);
    $row = $db->rawQueryOne(
        "SELECT 1 AS ok FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1",
        [$dbName, $table, $index]
    );
    return (bool) $row;
}

/** Create index only if missing (works on MySQL 5.x/8.x and MariaDB). */
/**
 * Column list of an index definition, or null when it cannot be compared safely.
 *
 * "`a`, `b`" becomes ['a','b']. A prefix length such as `note`(10) returns null:
 * two indexes over the same column with different prefixes are not the same
 * index, and rather than encode that comparison the caller falls back to
 * creating what the migration asked for.
 *
 * @return string[]|null
 */
function index_column_list(string $columns): ?array
{
    $parts = [];
    foreach (explode(',', $columns) as $part) {
        $part = trim($part);
        if ($part === '' || str_contains($part, '(')) {
            return null;                      // empty, or a prefix length
        }
        if (preg_match('/\s+(asc|desc)$/i', $part)) {
            return null;                      // ordered index; not worth comparing
        }
        $parts[] = strtolower(trim($part, '` '));
    }

    return $parts === [] ? null : $parts;
}

/**
 * An index over exactly these columns, with the same uniqueness, already there?
 *
 * Name is not enough. `add_index_if_missing()` asks information_schema whether
 * the NAME is taken, so an index over the same column under another name is
 * invisible to it -- which is how 5.7.56 came to build a second copy of an index
 * sql/init.sql already ships, on every fresh install. Comparing the column list
 * catches that.
 *
 * The comparison is deliberately exact. A composite (a, b) is a different index
 * from (a) and must still be created, and a UNIQUE index over the same columns
 * as a plain one carries a constraint the plain one does not -- skipping that
 * would drop the constraint silently, which is worse than a redundant index.
 *
 * @param string[] $columns
 */
function equivalent_index_exists(DatabaseService $db, string $table, array $columns, bool $unique): bool
{
    $dbName = current_db($db);
    $rows = $db->rawQuery(
        "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=?
            ORDER BY INDEX_NAME, SEQ_IN_INDEX",
        [$dbName, $table]
    );
    if (!$rows) {
        return false;
    }

    $byIndex = [];
    foreach ($rows as $r) {
        $name = (string) $r['INDEX_NAME'];
        $byIndex[$name]['unique'] = ((int) $r['NON_UNIQUE']) === 0;
        // A prefix on either side makes the two incomparable, same as above.
        $byIndex[$name]['prefixed'] = ($byIndex[$name]['prefixed'] ?? false) || $r['SUB_PART'] !== null;
        $byIndex[$name]['cols'][] = strtolower((string) $r['COLUMN_NAME']);
    }

    foreach ($byIndex as $existing) {
        if (($existing['prefixed'] ?? false) || ($existing['unique'] ?? false) !== $unique) {
            continue;
        }
        if (($existing['cols'] ?? []) === $columns) {
            return true;
        }
    }

    return false;
}

/**
 * Parse an ADD INDEX/KEY that was written without a name.
 *
 * "ALTER TABLE `t` ADD INDEX( `a`)" is the shape; a named one such as
 * "ADD INDEX `foo` (`a`)" is not matched, because that has its own handler and a
 * name to compare. Returns [table, columns|null, unique] or null when the
 * statement is something else. Columns come back null when they cannot be
 * compared safely -- see index_column_list().
 *
 * @return array{0: string, 1: string[]|null, 2: bool}|null
 */
function parse_unnamed_index_statement(string $sql): ?array
{
    if (!preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+add\s+(unique\s+)?(?:index|key)\s*\((.+)\)\s*;?$/is', $sql, $m)) {
        return null;
    }

    return [$m[1], index_column_list($m[3]), trim((string) $m[2]) !== ''];
}

/**
 * ADD INDEX only if one is not already present -- by name, then by definition.
 *
 * @param string[]|null $columns Parsed column list, when the caller could parse one.
 */
function add_index_if_missing(
    DatabaseService $db,
    string $table,
    string $index,
    string $ddl,
    ?array $columns = null,
    bool $unique = false
): int {
    if (index_exists($db, $table, $index)) {
        return MIG_SKIPPED;
    }
    if ($columns !== null && equivalent_index_exists($db, $table, $columns, $unique)) {
        return MIG_SKIPPED;
    }

    try {
        $db->rawQuery($ddl);
        assert_no_errno($db, $ddl);
    } catch (Throwable $e) {
        $isTextColumn = (int) $e->getCode() === 1170 || str_contains($e->getMessage(), 'DB error (1170)');
        // A UNIQUE index on the first 64 characters would refuse values that differ later.
        if (!$isTextColumn || $unique || $columns === null) {
            throw $e;
        }
        $withLengths = sprintf(
            'CREATE INDEX `%s` ON `%s` (%s)',
            $index,
            $table,
            index_columns_with_text_lengths($db, $table, $columns)
        );
        $db->rawQuery($withLengths);
        assert_no_errno($db, $withLengths);
        text_index_notes("Index $index on $table uses the first 64 characters of a TEXT column: $withLengths");
    }
    return MIG_EXECUTED;
}

/**
 * Keeps a note for each index that needed a length, until the progress bar is gone.
 *
 * With a note, adds it. Without one, returns the notes so far and forgets them.
 *
 * @return string[]
 */
function text_index_notes(?string $note = null): array
{
    static $notes = [];
    if ($note !== null) {
        $notes[] = $note;
        return $notes;
    }
    $all = $notes;
    $notes = [];
    return $all;
}

/**
 * The columns of an index, with a length of 64 on each TEXT or BLOB column.
 *
 * On some servers a column that a migration should have made VARCHAR is still
 * TEXT. MySQL refuses an index on it without a length (1170), and the upgrade
 * stopped there: form_eid.sample_package_code in 5.9.33.
 *
 * @param string[] $columns
 */
function index_columns_with_text_lengths(DatabaseService $db, string $table, array $columns): string
{
    $rows = $db->rawQuery(
        "SELECT LOWER(COLUMN_NAME) AS name FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=?
            AND (DATA_TYPE LIKE '%text' OR DATA_TYPE LIKE '%blob')",
        [current_db($db), $table]
    );
    $textColumns = array_column($rows ?: [], 'name');

    return implode(', ', array_map(
        static fn(string $column): string => "`$column`" . (in_array($column, $textColumns, true) ? '(64)' : ''),
        $columns
    ));
}

/** Column exists? */
function column_exists(DatabaseService $db, string $table, string $column): bool
{
    $dbName = current_db($db);
    $row = $db->rawQueryOne(
        "SELECT 1
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
        [$dbName, $table, $column]
    );
    return (bool) $row;
}

/** Foreign-key constraint exists (by name)? */
function foreign_key_exists(DatabaseService $db, string $table, string $constraint): bool
{
    $row = $db->rawQueryOne(
        "SELECT 1 AS ok FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND CONSTRAINT_NAME=?
            AND CONSTRAINT_TYPE='FOREIGN KEY' LIMIT 1",
        [current_db($db), $table, $constraint]
    );
    return (bool) $row;
}

/**
 * DROP COLUMN only if present. MySQL refuses the drop (errno 1072) while any
 * index or foreign key still references the column, and hand-rolled migrations
 * don't always drop those first. Sweep referencing FKs and non-PRIMARY indexes
 * before the drop so it always succeeds.
 */
function drop_column_if_exists(DatabaseService $db, string $table, string $column): int
{
    if (!column_exists($db, $table, $column)) {
        return MIG_SKIPPED;
    }

    $dbName = current_db($db);

    // 1. Drop FK constraints on the SOURCE side that include this column.
    //    (FKs where this column is the referenced parent are left alone —
    //    auto-dropping those would silently break integrity elsewhere.)
    $fks = $db->rawQuery(
        "SELECT DISTINCT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?
            AND REFERENCED_TABLE_NAME IS NOT NULL",
        [$dbName, $table, $column]
    ) ?? [];
    foreach ($fks as $fk) {
        $sql = "ALTER TABLE `{$table}` DROP FOREIGN KEY `{$fk['CONSTRAINT_NAME']}`";
        $db->rawQuery($sql);
        assert_no_errno($db, $sql);
    }

    // 2. Drop non-PRIMARY indexes that include this column. PRIMARY is left
    //    alone so we don't silently remove the table's primary key.
    $idx = $db->rawQuery(
        "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?
            AND INDEX_NAME != 'PRIMARY'",
        [$dbName, $table, $column]
    ) ?? [];
    foreach ($idx as $i) {
        $sql = "ALTER TABLE `{$table}` DROP INDEX `{$i['INDEX_NAME']}`";
        $db->rawQuery($sql);
        assert_no_errno($db, $sql);
    }

    // 3. Now the column drop will succeed.
    $sql = "ALTER TABLE `{$table}` DROP `{$column}`";
    $db->rawQuery($sql);
    assert_no_errno($db, $sql);
    return MIG_EXECUTED;
}

/** DROP FOREIGN KEY only if the constraint is present. */
function drop_foreign_key_if_exists(DatabaseService $db, string $table, string $constraint): int
{
    if (!foreign_key_exists($db, $table, $constraint)) {
        return MIG_SKIPPED;
    }
    $sql = "ALTER TABLE `{$table}` DROP FOREIGN KEY `{$constraint}`";
    $db->rawQuery($sql);
    assert_no_errno($db, $sql);
    return MIG_EXECUTED;
}

/** DROP INDEX only if present */
function drop_index_if_exists(DatabaseService $db, string $table, string $index): int
{
    if (index_exists($db, $table, $index)) {
        $sql = "ALTER TABLE `{$table}` DROP INDEX `{$index}`";
        $db->rawQuery($sql);
        assert_no_errno($db, $sql);
        return MIG_EXECUTED;
    }
    return MIG_SKIPPED;
}

/**
 * ALTER TABLE ... CHANGE [COLUMN] `old` `new` <coldef> — rename (and optional retype).
 * Idempotency hinges on which column is present:
 *   - `old` present -> run it. Either the rename hasn't applied yet, or
 *     old===new (a pure retype with no rename), harmless to re-run since
 *     CHANGE to the same definition is a no-op in MySQL.
 *   - `old` absent, `new` present -> already applied; skip cleanly (the
 *     retried-partial-deploy case).
 *   - neither present -> fall through to the raw path so a 1054 surfaces;
 *     we can't safely guess intent when both ends are missing.
 */
function _apply_change_column(DatabaseService $db, string $table, string $oldCol, string $newCol, string $ddl): int
{
    $isRename = strcasecmp($oldCol, $newCol) !== 0;

    if (column_exists($db, $table, $oldCol)) {
        if ($isRename && column_exists($db, $table, $newCol)) {
            return _reconcile_renamed_column($db, $table, $oldCol, $newCol, $ddl);
        }
        run_tolerating_wide_rows($db, $ddl);
        assert_no_errno($db, $ddl);
        return MIG_EXECUTED;
    }
    if ($isRename && column_exists($db, $table, $newCol)) {
        return MIG_SKIPPED;
    }
    return MIG_NOT_HANDLED;
}

/**
 * Whether the table holds any row at all.
 *
 * This is the only question about the data that can be answered without
 * guessing. An earlier version asked a cleverer one -- does this column hold
 * anything a person would miss -- and answered it by treating NULL, or the
 * column default, as "nobody wrote this". That is not something a database
 * records. A shelf reactivated today reads `storage_status = 'active'` exactly
 * as an untouched row does, and a received date somebody deliberately cleared
 * reads NULL exactly as one never entered does. Dropping the column on that
 * reasoning restores a stale value over a deliberate one, silently, which is
 * worse than the problem being repaired.
 *
 * So the heal below applies only where there is provably nothing to lose.
 */
function table_has_rows(DatabaseService $db, string $table): bool
{
    return $db->rawQuery(sprintf('SELECT 1 FROM `%s` LIMIT 1', $table)) !== [];
}

/** Every index this column is part of. */
function column_key_names(DatabaseService $db, string $table, string $column): array
{
    return array_column(
        $db->rawQuery(
            "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?",
            [current_db($db), $table, $column]
        ),
        'INDEX_NAME'
    );
}

/**
 * Both names present: repair it only where nothing can be lost, stop otherwise.
 *
 * MySQL will not CHANGE a column onto a name the table already holds. It raises
 * 1060, which is on the benign list, so the statement was written off as
 * already applied while the values stayed under the old name and the version
 * was stamped as done on top of that. Silent, and the reader just sees an empty
 * column.
 *
 * Labs reach this state by having been handed an ADD remedy for the missing new
 * column before the rename migration existed.
 *
 * On an EMPTY table there is nothing to weigh up: drop the stand-in and run the
 * rename as written. The direction matters -- copying values across and
 * dropping the OLD column would take that column's keys with it, where a real
 * CHANGE carries them over. instrument_controls.config_id is half of PRIMARY
 * KEY(test_type, config_id) until 5.2.8 renames it.
 *
 * With rows in the table it stops, and does not try to work out which column
 * wins. It cannot: a column holding only NULL, or only its default, does not
 * mean nobody wrote it. A shelf reactivated today reads 'active' exactly as an
 * untouched row does; a date deliberately cleared reads NULL exactly as one
 * never entered does. Choosing on that basis restores stale values over
 * deliberate ones without saying so -- worse than the problem being repaired,
 * and invisible afterwards.
 *
 * An upgrade that stops for a stated reason can be acted on. The silent version
 * could not, and a wrong guess cannot be either.
 */
function _reconcile_renamed_column(
    DatabaseService $db,
    string $table,
    string $oldCol,
    string $newCol,
    string $ddl
): int {
    if (!table_has_rows($db, $table)) {
        $newKeys = column_key_names($db, $table, $newCol);
        if ($newKeys !== []) {
            throw new RuntimeException(sprintf(
                "`%s` holds BOTH `%s` and `%s`. The table is empty, but `%s` is indexed by %s, so dropping\n"
                . "it would take those keys with it. Move or drop them, then re-run the migration.",
                $table,
                $oldCol,
                $newCol,
                $newCol,
                implode(', ', $newKeys)
            ));
        }

        // Nothing in the table, so nothing to choose between. Retire the
        // stand-in and rename for real: values, primary key and every secondary
        // index come across with the column.
        $drop = sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $newCol);
        $db->rawQuery($drop);
        assert_no_errno($db, $drop);

        run_tolerating_wide_rows($db, $ddl);
        assert_no_errno($db, $ddl);

        return MIG_EXECUTED;
    }

    throw new RuntimeException(sprintf(
        "`%s` holds BOTH `%s` and `%s`, and the table has rows, so this migration has stopped rather than\n"
        . "choose between them. `%s` holds what was written before `%s` was added, `%s` what was written\n"
        . "since. A row that is empty on one side may be one nobody ever wrote or one somebody deliberately\n"
        . "cleared, and nothing recorded here can tell those apart. Decide which each row should keep, move\n"
        . "the values across, then drop `%s` (carrying over any key it belongs to). Re-run afterwards.",
        $table,
        $oldCol,
        $newCol,
        $oldCol,
        $newCol,
        $newCol,
        $oldCol
    ));
}

/**
 * Split a comma-separated list without cutting inside quotes or parentheses.
 *
 * ENUM('yes','no') and DECIMAL(10,2) both carry commas that separate nothing.
 *
 * @return list<string>
 */
function split_top_level(string $clause): array
{
    $parts = [];
    $buffer = '';
    $depth = 0;
    $quote = null;
    $length = strlen($clause);

    for ($i = 0; $i < $length; $i++) {
        $char = $clause[$i];

        if ($quote !== null) {
            $buffer .= $char;
            if ($char === '\\' && $i + 1 < $length) {
                $buffer .= $clause[++$i];
            } elseif ($char === $quote) {
                $quote = null;
            }
            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }

        if ($char === '(') {
            $depth++;
        } elseif ($char === ')') {
            $depth--;
        }

        if ($char === ',' && $depth === 0) {
            $parts[] = trim($buffer);
            $buffer = '';
            continue;
        }

        $buffer .= $char;
    }

    if (trim($buffer) !== '') {
        $parts[] = trim($buffer);
    }

    return $parts;
}

/**
 * Route known DDL patterns through idempotent helpers.
 * Returns true if handled (do not execute again), false to execute raw.
 */
function handle_idempotent_ddl(DatabaseService $db, SymfonyStyle $io, string $query): int
{
    $q = trim($query);
    $q = preg_replace('/NULL\s*AFTER/i', 'NULL AFTER', $q);

    // An ALTER carrying several actions, where some of them may already be done.
    //
    // Every guard below reads the FIRST action and answers for the whole
    // statement, so `ADD a, ADD b` where a is already present was reported as
    // already applied and b was never added -- silently, with the version then
    // stamped as done. Running it raw is no better: MySQL fails the whole ALTER
    // on the duplicate a, 1060 is benign, and b is lost either way. Three
    // statements in 5.2.9 are written like this, one of them the pair that
    // leaves facility_details with an sts_token and no sts_token_expiry.
    //
    // The statement is still tried WHOLE first, and only taken apart when that
    // fails on something already applied. Splitting unconditionally would cost
    // far more than it fixes: MySQL rebuilds the table for most of these, and
    // 5.2.1 changes form_vl in one ALTER of 51 clauses -- one rebuild of the
    // largest table in the schema, which a blind split turns into 51.
    if (preg_match('/^alter\s+table\s+(`?[a-z0-9_$]+`?)\s+(.+?);?$/is', (string) $q, $alter)) {
        $actions = split_top_level($alter[2]);
        if (count($actions) > 1) {
            try {
                run_tolerating_wide_rows($db, $q);
                assert_no_errno($db, $q);
                return MIG_EXECUTED;      // nothing was applied yet: one rebuild, as written
            } catch (Throwable $e) {
                // Take it apart ONLY when something in it has already been
                // applied. That, not the error code, is what says a statement
                // is part-done and worth repairing action by action.
                //
                // The code is the wrong test in both directions. A part-applied
                // rename does not fail benignly -- four renames in one ALTER
                // (4.4.9 on system_admin) fail 1054 once the first has landed,
                // because the old column is gone -- so a benign-only rule left
                // the installation stuck on 4.4.9 with no way forward.
                //
                // And falling through on any error at all is worse than the
                // deadlock it fixes. 5.2.7 drops fifteen form_vl columns in one
                // ALTER. On an untouched instance where the last drop fails,
                // splitting applies the first fourteen individually and their
                // data is gone for good, where the atomic statement MySQL
                // rejected would have kept every one of them. A failure with
                // nothing already applied is a real failure, and the whole
                // point of an ALTER being atomic is that it stays that way.
                if (!some_action_already_applied($db, $alter[1], $actions)) {
                    // Rethrown as something the outer loop cannot file as
                    // benign. It classifies by error code, and the codes that
                    // arrive here are exactly the benign ones -- 1091 for a
                    // drop of a column that is not there, 1068 for a second
                    // primary key, 1826 for a duplicate constraint. Passed
                    // through unchanged, the run would report success and
                    // advance sc_version over a statement that did nothing,
                    // and the rest of it would never be attempted again.
                    //
                    // Whatever the code says, an ALTER that neither applied nor
                    // could be repaired is unfinished work, and the version has
                    // to stay where it is so somebody can see it.
                    throw new RuntimeException(sprintf(
                        "Could not apply, and could not repair, this statement:\n%s\n"
                        . "It failed with: %s\n"
                        . "Nothing in it was already applied, so taking it apart action by action would "
                        . "risk committing half of a statement MySQL refused whole.",
                        $q,
                        $e->getMessage()
                    ), 0, $e);
                }
            }

            $outcome = MIG_SKIPPED;
            foreach ($actions as $action) {
                $single = 'ALTER TABLE ' . $alter[1] . ' ' . trim($action);

                try {
                    $result = handle_idempotent_ddl($db, $io, $single);
                    if ($result === MIG_NOT_HANDLED) {
                        // No guard knows this one; run it on its own so the
                        // actions beside it are not lost with it.
                        run_tolerating_wide_rows($db, $single);
                        assert_no_errno($db, $single);
                        $result = MIG_EXECUTED;
                    }
                } catch (Throwable $e) {
                    // An action that is already satisfied must not end the loop
                    // and take the actions after it down: that is the failure
                    // this whole branch exists to stop.
                    if (!is_benign_ddl_error($e, $db)) {
                        throw $e;
                    }
                    $result = MIG_SKIPPED;
                }

                if ($result === MIG_EXECUTED) {
                    $outcome = MIG_EXECUTED;
                }
            }
            return $outcome;
        }
    }

    // ALTER TABLE ... ADD [COLUMN] `col` ...
    // Guard: the bare-ADD form below also matches ADD INDEX/KEY/PRIMARY/etc.,
    // capturing the keyword as a "column name". Skip those so they fall through
    // to their dedicated routes instead of being mis-parsed as a column add.
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+add\s+(?:column\s+)?`?([a-z0-9_]+)`?\s+/i', (string) $q, $m)) {
        $kw = strtolower($m[2]);
        if (!in_array($kw, ['index', 'key', 'primary', 'constraint', 'unique', 'fulltext', 'spatial', 'foreign'], true)) {
            return add_column_if_missing($db, $m[1], $m[2], $q);
        }
    }

    // CREATE [UNIQUE] INDEX idx ON table (...)
    if (preg_match('/^create\s+(unique\s+)?index\s+`?([^`]+)`?\s*(?:using\s+btree)?\s+on\s+`?([^`]+)`?\s*\((.+?)\)\s*(?:using\s+btree)?\s*;?$/is', (string) $q, $m)) {
        return add_index_if_missing($db, $m[3], $m[2], $q, index_column_list($m[4]), trim((string) $m[1]) !== '');
    }

    // ALTER TABLE ... ADD [UNIQUE] INDEX idx (...)
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+add\s+(unique\s+)?index\s+`?([a-z0-9_]+)`?\s*\((.+)\)\s*;?$/is', (string) $q, $m)) {
        $table = $m[1];
        $uniqueKw = empty($m[2]) ? '' : 'UNIQUE ';
        $index = $m[3];
        $cols = trim($m[4]);
        $ddl = sprintf('CREATE %sINDEX `%s` ON `%s` (%s)', $uniqueKw, $index, $table, $cols);
        return add_index_if_missing($db, $table, $index, $ddl, index_column_list($cols), $uniqueKw !== '');
    }

    // ALTER TABLE ... ADD [UNIQUE] INDEX|KEY (...) with NO name.
    //
    // MySQL names these after their first column and appends _2, _3 and onward
    // when that name is taken, so nothing about them collides and every replay
    // quietly adds another copy. Twenty-four statements in the migration history
    // are written this way, which is how one instance came to hold 63 copies of
    // one index on s_app_menu and 41 of one on user_details. They match neither
    // named-index pattern above, so before this they went straight to the server.
    //
    // The column check is the only thing that can catch them -- there is no name
    // to compare. When nothing equivalent is there the original statement runs
    // untouched, so MySQL still picks the name it always did.
    $unnamed = parse_unnamed_index_statement((string) $q);
    if ($unnamed !== null) {
        [$table, $columns, $unique] = $unnamed;

        if ($columns !== null && equivalent_index_exists($db, $table, $columns, $unique)) {
            return MIG_SKIPPED;
        }

        $db->rawQuery($q);
        assert_no_errno($db, $q);
        return MIG_EXECUTED;
    }

    // ALTER TABLE ... ADD [UNIQUE] KEY idx (...) (synonym)
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+add\s+(unique\s+)?key\s+`?([a-z0-9_]+)`?\s*\((.+)\)\s*;?$/is', (string) $q, $m)) {
        $table = $m[1];
        $uniqueKw = empty($m[2]) ? '' : 'UNIQUE ';
        $index = $m[3];
        $cols = trim($m[4]);
        $ddl = sprintf('CREATE %sINDEX `%s` ON `%s` (%s)', $uniqueKw, $index, $table, $cols);
        return add_index_if_missing($db, $table, $index, $ddl, index_column_list($cols), $uniqueKw !== '');
    }

    // ALTER TABLE ... ADD CONSTRAINT `name` FOREIGN KEY (...) — skip if the
    // constraint already exists. Re-adding raises errno 121, which bit a
    // retried partial deploy (columns + FK added, run retried, FK re-created).
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+add\s+constraint\s+`?([a-z0-9_]+)`?\s+foreign\s+key\b/i', (string) $q, $m)) {
        if (foreign_key_exists($db, $m[1], $m[2])) {
            return MIG_SKIPPED;
        }
        $db->rawQuery($q);
        assert_no_errno($db, $q);
        return MIG_EXECUTED;
    }

    // ALTER TABLE ... CHANGE [COLUMN] `old` `new` <coldef> — rename (and optional retype).
    // MODIFY is intentionally NOT routed here: it never renames, so re-running it is
    // already a harmless no-op at the raw-exec path.
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+change\s+(?:column\s+)?`?([a-z0-9_]+)`?\s+`?([a-z0-9_]+)`?\b/i', (string) $q, $m)) {
        return _apply_change_column($db, $m[1], $m[2], $m[3], $q);
    }

    // ALTER TABLE ... RENAME COLUMN `old` TO `new` (MySQL 8.0+ syntax). Idempotent:
    // if the rename already applied (old gone, new present), skip. Otherwise fall
    // through to raw exec so the rename runs (or surfaces a real error).
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+rename\s+column\s+`?([a-z0-9_]+)`?\s+to\s+`?([a-z0-9_]+)`?/i', (string) $q, $m)) {
        if (!column_exists($db, $m[1], $m[2]) && column_exists($db, $m[1], $m[3])) {
            return MIG_SKIPPED;
        }
    }

    // ALTER TABLE ... DROP FOREIGN KEY `fk` (must precede the DROP shorthand,
    // which would otherwise capture "foreign" as a column name and no-op).
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+drop\s+foreign\s+key\s+`?([a-z0-9_]+)`?/i', (string) $q, $m)) {
        return drop_foreign_key_if_exists($db, $m[1], $m[2]);
    }

    // ALTER TABLE ... DROP COLUMN `col`
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+drop\s+column\s+`?([a-z0-9_]+)`?/i', (string) $q, $m)) {
        return drop_column_if_exists($db, $m[1], $m[2]);
    }

    // ALTER TABLE ... DROP `col` (shorthand). Guard against DROP {PRIMARY|KEY|
    // INDEX|CONSTRAINT|...} being mis-read as a column drop — those fall
    // through to their own routes or raw exec.
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+drop\s+`?([a-z0-9_]+)`?/i', (string) $q, $m)) {
        $kw = strtolower($m[2]);
        if (!in_array($kw, ['index', 'key', 'primary', 'constraint', 'unique', 'fulltext', 'spatial', 'foreign', 'check'], true)) {
            return drop_column_if_exists($db, $m[1], $m[2]);
        }
    }

    // ALTER TABLE ... DROP INDEX `idx`
    if (preg_match('/^alter\s+table\s+`?([a-z0-9_]+)`?\s+drop\s+index\s+`?([a-z0-9_]+)`?/i', (string) $q, $m)) {
        return drop_index_if_exists($db, $m[1], $m[2]);
    }

    // ALTER TABLE ... ADD PRIMARY KEY [USING BTREE] (...) [USING BTREE]
    if (preg_match('/^alter\s+table\s+`?([^`]+)`?\s+add\s+primary\s+key\s*(?:using\s+btree)?\s*\((.+?)\)\s*(?:using\s+btree)?\s*;?$/is', (string) $q, $m)) {
        return _apply_add_primary_key($db, $io, $m[1], $m[2], $q);
    }

    // ALTER TABLE ... ADD CONSTRAINT `name` PRIMARY KEY [USING BTREE] (...) [USING BTREE]
    if (preg_match('/^alter\s+table\s+`?([^`]+)`?\s+add\s+constraint\s+`?([^`]+)`?\s+primary\s+key\s*(?:using\s+btree)?\s*\((.+?)\)\s*(?:using\s+btree)?\s*;?$/is', (string) $q, $m)) {
        return _apply_add_primary_key($db, $io, $m[1], $m[3], $q);
    }

    return MIG_NOT_HANDLED;
}

/**
 * The statements of one migration file, in order, as the runner executes them.
 *
 * "-- comment" needs a space after "--" per the SQL standard, but migration files
 * sometimes omit it (e.g. "--Insert ..."). Without the space the parser treats the
 * line as a statement, so the space is added first.
 *
 * @return list<string>
 */
function migration_statements(string $sqlContents): array
{
    $sqlContents = (string) preg_replace('/^(\s*--)(?=\S)/m', '$1 ', $sqlContents);
    $statements = [];
    foreach ((new Parser($sqlContents))->statements as $statement) {
        $query = trim($statement->build() ?? '');
        if ($query !== '') {
            $statements[] = $query;
        }
    }
    return $statements;
}

/* ---------------------- End helpers ---------------------- */

$db->whereEq('name', 'sc_version');
$currentVersion = $db->getValue('system_config', 'value');
$migrationFiles = (array) glob(ROOT_PATH . '/sys/migrations/*.sql');

// Extract version numbers and map them to files
$versions = array_map(fn($file): string => basename((string) $file, '.sql'), $migrationFiles);

// Sort versions
usort($versions, 'version_compare');

$options = getopt("yqv:", ["status", "dry-run", "version:"]);  // -y auto-continue on error, -q quiet, --status show pending, --dry-run preview, --version=X.Y.Z (or -v X.Y.Z) replay from version
$autoContinueOnError = isset($options['y']);
$quietMode = isset($options['q']);
$showStatus = isset($options['status']);
$dryRun = isset($options['dry-run']);
$fromVersion = $options['version'] ?? $options['v'] ?? null;
// In verbose mode the bar redraw clobbers any error/benign notice printed via
// spinnerPausePrint, so drop the bar and let messages print on their own lines.
$showProgress = !$quietMode && !$dryRun && !$showStatus && !getenv('MIG_VERBOSE');

if ($quietMode) {
    error_reporting(0);
}

$startVersion = $fromVersion ?? $currentVersion;

// sc_version advances only after a clean run, so a version recorded in the DB is
// one that fully applied. Re-running it is never needed and is sometimes fatal:
// 5.4.1 copies form_tb.purpose_of_test into reason_for_tb_test and then drops the
// column, so a second pass errors on the column that is no longer there, the
// version is not bumped, and every later migration is held back for good. An
// instance resting on such a version could never be upgraded again.
//
// An explicit --version is a deliberate replay, so that one still runs the
// version it names. Note that replaying below the current version will hit
// objects later migrations renamed or dropped (5.3.2 renames package_details to
// specimen_manifests, for one), so it is a repair tool, not a routine step.
$startComparison = $fromVersion !== null ? '>=' : '>';
$hasStartVersion = $startVersion !== null && $startVersion !== '';

// Nothing recorded yet means a fresh database: every migration is pending.
$isPending = fn(string $v): bool => !$hasStartVersion
    || version_compare($v, (string) $startVersion, $startComparison);

$pendingVersions = array_values(array_filter($versions, $isPending));

if ($showStatus) {
    $io->writeln("Current DB version: " . ($currentVersion ?: '(none)'));
    if ($fromVersion !== null) {
        $io->writeln("Replay from:        $fromVersion");
    }
    $io->writeln("Pending migrations:");
    if (empty($pendingVersions)) {
        $io->writeln("  (none — database is up to date)");
    } else {
        foreach ($pendingVersions as $v) {
            $io->writeln("  $v.sql");
        }
    }
    exit(0);
}

$totalMigrations = 0;
$totalQueries = 0;
$skippedQueries = $successfulQueries = 0;
$totalErrors = 0;
// Each failed statement with its version and error, for migrate-last-failure.txt.
$failedStatements = [];
$lastVersion = $currentVersion;

foreach ($versions as $version) {
    $file = ROOT_PATH . '/sys/migrations/' . $version . '.sql';

    if ($isPending($version)) {
        if (!$quietMode) {
            $io->section($dryRun ? "DRY RUN: version $version" : "Migrating to version $version");
        }
        $totalMigrations++;
        $versionErrors = 0;

        // Each migration file bumps sc_version itself as its last statement, but the
        // loop keeps executing after a non-benign error, so that bump lands even when
        // the run failed -- the file then reports itself done while missing schema
        // (exactly the silent drift the withheld runner-bump below is meant to stop).
        // Snapshot the version now so a failed run can be put back to it.
        $db->whereEq('name', 'sc_version');
        $scVersionBefore = $db->getValue('system_config', 'value');

        // Parse and pre-build statements, filtering out empties, so we know the total
        $builtStatements = migration_statements((string) file_get_contents($file));
        $versionTotal = count($builtStatements);
        $processedForVersion = 0;

        if ($dryRun) {
            foreach ($builtStatements as $query) {
                $totalQueries++;
                $preview = mb_substr(preg_replace('/\s+/', ' ', $query), 0, 100);
                $io->writeln("  WOULD RUN  $preview");
            }
            $lastVersion = $version;
            continue;
        }

        // New spinner/progress bar
        $bar = null;
        if ($showProgress && $versionTotal > 0) {
            $bar = MiscUtility::spinnerStart(
                $versionTotal,
                "Migrating $version …",
                '█',
                '░',
                '█',
                'cyan'
            );
        }

        $db->beginTransaction();
        $aborted = false;
        try {
            $db->rawQuery("SET FOREIGN_KEY_CHECKS = 0;");

            foreach ($builtStatements as $query) {
                try {
                    $totalQueries++;

                    // A long ALTER or UPDATE blocks PHP; keep the bar's clock moving meanwhile.
                    $status = MiscUtility::spinnerKeepAlive($bar, fn() => handle_idempotent_ddl($db, $io, $query));
                    if ($status === MIG_SKIPPED) {
                        $skippedQueries++;
                    } elseif ($status === MIG_EXECUTED) {
                        $successfulQueries++;
                    } else {
                        MiscUtility::spinnerKeepAlive($bar, fn() => run_tolerating_wide_rows($db, $query));
                        $errno = $db->getLastErrno();
                        if ($errno > 0) {
                            // Benign idempotence codes: 1050 table exists, 1060 dup column,
                            // 1061 dup key, 1068 multi PK, 1091 can't-drop-missing, 1826 dup FK.
                            // 1062 (duplicate entry) is benign only for seed-style INSERTs,
                            // which are re-runnable; elsewhere it's a real constraint violation.
                            $isInsertDupBenign = $errno === 1062 && strpos(strtolower(trim($query)), 'insert') === 0;
                            // Legacy audit tables (audit_form_*) were removed by Audit Trail v2; their
                            // historical ALTER/DROP statements in pre-v2 migrations are no-ops on a fresh
                            // install (the tables are never created), so a 1146 "table doesn't exist" on
                            // such a statement is benign.
                            $isLegacyAuditMissing = $errno === 1146 && stripos($query, 'audit_form_') !== false;
                            if (in_array($errno, [1050, 1060, 1061, 1068, 1091, 1826], true) || $isInsertDupBenign || $isLegacyAuditMissing) {
                                if (!$quietMode && getenv('MIG_VERBOSE')) {
                                    if ($bar instanceof ProgressBar) {
                                        MiscUtility::spinnerPausePrint($bar, function () use ($db): void {
                                            echo "Benign idempotence (errno={$db->getLastErrno()}): {$db->getLastError()}\n{$db->getLastQuery()}\n";
                                        });
                                    } else {
                                        $io->comment("Benign idempotence (errno={$db->getLastErrno()}): {$db->getLastError()}\n{$db->getLastQuery()}\n");
                                    }
                                }
                                $skippedQueries++;
                            } else {
                                $totalErrors++;
                                $versionErrors++;
                                $msg = "Error executing query ({$errno}): {$db->getLastError()}\n{$db->getLastQuery()}\n";
                                $failedStatements[] = "{$version}: ({$errno}) {$db->getLastError()}\n"
                                    . $db->getLastQuery();
                                if (!$quietMode) {
                                    if ($bar instanceof ProgressBar) {
                                        MiscUtility::spinnerPausePrint($bar, fn() => print $msg);
                                    } else {
                                        $io->error($msg);
                                    }
                                    if ($canLog) {
                                        LoggerUtility::logError($msg);
                                    }
                                }
                                if (!$autoContinueOnError) {
                                    if ($bar instanceof ProgressBar) {
                                        MiscUtility::spinnerPausePrint($bar, fn() => print "Do you want to continue? (y/n): ");
                                    } else {
                                        echo "Do you want to continue? (y/n): ";
                                    }
                                    $handle = fopen("php://stdin", "r");
                                    $response = trim(fgets($handle));
                                    fclose($handle);
                                    if (strtolower($response) !== 'y') {
                                        $aborted = true;
                                        throw new RuntimeException("Migration aborted by user.");
                                    }
                                }
                            }
                        } else {
                            $successfulQueries++;
                        }
                    }
                } catch (Throwable $e) {
                    $msgStr = $e->getMessage() ?? '';
                    $sqlInMsg = $query ?? '';

                    // The mysqli driver runs in exception mode, so SQL errors surface here
                    // as a mysqli_sql_exception rather than via getLastErrno(). The numeric
                    // error code rides on the exception (getCode()) but is NOT in the message
                    // text -- a duplicate table reads "Table 'x' already exists" with no
                    // "1050" anywhere. Classify on the code first (reliable); fall back to
                    // message sniffing only for drivers that don't surface one.
                    $errCode = (int) $e->getCode();
                    $qlower = strtolower(trim($query));

                    // Benign idempotence codes: 1050 table exists, 1060 dup column,
                    // 1061 dup key, 1068 multi PK, 1091 can't-drop-missing, 1826 dup FK.
                    // 1062 (duplicate entry) is benign only for re-runnable seed INSERTs.
                    $isInsertDupBenign = $errCode === 1062 && strpos($qlower, 'insert') === 0;
                    // Legacy audit_form_* tables were removed by Audit Trail v2; a 1146
                    // "table doesn't exist" on such a statement is a no-op on fresh installs.
                    $isLegacyAuditMissing =
                        ($errCode === 1146 || stripos($msgStr, "doesn't exist") !== false) &&
                        (strpos($qlower, 'audit_form_') !== false || stripos($msgStr, 'audit_form_') !== false);
                    $isBenign =
                        in_array($errCode, [1050, 1060, 1061, 1068, 1091, 1826], true) ||
                        $isInsertDupBenign ||
                        $isLegacyAuditMissing ||
                        stripos($msgStr, 'Duplicate column name') !== false ||
                        stripos($msgStr, 'Duplicate key name') !== false ||
                        stripos($msgStr, 'already exists') !== false ||
                        (stripos($msgStr, "Can't DROP") !== false && stripos($msgStr, 'check that column/key exists') !== false) ||
                        stripos($msgStr, 'Multiple primary key defined') !== false ||
                        stripos($msgStr, 'Duplicate foreign key') !== false ||
                        ((str_contains($msgStr, '1062') || stripos($msgStr, 'Duplicate entry') !== false) && strpos($qlower, 'insert') === 0);

                    if ($isBenign) {
                        if (!$quietMode && getenv('MIG_VERBOSE')) {
                            $toPrint = "Benign idempotence (exception):\n{$sqlInMsg}\n{$msgStr}\n";
                            if ($bar instanceof ProgressBar) {
                                MiscUtility::spinnerPausePrint($bar, fn() => print $toPrint);
                            } else {
                                echo $toPrint;
                            }
                            if ($canLog) {
                                LoggerUtility::log('info', $toPrint);
                            }
                        }
                        $skippedQueries++;
                    } else {
                        $totalErrors++;
                        $versionErrors++;
                        $failedStatements[] = "{$version}: ({$errCode}) {$msgStr}\n{$sqlInMsg}";
                        if (!$quietMode) {
                            $toPrint = "Error executing query ({$errCode}): {$msgStr}\n{$sqlInMsg}\n";
                            if ($bar instanceof ProgressBar) {
                                MiscUtility::spinnerPausePrint($bar, fn() => print $toPrint);
                            } else {
                                echo $toPrint;
                            }
                            if ($canLog) {
                                LoggerUtility::logError($toPrint);
                            }
                        }
                        if (!$autoContinueOnError) {
                            if ($bar instanceof ProgressBar) {
                                MiscUtility::spinnerPausePrint($bar, fn() => print "Do you want to continue? (y/n): ");
                            } else {
                                echo "Do you want to continue? (y/n): ";
                            }
                            $handle = fopen("php://stdin", "r");
                            $response = trim(fgets($handle));
                            fclose($handle);
                            if (strtolower($response) !== 'y') {
                                $aborted = true;
                                throw new RuntimeException("Migration aborted by user.", $e->getCode(), $e);
                            }
                        }
                    }
                } finally {
                    $processedForVersion++;
                    if ($bar instanceof ProgressBar) {
                        // The bar already shows the step count; spinnerUpdate() would relabel it "Converting".
                        MiscUtility::spinnerAdvance($bar, 1);
                    }
                }
            }

            if (!$quietMode) {
                if ($bar instanceof ProgressBar) {
                    MiscUtility::spinnerFinish($bar);
                }
                $io->newLine();
                $io->success("Migration to version $version completed.");
                foreach (text_index_notes() as $note) {
                    $io->note($note);
                }
            }
        } finally {
            $db->rawQuery("SET FOREIGN_KEY_CHECKS = 1;");
            if ($aborted) {
                $db->rollbackTransaction();

                // The rollback is not enough on its own. A migration file may
                // write its own sc_version part way through -- 5.2.6 does, well
                // before the rename it exists for -- and any DDL after that
                // implicitly commits it, so the version survives the rollback
                // while the work does not. Left alone, the next run skips the
                // file as already applied and the rename never happens.
                // Restoring the value read at the start puts the run back where
                // it began, which is what an abort is supposed to mean.
                restore_sc_version($db, $scVersionBefore);

                if ($bar instanceof ProgressBar) {
                    MiscUtility::spinnerFinish($bar);
                }
                // exit() with a string prints it and exits 0, which reported an
                // aborted migration as a success. Print, then exit with a failure code.
                fwrite(STDERR, "Migration aborted by user.\n");
                exit(CLI\ERROR);
            }

            // Persist the version only if the run wasn't aborted AND no non-benign
            // errors occurred. Previously the version was bumped unconditionally, so a
            // migration with a failed/skipped DDL marked itself "done" while silently
            // missing schema (the silent-drift bug). Commit either way so the work that
            // did succeed lands, but only advance sc_version on a clean run.
            $shouldBumpVersion = $versionErrors === 0;
            if ($shouldBumpVersion) {
                $db->whereEq('name', 'sc_version');
                $db->update('system_config', ['value' => $version]);
                $lastVersion = $version;
            } else {
                // The file's own bump already ran; undo it so a failed migration cannot
                // report itself done. Restoring the snapshot rather than skipping the
                // statement keeps every migration file untouched (they still apply
                // standalone) and does not care whether the key is 'version' or
                // 'sc_version' in older files. Only restore when there was a value to
                // begin with, so a first-ever install with no key set is left alone.
                restore_sc_version($db, $scVersionBefore);
                if (!$quietMode) {
                    $io->warning("app_version NOT bumped to $version: $versionErrors non-benign error(s) occurred. Fix the issue(s) above and re-run migrate.php.");
                }
            }

            $db->commitTransaction();
        }

        // Halt the migration chain on unresolved errors: downstream migrations often
        // assume prior versions applied cleanly, so continuing risks cascading damage.
        if ($versionErrors > 0) {
            if (!$quietMode) {
                $io->warning("Halting further migrations after $version due to unresolved errors.");
            }
            break;
        }
    }

    gc_collect_cycles();
}

if (!$quietMode) {
    $summaryRows = [];
    if ($dryRun) {
        $summaryRows[] = ['Mode', 'DRY RUN (no changes made)'];
    }
    $summaryRows[] = ['DB version', ($currentVersion ?: '(none)') . '  ->  ' . ($lastVersion ?: '(none)')];
    $summaryRows[] = ['Migrations attempted', $totalMigrations];
    $summaryRows[] = ['Queries executed', $totalQueries];
    if (!$dryRun) {
        $summaryRows[] = ['Successful queries', $successfulQueries];
        $summaryRows[] = ['Skipped queries', $skippedQueries];
        $summaryRows[] = ['Potential Errors logged', $totalErrors];
    }
    $io->table(['Migration summary', ''], $summaryRows);
}

// What failed, kept where the upgrade can find it. The error is printed the
// moment it happens, and by the time the upgrade finishes it has scrolled far
// out of sight: the screenshot from a lab shows the summary and "Failed to
// update" with nothing about why. upgrade.sh prints this file under its own
// summary, so the last screen names the statement and the error. Overwritten by
// every run and removed by a clean one, so it never describes an old failure.
// Capped at five statements: the chain halts at the first failing version.
if (!$dryRun) {
    $failuresFile = LOG_PATH . '/migrate-last-failure.txt';
    if ($failedStatements === []) {
        MiscUtility::deleteFile($failuresFile);
    } else {
        $failureText = implode("\n\n", array_map(
            static fn(string $s): string => mb_strimwidth($s, 0, 600, ' ...'),
            array_slice($failedStatements, 0, 5)
        ));
        @file_put_contents($failuresFile, $failureText . "\n");
    }
}

// A failed migration has to be a failed command. `composer post-update` runs
// `migrate.php -y`, so -y keeps the run going past an error to apply what it
// can, and the chain then halts -- but a zero exit told composer the step
// succeeded and it moved on to @audit-triggers-install, which failed with
// "audit_log is not present yet" and buried the real error far up the scroll.
// The exit code now reports what the summary already says.
if ($totalErrors > 0) {
    exit(CLI\ERROR);
}
