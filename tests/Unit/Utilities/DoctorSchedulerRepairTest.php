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
    private const LINE = '* * * * * cd DIR/intelis && /usr/sbin/runuser -u www-data -- ./cron.sh';

    /** The line before 2026-12: root ran files that www-data can write. */
    private const LINE_AS_ROOT = '* * * * * cd DIR/intelis && ./cron.sh';

    /** Another task, another install's tasks, and a note: none is the doctor's to change. */
    private const OTHERS = "0 1 * * * /usr/local/bin/other-task\n"
        . "* * * * * cd DIR/intelis2 && ./cron.sh\n# * * * * * a note";

    /** www-data has no crontab */
    private const NO_WEB_TAB = '[ "$1" != -u ] || exit 1; ';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/doctor-cron-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/intelis', 0755, true);
        file_put_contents($this->dir . '/intelis/cron.sh', "#!/bin/bash\n");
        // Root's crontab, and a cron service that runs while the file "running" exists
        $this->stub('crontab', 'if [ "$1" = -u ]; then cat "$DIR/web-tab" 2>/dev/null; '
            . 'elif [ "$1" = -l ]; then cat "$DIR/tab"; '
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
            . "INSTALL_PATH=\"\$DIR/intelis\"\nSHARED_FN_VERSION=64\nprint() { :; }\nlog_action() { :; }\n"
            . "as_web_user() { \"\$@\"; }\nown_inside() { :; }\n"
            . "hand_over_task_files() { :; }\ntasks_can_run_as_web_user() { [ ! -e \"\$DIR/not-ready\" ]; }\n"
            . self::functionOf('shared-functions.sh', 'intelis_cron_line')
            . self::functionOf('shared-functions.sh', 'root_task_lines')
            . self::functionOf('shared-functions.sh', 'setup_intelis_cron')
            . self::functionOf('shared-functions.sh', 'scheduler_lines')
            . self::functionOf('shared-functions.sh', 'crunz_lines_to_cron_sh')
            . self::functionOf('shared-functions.sh', 'warn_second_scheduler')
            . self::functionOf('intelis-doctor.sh', 'scheduler_line_count')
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
            'only once a day' => [
                '0 0 * * * cd DIR/intelis && ./cron.sh', true, "Their line is missing from root's crontab.",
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

    /** @return array<string, array{string}> */
    public static function linesAsRoot(): array
    {
        return [
            'as setup wrote it' => [self::LINE_AS_ROOT],
            'next to the new one' => [self::LINE . "\n" . self::LINE_AS_ROOT],
            'with its output sent away' => [self::LINE_AS_ROOT . ' >/dev/null 2>&1'],
            'with its output attached' => [self::LINE_AS_ROOT . '>/dev/null 2>&1'],
            'with a comment' => [self::LINE_AS_ROOT . ' # InteLIS'],
            'as www-data already, with its output sent away' => [self::LINE . ' >/dev/null 2>&1'],
            'with an environment' => [self::LINE_AS_ROOT . ' production'],
            'another schedule' => ['*/2 * * * * cd DIR/intelis/ && ./cron.sh'],
        ];
    }

    #[DataProvider('linesAsRoot')]
    public function testNoLineIsLeftThatRunsTheTasksAsRoot(string $lines): void
    {
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, self::OTHERS . "\n$lines\n"));

        self::assertSame([0, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        $first = (string) file_get_contents("$this->dir/tab");
        self::assertSame(self::OTHERS . "\n" . self::LINE . "\n", str_replace($this->dir, 'DIR', $first));

        self::assertSame([0, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        self::assertSame($first, file_get_contents("$this->dir/tab"), 'the next update changes nothing');
    }

    /** What works today goes on working: the line stays until www-data can do all the tasks need. */
    #[DataProvider('linesThatWork')]
    public function testTheTasksStayAsTheyAreWhenTheWebAccountCannotRunThem(string $line): void
    {
        $before = str_replace('DIR', $this->dir, self::OTHERS . "\n$line\n");
        file_put_contents("$this->dir/tab", $before);
        touch("$this->dir/not-ready");
        touch("$this->dir/running");

        [$status, $said] = $this->inShell('print() { echo "$2"; }; setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame(0, $status);
        self::assertStringContainsString('keep running as root, as before', $said);
        self::assertSame($before, file_get_contents("$this->dir/tab"));
        self::assertSame([0, "Their line is in root's crontab."], $this->inShell('scheduler_entry'));
        self::assertSame([0, ''], $this->inShell('fix_scheduler'));
        self::assertSame($before, file_get_contents("$this->dir/tab"));

        unlink("$this->dir/not-ready");
        $this->inShell('setup_intelis_cron "$INSTALL_PATH"');
        self::assertStringContainsString('runuser', (string) file_get_contents("$this->dir/tab"), 'the next update');
    }

    /** @return array<string, array{string}> */
    public static function linesThatWork(): array
    {
        return [
            'as setup wrote it' => [self::LINE_AS_ROOT],
            'with its output sent away' => [self::LINE_AS_ROOT . ' >/dev/null 2>&1'],
            'with a tab' => ["* * * * * cd DIR/intelis\t&& ./cron.sh"],
        ];
    }

    /** Nothing ran before, so there is nothing to keep, and new lines never run as root. */
    public function testANewInstallationNeverStartsAsRoot(): void
    {
        // OTHERS has an installation next to this one, whose tasks run as root
        $lines = self::OTHERS . "\n#" . self::LINE_AS_ROOT . "\n";
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, $lines));
        touch("$this->dir/not-ready");

        self::assertSame([0, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        self::assertStringEndsWith(
            "\n" . str_replace('DIR', $this->dir, self::LINE) . "\n",
            (string) file_get_contents("$this->dir/tab")
        );
    }

    /** They now write as www-data to what root left, so that is handed over first. */
    public function testTheFilesAreHandedOverWithTheLine(): void
    {
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, self::LINE_AS_ROOT . "\n"));
        $calls = 'hand_over_task_files() { echo "files $1" >> "$DIR/calls"; }
            tasks_can_run_as_web_user() { [ -e "$DIR/seen" ] || echo "check $1" >> "$DIR/calls"; touch "$DIR/seen"; }
            setup_intelis_cron "$INSTALL_PATH"';

        self::assertSame([0, ''], $this->inShell($calls));
        self::assertSame([0, ''], $this->inShell($calls));
        self::assertSame(
            "files $this->dir/intelis\ncheck $this->dir/intelis\n",
            file_get_contents("$this->dir/calls"),
            'once, not at every update'
        );
    }

    /** @return array<string, array{string}> */
    public static function otherForms(): array
    {
        return [
            'by its full path' => ['* * * * * bash DIR/intelis/cron.sh'],
            'from its folder' => ['* * * * * cd DIR/intelis && bash ./cron.sh'],
        ];
    }

    #[DataProvider('otherForms')]
    public function testALineWrittenAnotherWayIsNamed(string $line): void
    {
        $line = str_replace('DIR', $this->dir, $line);
        file_put_contents("$this->dir/tab", "$line\n");

        [, $said] = $this->inShell('print() { echo "$2"; }; setup_intelis_cron "$INSTALL_PATH"');
        self::assertStringContainsString('every task runs more than once', $said);
        self::assertStringContainsString($line, $said);
    }

    /** @return array<string, array{string}> */
    public static function crunzLines(): array
    {
        return [
            'as one server had it' => ['* * * * * cd DIR/intelis/ && ./vendor/bin/crunz schedule:run'],
            'with php and a log' => ['* * * * * cd DIR/intelis && php vendor/bin/crunz schedule:run >> /dev/null 2>&1'],
            'with options' => ['* * * * * cd DIR/intelis && vendor/bin/crunz schedule:run -v --no-ansi > /dev/null'],
            'by its full path' => ["*/5 * * * *\t/usr/bin/php8.4 DIR/intelis/vendor/bin/crunz schedule:run"],
        ];
    }

    /** One server ran every task twice, once as root, because of a line like these. */
    #[DataProvider('crunzLines')]
    public function testCronShReplacesCrunz(string $crunz): void
    {
        $others = "0 3 * * * /usr/local/bin/other\n* * * * * cd DIR/intelis2 && ./vendor/bin/crunz schedule:run\n"
            . "* * * * * cd DIR/dash && ./vendor/bin/crunz schedule:run\n";
        $tabs = ["$crunz\n", "$crunz\n" . self::LINE . "\n", self::LINE . "\n$crunz\n", "$crunz\n$crunz\n"];
        foreach ($tabs as $lines) {
            file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, $others . $lines));
            self::assertSame([0, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
            self::assertSame($others . self::LINE . "\n", $this->tab(), $lines);
        }
    }

    /** While www-data cannot run the tasks, the line that runs as root can be the only one that works. */
    #[DataProvider('crunzLines')]
    public function testNothingChangesWhileTheTasksStillNeedRoot(string $crunz): void
    {
        touch("$this->dir/not-ready");
        $others = ['', self::LINE_AS_ROOT . "\n", self::LINE . "\n", self::LINE . " >/dev/null 2>&1\n"];
        foreach ([...$others, "0 1 * * * cd DIR/intelis && ./cron.sh staging\n" . self::LINE . "\n"] as $cronSh) {
            file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$crunz\n$cronSh"));
            [$status, $said] = $this->inShell('print() { echo "$2"; }; setup_intelis_cron "$INSTALL_PATH"');
            self::assertSame(0, $status);
            self::assertStringNotContainsString('remove', $said, 'the line to remove can be the one that works');
            self::assertSame("$crunz\n$cronSh", $this->tab());
        }

        // The next update, when www-data can
        unlink("$this->dir/not-ready");
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$crunz\n" . self::LINE . "\n"));
        $this->inShell('setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame(self::LINE . "\n", $this->tab());
    }

    /** @return array<string, array{string}> */
    public static function crunzLinesThatDoMore(): array
    {
        return [
            'inside a lock' => [
                "* * * * * flock -n /tmp/x bash -c 'cd DIR/intelis && ./vendor/bin/crunz schedule:run'",
            ],
            'one task only' => ['0 1 * * * cd DIR/intelis && ./vendor/bin/crunz schedule:run --task 3'],
            'a command that depends on the folder' => [
                '* * * * * DIR/intelis/vendor/bin/crunz schedule:run && ./report',
            ],
            'with an unknown option' => ['* * * * * cd DIR/intelis && ./vendor/bin/crunz schedule:run --force'],
        ];
    }

    #[DataProvider('crunzLinesThatDoMore')]
    public function testACrunzLineThatDoesMoreIsLeftAndNamed(string $line): void
    {
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$line\n"));

        [, $said] = $this->inShell('print() { echo "$2"; }; setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame($line . "\n" . self::LINE . "\n", $this->tab());
        self::assertStringContainsString(str_replace('DIR', $this->dir, $line), $said);
    }

    /** @return array<string, array{string, string, int}> */
    public static function crontabs(): array
    {
        return [
            'one line' => [self::LINE, '', 1],
            'none' => ['0 3 * * * /usr/local/bin/refresh -p DIR/intelis -m quick', '', 0],
            'cron.sh and crunz' => [
                self::LINE . "\n* * * * * cd DIR/intelis/ && ./vendor/bin/crunz schedule:run", '', 2,
            ],
            'one more in the crontab of www-data' => [self::LINE, '* * * * * DIR/intelis/cron.sh >> /tmp/log 2>&1', 2],
            'scripts with a similar name' => [
                self::LINE . "\n* * * * * cd DIR/intelis && ./other-cron.sh\n* * * * * DIR/intelis/cron.sh.old\n"
                    . "* * * * * cd DIR/intelis && DIR/dash/cron.sh\n"
                    . '* * * * * cd DIR/intelis && cd DIR/dash && ./cron.sh',
                '', 1,
            ],
            'one task only' => [
                self::LINE . "\n0 1 * * * cd DIR/intelis && ./vendor/bin/crunz schedule:run --task 3", '', 1,
            ],
            'switched off' => [self::LINE . "\n#" . self::LINE, '', 1],
            'other installations and environments' => [
                self::LINE . "\n* * * * * cd DIR/intelis2 && ./cron.sh\n* * * * * cd /old/DIR/intelis && ./cron.sh\n"
                    . '*/5 * * * * cd DIR/intelis && ./cron.sh staging',
                '* * * * * DIR/dash/cron.sh', 1,
            ],
        ];
    }

    #[DataProvider('crontabs')]
    public function testTheLinesThatStartTheTasksAreCounted(string $root, string $web, int $count): void
    {
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$root\n"));
        file_put_contents("$this->dir/web-tab", str_replace('DIR', $this->dir, "$web\n"));

        self::assertSame((string) $count, $this->inShell('scheduler_line_count')[1]);
        $said = $this->inShell('print() { echo "$2"; }; warn_second_scheduler "$INSTALL_PATH"')[1];
        self::assertSame($count > 1, str_contains($said, 'more than once'), $said);
    }

    /** An update stops at any command that fails. Most accounts have no crontab, and then crontab -l fails. */
    public function testAnAccountWithoutACrontabDoesNotStopAnUpdate(): void
    {
        touch("$this->dir/tab");
        $call = 'set -Eeuo pipefail; setup_intelis_cron "$INSTALL_PATH"; setup_intelis_cron "$INSTALL_PATH"; echo done';
        self::assertSame([0, 'done'], $this->inShell($call));
        self::assertSame(self::LINE . "\n", ltrim($this->tab()));
    }

    public function testACommandThatFollowsCrunzIsKept(): void
    {
        $crunz = '* * * * * cd DIR/intelis && ./vendor/bin/crunz schedule:run -v && ./report';
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$crunz\n"));
        self::assertSame([0, ''], $this->inShell('setup_intelis_cron "$INSTALL_PATH"'));
        self::assertSame(self::LINE . " && ./report\n", $this->tab());
    }

    /** A line for one task or for another environment does not run the lab's tasks. */
    public function testOtherRootLinesAreNotTakenForTheScheduler(): void
    {
        touch("$this->dir/not-ready");
        $lines = "0 1 * * * cd DIR/intelis && ./vendor/bin/crunz schedule:run --task 3\n";
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, $lines));
        $this->inShell('setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame($lines . self::LINE . "\n", $this->tab());
    }

    public function testCronIsStartedForTheOlderLineToo(): void
    {
        touch("$this->dir/not-ready");
        file_put_contents("$this->dir/tab", "* * * * * cd $this->dir/intelis && ./vendor/bin/crunz schedule:run\n");
        self::assertSame([0, ''], $this->inShell('fix_scheduler'));
        self::assertFileExists("$this->dir/running");
    }

    /** The repair cannot remove a line of www-data. It must still start a stopped cron. */
    public function testASecondLineDoesNotLeaveCronStopped(): void
    {
        file_put_contents("$this->dir/tab", '');
        file_put_contents("$this->dir/web-tab", "* * * * * $this->dir/intelis/cron.sh\n");
        touch("$this->dir/intelis/cron.sh");

        self::assertSame(1, $this->inShell('fix_scheduler')[0], 'not repaired: two lines are left');
        self::assertFileExists("$this->dir/running");
    }

    private function tab(): string
    {
        return str_replace($this->dir, 'DIR', (string) file_get_contents("$this->dir/tab"));
    }

    public function testACommandThatFollowsTheTasksIsKept(): void
    {
        $line = "* * * * * cd DIR/intelis && ./cron.sh >/dev/null 2>&1 && /usr/local/bin/mine 'Lab  A'";
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$line\n"));

        $this->inShell('setup_intelis_cron "$INSTALL_PATH"; setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame(
            self::LINE . " >/dev/null 2>&1 && /usr/local/bin/mine 'Lab  A'\n",
            str_replace($this->dir, 'DIR', (string) file_get_contents("$this->dir/tab")),
            'one line: the tasks do not start twice'
        );
    }

    public function testALineSwitchedOffForAnotherEnvironmentIsKept(): void
    {
        $lines = '# */5 * * * * cd DIR/intelis && ./cron.sh staging';
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$lines\n"));

        $this->inShell('setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame(
            "$lines\n" . self::LINE . "\n",
            str_replace($this->dir, 'DIR', (string) file_get_contents("$this->dir/tab"))
        );
    }

    public function testALineForAnotherEnvironmentIsNotTheLabsOwn(): void
    {
        file_put_contents("$this->dir/tab", "* * * * * cd $this->dir/intelis && ./cron.sh staging\n");
        touch("$this->dir/running");

        self::assertSame([0, "Their line is missing from root's crontab."], $this->inShell('scheduler_entry'));
    }

    /** Its tasks go on for that environment, and no longer as root. */
    public function testALineForAnotherEnvironmentKeepsIt(): void
    {
        $line = '*/5 * * * * cd DIR/intelis && ./cron.sh staging >/dev/null 2>&1';
        // The new line is there already, as after an update that missed the other one
        file_put_contents("$this->dir/tab", str_replace('DIR', $this->dir, "$line\n" . self::LINE . "\n"));

        $this->inShell('setup_intelis_cron "$INSTALL_PATH"; setup_intelis_cron "$INSTALL_PATH"');
        self::assertSame(
            '*/5 * * * * cd DIR/intelis && /usr/sbin/runuser -u www-data -- ./cron.sh staging >/dev/null 2>&1'
            . "\n" . self::LINE . "\n",
            str_replace($this->dir, 'DIR', (string) file_get_contents("$this->dir/tab"))
        );
    }

    public function testACrontabThatCannotBeSavedIsNotCalledRepaired(): void
    {
        file_put_contents("$this->dir/tab", self::OTHERS . "\n");
        touch("$this->dir/running");
        $this->stub('crontab', self::NO_WEB_TAB
            . 'if [ "$1" = -l ]; then cat "$DIR/tab"; else cat > /dev/null; exit 1; fi');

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
        $this->stub('crontab', self::NO_WEB_TAB
            . 'if [ "$1" = -l ]; then echo "' . $said . '" >&2; exit 1; fi; cat > "$DIR/tab"');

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
        self::assertSame([1, ''], $this->inShell("SHARED_FN_VERSION=63\n$older\nfix_scheduler"));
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
        $this->stub('crontab', self::NO_WEB_TAB . 'if [ "$1" = -l ]; then cat "$DIR/tab"; else cat > /dev/null; fi');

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
