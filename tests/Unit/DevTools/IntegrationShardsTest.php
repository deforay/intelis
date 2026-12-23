<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\IntegrationShards;
use Tests\Unit\DevTools\Isolation\Heir;
use Tests\Unit\DevTools\Isolation\MethodChild;

final class IntegrationShardsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testEveryFileRunsInExactlyOneShard(): void
    {
        $files = array_map(static fn(int $i): string => "tests/Integration/F{$i}Test.php", range(1, 40));
        $timings = [];
        foreach ($files as $i => $file) {
            $timings[$file] = ($i * 7) % 13 + 0.5;
        }

        $shards = IntegrationShards::split($files, $timings, 6);

        self::assertCount(6, $shards);
        $all = array_merge(...$shards);
        sort($all);
        $expected = $files;
        sort($expected);
        self::assertSame($expected, $all);
    }

    public function testLongestFilesAreSpreadSoShardsFinishTogether(): void
    {
        // Round-robin would put both 10s files in shard 1 (20s) and leave
        // shard 2 with 2s.
        $timings = ['a' => 10.0, 'b' => 1.0, 'c' => 10.0, 'd' => 1.0];

        $shards = IntegrationShards::split(array_keys($timings), $timings, 2);

        self::assertSame([['a', 'b'], ['c', 'd']], $shards);
    }

    public function testAFileWithNoTimeCountsAsTheMedian(): void
    {
        // The median of 7, 6 and 1 is 6, so 'new' gets a shard of its own.
        // Counted as 0, 1, the mean or the longest time, it would share one.
        $timings = ['a' => 7.0, 'b' => 6.0, 'c' => 1.0];

        $shards = IntegrationShards::split(['a', 'b', 'c', 'new'], $timings, 3);

        self::assertSame([['a'], ['b', 'c'], ['new']], $shards);
    }

    public function testTheSplitDoesNotDependOnTheOrderFilesAreListedIn(): void
    {
        $timings = ['a' => 3.0, 'b' => 3.0, 'c' => 3.0, 'd' => 1.0, 'e' => 2.0];
        $files = array_keys($timings);

        $forward = IntegrationShards::split($files, $timings, 3);
        $reversed = IntegrationShards::split(array_reverse($files), $timings, 3);

        self::assertSame($forward, $reversed);
    }

    public function testPdfTestsGoOnlyToThePdfShards(): void
    {
        $source = [
            'tests/Integration/APdfTest.php' => '<?php class APdfTest extends PdfOutputTestCase {}',
            'tests/Integration/BTest.php' => '<?php class BTest {}',
            'tests/Integration/CTest.php' => '<?php exec("pdftotext x");',
            'tests/Integration/DTest.php' => '<?php class DTest {}',
        ];
        $read = static fn(string $file): string => $source[$file];
        $files = array_keys($source);

        $run = static function (string ...$shards) use ($files, $read): array {
            $picked = array_merge(...array_map(
                static fn(string $shard): array => IntegrationShards::filesFor($shard, 4, $files, [], $read),
                $shards
            ));
            sort($picked);
            return $picked;
        };

        self::assertSame(['tests/Integration/APdfTest.php', 'tests/Integration/CTest.php'], $run('pdf', '3', '4'));
        self::assertSame(['tests/Integration/BTest.php', 'tests/Integration/DTest.php'], $run('1', '2'));
    }

    public function testPdfShardsSplitByTheRecordedTimes(): void
    {
        $read = static fn(): string => '<?php exec("pdftotext x");';
        $files = ['a', 'b', 'c', 'd'];
        $timings = ['a' => 10.0, 'b' => 9.0, 'c' => 5.0, 'd' => 3.0];

        self::assertSame(['a'], IntegrationShards::filesFor('pdf', 3, $files, $timings, $read));
        self::assertSame(['b'], IntegrationShards::filesFor('2', 3, $files, $timings, $read));
        self::assertSame(['c', 'd'], IntegrationShards::filesFor('3', 3, $files, $timings, $read));
    }

    /** Left with no numbered shard for the other tests, they would silently not run. */
    public function testTooFewShardsForTheOtherTestsIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        IntegrationShards::filesFor('pdf', IntegrationShards::EXTRA_PDF_SHARDS, ['a'], [], static fn(): string => '');
    }

    public function testNumberedShardsSplitByTheRecordedTimes(): void
    {
        $read = static fn(): string => '<?php';
        $files = ['a', 'b', 'c', 'd'];
        $timings = ['a' => 10.0, 'b' => 1.0, 'c' => 10.0, 'd' => 1.0];

        self::assertSame(['a', 'b'], IntegrationShards::filesFor('1', 4, $files, $timings, $read));
        self::assertSame(['c', 'd'], IntegrationShards::filesFor('2', 4, $files, $timings, $read));
    }

    public function testEqualTimesStillSpreadAcrossEveryShard(): void
    {
        $files = array_map(static fn(int $i): string => "f$i", range(1, 12));
        $zero = array_fill_keys($files, 0.0);

        $shards = IntegrationShards::split($files, $zero, 6);

        self::assertSame(array_fill(0, 6, 2), array_map('count', $shards));
    }

    public function testFilesInSubfoldersAreFound(): void
    {
        $root = sys_get_temp_dir() . '/integration-shards-' . bin2hex(random_bytes(4));
        mkdir("$root/tests/Integration/Api", 0777, true);
        touch("$root/tests/Integration/ATest.php");
        touch("$root/tests/Integration/Api/BTest.php");
        touch("$root/tests/Integration/Helper.php");
        try {
            self::assertSame(
                ['tests/Integration/ATest.php', 'tests/Integration/Api/BTest.php'],
                IntegrationShards::testFiles($root)
            );
        } finally {
            unlink("$root/tests/Integration/ATest.php");
            unlink("$root/tests/Integration/Api/BTest.php");
            unlink("$root/tests/Integration/Helper.php");
            rmdir("$root/tests/Integration/Api");
            rmdir("$root/tests/Integration");
            rmdir("$root/tests");
            rmdir($root);
        }
    }

    public function testAFolderLinkedFromOutsideKeepsItsAbsolutePath(): void
    {
        $base = sys_get_temp_dir() . '/integration-shards-' . bin2hex(random_bytes(4));
        mkdir("$base/repo/tests/Integration", 0777, true);
        mkdir("$base/shared");
        touch("$base/shared/ExampleTest.php");
        symlink("$base/shared", "$base/repo/tests/Integration/Shared");
        try {
            $files = IntegrationShards::testFiles("$base/repo");

            self::assertSame([realpath("$base/shared/ExampleTest.php")], $files);
            self::assertFileExists($files[0]);
        } finally {
            unlink("$base/repo/tests/Integration/Shared");
            unlink("$base/shared/ExampleTest.php");
            rmdir("$base/shared");
            rmdir("$base/repo/tests/Integration");
            rmdir("$base/repo/tests");
            rmdir("$base/repo");
            rmdir($base);
        }
    }

    public function testAShardOutsideTheCountIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        IntegrationShards::filesFor('7', 6, ['a'], [], static fn(): string => '');
    }

    public function testTimingsAddUpEveryCaseInAFileIncludingInheritedOnes(): void
    {
        $root = '/work/repo';
        $xml = <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="ATest" file="/work/repo/tests/Integration/ATest.php">
                <testcase name="one" file="/work/repo/tests/Integration/ATest.php" time="1.25"/>
                <testcase name="inherited" file="/work/repo/tests/Support/BaseCase.php" time="3"/>
                <testsuite name="ATest::provided">
                  <testcase name="two" file="/work/repo/tests/Integration/ATest.php" time="0.5"/>
                </testsuite>
              </testsuite>
              <testsuite name="BTest" file="/work/repo/tests/Integration/BTest.php">
                <testcase name="one" file="/work/repo/tests/Integration/BTest.php" time="2"/>
              </testsuite>
            </testsuite></testsuites>
            XML;

        self::assertSame(
            ['tests/Integration/ATest.php' => 4.8, 'tests/Integration/BTest.php' => 2.0],
            IntegrationShards::timingsFromJunit([$xml], $root)
        );
    }

    public function testMeasuredTimesReplaceOldOnesAndKeepTheRest(): void
    {
        $existing = ['a' => 5.0, 'b' => 3.0, 'gone' => 9.0];
        $measured = [['a' => 1.04], ['c' => 2.0]];

        self::assertSame(
            ['a' => 1.0, 'b' => 3.0, 'c' => 2.0],
            IntegrationShards::mergeTimings($existing, $measured, ['a', 'b', 'c'])
        );
    }

    public function testAFileSplitAcrossReportsAddsUp(): void
    {
        self::assertSame(
            ['a' => 5.0],
            IntegrationShards::mergeTimings(['a' => 9.0], [['a' => 2.0], ['a' => 3.0]], ['a'])
        );
    }

    public function testMeasuredTimesAreReadBackFromJson(): void
    {
        self::assertSame(
            ['tests/Integration/ATest.php' => 1.5, 'tests/Integration/BTest.php' => 2.0],
            IntegrationShards::timingsFromJson('{"tests/Integration/ATest.php": 1.5, "tests/Integration/BTest.php": 2}')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function notMeasuredTimes(): iterable
    {
        yield 'a list' => ['[1, 2]'];
        yield 'a text time' => ['{"a": "1"}'];
        yield 'a negative time' => ['{"a": -1}'];
        yield 'not JSON' => ['{"a": 1'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notMeasuredTimes')]
    public function testJsonThatIsNotMeasuredTimesIsRefused(string $json): void
    {
        $this->expectException(\Throwable::class);

        IntegrationShards::timingsFromJson($json);
    }

    public function testMeasureTurnsAJunitReportIntoRepositoryPaths(): void
    {
        $root = realpath(self::ROOT);
        $report = tempnam(sys_get_temp_dir(), 'junit-');
        $heir = Heir::class;
        $child = MethodChild::class;
        // Heir::testOwn runs in its own process, so it also counts the start.
        file_put_contents($report, <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="ATest" file="$root/tests/Integration/AcceptAllImportedResultsTest.php">
                <testcase name="one" file="$root/tests/Integration/AcceptAllImportedResultsTest.php" time="1.25"/>
                <testcase name="testOwn" class="{$heir}" time="1"/>
                <testcase name="testPlain" class="{$child}" time="1"/>
              </testsuite>
            </testsuite></testsuites>
            XML);
        try {
            exec(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/dev/integration-shards.php")
                    . ' measure ' . escapeshellarg($report),
                $output,
                $status
            );
        } finally {
            unlink($report);
        }

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame(
            [
                'tests/Integration/AcceptAllImportedResultsTest.php' =>
                    round(3.25 + IntegrationShards::ISOLATED_START, 1),
            ],
            json_decode(implode("\n", $output), true)
        );
    }

    public function testIsolationIsReadTheWayPhpunitReadsIt(): void
    {
        $cases = [
            'class-wide attribute on a grandparent' => [Heir::class, 'testOwn', true],
            'method attribute on an inherited method' => [MethodChild::class, 'testInherited', true],
            'inherited method with no attribute' => [MethodChild::class, 'testPlain', false],
            'own method with no attribute' => [MethodChild::class, 'testOwn', false],
            'method that no longer exists' => [MethodChild::class, 'testGone', false],
            'class that no longer exists' => ['Tests\\Unit\\DevTools\\Isolation\\Gone', 'testOwn', false],
        ];
        foreach ($cases as $label => [$class, $method, $expected]) {
            self::assertSame($expected, IntegrationShards::runsInSeparateProcess($class, $method), $label);
        }
    }

    public function testEachIsolatedTestAlsoCountsItsProcessStart(): void
    {
        $heir = Heir::class;
        $child = MethodChild::class;
        $xml = <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="{$heir}" file="/r/tests/Integration/HeirTest.php">
                <testcase name="testOwn" class="{$heir}" time="1"/>
              </testsuite>
              <testsuite name="{$child}" file="/r/tests/Integration/ChildTest.php">
                <testsuite name="{$child}::testInherited">
                  <testcase name="testInherited with data set &quot;a b&quot;" class="{$child}" time="1"/>
                  <testcase name="testInherited with data set &quot;c&quot;" class="{$child}" time="1"/>
                </testsuite>
                <testcase name="testPlain" class="{$child}" time="1"/>
                <testcase name="testOwn" class="{$child}" time="1"/>
              </testsuite>
            </testsuite></testsuites>
            XML;

        $timings = IntegrationShards::timingsFromJunit([$xml], '/r', IntegrationShards::runsInSeparateProcess(...));

        $start = IntegrationShards::ISOLATED_START;
        self::assertSame(
            [
                'tests/Integration/ChildTest.php' => round(4 + 2 * $start, 1),
                'tests/Integration/HeirTest.php' => round(1 + $start, 1),
            ],
            $timings
        );
        self::assertSame(
            ['tests/Integration/ChildTest.php' => 4.0, 'tests/Integration/HeirTest.php' => 1.0],
            IntegrationShards::timingsFromJunit([$xml], '/r'),
            'Without the isolation check, only what JUnit recorded counts.'
        );
    }

    public function testTheTimingsFileIsValidAndNamesOnlyFilesThatExist(): void
    {
        $timings = json_decode(
            (string) file_get_contents(self::ROOT . '/tests/integration-timings.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertNotEmpty($timings);
        foreach ($timings as $file => $seconds) {
            self::assertFileExists(self::ROOT . '/' . $file);
            self::assertIsNumeric($seconds);
        }
    }

    public function testTheWorkflowShardsMatchTheShardCount(): void
    {
        $workflow = (string) file_get_contents(self::ROOT . '/.github/workflows/no-conflict-markers.yml');

        self::assertMatchesRegularExpression('/^\s+SHARDS: (\d+)$/m', $workflow);
        preg_match('/^\s+SHARDS: (\d+)$/m', $workflow, $count);
        preg_match('/^\s+shard: \[pdf, ([\d, ]+)\]$/m', $workflow, $matrix);
        self::assertSame(
            range(1, (int) $count[1]),
            array_map('intval', explode(', ', $matrix[1] ?? '')),
            'The matrix must list every shard from 1 to SHARDS, or some test files never run.'
        );
    }

    /** A shard given PDF tests without poppler would skip their checks and still pass. */
    public function testTheWorkflowInstallsPopplerInEveryPdfShard(): void
    {
        $workflow = (string) file_get_contents(self::ROOT . '/.github/workflows/no-conflict-markers.yml');
        preg_match('/^\s+SHARDS: (\d+)$/m', $workflow, $count);
        preg_match('/^\s+READS_PDFS: .*fromJSON\(\'(\[.+\])\'\), matrix\.shard\) \}\}$/m', $workflow, $list);

        $last = (int) $count[1];
        self::assertSame(
            [IntegrationShards::PDF_SHARD, ...range($last - IntegrationShards::EXTRA_PDF_SHARDS + 1, $last)],
            json_decode($list[1] ?? '', true)
        );
        self::assertSame(2, substr_count($workflow, "if: env.READS_PDFS == 'true'"));
    }
}
