<?php

/**
 * Checks the app version and the migrations agree, and that no shipped migration changed.
 *
 * A lab upgrades by running each migration newer than its recorded version,
 * once. Four rules keep that working:
 *
 *   1. composer.json "version" equals VERSION in app/system/version.php.
 *   2. The newest file in sys/migrations/ is named for VERSION. A migration
 *      named for a newer version never runs, and a version with no migration
 *      means the bump was done by hand.
 *   3. VERSION is not lower than the version on the stable branch.
 *   4. A migration named for the stable version or an older one is the same as
 *      on the stable branch. Labs on that version have already run it, so a
 *      change there reaches no one. Trailing "-- END OF VERSION --" lines,
 *      blank lines and line endings are ignored: the next bump adds the marker.
 *
 * To add schema work after a release, run php bin/build/generate-version.php
 * patch and put the statements in the new migration.
 *
 * Usage:
 *   php bin/build/check-versions.php
 *   php bin/build/check-versions.php --ref=<git ref>    compare with this ref
 *   php bin/build/check-versions.php --root=<folder>    check this checkout
 *
 * The default ref is origin/stable. CI fetches it first. Exits 1 when a rule
 * fails or the ref cannot be read.
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

const EOV_MARKER = '-- END OF VERSION --';
const MIGRATIONS = 'sys/migrations';
const VERSION_FILE = 'app/system/version.php';

$options = getopt('', ['ref:', 'root:']);
$ref = (string) ($options['ref'] ?? 'origin/stable');
$root = (string) ($options['root'] ?? dirname(__DIR__, 2));

if (!is_dir($root . '/' . MIGRATIONS)) {
    fwrite(STDERR, "check-versions: {$root} has no " . MIGRATIONS . " folder.\n");
    exit(1);
}

/** Runs git in $root. Returns its output, or null when it fails. */
function git(string $root, string ...$args): ?string
{
    $command = 'git -C ' . escapeshellarg($root);
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }
    // Not exec(): it strips trailing spaces from each line, and the comparison needs them.
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return proc_close($process) === 0 ? $output : null;
}

/** The VERSION that a version.php defines, or null. */
function versionIn(string $php): ?string
{
    return preg_match("/define\\(\\s*'VERSION'\\s*,\\s*'([^']+)'\\s*\\)/", $php, $m) === 1 ? $m[1] : null;
}

/** Migration content without line endings, trailing blank lines or end-of-version markers. */
function normalized(string $sql): string
{
    $lines = explode("\n", str_replace("\r", '', $sql));
    while ($lines !== [] && in_array(trim((string) end($lines)), ['', EOV_MARKER], true)) {
        array_pop($lines);
    }

    return implode("\n", $lines);
}

/**
 * Migration versions mapped to file names.
 *
 * @param list<string> $names
 * @return array<string, string>
 */
function migrations(array $names): array
{
    $found = [];
    foreach ($names as $name) {
        $name = basename($name);
        if (preg_match('/^(\d+\.\d+\.\d+)\.sql$/', $name, $m) === 1) {
            $found[$m[1]] = $name;
        }
    }
    uksort($found, 'version_compare');

    return $found;
}

$problems = [];

// Rule 1.
$composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
$composerVersion = is_array($composer) ? (string) ($composer['version'] ?? '') : '';
$version = versionIn((string) @file_get_contents($root . '/' . VERSION_FILE));
if ($version === null) {
    fwrite(STDERR, 'check-versions: ' . VERSION_FILE . " does not define VERSION.\n");
    exit(1);
}
if ($composerVersion !== $version) {
    $problems[] = "composer.json says version {$composerVersion}, and " . VERSION_FILE . " says {$version}. Run: php bin/build/generate-version.php";
}

// Rule 2.
$local = migrations(glob($root . '/' . MIGRATIONS . '/*.sql') ?: []);
$newest = array_key_last($local);
if ($newest !== $version) {
    $problems[] = "The newest migration is " . MIGRATIONS . "/{$newest}.sql, and VERSION is {$version}. They must match.";
}

// Rules 3 and 4 need the stable branch.
$stableVersion = null;
if (git($root, 'rev-parse', '--verify', '--quiet', $ref . '^{commit}') === null) {
    $problems[] = "Cannot read {$ref}. Run: git fetch origin stable";
} else {
    $stableVersion = versionIn((string) git($root, 'show', $ref . ':' . VERSION_FILE));
    if ($stableVersion === null) {
        $problems[] = "{$ref}:" . VERSION_FILE . ' does not define VERSION.';
    }
}

if ($stableVersion !== null) {
    if (version_compare($version, $stableVersion, '<')) {
        $problems[] = "VERSION is {$version}, lower than {$stableVersion} on {$ref}.";
    }

    $moveAdvice = version_compare($version, $stableVersion, '>')
        ? "Move the statements to " . MIGRATIONS . "/{$version}.sql."
        : "Run php bin/build/generate-version.php patch, and move the statements to the new migration.";
    $shipped = migrations(explode("\n", trim((string) git($root, 'ls-tree', '--name-only', $ref . ':' . MIGRATIONS))));
    $versions = array_unique(array_merge(array_keys($shipped), array_keys($local)));
    usort($versions, 'version_compare');
    foreach ($versions as $migration) {
        if (version_compare((string) $migration, $stableVersion, '>')) {
            continue;
        }
        $file = MIGRATIONS . "/{$migration}.sql";
        if (!isset($local[$migration])) {
            $problems[] = "{$file} is on {$ref} and missing here. Restore it: git checkout {$ref} -- {$file}";
        } elseif (!isset($shipped[$migration])) {
            $problems[] = "{$file} is new, and named for a version labs already have, so it never runs. {$moveAdvice} Then delete {$file}.";
        } elseif (normalized((string) file_get_contents($root . '/' . $file)) !== normalized((string) git($root, 'show', $ref . ':' . $file))) {
            $problems[] = "{$file} changed after it shipped, so labs on {$migration} never run the change. {$moveAdvice} Then restore the file: git checkout {$ref} -- {$file}";
        }
    }
}

if ($problems !== []) {
    fwrite(STDERR, 'check-versions: ' . count($problems) . " problem(s)\n");
    foreach ($problems as $problem) {
        fwrite(STDERR, "  - {$problem}\n");
    }
    exit(1);
}

echo "check-versions: version {$version}, its migration exists, and no migration up to {$stableVersion} changed since {$ref}.\n";
