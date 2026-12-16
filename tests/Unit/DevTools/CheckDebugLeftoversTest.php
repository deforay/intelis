<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-debug-leftovers.sh reads the lines a range of commits adds.
 * In CI the checkout is a partial clone, which fetches file contents as git
 * diff reads them, so a failing fetch is a failing diff. The check must fail
 * then, not pass because it found no lines.
 */
final class CheckDebugLeftoversTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../../bin/build/check-debug-leftovers.sh';

    public function testAGitFailureFailsTheCheck(): void
    {
        [$status, $output] = $this->runCheck('0000000000000000000000000000000000000000', 'HEAD');

        self::assertSame(2, $status, $output);
        self::assertStringContainsString('git could not list the added lines', $output);
    }

    public function testARangeWithNoDebuggingPasses(): void
    {
        [$status, $output] = $this->runCheck('HEAD', 'HEAD');

        self::assertSame(0, $status, $output);
    }

    /** @return array{int, string} */
    private function runCheck(string $base, string $head): array
    {
        $command = 'cd ' . escapeshellarg(dirname(self::SCRIPT, 3)) . ' && bash '
            . escapeshellarg(self::SCRIPT) . ' ' . escapeshellarg($base) . ' ' . escapeshellarg($head) . ' 2>&1';
        exec($command, $lines, $status);
        return [$status, implode("\n", $lines)];
    }
}
