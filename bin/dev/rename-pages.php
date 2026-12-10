#!/usr/bin/env php
<?php

/**
 * Renames camelCase page files under app/ to kebab-case, and everything that
 * names them.
 *
 * Usage:
 *   php bin/dev/rename-pages.php --migration=sys/migrations/5.9.12.sql roles users
 *   php bin/dev/rename-pages.php --migration=... roles/addRolesHelper.php=roles/add-role-helper.php
 *   php bin/dev/rename-pages.php --dry-run roles
 *
 * An argument is a folder under app/ (every camelCase .php file in it and its
 * subfolders, given the kebab-case name) or one file, optionally with the new
 * name after "=". A file named on its own overrides the name its folder gives.
 *
 * For each page it:
 *   1. moves the file with git mv;
 *   2. rewrites every reference in the tracked files, except the ones that
 *      record history (migrations, sql/, translations, test fixtures);
 *   3. adds the page to app/system/renamed-pages.php, so old URLs redirect and
 *      sessions that began before the upgrade keep their access;
 *   4. writes the SQL that renames the page in privileges, roles.landing_page
 *      and s_app_menu into the migration, before its sc_version line;
 *   5. rebuilds app/system/page-callers.php.
 *
 * Then it lists any reference it would not change on its own: a bare file
 * name, in another folder, that more than one file has, unless every file with
 * that name is renamed to the same new name in this run.
 *
 * Pages that other systems call by URL keep their names: an LIS or STS on an
 * older version, the mobile app, the Recency app and the interfacing tool
 * would break.
 *
 * Afterwards: regenerate sql/init.sql (bin/dev/regenerate-init-sql.php), run
 * the tests, and check the diff.
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

const ROOT = __DIR__ . '/../..';

/** Called by other systems, which upgrade on their own schedule. */
const REFUSED_PREFIXES = ['api/', 'remote/', 'scheduled-jobs/', 'tasks/', 'system/', 'recency/'];

/** These record what was, or are rebuilt from the code. */
const UNTOUCHED_PREFIXES = [
    'sys/migrations/',
    'sql/',
    'app/locales/',
    'tests/Fixtures/',
    // Replay old migrations on data from before them
    'tests/Integration/AdminMenuHubTest.php',
    'tests/Integration/PrivilegePageRepairTest.php',
    'tests/Integration/PrivilegeDataRepairTest.php',
    'vendor/',
    'app/system/page-callers.php',
    'app/system/renamed-pages.php',
    'bin/dev/rename-pages.php',
];

/** Where a path from app/ may begin: not inside a name, nor after another folder than app/ */
const FOLDER_START = '(?<![A-Za-z0-9_.-])(?:(?<=app/)|(?<![A-Za-z0-9_-]/))';

const TEXT_EXTENSIONS = ['php', 'js', 'html', 'htm', 'css', 'md', 'json', 'xml', 'yml', 'yaml', 'sh', 'txt', 'cjs', 'mjs'];

function fail(string $message): never
{
    fwrite(STDERR, "rename-pages: $message\n");
    exit(1);
}

function kebab(string $name): string
{
    $base = substr($name, 0, -4);
    $base = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $base);
    return strtolower((string) $base) . '.php';
}

/** "a/addRole.php" as a regular expression writes it: "a/addRole\.php" */
function escapeDot(string $path): string
{
    return substr($path, 0, -4) . '\\.php';
}

function isCamel(string $name): bool
{
    return (bool) preg_match('/^[a-z][a-z0-9]*[A-Z][A-Za-z0-9]*\.php$/', $name);
}

/** @return list<string> tracked files, relative to the repository */
function trackedFiles(): array
{
    exec('git -C ' . escapeshellarg(ROOT) . ' ls-files -z', $out, $code);
    if ($code !== 0) {
        fail('git ls-files failed');
    }
    return array_values(array_filter(explode("\0", implode("\n", $out)), 'strlen'));
}

function run(string $command): void
{
    passthru($command, $code);
    if ($code !== 0) {
        fail("failed: $command");
    }
}

// --- arguments -------------------------------------------------------------

$dryRun = false;
$migration = null;
$targets = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--migration=')) {
        $migration = substr($arg, strlen('--migration='));
    } elseif (str_starts_with($arg, '-')) {
        fail("unknown option $arg");
    } else {
        $targets[] = $arg;
    }
}
if ($targets === []) {
    fail('name at least one folder or file under app/');
}
if (!$dryRun && $migration === null) {
    fail('give --migration=sys/migrations/<version>.sql (or --dry-run)');
}
if ($migration !== null && !is_file(ROOT . '/' . $migration)) {
    fail("no migration file $migration; make it with composer run-script version first");
}

$tracked = trackedFiles();
$trackedSet = array_flip($tracked);

// --- the pages to rename ---------------------------------------------------

/** @var array<string, string> $pairs app-relative old => app-relative new */
$pairs = [];
$overrides = [];
foreach ($targets as $target) {
    $target = trim(preg_replace('#^app/#', '', $target), '/');
    if (str_contains($target, '=')) {
        [$old, $new] = array_map(static fn($p) => trim(preg_replace('#^app/#', '', $p), '/'), explode('=', $target, 2));
        $overrides[$old] = $new;
    } elseif (str_ends_with($target, '.php')) {
        $overrides[$target] = dirname($target) === '.' ? kebab($target) : dirname($target) . '/' . kebab(basename($target));
    } else {
        foreach ($tracked as $file) {
            if (str_starts_with($file, "app/$target/") && isCamel(basename($file))) {
                $old = substr($file, 4);
                $pairs[$old] = dirname($old) . '/' . kebab(basename($old));
            }
        }
    }
}
$pairs = array_merge($pairs, $overrides);
ksort($pairs);
if ($pairs === []) {
    fail('no camelCase pages found');
}

foreach ($pairs as $old => $new) {
    foreach (REFUSED_PREFIXES as $prefix) {
        if (str_starts_with($old, $prefix) || str_contains($old, "/$prefix")) {
            fail("$old is called by other systems by URL; leave its name");
        }
    }
    if (!isset($trackedSet["app/$old"])) {
        fail("app/$old is not a tracked file");
    }
    // A leading underscore marks a partial that other pages include
    if (!preg_match('#^([a-z0-9/_-]+/)?_?[a-z0-9]+(-[a-z0-9]+)*\.php$#', $new)) {
        fail("$new is not a kebab-case path");
    }
    if (file_exists(ROOT . "/app/$new")) {
        fail("app/$new already exists");
    }
    if (!preg_match('#^[A-Za-z0-9/_.-]+$#', $old)) {
        fail("unexpected characters in $old");
    }
}
if (count(array_unique($pairs)) !== count($pairs)) {
    fail('two pages would get the same new name');
}

echo ($dryRun ? "Would rename" : "Renaming") . ' ' . count($pairs) . " pages:\n";
foreach ($pairs as $old => $new) {
    echo "  app/$old -> app/$new\n";
}

// Counted before the move: a bare file name is changed outside its own
// folder only when no other file has it.
$basenameCount = [];
foreach ($tracked as $file) {
    $basenameCount[basename($file)] = ($basenameCount[basename($file)] ?? 0) + 1;
}

// A file name every holder of which is renamed, all to the same new name
// (patientModal.php in each module), is changed wherever it appears, in a
// path built from a variable too: "/$module/requests/patientModal.php".
$renamedTo = [];
foreach ($pairs as $old => $new) {
    $renamedTo[basename($old)][] = basename($new);
}
$unanimous = [];
foreach ($renamedTo as $oldName => $newNames) {
    if (count($newNames) === ($basenameCount[$oldName] ?? 0) && count(array_unique($newNames)) === 1) {
        $unanimous[$oldName] = $newNames[0];
    }
}

// --- 1. move the files -----------------------------------------------------

if (!$dryRun) {
    foreach ($pairs as $old => $new) {
        // A page may move to a folder that does not exist yet
        if (!is_dir(dirname(ROOT . "/app/$new"))) {
            mkdir(dirname(ROOT . "/app/$new"), 0755, true);
        }
        run('git -C ' . escapeshellarg(ROOT) . ' mv ' . escapeshellarg("app/$old") . ' ' . escapeshellarg("app/$new"));
    }
    $tracked = trackedFiles();
}

// --- 2. rewrite references -------------------------------------------------

$changedFiles = [];
$leftovers = [];
foreach ($tracked as $file) {
    foreach (UNTOUCHED_PREFIXES as $prefix) {
        if (str_starts_with($file, $prefix)) {
            continue 2;
        }
    }
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    // Hooks and shell entry points under bin/ and .githooks/ have no extension
    $extensionless = $extension === '' && (str_starts_with($file, 'bin/') || str_starts_with($file, '.githooks/'));
    if (!$extensionless && !in_array($extension, TEXT_EXTENSIONS, true)) {
        continue;
    }
    $path = ROOT . '/' . $file;
    if (!is_file($path)) {
        continue;
    }
    // Bytes in, bytes out: line endings stay as they are
    $content = (string) file_get_contents($path);
    $before = $content;
    $dir = dirname($file);
    foreach ($pairs as $old => $new) {
        // A path that names the folder: /roles/addRole.php, app/roles/addRole.php, ../roles/addRole.php,
        // but not the end of a longer one: setup/x.php is not /system-admin/setup/x.php
        $content = (string) preg_replace(
            '#' . FOLDER_START . preg_quote($old, '#') . '(?![A-Za-z0-9_])#',
            $new,
            $content
        );
        // The same written as a regular expression: roles/addRole\.php
        $content = (string) preg_replace(
            '#' . FOLDER_START . preg_quote(escapeDot($old), '#') . '(?![A-Za-z0-9_])#',
            escapeDot($new),
            $content
        );
        // The file name alone
        $oldName = basename($old);
        if (isset($unanimous[$oldName])) {
            foreach ([[$oldName, $unanimous[$oldName]], [escapeDot($oldName), escapeDot($unanimous[$oldName])]] as [$from, $to]) {
                $content = (string) preg_replace(
                    '#(?<![A-Za-z0-9_.-])' . preg_quote($from, '#') . '(?![A-Za-z0-9_])#',
                    $to,
                    $content
                );
            }
            continue;
        }
        $bare = '#(?<![A-Za-z0-9_./-])' . preg_quote($oldName, '#') . '(?![A-Za-z0-9_])#';
        $bareEscaped = '#(?<![A-Za-z0-9_./-])' . preg_quote(escapeDot($oldName), '#') . '(?![A-Za-z0-9_])#';
        if (preg_match($bareEscaped, $content)) {
            $content = (string) preg_replace($bareEscaped, escapeDot(basename($new)), $content);
        }
        if (!preg_match($bare, $content)) {
            continue;
        }
        $sameFolder = $dir === 'app/' . dirname($old) || $dir === 'app/' . dirname($new);
        $unique = ($basenameCount[$oldName] ?? 0) === 1;
        if ($sameFolder || $unique) {
            $content = (string) preg_replace($bare, basename($new), $content);
        } else {
            $leftovers[] = "$file: $oldName (more than one file has this name)";
        }
    }
    if ($content !== $before) {
        $changedFiles[] = $file;
        if (!$dryRun) {
            file_put_contents($path, $content);
        }
    }
}
echo "\nReferences " . ($dryRun ? 'to change' : 'changed') . ' in ' . count($changedFiles) . " files:\n";
foreach ($changedFiles as $file) {
    echo "  $file\n";
}

// --- 3. the map ------------------------------------------------------------

$mapFile = ROOT . '/app/system/renamed-pages.php';
$map = is_file($mapFile) ? require $mapFile : [];
foreach ($pairs as $old => $new) {
    $map["/$old"] = "/$new";
}
ksort($map);
if (!$dryRun) {
    $source = (string) file_get_contents($mapFile);
    $at = strpos($source, 'return [');
    if ($at === false) {
        fail('app/system/renamed-pages.php has no "return [" line');
    }
    $body = '';
    foreach ($map as $old => $new) {
        $body .= '    ' . var_export($old, true) . ' => ' . var_export($new, true) . ",\n";
    }
    file_put_contents($mapFile, substr($source, 0, $at) . "return [\n$body];\n");
}

// --- 4. the migration ------------------------------------------------------

$sql = "\n-- Pages renamed to kebab-case (bin/dev/rename-pages.php). A name may carry a\n"
    . "-- query string, which is kept. Role grants link by privilege_id, so they stay.\n";
foreach ($pairs as $old => $new) {
    $o = "/$old";
    $n = "/$new";
    $len = strlen($o);
    foreach ([['privileges', 'privilege_name'], ['privileges', 'parent_privilege'], ['roles', 'landing_page'], ['s_app_menu', 'link']] as [$table, $column]) {
        $sql .= "UPDATE `$table` SET `$column` = CONCAT('$n', SUBSTRING(`$column`, " . ($len + 1) . "))"
            . " WHERE `$column` = '$o' OR LEFT(`$column`, " . ($len + 1) . ") = '$o?';\n";
    }
    $sql .= "UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',$o,', ',$n,'), ',$o?', ',$n?'))"
        . " WHERE FIND_IN_SET('$o', `inner_pages`) > 0 OR LOCATE(',$o?', CONCAT(',', `inner_pages`)) > 0;\n";
    $sql .= "UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '\"$o\"', '\"$n\"'), '\"$o?', '\"$n?') AS JSON)"
        . " WHERE CAST(`shared_privileges` AS CHAR) LIKE '%\"$o%';\n";
}

if ($dryRun) {
    echo "\nSQL for the migration:\n$sql";
} else {
    $migrationPath = ROOT . '/' . $migration;
    $source = (string) file_get_contents($migrationPath);
    $versionLine = strrpos($source, "UPDATE `system_config` SET `value` =");
    $source = $versionLine === false
        ? rtrim($source) . "\n$sql"
        : rtrim(substr($source, 0, $versionLine)) . "\n$sql\n" . substr($source, $versionLine);
    file_put_contents($migrationPath, $source);
    echo "\nSQL written to $migration\n";
}

// --- 5. page callers -------------------------------------------------------

if (!$dryRun) {
    run('php ' . escapeshellarg(ROOT . '/bin/build/generate-page-callers.php'));
}

// --- what is left ----------------------------------------------------------

$names = implode('|', array_map(static fn($old) => preg_quote(basename($old, '.php'), '#') . '\\\\?\\.php', array_keys($pairs)));
exec(
    'git -C ' . escapeshellarg(ROOT) . ' grep -nIE ' . escapeshellarg("(^|[^A-Za-z0-9_.-])($names)([^A-Za-z0-9_]|$)")
        . ' -- . ' . implode(' ', array_map(static fn($p) => escapeshellarg(":!$p"), UNTOUCHED_PREFIXES)),
    $remaining
);
$leftovers = array_unique(array_merge($leftovers, $dryRun ? [] : $remaining));
if ($leftovers !== []) {
    echo "\nCheck these by hand:\n";
    foreach ($leftovers as $line) {
        echo "  $line\n";
    }
}
echo $dryRun ? "\nDry run: nothing changed.\n" : "\nDone. Next: regenerate sql/init.sql, run the tests, read the diff.\n";
