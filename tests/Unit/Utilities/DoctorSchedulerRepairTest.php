<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The doctor's repair of the scheduled tasks. It switched off the crontab line
 * that runs them, set up a systemd timer, and then removed that timer as an old
 * one. The next update could not add the line back: it turned the line switched
 * off into one that crontab refuses, and said it had worked.
 */
final class DoctorSchedulerRepairTest extends TestCase
{
    /** DIR stands for the test's own folder. */
    private const LINE = '* * * * * cd DIR/intelis && ./cron.sh';

    /** Another task, another install's tasks, and a note: none is the doctor's to change. */
    private const OTHERS = "0 1 * * * /usr/local/bin/other-task\n"
        . "* * * * * cd DIR/intelis2 && ./cron.sh\n# * * * * * a note";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/doctor-cron-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/intelis', 0755, true);
        file_put_contents($this->dir . '/intelis/cron.sh', "#!/bin/bash\n");
        // Root's crontab, and a cron service that runs while the file "running" exists
        $this->stub('crontab', 'if [ "$1" = -l ]; then cat "$DIR/tab"; '
            . 'else cat > "$DIR/new"; mv "$DIR/new" "$DIR/tab"; fi');
        $this->stub('systemctl', '[ "${!#}" = cron ] || exit 1
            case "$1 $2" in "enable --now") touch "$DIR/running" ;;
                "is-active --quiet") [ -f "$DIR/running" ] ;; esac');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function stub(string $command, string $body): void
    {
        file_put_contents("$this->dir/$command", "#!/bin/bash\n$body\n");
        chmod("$this->dir/$command", 0755);
    }

    private static function functionOf(string $script, string $name): string
    {
        $path = dirname(__DIR__, 3) . "/scripts/$script";
        $range = escapeshellarg("/^$name\\(\\) \\{/,/^}/");
        $function = (string) shell_exec("awk $range " . escapeshellarg($path));
        self::assertNotEmpty($function, "$script has no $name.");
        return $function . "\n";
    }

    /** @return array{int, string} the exit code and what it printed */
    private function inShell(string $call): array
    {
        $script = 'export DIR=' . escapeshellarg($this->dir) . '; export PATH="$DIR:$PATH"' . "\n"
            . "INSTALL_PATH=\"\$DIR/intelis\"\nSHARED_FN_VERSION=55\nprint() { :; }\nlog_action() { :; }\n"
            . self::functionOf('shared-functions.sh', 'setup_intelis_cron')
            . self::functionOf('intelis-doctor.sh', 'scheduler_line_saved')
            . self::functionOf('intelis-doctor.sh', 'scheduler_entry')
            . self::functionOf('intelis-doctor.sh', 'fix_scheduler') . $call;
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        return [$status, implode("\n", $output)];
    }

    /** @return array<string, array{string, bool, string}> */
    public static function machines(): array
    {
        return [
            'the line is there, cron stopped' => [self::LINE, false, 'The cron service is not running.'],
            'the line is there, cron runs' => [self::LINE, true, "Their line is in root's crontab."],
            'the line is switched off' => ['#' . self::LINE, true, "Their line is missing from root's crontab."],
            'the line is switched off and spaced differently' => [
                '  # * * * * *   cd DIR/intelis  &&  ./cron.sh', true,
                "Their line is missing from root's crontab.",
            ],
            'the line is missing' => ['', true, "Their line is missing from root's crontab."],
        ];
    }

    #[DataProvider('machines')]
    public function testTheRepairLeavesTheTasksRunningFromCron(string $line, bool $running, string $said): void
    {
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, self::OTHERS . "\n$line\n"));
        if ($running) {
            touch("$this->dir/running");
        }

        self::assertSame([0, $said], $this->inShell('scheduler_entry'));
        self::assertSame([0, ''], $this->inShell('fix_scheduler'));

        $saved = str_replace($this->dir, 'DIR', (string) file_get_contents("$this->dir/tab"));
        $lines = array_filter(explode("\n", $saved));
        self::assertSame([...explode("\n", self::OTHERS), self::LINE], array_values($lines));
        self::assertSame([0, "Their line is in root's crontab."], $this->inShell('scheduler_entry'));
    }

    public function testACrontabThatCannotBeSavedIsNotCalledRepaired(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS . "\n");
        touch("$this->dir/running");
        $this->stub('crontab', 'if [ "$1" = -l ]; then cat "$DIR/tab"; else cat > /dev/null; exit 1; fi');

        self::assertSame([1, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        self::assertSame([1, ''], $this->inShell('fix_scheduler'));
    }

    /** @return array<string, array{string, int, string}> */
    public static function unreadable(): array
    {
        return ['root has none yet' => ['no crontab for root', 0, self::LINE],
            'reading it failed' => ['cannot read the file', 1, 'the other jobs']];
    }

    /** A crontab that could not be read was taken for an empty one, and root's other jobs were lost. */
    #[DataProvider('unreadable')]
    public function testOnlyAMissingCrontabIsTakenForAnEmptyOne(string $said, int $status, string $kept): void
    {
        file_put_contents("$this->dir/tab", 'the other jobs');
        $this->stub('crontab', 'if [ "$1" = -l ]; then echo "' . $said . '" >&2; exit 1; fi; cat > "$DIR/tab"');

        self::assertSame([$status, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        $saved = str_replace($this->dir, 'DIR', trim((string) file_get_contents("$this->dir/tab")));
        self::assertSame($kept, $saved);
    }

    /** Offline, the doctor runs with the shared functions an earlier run saved. */
    public function testAnOlderSharedFunctionIsNeverUsed(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS . "\n");
        touch("$this->dir/running");

        $older = 'setup_intelis_cron() { echo "* * * * * cd $DIR/intelis && ./cron.sh" | crontab -; }';
        self::assertSame([1, ''], $this->inShell("SHARED_FN_VERSION=54\n$older\nfix_scheduler"));
        self::assertSame(self::OTHERS . "\n", file_get_contents("$this->dir/tab"), "root's other jobs stay");
    }

    /** The other jobs are filtered before they are written back: a filter that fails writes nothing. */
    public function testAFilterThatFailsLeavesTheCrontabAsItWas(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS);
        // It reads its input first: a writer left without a reader reports a broken pipe.
        $this->stub('awk', 'cat > /dev/null; exit 137');

        self::assertSame([1, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        self::assertSame(self::OTHERS, file_get_contents("$this->dir/tab"));
    }

    public function testAnInstallWithoutItsTaskScriptIsNotCalledRepaired(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS . "\n");
        touch("$this->dir/running");
        unlink("$this->dir/intelis/cron.sh");

        self::assertSame([1, ''], $this->inShell('fix_scheduler'));
        self::assertSame(self::OTHERS . "\n", file_get_contents("$this->dir/tab"), 'no line that can only fail');
    }

    public function testALineThatWasNotKeptIsNotCalledRepaired(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS . "\n");
        touch("$this->dir/running");
        $this->stub('crontab', 'if [ "$1" = -l ]; then cat "$DIR/tab"; else cat > /dev/null; fi');

        self::assertSame([1, ''], $this->inShell('fix_scheduler'));
    }

    /** Setup and update go on without the tasks, so their last words have to say so. */
    #[DataProvider('scriptsThatAddTheTasks')]
    public function testARunThatCouldNotAddTheTasksEndsBySayingSo(string $script, string $before, string $last): void
    {
        $code = (string) file_get_contents(dirname(__DIR__, 3) . "/scripts/$script");
        self::assertSame(1, preg_match("/$before\\n *setup_intelis_cron .*\\n/", $code, $adding));
        $end = substr($code, (int) strrpos($code, $last));
        preg_match_all('/^(?:if [^\n]*\n(?:  [^\n]*\n)+fi|\$\w+ \|\| warn_[^\n]*)$/m', $end, $blocks);
        $said = array_values(array_filter(
            $blocks[0],
            static fn(string $block): bool => str_contains($block, 'warn_scheduled_tasks_not_set_up')
        ));
        self::assertCount(1, $said, 'said after the last good news');

        $run = fn(int $status): array => $this->inShell(
            "declare -a instances_without_cron=()\nlis_path='/srv/lab(A)'\nprint() { echo \"\$2\"; }\n"
            . "setup_intelis_cron() { return $status; }\n"
            . self::functionOf('shared-functions.sh', 'warn_scheduled_tasks_not_set_up') . "$adding[0]\n"
            // An update of several installs has moved on to the next one by the end.
            . ($script === 'upgrade.sh' ? "lis_path=/srv/next\n" : '') . $said[0]
        );

        self::assertStringContainsString('could not be set up for /srv/lab(A).', $run(1)[1]);
        self::assertStringContainsString('sudo intelis update -p /srv/lab\(A\)', $run(1)[1]);
        self::assertSame([0, ''], $run(0));
    }

    /** @return array<string, array{string, string, string}> */
    public static function scriptsThatAddTheTasks(): array
    {
        return ['setup' => ['setup.sh', 'scheduled_tasks_on=true', 'Setup is complete.'],
            'update' => ['upgrade.sh', '# Cron job setup', 'Total time:']];
    }
}
