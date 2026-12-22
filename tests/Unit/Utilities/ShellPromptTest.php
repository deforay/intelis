<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The questions scripts/shared-functions.sh asks, on a real terminal.
 *
 * The list of instances to update once answered itself with "all" in three
 * ways: DEBIAN_FRONTEND set for apt, Esc in the gum list, and Ctrl+C. gum is a
 * stand-in here that returns the exit codes the real one does.
 */
final class ShellPromptTest extends TestCase
{
    private const FUNCTIONS = [
        'ui_interactive', 'ui_unattended', 'ui_renderer', 'ask_yes_no', 'ask_choice', 'ask_multi',
        '_ui_can_ask', '_ui_gum_failed', '_ui_read_line', '_ui_answered', 'ask_text', 'ask_password',
    ];
    private const PICK = 'mapfile -t got < <(ask_multi "Which?" one two three); echo "got: ${got[*]}."';
    private const ASKS = 'enter for all: ';

    private string $dir;

    protected function setUp(): void
    {
        exec('command -v python3 && bash -c "((BASH_VERSINFO[0] >= 4))"', $out, $status);
        if ($status !== 0) {
            $this->markTestSkipped('Needs python3 and bash 4 or later.');
        }
        $this->dir = sys_get_temp_dir() . '/shell-prompt-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/bin', 0700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function typedPicks(): array
    {
        return [
            'one' => ['2', 'two'],
            'commas' => ['1,2', 'one two'],
            'a space' => ['1 2', 'one two'],
            'both' => [' 1, 3 ', 'one three'],
            'a leading zero' => ['03', 'three'],
            'twice the same' => ['2,2', 'two'],
            'enter' => ['', 'one two three'],
            'all' => ['All', 'one two three'],
        ];
    }

    #[DataProvider('typedPicks')]
    public function testOnlyWhatWasTypedIsPicked(string $typed, string $picked): void
    {
        foreach (['', 'DEBIAN_FRONTEND=noninteractive'] as $environment) {
            $out = $this->type($environment, self::PICK, self::ASKS, $typed . '\r');
            $this->assertStringContainsString("got: $picked.", $out, $environment);
        }
    }

    /** @return array<string, array{string}> */
    public static function slips(): array
    {
        return [[','], ['1,,3'], ['1,'], ['1, ,3'], ['4'], ['0'], ['12'], ['x'], ['18446744073709551617']];
    }

    #[DataProvider('slips')]
    public function testASlipIsAskedAgain(string $typed): void
    {
        $out = $this->type('', self::PICK, self::ASKS, $typed . '\r', self::ASKS, '2\r');

        $this->assertSame(2, substr_count($out, self::ASKS), $out);
        $this->assertStringContainsString('got: two.', $out);
    }

    public function testAnEndedTerminalPicksNothing(): void
    {
        $this->assertStringContainsString('got: .', $this->type('', self::PICK, self::ASKS, '\x04'));
    }

    public function testAnUnattendedRunIsNeverAsked(): void
    {
        $script = self::PICK . '; ask_yes_no "Sure?" no || echo "answer: no"; '
            . 'ask_choice c b "Kind?" a:A:x b:B:y; echo "kind: $c"';
        foreach (['INTELIS_UNATTENDED=1', 'CI=true'] as $environment) {
            $out = $this->type($environment, $script);
            $this->assertStringContainsString('got: one two three.', $out);
            $this->assertStringContainsString('answer: no', $out);
            $this->assertStringContainsString('kind: b', $out);
            $this->assertStringNotContainsString('Sure?', $out);
            $this->assertStringContainsString('exit=0', $out);
        }
    }

    public function testEscInTheGumListNeverPicksEverything(): void
    {
        $this->gum('[ -e "$0.asked" ] && { echo two; exit 0; }; touch "$0.asked"; exit 1');
        $out = $this->type('', self::PICK);

        $this->assertStringContainsString('got: two.', $out);
        $this->assertStringContainsString('Esc picks nothing', $out);
    }

    /** @return array<string, array{string}> */
    public static function questions(): array
    {
        return [
            'list' => [self::PICK],
            'menu' => ['ask_choice c b "Kind?" a:A:x b:B:y'],
            'yes or no' => ['ask_yes_no "Sure?" yes || true'],
            'text' => ['ask_text t fallback "Name?"'],
            'password' => ['ask_password p "Password" ""'],
        ];
    }

    /** gum catches the key itself, so the run went on with the default. */
    #[DataProvider('questions')]
    public function testCtrlCInGumStopsTheRun(string $question): void
    {
        $this->gum('exit 130');
        $out = $this->type('', $question . '; echo "went on"');

        $this->assertStringContainsString('Stopped.', $out);
        $this->assertStringNotContainsString('went on', $out);
        $this->assertStringNotContainsString('exit=0', $out);
        $this->assertStringNotContainsString('TIMED OUT', $out);
    }

    public function testABrokenGumFallsBackToThePlainQuestion(): void
    {
        $this->gum('exit 2');
        $out = $this->type('', self::PICK, self::ASKS, '3\r');

        $this->assertStringContainsString('got: three.', $out);
    }

    private function gum(string $body): void
    {
        file_put_contents($this->dir . '/bin/gum', "#!/bin/bash\n$body\n");
        chmod($this->dir . '/bin/gum', 0700);
    }

    /** What the terminal showed while $script ran, with an answer typed at each question. */
    private function type(string $environment, string $script, string ...$steps): string
    {
        $root = dirname(__DIR__, 3);
        $shared = (string) file_get_contents($root . '/scripts/shared-functions.sh');
        $code = "unset CI INTELIS_UNATTENDED INTELIS_UI DEBIAN_FRONTEND\n"
            . 'export PATH=' . escapeshellarg($this->dir . '/bin') . ":\$PATH $environment\n"
            // Plain questions unless the test brings its gum: this machine can have a real one.
            . (is_file($this->dir . '/bin/gum') ? '' : "export INTELIS_UI=plain\n")
            . "print() { echo \"\$2\"; }\nlog_action() { :; }\n";
        foreach (self::FUNCTIONS as $name) {
            $this->assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}$/ms', $shared, $m), $name);
            $code .= $m[0] . "\n";
        }
        file_put_contents($this->dir . '/script.sh', $code . $script . "\n");
        $command = ['python3', '-I', $root . '/tests/Support/type-at-prompt.py', $this->dir . '/script.sh', ...$steps];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $out);

        return implode("\n", $out);
    }
}
