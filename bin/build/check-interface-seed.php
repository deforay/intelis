#!/usr/bin/env php
<?php
// Live check: sql/interface-init.sql still describes what the Interface Tool's
// migrations build.
//
// The seed lives here and the migrations live in the vlsm-interfacing
// repository, so nothing has ever held the two together. The seed reached
// migration 003 and stopped, and six migrations' worth of schema went missing
// from it without a word: a fresh installation got a schema three years old and
// depended entirely on the migration run to catch up. Nothing failed, which is
// why it went unnoticed.
//
// The check builds two scratch databases. One holds the seed alone. The other
// holds what the migrations build from an empty database, which is where
// 001.sql starts. It then compares every column definition and every index in
// both directions. Anything the migrations build that the seed lacks or defines
// differently is what a fresh install is missing, named.
//
// Replaying the migrations over the seed cannot answer this. A statement that
// fails there with a benign "already exists" error is skipped whole, so an
// ALTER that adds a column the seed has and an index it lacks adds nothing,
// and the gap never shows. The migrations still run over the seed as well,
// because one that fails outright against a fresh install is a problem too.
//
// Needs a MySQL account that can create a database, and a checkout of
// vlsm-interfacing. Skips cleanly without either, because neither is present on
// a lab machine and this is a check for whoever changes the schema.
//
// Usage:
//   php bin/build/check-interface-seed.php
//   php bin/build/check-interface-seed.php --migrations=/path/to/mysql-migrations
//   php bin/build/check-interface-seed.php --seed=/path/to/interface-init.sql
//   php bin/build/check-interface-seed.php --keep       leave the scratch databases

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../../bootstrap.php';


const SEED_OK = 0;
const SEED_BEHIND = 1;
const SEED_SKIPPED = 0;

$argvOpts = $argv ?? [];
$keep = in_array('--keep', $argvOpts, true);
$migrationsDir = null;
$seedPath = ROOT_PATH . '/sql/interface-init.sql';
foreach ($argvOpts as $arg) {
    if (str_starts_with((string) $arg, '--migrations=')) {
        $migrationsDir = rtrim(substr((string) $arg, 13), '/');
    }
    if (str_starts_with((string) $arg, '--seed=')) {
        $seedPath = substr((string) $arg, 7);
    }
}

if (!is_readable($seedPath)) {
    echo "check-interface-seed: $seedPath is not readable.\n";
    exit(SEED_BEHIND);
}

// The sibling checkout, where the migrations actually live.
$candidates = $migrationsDir !== null ? [$migrationsDir] : [
    dirname(ROOT_PATH) . '/vlsm-interfacing/app/mysql-migrations',
];
$found = null;
foreach ($candidates as $dir) {
    if (is_dir($dir)) {
        $found = $dir;
        break;
    }
}
if ($found === null) {
    echo "check-interface-seed: no vlsm-interfacing checkout found — nothing to compare against.\n";
    echo "check-interface-seed: pass --migrations=/path/to/app/mysql-migrations to run it.\n";
    exit(SEED_SKIPPED);
}

$files = (array) glob($found . '/*.sql');
usort($files, 'strnatcasecmp');
if ($files === []) {
    echo "check-interface-seed: no migrations in $found.\n";
    exit(SEED_SKIPPED);
}

// A direct connection rather than DatabaseService, which prepares every
// statement it is given. USE cannot be prepared -- MySQL answers "not supported
// in the prepared statement protocol" -- and switching database is the whole
// job here. This builds a throwaway schema and reads information_schema; it
// touches no application data and wants none of the service's machinery.
$config = SYSTEM_CONFIG['database'] ?? [];
// Two fixed scratch databases. A server-wide lock, taken below, makes a second
// run on the same server wait instead of dropping the first run's work.
$seedDb = 'intelis_interface_seed_check_seed';
$migrationsDb = 'intelis_interface_seed_check_migrations';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $link = new mysqli(
        (string) ($config['host'] ?? '127.0.0.1'),
        (string) ($config['username'] ?? ''),
        (string) ($config['password'] ?? ''),
        null,
        (int) ($config['port'] ?? 3306)
    );
} catch (Throwable $e) {
    echo "check-interface-seed: cannot connect — " . trim($e->getMessage()) . "\n";
    exit(SEED_SKIPPED);
}

/**
 * Every column and index with its full definition, keyed by table.name.
 *
 * @return array{column: array<string, string>, index: array<string, string>}
 */
$snapshot = static function (mysqli $link, string $schema): array {
    $out = ['column' => [], 'index' => []];

    $stmt = $link->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, COLUMN_NAME"
    );
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    foreach ($stmt->get_result() as $r) {
        $out['column'][$r['TABLE_NAME'] . '.' . $r['COLUMN_NAME']] = $r['COLUMN_TYPE']
            . ($r['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL')
            . ($r['COLUMN_DEFAULT'] === null ? '' : ' DEFAULT ' . $r['COLUMN_DEFAULT'])
            . ($r['EXTRA'] === '' ? '' : ' ' . $r['EXTRA']);
    }
    $stmt->close();

    $stmt = $link->prepare(
        "SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, SUB_PART, NON_UNIQUE FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"
    );
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $parts = [];
    foreach ($stmt->get_result() as $r) {
        $key = $r['TABLE_NAME'] . '.' . $r['INDEX_NAME'];
        $parts[$key]['unique'] = (int) $r['NON_UNIQUE'] === 0;
        $parts[$key]['cols'][] = $r['COLUMN_NAME'] . ($r['SUB_PART'] === null ? '' : '(' . $r['SUB_PART'] . ')');
    }
    $stmt->close();
    foreach ($parts as $key => $index) {
        $out['index'][$key] = ($index['unique'] ? 'UNIQUE ' : '') . '(' . implode(', ', $index['cols']) . ')';
    }

    return $out;
};

$dropScratch = static function (mysqli $link): void {
    foreach (
        [
            'DROP DATABASE IF EXISTS `intelis_interface_seed_check_seed`',
            'DROP DATABASE IF EXISTS `intelis_interface_seed_check_migrations`',
        ] as $drop
    ) {
        try {
            $link->query($drop);
        } catch (Throwable) {
            // Leaving a scratch database behind is not worth failing over.
        }
    }
};

// The lock ends with the connection, so a run that dies cannot hold it.
$lock = $link->query("SELECT GET_LOCK('intelis_interface_seed_check', 0)")->fetch_row()[0] ?? null;
if ((int) $lock !== 1) {
    echo "check-interface-seed: another run is using the scratch databases on this server. Waiting for it.\n";
    $lock = $link->query("SELECT GET_LOCK('intelis_interface_seed_check', 600)")->fetch_row()[0] ?? null;
    if ((int) $lock !== 1) {
        echo "check-interface-seed: still busy after 10 minutes. Run it again when the other run ends.\n";
        exit(SEED_BEHIND);
    }
}

try {
    $dropScratch($link);
    $link->query('CREATE DATABASE `intelis_interface_seed_check_seed`');
    $link->query('CREATE DATABASE `intelis_interface_seed_check_migrations`');
} catch (Throwable $e) {
    echo "check-interface-seed: cannot create a scratch database — " . trim($e->getMessage()) . "\n";
    echo "check-interface-seed: skipped. This needs an account that can CREATE DATABASE.\n";
    $dropScratch($link);
    exit(SEED_SKIPPED);
}

/**
 * Run a whole SQL file through the server rather than splitting it here.
 *
 * The seed opens with SET SQL_MODE, START TRANSACTION and SET time_zone, and
 * rebuilding those through a parser ran them together into one statement the
 * server would not take. MySQL already knows where a statement ends, so for a
 * file that has to apply as a whole it does the splitting.
 *
 * @return string[] Problems, empty when the file applied.
 */
$applyWholeFile = static function (mysqli $link, string $sql, string $scratch): array {
    $sql = preg_replace(
        '/CREATE\s+DATABASE\s+(IF\s+NOT\s+EXISTS\s+)?`?interfacing`?/i',
        "CREATE DATABASE IF NOT EXISTS `$scratch`",
        $sql
    ) ?? $sql;
    $sql = preg_replace('/^\s*USE\s+`?interfacing`?\s*;/im', "USE `$scratch`;", $sql) ?? $sql;

    $problems = [];
    try {
        $link->multi_query($sql);
        do {
            $result = $link->store_result();
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        } while ($link->more_results() && $link->next_result());
    } catch (Throwable $e) {
        $problems[] = '[' . $e->getCode() . '] ' . trim($e->getMessage());
    }

    return $problems;
};

$applySql = static function (mysqli $link, string $sql, string $scratch): array {
    // The seed names its own database; point it at the scratch one instead.
    $sql = preg_replace(
        '/CREATE\s+DATABASE\s+(IF\s+NOT\s+EXISTS\s+)?`?interfacing`?/i',
        "CREATE DATABASE IF NOT EXISTS `$scratch`",
        $sql
    ) ?? $sql;
    $sql = preg_replace('/^\s*USE\s+`?interfacing`?\s*;/im', "USE `$scratch`;", $sql) ?? $sql;

    $benign = [1050, 1054, 1060, 1061, 1068, 1091, 1146, 1826];
    $problems = [];
    foreach ((new PhpMyAdmin\SqlParser\Parser($sql))->statements as $statement) {
        $q = trim((string) $statement->build());
        if ($q === '') {
            continue;
        }
        try {
            $link->query($q);
        } catch (Throwable $e) {
            $code = (int) $e->getCode();
            if (!in_array($code, $benign, true)) {
                $problems[] = "[$code] " . trim($e->getMessage());
            }
        }
    }
    return $problems;
};

$exit = SEED_OK;

/**
 * Lines for what the seed lacks or defines differently, and notes for what only
 * the seed has. An extra cannot leave a fresh install short: the migrations run
 * over the seed there, so a column one of them drops is dropped all the same.
 *
 * @param array<string, string> $want
 * @param array<string, string> $have
 * @return array{string[], string[]}
 */
$compare = static function (string $kind, array $want, array $have): array {
    $lines = [];
    $notes = [];
    foreach ($want as $name => $definition) {
        if (!array_key_exists($name, $have)) {
            $lines[] = sprintf('  SEED MISSING %-7s %s  %s', strtoupper($kind), $name, $definition);
        } elseif ($have[$name] !== $definition) {
            $lines[] = sprintf(
                '  SEED DIFFERS %-7s %s  seed: %s  migrations: %s',
                strtoupper($kind),
                $name,
                $have[$name],
                $definition
            );
        }
    }
    foreach (array_diff_key($have, $want) as $name => $definition) {
        $notes[] = sprintf('  seed only    %-7s %s  %s', strtoupper($kind), $name, $definition);
    }
    return [$lines, $notes];
};

try {
    // What the migrations build on their own.
    $link->select_db($migrationsDb);
    foreach ($files as $file) {
        foreach ($applySql($link, (string) file_get_contents((string) $file), $migrationsDb) as $p) {
            echo "  ! " . basename((string) $file) . " (from empty): $p\n";
            $exit = SEED_BEHIND;
        }
    }
    $link->select_db($migrationsDb);
    $built = $snapshot($link, $migrationsDb);

    // What the seed builds.
    $link->select_db($seedDb);
    $seedProblems = $applyWholeFile($link, (string) file_get_contents($seedPath), $seedDb);
    if ($seedProblems !== []) {
        echo "check-interface-seed: the seed itself did not apply cleanly:\n";
        foreach (array_slice($seedProblems, 0, 5) as $p) {
            echo "  ! $p\n";
        }
        $exit = SEED_BEHIND;
    }
    $link->select_db($seedDb);
    $seeded = $snapshot($link, $seedDb);

    // The migrations must also run over the seed, as they do on a fresh install.
    foreach ($files as $file) {
        $link->select_db($seedDb);
        foreach ($applySql($link, (string) file_get_contents((string) $file), $seedDb) as $p) {
            echo "  ! " . basename((string) $file) . " (over the seed): $p\n";
            $exit = SEED_BEHIND;
        }
    }

    [$columnLines, $columnNotes] = $compare('column', $built['column'], $seeded['column']);
    [$indexLines, $indexNotes] = $compare('index', $built['index'], $seeded['index']);
    $lines = array_merge($columnLines, $indexLines);
    $notes = array_merge($columnNotes, $indexNotes);

    echo "check-interface-seed: seed compared with " . count($files) . " migration(s) from " . basename($found) . "\n";

    if ($notes !== []) {
        echo "check-interface-seed: in the seed but not built by the migrations (not a failure):\n";
        foreach ($notes as $note) {
            echo "$note\n";
        }
    }

    if ($lines === [] && $exit === SEED_OK) {
        echo "check-interface-seed: the seed already describes everything the migrations build.\n";
    } else {
        foreach ($lines as $line) {
            echo "$line\n";
        }
        if ($lines !== []) {
            echo "check-interface-seed: " . count($lines) . " difference(s) between the seed and the migrations.\n";
            echo "check-interface-seed: a fresh install starts from the seed. Bring sql/interface-init.sql in line.\n";
        }
        $exit = SEED_BEHIND;
    }
} finally {
    if ($keep) {
        echo "check-interface-seed: scratch databases `$seedDb` and `$migrationsDb` kept.\n";
    } else {
        $dropScratch($link);
    }
}

exit($exit);
