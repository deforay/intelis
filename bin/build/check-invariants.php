<?php

/**
 * Runs every static invariant check at once, then prints each one's output in order.
 *
 * The checks are the composer scripts named in CHECKS below. Each is a
 * "@php ..." script in composer.json and reads only the checkout, so they can
 * run side by side. The list lives here, not in composer.json: a change to
 * composer.json's "extra" would also change composer.lock.
 *
 * One after another they took 5 to 7 seconds, most of it starting PHP for
 * each check. Side by side they take as long as the slowest one, check-versions.
 *
 * The output of each check is printed in the order of the list, whatever order
 * they finish in. A failing check is named, and the script exits 1 when any
 * check failed.
 *
 * Usage:
 *   composer check-invariants
 *   php bin/build/check-invariants.php
 *   php bin/build/check-invariants.php --root=<folder>    use this checkout's composer.json
 *   php bin/build/check-invariants.php --only=a,b         run these scripts instead (for tests)
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

// A command-line script that runs: PSR1's side-effects rule does not fit it.
// phpcs:disable PSR1.Files.SideEffects

const CHECKS = [
    'check-counts',
    'check-sync-ownership',
    'check-sql-value-safety',
    'check-repository-boundaries',
    'check-request-output-escaping',
    'check-query-builder',
    'check-sample-links',
    'check-asset-links',
    'check-minified-assets',
    'check-page-rethrows',
    'check-spreadsheet-cells',
    'check-shell-loaders',
    'check-versions',
    'check-page-callers',
];

$root = dirname(__DIR__, 2);
$names = CHECKS;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--root=')) {
        $root = substr($argument, strlen('--root='));
    } elseif (str_starts_with($argument, '--only=')) {
        $names = array_values(array_filter(explode(',', substr($argument, strlen('--only=')))));
    }
}

$composer = json_decode((string) @file_get_contents("$root/composer.json"), true);
$scripts = is_array($composer) ? ($composer['scripts'] ?? null) : null;
if (!is_array($scripts) || $names === []) {
    fwrite(STDERR, "check-invariants: no composer.json scripts in $root, or no checks to run.\n");
    exit(1);
}

// Each check is a composer script of the form "@php <file> [arguments]". It is
// run with this PHP and this memory limit, as composer's @php would, from the
// checkout's root.
$php = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('memory_limit=' . ini_get('memory_limit'));
$commands = [];
foreach ($names as $name) {
    $script = is_string($name) ? ($scripts[$name] ?? null) : null;
    if (!is_string($script) || !str_starts_with($script, '@php ')) {
        fwrite(STDERR, 'check-invariants: ' . var_export($name, true)
            . " is not a \"@php ...\" script in composer.json.\n");
        exit(1);
    }
    $commands[$name] = $php . ' ' . substr($script, strlen('@php '));
}

// Output goes to temporary files, not pipes: a check that prints more than a
// pipe holds would otherwise wait for a reader that is waiting for it.
$running = [];
foreach ($commands as $name => $command) {
    $output = tmpfile();
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output], $pipes, $root);
    if ($process === false) {
        fwrite(STDERR, "check-invariants: could not start $name.\n");
        exit(1);
    }
    $running[$name] = [$process, $output];
}

$failed = [];
foreach ($running as $name => [$process, $output]) {
    $status = proc_close($process);
    rewind($output);
    $text = (string) stream_get_contents($output);
    fclose($output);
    echo "> $name\n", $text;
    if ($text !== '' && !str_ends_with($text, "\n")) {
        echo "\n";
    }
    if ($status !== 0) {
        $failed[] = "$name (exit $status)";
    }
}

if ($failed !== []) {
    fwrite(STDERR, "\ncheck-invariants: " . count($failed) . ' check(s) failed: ' . implode(', ', $failed) . "\n");
    exit(1);
}
