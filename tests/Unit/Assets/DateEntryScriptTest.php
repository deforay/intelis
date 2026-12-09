<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;

/**
 * public/assets/js/date-entry.js, tested by date-entry.test.cjs with Node's
 * own test runner. This test runs that file, so the PHPUnit suite and CI run it.
 *
 * Without Node the test skips on a developer machine. On CI it fails, because
 * a skip there would pass with the script untested.
 */
final class DateEntryScriptTest extends TestCase
{
    public function testTheDateEntryScriptPassesItsTests(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            if (getenv('CI') !== false && getenv('CI') !== '') {
                self::fail('Node is not installed, so date-entry.js cannot be tested.');
            }
            self::markTestSkipped('Node is not installed.');
        }

        $command = escapeshellarg($node) . ' --test --test-reporter=tap '
            . escapeshellarg(__DIR__ . '/date-entry.test.cjs') . ' 2>&1';
        exec($command, $output, $code);
        $report = implode("\n", $output);

        self::assertSame(0, $code, $report);
        // A file that loads no tests also exits 0.
        self::assertMatchesRegularExpression('/^# pass [1-9]\d*$/m', $report, $report);
        self::assertMatchesRegularExpression('/^# fail 0$/m', $report, $report);
    }
}
