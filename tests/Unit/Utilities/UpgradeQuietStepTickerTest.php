<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * capture_with_ticker in scripts/upgrade.sh, run through bash.
 *
 * The upgrade ran switch-php inside $(...). While apt installed a dozen PHP
 * packages the screen showed nothing for minutes, and an operator could not
 * tell the update from a hang.
 */
final class UpgradeQuietStepTickerTest extends TestCase
{
    private const SCRIPT = '/scripts/upgrade.sh';

    public function testItKeepsTheOutputAndTheExitStatus(): void
    {
        $out = self::bash(
            'capture_with_ticker "Working" bash -c "echo on-stdout; echo on-stderr >&2; exit 3"; '
            . 'echo "rc=$?"; printf "%s\n" "$captured_out"'
        );

        $this->assertSame(['rc=3', 'on-stdout', 'on-stderr'], $out);
    }

    /**
     * Under `curl ... | bash` stdin is the rest of the upgrade script. A
     * command that reads stdin must get nothing, not the script.
     */
    public function testTheCommandDoesNotReadTheCallersInput(): void
    {
        $out = self::bash(
            'echo script-text | { capture_with_ticker "Working" cat; echo "rc=$?"; printf "[%s]\n" "$captured_out"; }'
        );

        $this->assertSame(['rc=0', '[]'], $out);
    }

    public function testATerminalSeesTheStepWhileItRuns(): void
    {
        $screen = self::onTerminal('capture_with_ticker "Switching to PHP 8.5" sleep 2');

        preg_match_all('/Switching to PHP 8\.5\s+(\d+)s/', $screen, $ticks);
        $this->assertGreaterThanOrEqual(
            2,
            count(array_unique($ticks[1])),
            "The elapsed time moves while the step runs. Screen: $screen"
        );
    }

    /**
     * Ctrl-C ends what the command started as well. apt-get runs as a child
     * of switch-php, and left running it keeps the dpkg lock while the
     * operator runs the update again.
     */
    public function testCtrlCStopsWhatTheCommandStarted(): void
    {
        $marker = sys_get_temp_dir() . '/ticker-' . bin2hex(random_bytes(6));
        $child = 'sleep 3; touch ' . escapeshellarg($marker);
        $script = self::functions()
            . 'capture_with_ticker "Working" bash -c ' . escapeshellarg("bash -c '$child'; true");

        // exec makes the pid bash's own, and the signal reaches it as Ctrl-C
        // reaches the upgrade: the foreground shell, waiting on the step.
        $process = proc_open(
            'exec bash -c ' . escapeshellarg($script),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        sleep(1);
        exec('kill -INT ' . (int) proc_get_status($process)['pid']);
        proc_close($process);
        sleep(4);
        $survived = file_exists($marker);
        @unlink($marker);

        $this->assertFalse($survived, 'The grandchild was stopped with the step.');
    }

    public function testEveryPhpSwitchShowsTheTicker(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . self::SCRIPT);
        $calls = preg_match_all('/^\s*(?:if ! )?capture_with_ticker "[^"]+" switch-php /m', $source);

        $this->assertSame(3, $calls, 'The switch, its retry and the switch back each show the ticker.');
        $this->assertDoesNotMatchRegularExpression(
            '/\$\(\s*switch-php/',
            $source,
            'No switch-php runs silently in $(...).'
        );
    }

    /** @return list<string> */
    private static function bash(string $calls): array
    {
        exec('bash -c ' . escapeshellarg(self::functions() . $calls) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        return $output;
    }

    /** Run under a pseudo-terminal, as an operator's ssh session is, and return the screen. */
    private static function onTerminal(string $calls): string
    {
        $file = tempnam(sys_get_temp_dir(), 'ticker');
        self::assertIsString($file);
        file_put_contents($file, self::functions() . $calls . "\n");
        $command = PHP_OS_FAMILY === 'Darwin'
            ? 'script -q /dev/null bash ' . escapeshellarg($file)
            : 'script -qec ' . escapeshellarg('bash ' . escapeshellarg($file)) . ' /dev/null';
        if (trim((string) shell_exec('command -v script')) === '') {
            unlink($file);
            self::markTestSkipped('script(1) is not installed.');
        }
        $screen = (string) shell_exec($command . ' </dev/null 2>&1');
        unlink($file);
        return $screen;
    }

    private static function functions(): string
    {
        $root = dirname(__DIR__, 3);
        $functions = '';
        $wanted = [
            [self::SCRIPT, 'tick_while_running'],
            [self::SCRIPT, 'capture_with_ticker'],
            ['/scripts/shared-functions.sh', 'format_duration'],
        ];
        foreach ($wanted as [$file, $name]) {
            $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
            $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg($root . $file));
            self::assertNotEmpty($function, "$file has no $name.");
            $functions .= $function . "\n";
        }
        return $functions;
    }
}
