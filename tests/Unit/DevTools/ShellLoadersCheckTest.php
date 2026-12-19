<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-shell-loaders.php, run on a copy of the scripts with one
 * change made to it, as a push would run it on the real ones.
 */
final class ShellLoadersCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->dir = sys_get_temp_dir() . '/shell-loaders-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/scripts', 0755, true);
        foreach (glob("$root/scripts/*.sh") ?: [] as $script) {
            copy($script, $this->dir . '/scripts/' . basename($script));
        }
        copy("$root/intelis", $this->dir . '/intelis');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{status: int, output: string} */
    private function check(): array
    {
        $env = ['SHELL_LOADERS_ROOT' => $this->dir, 'SHIP_BASE' => '', 'PATH' => (string) getenv('PATH')];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/build/check-shell-loaders.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
            $env
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['status' => proc_close($process), 'output' => (string) $output];
    }

    private function edit(string $script, string $from, string $to): void
    {
        $path = $this->dir . '/' . $script;
        $text = (string) file_get_contents($path);
        $this->assertSame(1, substr_count($text, $from), "$script holds the text to change once");
        file_put_contents($path, str_replace($from, $to, $text));
    }

    public function testTheScriptsAsTheyArePass(): void
    {
        $run = $this->check();

        $this->assertSame(0, $run['status'], $run['output']);
    }

    public function testALoadWithoutTheCheckFails(): void
    {
        $this->edit('scripts/upgrade.sh', "intelis_require_trusted_shared_fn \"\$SHARED_FN_PATH\"\n", '');

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('scripts/upgrade.sh:', $run['output']);
        $this->assertStringContainsString('without checking who could have changed it', $run['output']);
    }

    /** A second load is not covered by the check above the first, even under the same comment. */
    public function testASecondLoadNeedsItsOwnCheck(): void
    {
        $this->edit(
            'scripts/upgrade.sh',
            "\nintelis_require_shared_fn_version ",
            "\n# Source the shared functions\nsource \"\$SHARED_FN_PATH\"\nintelis_require_shared_fn_version "
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertSame(1, substr_count($run['output'], 'scripts/upgrade.sh:'), $run['output']);
    }

    /** @return array<string, array{string}> */
    public static function otherSpellings(): array
    {
        return [
            'unquoted' => ['source $SHARED_FN_PATH'],
            'dot, braces' => ['. "${SHARED_FN_PATH}"'],
            'unquoted, then a semicolon' => ['source $SHARED_FN_PATH;'],
        ];
    }

    /** However it is spelled, it is still a load. */
    #[DataProvider('otherSpellings')]
    public function testALoadSpelledAnotherWayWithoutTheCheckFails(string $load): void
    {
        $this->edit(
            'scripts/upgrade.sh',
            "intelis_require_trusted_shared_fn \"\$SHARED_FN_PATH\"\n# Source the shared functions\n"
                . "source \"\$SHARED_FN_PATH\"\n",
            "# Source the shared functions\n$load\n"
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('scripts/upgrade.sh:', $run['output']);
    }

    /** @return array<string, array{string}> */
    public static function inlineLoads(): array
    {
        return [
            'after then' => ['if [ -r "$SHARED_FN_PATH" ]; then source "$SHARED_FN_PATH"; fi'],
            'after &&' => ['[ -r "$SHARED_FN_PATH" ] && . "$SHARED_FN_PATH"'],
            'after a semicolon' => ['true; source $SHARED_FN_PATH'],
            'twice on one line' => ['source "$SHARED_FN_PATH"; source "$SHARED_FN_PATH"'],
        ];
    }

    /** Behind the check or not, a load inside another command is one the check cannot be seen to cover. */
    #[DataProvider('inlineLoads')]
    public function testALoadInsideAnotherCommandFails(string $line): void
    {
        $this->edit(
            'scripts/upgrade.sh',
            "\nintelis_require_shared_fn_version ",
            "\n$line\nintelis_require_shared_fn_version "
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('inside another command', $run['output']);
    }

    /** One check above a line covers one load, not two. */
    public function testTwoLoadsAfterOneCheckFail(): void
    {
        $this->edit(
            'scripts/upgrade.sh',
            "# Source the shared functions\nsource \"\$SHARED_FN_PATH\"\n",
            "# Source the shared functions\nsource \"\$SHARED_FN_PATH\"; source \"\$SHARED_FN_PATH\"\n"
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('inside another command', $run['output']);
    }

    /** Words in a message or a comment are not a load. */
    public function testALoadInACommentIsNotOne(): void
    {
        $this->edit(
            'scripts/upgrade.sh',
            "\nintelis_require_shared_fn_version ",
            "\n# then source \"\$SHARED_FN_PATH\" by hand\ntrue # source \"\$SHARED_FN_PATH\" here\n"
                . "intelis_require_shared_fn_version "
        );

        $run = $this->check();

        $this->assertSame(0, $run['status'], $run['output']);
    }

    public function testTheDoctorLoadsOnlyInsideTheCheck(): void
    {
        $this->edit(
            'scripts/intelis-doctor.sh',
            "HAVE_SHARED=false\n",
            "HAVE_SHARED=false\nsource \"\$SHARED_FN_PATH\" 2>/dev/null || true\n"
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('scripts/intelis-doctor.sh:', $run['output']);
    }

    public function testTheDoctorWithoutTheCheckFails(): void
    {
        $this->edit(
            'scripts/intelis-doctor.sh',
            'if [ -r "$SHARED_FN_PATH" ] && intelis_shared_fn_trusted "$SHARED_FN_PATH"; then',
            'if [ -r "$SHARED_FN_PATH" ]; then'
        );

        $run = $this->check();

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString('scripts/intelis-doctor.sh:', $run['output']);
    }
}
