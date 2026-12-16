#!/usr/bin/env php
<?php

/**
 * Splits the integration tests into CI shards, and records how long each test
 * file takes.
 *
 * Usage:
 *   php bin/dev/integration-shards.php files <shard> <count>
 *   php bin/dev/integration-shards.php measure <junit.xml>
 *   php bin/dev/integration-shards.php timings <report>...
 *   php bin/dev/integration-shards.php ci [<run-id>]
 *
 * files prints the test files that one CI shard runs, one per line. The shard
 * is "pdf" or a number from 1 to <count>.
 *
 * measure prints the seconds each test file took, as JSON, from a JUnit
 * report, plus what starting a process costs for each test that runs in its
 * own. Each CI shard runs it after its tests and keeps the result as the
 * artifact integration-times-<shard>.
 *
 * timings updates tests/integration-timings.json from JUnit reports or the
 * JSON that measure prints. A measured file gets its new time. A file not in
 * the reports keeps its old time, and a file that no longer exists is dropped.
 *
 * ci does the same from the artifacts of a CI run: the given run, or else the
 * latest passing pull request run that has them. Refresh the timings this way
 * when the shards in a CI run finish far apart. It needs the gh command,
 * signed in.
  */

declare(strict_types=1);

use Tests\Support\IntegrationShards;

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

const TIMINGS = 'tests/integration-timings.json';

$fail = static function (string $message): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
};

$command = $argv[1] ?? '';

if ($command === 'files' && count($argv) === 4) {
    $count = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($count === false) {
        $fail("The shard count must be a whole number of 1 or more, not '{$argv[3]}'.");
    }

    $timings = json_decode((string) file_get_contents("$root/" . TIMINGS), true, flags: JSON_THROW_ON_ERROR);
    $files = IntegrationShards::testFiles($root);

    try {
        $picked = IntegrationShards::filesFor(
            $argv[2],
            $count,
            $files,
            $timings,
            static fn(string $file): string => (string) file_get_contents(
                str_starts_with($file, '/') ? $file : "$root/$file"
            )
        );
    } catch (RuntimeException $e) {
        $fail($e->getMessage());
    }

    foreach ($picked as $file) {
        echo $file, PHP_EOL;
    }
    exit(0);
}

/**
 * Times from each report path: a JUnit XML report, or the JSON measure prints.
 *
 * @param list<string> $paths
 * @return list<array<string, float>>
 */
$readReports = static function (array $paths) use ($root, $fail): array {
    $measured = [];
    foreach ($paths as $path) {
        $content = @file_get_contents($path);
        if ($content === false) {
            $fail("Cannot read $path.");
        }
        try {
            $measured[] = str_starts_with(ltrim($content), '{')
                ? IntegrationShards::timingsFromJson($content)
                : IntegrationShards::timingsFromJunit(
                    [$content],
                    $root,
                    static fn(string $file): string => (string) @file_get_contents(
                        str_starts_with($file, '/') ? $file : "$root/$file"
                    )
                );
        } catch (Throwable $e) {
            $fail("$path is not a JUnit report or measured times: " . $e->getMessage());
        }
    }
    return $measured;
};

/** @param list<array<string, float>> $measured */
$writeTimings = static function (array $measured) use ($root, $fail): never {
    $target = "$root/" . TIMINGS;
    $existing = [];
    if (file_exists($target)) {
        // Unmeasured files keep their old times, so an old file that cannot be
        // read must stop the refresh rather than count as empty.
        try {
            $existing = IntegrationShards::timingsFromJson((string) file_get_contents($target));
        } catch (Throwable $e) {
            $fail("Cannot read the current $target: " . $e->getMessage());
        }
    }
    $timings = IntegrationShards::mergeTimings(
        $existing,
        $measured,
        IntegrationShards::testFiles($root)
    );
    $total = array_sum(array_map('array_sum', $measured));
    if ($total <= 0) {
        // A run with no test database skips every test and records nothing.
        $fail('Every file in the reports took no time. Were the tests skipped?');
    }

    // Written beside the file and moved over it, so a failed write leaves the
    // old timings in place rather than half a file.
    $temporary = tempnam(dirname($target), 'timings-');
    $json = json_encode($timings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (
        $temporary === false
        || file_put_contents($temporary, $json) !== strlen($json)
        || !rename($temporary, $target)
    ) {
        if ($temporary !== false) {
            @unlink($temporary);
        }
        $fail("Could not write $target.");
    }
    $count = count(array_merge(...$measured));
    echo "$count files measured, ", count($timings), ' written to ', TIMINGS, PHP_EOL;
    exit(0);
};

if ($command === 'measure' && count($argv) === 3) {
    [$times] = $readReports([$argv[2]]);
    if ($times === []) {
        $fail('The report names no test files.');
    }
    echo json_encode($times, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

if ($command === 'timings' && count($argv) >= 3) {
    $measured = $readReports(array_slice($argv, 2));
    if (array_merge(...$measured) === []) {
        $fail('The reports name no test files.');
    }
    $writeTimings($measured);
}

if ($command === 'ci' && count($argv) <= 3) {
    $run = $argv[2] ?? null;
    if ($run !== null && preg_match('/^\d+$/', $run) !== 1) {
        $fail("A run id is a number, not '$run'.");
    }
    $gh = static function (string $arguments) use ($root): array {
        $output = [];
        $status = 0;
        exec('cd ' . escapeshellarg($root) . ' && gh ' . $arguments . ' 2>&1', $output, $status);
        return [$status, $output];
    };
    if ($run === null) {
        [$status, $output] = $gh(
            'run list --workflow no-conflict-markers.yml --event pull_request --status success'
                . " --limit 20 --json databaseId --jq '.[].databaseId'"
        );
        if ($status !== 0) {
            $fail('gh could not list the runs: ' . implode(' ', $output));
        }
        $candidates = $output;
    } else {
        $candidates = [$run];
    }

    foreach ($candidates as $candidate) {
        $directory = sys_get_temp_dir() . '/integration-times-' . bin2hex(random_bytes(4));
        [$status] = $gh(
            'run download ' . escapeshellarg($candidate)
                . " --pattern 'integration-times-*' --dir " . escapeshellarg($directory)
        );
        $reports = glob("$directory/integration-times-*/*.json") ?: [];
        $measured = $status === 0 && $reports !== [] ? $readReports($reports) : [];
        foreach (glob("$directory/*/*") ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob("$directory/*") ?: [] as $folder) {
            @rmdir($folder);
        }
        @rmdir($directory);
        if ($measured === []) {
            continue;
        }
        echo "Times from run $candidate", PHP_EOL;
        $writeTimings($measured);
    }
    $fail($run === null
        ? 'No recent passing pull request run has the integration-times artifacts.'
        : "Run $run has no integration-times artifacts.");
}

$fail(
    'Usage: integration-shards.php files <shard> <count> | measure <junit.xml>'
        . ' | timings <report>... | ci [<run-id>]'
);
