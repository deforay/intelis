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

    public function testAnUntrackedFileWithAnUnusualNameIsStillRead(): void
    {
        // A repository of its own, so no other test sees the file.
        $repo = sys_get_temp_dir() . '/debug-check-' . bin2hex(random_bytes(4));
        mkdir("$repo/app", 0777, true);
        $git = 'cd ' . escapeshellarg($repo) . ' && git -c user.name=t -c user.email=t@example.invalid';
        exec("$git init -q && touch app/.keep && git add app && $git commit -qm base"
            . ' && git update-ref refs/remotes/origin/master HEAD 2>&1', $setup, $setupStatus);
        self::assertSame(0, $setupStatus, implode("\n", $setup));
        // Built from pieces, or the pre-commit hook would flag this test itself.
        $stop = 'di' . "e('left in');";
        file_put_contents("$repo/app/é-left.php", "<?php\n$stop\n");
        try {
            $check = 'bash ' . escapeshellarg((string) realpath(self::SCRIPT));
            exec('cd ' . escapeshellarg($repo) . " && $check 2>&1", $lines, $status);
        } finally {
            exec('rm -rf ' . escapeshellarg($repo));
        }

        self::assertSame(1, $status, implode("\n", $lines));
        self::assertStringContainsString($stop, implode("\n", $lines));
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
