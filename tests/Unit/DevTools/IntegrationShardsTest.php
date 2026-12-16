<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\IntegrationShards;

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

    public function testPdfTestsGoOnlyToThePdfShard(): void
    {
        $source = [
            'tests/Integration/APdfTest.php' => '<?php class APdfTest extends PdfOutputTestCase {}',
            'tests/Integration/BTest.php' => '<?php class BTest {}',
            'tests/Integration/CTest.php' => '<?php exec("pdftotext x");',
            'tests/Integration/DTest.php' => '<?php class DTest {}',
        ];
        $read = static fn(string $file): string => $source[$file];
        $files = array_keys($source);

        self::assertSame(
            ['tests/Integration/APdfTest.php', 'tests/Integration/CTest.php'],
            IntegrationShards::filesFor('pdf', 2, $files, [], $read)
        );
        $numbered = array_merge(
            IntegrationShards::filesFor('1', 2, $files, [], $read),
            IntegrationShards::filesFor('2', 2, $files, [], $read)
        );
        sort($numbered);
        self::assertSame(['tests/Integration/BTest.php', 'tests/Integration/DTest.php'], $numbered);
    }

    public function testNumberedShardsSplitByTheRecordedTimes(): void
    {
        $read = static fn(): string => '<?php';
        $files = ['a', 'b', 'c', 'd'];
        $timings = ['a' => 10.0, 'b' => 1.0, 'c' => 10.0, 'd' => 1.0];

        self::assertSame(['a', 'b'], IntegrationShards::filesFor('1', 2, $files, $timings, $read));
        self::assertSame(['c', 'd'], IntegrationShards::filesFor('2', 2, $files, $timings, $read));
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
        file_put_contents($report, <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="ATest" file="$root/tests/Integration/AcceptAllImportedResultsTest.php">
                <testcase name="one" file="$root/tests/Integration/AcceptAllImportedResultsTest.php" time="1.25"/>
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
            ['tests/Integration/AcceptAllImportedResultsTest.php' => 1.3],
            json_decode(implode("\n", $output), true)
        );
    }

    public function testIsolatedTestsAreFoundByTheirAttributes(): void
    {
        $methods = <<<'PHP'
            <?php
            final class ATest extends TestCase
            {
                #[RunInSeparateProcess]
                public function testOne(): void {}

                #[RunInSeparateProcess]
                #[DataProvider('cases')]
                public function testTwo(string $x): void {}

                public function testInProcess(): void {}
            }
            PHP;
        $whole = <<<'PHP'
            <?php
            #[RunTestsInSeparateProcesses]
            #[PreserveGlobalState(false)]
            final class BTest extends TestCase {}
            PHP;

        self::assertSame(['testOne', 'testTwo'], IntegrationShards::isolatedTests($methods));
        self::assertTrue(IntegrationShards::isolatedTests($whole));
        self::assertSame([], IntegrationShards::isolatedTests('<?php final class CTest extends TestCase {}'));
    }

    public function testEachIsolatedTestAlsoCountsItsProcessStart(): void
    {
        $xml = <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="ATest" file="/r/tests/Integration/ATest.php">
                <testcase name="testOne" time="1"/>
                <testsuite name="ATest::testTwo">
                  <testcase name="testTwo with data set &quot;a b&quot;" time="1"/>
                  <testcase name="testTwo with data set &quot;c&quot;" time="1"/>
                </testsuite>
                <testcase name="testInProcess" time="1"/>
              </testsuite>
            </testsuite></testsuites>
            XML;
        $source = "<?php\n#[RunInSeparateProcess]\npublic function testOne() {}\n"
            . "#[RunInSeparateProcess]\npublic function testTwo() {}\n";

        $timings = IntegrationShards::timingsFromJunit([$xml], '/r', static fn(): string => $source);

        $expected = round(4 + 3 * IntegrationShards::ISOLATED_START, 1);
        self::assertSame(['tests/Integration/ATest.php' => $expected], $timings);
        self::assertSame(
            ['tests/Integration/ATest.php' => 4.0],
            IntegrationShards::timingsFromJunit([$xml], '/r'),
            'Without the source, only what JUnit recorded counts.'
        );
    }

    public function testWholeIsolatedClassesAndInheritedIsolatedTestsCountTheStart(): void
    {
        $xml = <<<XML
            <testsuites><testsuite name="all">
              <testsuite name="WholeTest" file="/r/tests/Integration/WholeTest.php">
                <testcase name="testA" file="/r/tests/Integration/WholeTest.php" time="1"/>
                <testcase name="testB" file="/r/tests/Integration/WholeTest.php" time="1"/>
              </testsuite>
              <testsuite name="ChildTest" file="/r/tests/Integration/ChildTest.php">
                <testcase name="testInherited" file="/r/tests/Support/BaseCase.php" time="1"/>
                <testcase name="testOwn" file="/r/tests/Integration/ChildTest.php" time="1"/>
              </testsuite>
              <testsuite name="HeirTest" file="/r/tests/Integration/HeirTest.php">
                <testcase name="testOwn" file="/r/tests/Integration/HeirTest.php" time="1"/>
              </testsuite>
              <testsuite name="WholeChildTest" file="/r/tests/Integration/WholeChildTest.php">
                <testcase name="testPlain" file="/r/tests/Support/BaseCase.php" time="1"/>
              </testsuite>
            </testsuite></testsuites>
            XML;
        $sources = [
            'tests/Integration/HeirTest.php' =>
                "<?php\nnamespace Tests\\Integration;\nuse Tests\\Support\\WholeBase;\n"
                . 'final class HeirTest extends WholeBase {}',
            'tests/Support/WholeBase.php' =>
                "<?php\nnamespace Tests\\Support;\n#[RunTestsInSeparateProcesses]\n"
                . 'abstract class WholeBase extends \\Base {}',
            'tests/Integration/WholeChildTest.php' =>
                "<?php\n#[RunTestsInSeparateProcesses]\nfinal class WholeChildTest extends BaseCase {}",
            'tests/Integration/WholeTest.php' => "<?php\n#[RunTestsInSeparateProcesses]\nfinal class WholeTest {}",
            'tests/Integration/ChildTest.php' => '<?php final class ChildTest extends BaseCase {}',
            'tests/Support/BaseCase.php' =>
                "<?php\n#[RunInSeparateProcess]\npublic function testInherited() {}\npublic function testPlain() {}",
        ];

        $timings = IntegrationShards::timingsFromJunit([$xml], '/r', static fn(string $f): string => $sources[$f]);

        $start = IntegrationShards::ISOLATED_START;
        self::assertSame(
            [
                'tests/Integration/ChildTest.php' => round(2 + $start, 1),
                'tests/Integration/HeirTest.php' => round(1 + $start, 1),
                'tests/Integration/WholeChildTest.php' => round(1 + $start, 1),
                'tests/Integration/WholeTest.php' => round(2 + 2 * $start, 1),
            ],
            $timings
        );
    }

    public function testAParentClassIsFoundTheWayPhpResolvesItsName(): void
    {
        $head = "<?php\nnamespace Tests\\Integration;\n";
        $cases = [
            'use import' => ["use Tests\\Support\\Base;\nfinal class A extends Base {}", 'tests/Support/Base.php'],
            'use alias' => [
                "use Tests\\Support as Sup;\nclass A extends Sup\\Deep\\Base {}",
                'tests/Support/Deep/Base.php',
            ],
            'same namespace' => ['final class A extends Base {}', 'tests/Integration/Base.php'],
            'fully qualified' => ['final class A extends \\Tests\\Support\\Base {}', 'tests/Support/Base.php'],
            'outside Tests' => ["use PHPUnit\\Framework\\TestCase;\nfinal class A extends TestCase {}", null],
            'no parent' => ['final class A {}', null],
        ];
        foreach ($cases as $label => [$body, $expected]) {
            self::assertSame($expected, IntegrationShards::parentTestFile($head . $body), $label);
        }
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
}
