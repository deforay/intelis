<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scripts in public/assets/js that have tests: each *.test.cjs file in
 * this folder, run with Node's own test runner. This test runs those files,
 * so the PHPUnit suite and CI run them.
 *
 * Without Node the test skips on a developer machine. On CI it fails, because
 * a skip there would pass with the scripts untested.
 */
final class BrowserScriptsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scriptTestFiles(): iterable
    {
        foreach (glob(__DIR__ . '/*.test.cjs') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('scriptTestFiles')]
    public function testTheScriptPassesItsTests(string $file): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            if (getenv('CI') !== false && getenv('CI') !== '') {
                self::fail('Node is not installed, so ' . basename($file) . ' cannot run.');
            }
            self::markTestSkipped('Node is not installed.');
        }

        $command = escapeshellarg($node) . ' --test --test-reporter=tap ' . escapeshellarg($file) . ' 2>&1';
        exec($command, $output, $code);
        $report = implode("\n", $output);

        self::assertSame(0, $code, $report);
        // A file that loads no tests also exits 0.
        self::assertMatchesRegularExpression('/^# pass [1-9]\d*$/m', $report, $report);
        self::assertMatchesRegularExpression('/^# fail 0$/m', $report, $report);
    }
}
