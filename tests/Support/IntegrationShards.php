<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use SebastianBergmann\FileIterator\Facade;
use SimpleXMLElement;

/**
 * Splits the integration test files into CI shards of about equal run time.
 *
 * A shard ends when its slowest file does, and the CI run ends when its slowest
 * shard does. Dealing the files out in turn left one shard with three times the
 * work of another. This class hands the longest files out first, each to the
 * shard with the least work so far, using the times in tests/integration-timings.json.
 *
 * A file with no recorded time counts as the median of the recorded ones, so a
 * new test file still lands in a shard. The times only decide the balance. Every
 * file runs in exactly one shard whatever the times say.
 *
 * The PDF tests need poppler, which only the pdf shard installs, so they go there
 * and nowhere else.
 */
final class IntegrationShards
{
    public const string PDF_SHARD = 'pdf';

    /**
     * Seconds a test run in its own process costs beyond what JUnit records:
     * starting PHP and loading the bootstrap. Measured at about 0.25 seconds,
     * as the gap between an isolated test's median time and an in-process
     * one's. Without it, a file of many small isolated tests looks cheaper than
     * it runs, and its shard finishes last.
     */
    public const float ISOLATED_START = 0.25;

    /** What a test calls when it reads a PDF through poppler. */
    private const string POPPLER = '/pdftotext|pdfinfo|pdfimages|PdfFingerprint|PdfOutputTestCase/';

    /**
     * The files one shard runs, in a fixed order.
     *
     * @param list<string> $files every integration test file, as a path
     * @param array<string, float> $timings seconds per file, keyed by path
     * @param callable(string): string $read returns a file's source
     * @return list<string>
     */
    public static function filesFor(string $shard, int $shardCount, array $files, array $timings, callable $read): array
    {
        sort($files);
        $pdf = [];
        $rest = [];
        foreach ($files as $file) {
            if (preg_match(self::POPPLER, $read($file)) === 1) {
                $pdf[] = $file;
            } else {
                $rest[] = $file;
            }
        }

        if ($shard === self::PDF_SHARD) {
            return $pdf;
        }

        $range = ['options' => ['min_range' => 1, 'max_range' => $shardCount]];
        $index = filter_var($shard, FILTER_VALIDATE_INT, $range);
        if ($index === false) {
            throw new RuntimeException(
                "Shard must be '" . self::PDF_SHARD . "' or a number from 1 to $shardCount, not '$shard'."
            );
        }

        return self::split($rest, $timings, $shardCount)[$index - 1];
    }

    /**
     * Every integration test file under $root/tests/Integration, found the way
     * PHPUnit's <directory> finds them.
     *
     * @return list<string> paths relative to $root, or absolute outside it
     */
    public static function testFiles(string $root): array
    {
        // PHPUnit's iterator returns resolved paths, so the root must be too.
        $root = rtrim(realpath($root) ?: $root, '/');
        // PHPUnit's own iterator, so hidden folders and linked ones are
        // treated exactly as a local run treats them.
        // A linked folder can resolve outside the root. Its files keep their
        // absolute path, which PHPUnit's <file> accepts too.
        $files = array_map(
            static fn(string $path): string => str_starts_with($path, "$root/")
                ? substr($path, strlen($root) + 1)
                : $path,
            (new Facade())->getFilesAsArray("$root/tests/Integration", 'Test.php')
        );
        sort($files);
        return $files;
    }

    /**
     * Deals the files into $shardCount lists of about equal total time.
     *
     * @param list<string> $files
     * @param array<string, float> $timings
     * @return list<list<string>>
     */
    public static function split(array $files, array $timings, int $shardCount): array
    {
        if ($shardCount < 1) {
            throw new RuntimeException('There must be at least one shard.');
        }

        $default = self::median(array_values($timings));
        $time = [];
        foreach ($files as $file) {
            $time[$file] = (float) ($timings[$file] ?? $default);
        }

        // Longest first, and by name between equal times, so every shard
        // works out the same split.
        uksort($time, static fn(string $a, string $b): int => [$time[$b], $a] <=> [$time[$a], $b]);

        $shards = array_fill(0, $shardCount, []);
        $load = array_fill(0, $shardCount, 0.0);
        foreach ($time as $file => $seconds) {
            // The least loaded shard, then the one with fewest files, so equal
            // times (all zero, say) still spread out. Then the first.
            $least = 0;
            foreach ($load as $i => $shardLoad) {
                if ([$shardLoad, count($shards[$i])] < [$load[$least], count($shards[$least])]) {
                    $least = $i;
                }
            }
            $shards[$least][] = $file;
            $load[$least] += $seconds;
        }

        foreach ($shards as &$shardFiles) {
            sort($shardFiles);
        }
        unset($shardFiles);

        return $shards;
    }

    /**
     * Seconds per test file, read from PHPUnit or ParaTest JUnit reports.
     *
     * Given $read, which returns a test file's source, each test that runs in
     * its own process also counts ISOLATED_START.
     *
     * @param list<string> $junitXml the reports' contents
     * @param (callable(string): string)|null $read
     * @return array<string, float> keyed by the path relative to $root, sorted by path
     */
    public static function timingsFromJunit(array $junitXml, string $root, ?callable $read = null): array
    {
        $root = rtrim($root, '/') . '/';
        $timings = [];
        /** @var array<string, true|list<string>> $isolated */
        $isolated = [];
        /** @var array<string, bool> $wholeClass */
        $wholeClass = [];
        foreach ($junitXml as $xml) {
            $report = new SimpleXMLElement($xml);
            // A case's own file is where its method is written, which for an
            // inherited test is the base class. The shard runs the test class,
            // so the time belongs to the class's suite.
            foreach ($report->xpath('//testcase[ancestor::testsuite[@file]]') ?: [] as $case) {
                $suite = $case->xpath('ancestor::testsuite[@file][1]');
                $file = (string) $suite[0]['file'];
                if (str_starts_with($file, $root)) {
                    $file = substr($file, strlen($root));
                }
                $seconds = (float) $case['time'];
                if ($read !== null) {
                    // Whether a test is isolated is written where its method
                    // is: the case's own file, the base class for an inherited
                    // test. #[RunTestsInSeparateProcesses] counts on the test
                    // class or any class it extends, as PHPUnit reads it.
                    $declared = isset($case['file']) ? (string) $case['file'] : $file;
                    if (str_starts_with($declared, $root)) {
                        $declared = substr($declared, strlen($root));
                    }
                    $wholeClass[$file] ??= self::classRunsIsolated($file, $read);
                    $isolated[$declared] ??= self::isolatedTests($read($declared));
                    // "testX with data set #0" runs testX.
                    $method = strtok((string) $case['name'], ' ');
                    if (
                        $wholeClass[$file]
                        || (is_array($isolated[$declared]) && in_array($method, $isolated[$declared], true))
                    ) {
                        $seconds += self::ISOLATED_START;
                    }
                }
                $timings[$file] = ($timings[$file] ?? 0.0) + $seconds;
            }
        }

        ksort($timings);
        return array_map(static fn(float $seconds): float => round($seconds, 1), $timings);
    }

    /**
     * Seconds per test file from the JSON that `integration-shards.php measure`
     * prints.
     *
     * @return array<string, float>
     */
    public static function timingsFromJson(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Expected an object of file paths to seconds.');
        }
        $timings = [];
        foreach ($decoded as $file => $seconds) {
            if (!is_string($file) || (!is_int($seconds) && !is_float($seconds)) || $seconds < 0) {
                throw new RuntimeException('Expected an object of file paths to seconds.');
            }
            $timings[$file] = (float) $seconds;
        }
        return $timings;
    }

    /**
     * The timings file after a run: each measured file gets its new time,
     * summed over the reports, a file not measured keeps its old one, and a
     * file that no longer exists is dropped.
     *
     * @param array<string, float|int> $existing
     * @param list<array<string, float>> $measured
     * @param list<string> $files every integration test file there is now
     * @return array<string, float>
     */
    public static function mergeTimings(array $existing, array $measured, array $files): array
    {
        // One file's cases can be split across reports, so they add up.
        $fresh = [];
        foreach ($measured as $times) {
            foreach ($times as $file => $seconds) {
                $fresh[$file] = ($fresh[$file] ?? 0.0) + (float) $seconds;
            }
        }
        $timings = array_map('floatval', $existing);
        foreach ($fresh as $file => $seconds) {
            $timings[$file] = round($seconds, 1);
        }
        $timings = array_intersect_key($timings, array_flip($files));
        ksort($timings);
        return $timings;
    }

    /**
     * Which tests in a test class's source run in a process of their own: true
     * for all of them, or the names of the methods marked one by one.
     *
     * @return true|list<string>
     */
    public static function isolatedTests(string $source): true|array
    {
        $attributes = '((?:\s*#\[[^\]]*\])*)';
        $wholeClass = '/#\[RunTestsInSeparateProcesses\]' . $attributes
            . '\s*(?:(?:final|abstract|readonly)\s+)*class\b/';
        if (preg_match($wholeClass, $source) === 1) {
            return true;
        }
        preg_match_all(
            '/#\[RunInSeparateProcess\]' . $attributes
                . '\s*(?:(?:public|protected|private|static|final)\s+)*function\s+(\w+)/',
            $source,
            $matches
        );
        return array_values(array_unique($matches[2]));
    }

    /**
     * Whether a test class or a class it extends carries
     * #[RunTestsInSeparateProcesses]. The walk follows parents in the Tests\
     * namespace, whose files sit under tests/ by PSR-4, and stops at the first
     * parent outside it, such as PHPUnit's own TestCase.
     *
     * @param callable(string): string $read returns a file's source
     */
    public static function classRunsIsolated(string $file, callable $read): bool
    {
        $seen = [];
        while ($file !== null && !isset($seen[$file])) {
            $seen[$file] = true;
            $source = $read($file);
            if (self::isolatedTests($source) === true) {
                return true;
            }
            $file = self::parentTestFile($source);
        }
        return false;
    }

    /**
     * The file of the class this source's class extends, when that class is
     * in the Tests\ namespace. The name is resolved as PHP resolves it: fully
     * qualified, through a use import, or in the file's own namespace.
     */
    public static function parentTestFile(string $source): ?string
    {
        if (preg_match('/\bclass\s+\w+\s+extends\s+(\\\\?[\w\\\\]+)/', $source, $extends) !== 1) {
            return null;
        }
        $name = $extends[1];
        if (str_starts_with($name, '\\')) {
            $class = substr($name, 1);
        } else {
            $first = strtok($name, '\\');
            $rest = substr($name, strlen($first));
            preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $source, $uses, PREG_SET_ORDER);
            $class = null;
            foreach ($uses as $use) {
                $alias = $use[2] ?? '';
                if (($alias !== '' ? $alias : substr(strrchr('\\' . $use[1], '\\'), 1)) === $first) {
                    $class = $use[1] . $rest;
                    break;
                }
            }
            if ($class === null) {
                $namespace = preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $source, $ns) === 1 ? $ns[1] . '\\' : '';
                $class = $namespace . $name;
            }
        }
        if (!str_starts_with($class, 'Tests\\')) {
            return null;
        }
        return 'tests/' . str_replace('\\', '/', substr($class, strlen('Tests\\'))) . '.php';
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        if ($values === []) {
            return 1.0;
        }
        sort($values);
        $middle = intdiv(count($values), 2);
        return count($values) % 2 === 1
            ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }
}
