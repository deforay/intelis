#!/usr/bin/env php
<?php

/**
 * Splits the integration tests into CI shards, and records how long each test
 * file takes.
 *
 * Usage:
 *   php bin/dev/integration-shards.php files <shard> <count>
 *   php bin/dev/integration-shards.php timings <junit.xml>...
 *
 * files prints the test files that one CI shard runs, one per line. The shard
 * is "pdf" or a number from 1 to <count>.
 *
 * timings rewrites tests/integration-timings.json from JUnit reports. Refresh
 * it when the shards in a CI run finish far apart:
 *   vendor/bin/paratest --testsuite Integration --log-junit /tmp/junit.xml
 *   php bin/dev/integration-shards.php timings /tmp/junit.xml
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

if ($command === 'timings' && count($argv) >= 3) {
    $reports = [];
    foreach (array_slice($argv, 2) as $path) {
        $xml = @file_get_contents($path);
        if ($xml === false) {
            $fail("Cannot read $path.");
        }
        $reports[] = $xml;
    }

    $timings = IntegrationShards::timingsFromJunit($reports, $root);
    if ($timings === []) {
        $fail('The reports name no test files.');
    }
    // A run with no test database skips every test and records nothing useful.
    if (array_sum($timings) <= 0) {
        $fail('Every file in the reports took no time. Were the tests skipped?');
    }

    // Written beside the file and moved over it, so a failed write leaves the
    // old timings in place rather than half a file.
    $target = "$root/" . TIMINGS;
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
    echo count($timings), ' files written to ', TIMINGS, PHP_EOL;
    exit(0);
}

$fail('Usage: integration-shards.php files <shard> <count> | timings <junit.xml>...');
