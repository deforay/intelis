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

        $this->assertStringContainsString('Switching to PHP 8.5', $screen);
        $this->assertMatchesRegularExpression('/Switching to PHP 8\.5\s+\d+s/', $screen);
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
