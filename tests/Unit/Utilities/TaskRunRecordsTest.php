<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\TaskRunRecords;
use Crunz\Schedule;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each scheduled task's runs are recorded in a file of its own, and a task is
 * late when a scheduled time passed, a grace period ago, with no success since.
 */
final class TaskRunRecordsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/task-runs-' . getmypid() . '-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function testARunIsRecordedFromStartToEnd(): void
    {
        $records = new TaskRunRecords($this->dir);

        $this->assertTrue($records->started('sample-codes', 'php bin/x.php', 42, 1000));
        $this->assertSame(['pid' => 42, 'started' => 1000], $records->read('sample-codes')['running']);

        $this->assertTrue($records->finished('sample-codes', 1000, 1003, 0));
        $record = $records->read('sample-codes');
        $this->assertArrayNotHasKey('running', $record);
        $this->assertSame(['started' => 1000, 'ended' => 1003, 'seconds' => 3, 'exit' => 0], $record['last']);
        $this->assertSame($record['last'], $record['last_success']);
        $this->assertSame(1000, $record['since']);
    }

    public function testAFailureKeepsTheEndOfItsOutputAndTheLastSuccess(): void
    {
        $records = new TaskRunRecords($this->dir);
        $records->finished('db-backup', 1000, 1010, 0);

        $records->finished('db-backup', 2000, 2001, 2, str_repeat('a', 10000) . 'END', 'disk full');

        $record = $records->read('db-backup');
        $this->assertSame(2, $record['last']['exit']);
        $this->assertSame(1000, $record['last_success']['started']);
        $this->assertSame('disk full', $record['last_failure']['stderr']);
        $this->assertSame(TaskRunRecords::OUTPUT_KEPT, strlen($record['last_failure']['stdout']));
        $this->assertStringEndsWith('END', $record['last_failure']['stdout']);
    }

    public function testOnlyTheLatestRunsAreKept(): void
    {
        $records = new TaskRunRecords($this->dir);
        for ($i = 1; $i <= TaskRunRecords::RUNS_KEPT + 5; $i++) {
            $records->finished('vl-suppression', $i * 60, $i * 60 + 1, 0);
        }

        $runs = $records->read('vl-suppression')['runs'];

        $this->assertCount(TaskRunRecords::RUNS_KEPT, $runs);
        $this->assertSame((TaskRunRecords::RUNS_KEPT + 5) * 60, $runs[0]['started'], 'newest first');
    }

    public function testANameThatIsNotAFileNameIsRefused(): void
    {
        $records = new TaskRunRecords($this->dir);

        $this->assertFalse($records->started('../escape', 'x', 1, 1));
        $this->assertFalse($records->started('Upper', 'x', 1, 1));
        $this->assertNull($records->read('../escape'));
        $this->assertFileDoesNotExist(dirname($this->dir) . '/escape.json');
    }

    public function testSinceIsTheFirstRunOfAnyTask(): void
    {
        $records = new TaskRunRecords($this->dir);
        $this->assertNull($records->since());

        $records->started('b', 'x', 1, 5000);
        $records->started('a', 'x', 1, 3000);

        $this->assertSame(3000, $records->since());
    }

    /** @return array<string, array{string, string, string}> */
    public static function dueTimes(): array
    {
        return [
            // Every minute: 35 minutes of grace, past the 30 an upgrade may pause the scheduler
            'every minute' => ['* * * * *', '2026-12-18 10:00:30', '2026-12-18 09:25:00'],
            // Every five minutes: still the shortest grace
            'every five minutes' => ['*/5 * * * *', '2026-12-18 10:00:00', '2026-12-18 09:25:00'],
            // Once a day: an hour of grace
            'daily, more than an hour after' => ['45 0 * * *', '2026-12-18 02:00:00', '2026-12-18 00:45:00'],
            'daily, within the hour' => ['45 0 * * *', '2026-12-18 01:30:00', '2026-12-17 00:45:00'],
            'every six hours' => ['0 */6 * * *', '2026-12-18 07:30:00', '2026-12-18 06:00:00'],
        ];
    }

    #[DataProvider('dueTimes')]
    public function testLastDue(string $cron, string $now, string $due): void
    {
        $this->assertSame(self::at($due)->getTimestamp(), TaskRunRecords::lastDue($cron, self::at($now)));
    }

    public function testAnUnreadableExpressionIsNeverDue(): void
    {
        $this->assertNull(TaskRunRecords::lastDue('not cron', self::at('2026-12-18 10:00')));
    }

    public function testLate(): void
    {
        $now = self::at('2026-12-18 02:00:00');
        $due = self::at('2026-12-18 00:45:00')->getTimestamp();
        $since = self::at('2026-12-01')->getTimestamp();
        $success = static fn (int $at): array => ['last_success' => ['started' => $at]];

        $this->assertNull(TaskRunRecords::late('45 0 * * *', null, null, $now), 'nothing recorded anywhere yet');
        $this->assertNull(TaskRunRecords::late('45 0 * * *', null, $due + 1, $now), 'due before the records began');
        $this->assertNull(
            TaskRunRecords::late('45 0 * * *', $success($due + 5), $since, $now),
            'succeeded after its time'
        );
        $alive = static fn (int $pid): bool => $pid === 4242;
        $running = static fn (int $at, int $pid = 4242): array => ['running' => ['pid' => $pid, 'started' => $at]];
        $this->assertNull(
            TaskRunRecords::late('45 0 * * *', $running($due + 5), $since, $now, $alive),
            'still running the run that was due'
        );
        $this->assertSame(
            ['due' => $due, 'last_success' => null],
            TaskRunRecords::late('45 0 * * *', $running($due + 5, 999), $since, $now, $alive),
            'its process has gone, as after a reboot'
        );
        $this->assertSame(
            ['due' => $due, 'last_success' => null],
            TaskRunRecords::late(
                '45 0 * * *',
                $running($due + 600) + ['last' => ['started' => $due + 5, 'exit' => 1]],
                $since,
                $now,
                $alive
            ),
            'a retry after a failed run since its time'
        );

        $this->assertSame(
            ['due' => $due, 'last_success' => $due - 86400],
            TaskRunRecords::late('45 0 * * *', $success($due - 86400), $since, $now),
            'last success the day before'
        );
        $this->assertSame(
            ['due' => $due, 'last_success' => null],
            TaskRunRecords::late('45 0 * * *', null, $since, $now),
            'never ran'
        );
        $this->assertSame(
            ['due' => $due, 'last_success' => null],
            TaskRunRecords::late('45 0 * * *', $running($due - 86400), $since, $now, $alive),
            'a run left from the day before'
        );
    }

    public function testTheTaskNameIsReadFromTheWrappedCommand(): void
    {
        $wrapper = '/srv/intelis/bin/scheduled-task.php';
        $this->assertSame('db-backup', TaskRunRecords::taskName("/usr/bin/php {$wrapper} db-backup -- /usr/bin/php x"));
        $this->assertSame('sts-sync', TaskRunRecords::taskName("A=1 B=2 php {$wrapper} sts-sync -- composer run"));
        $this->assertNull(TaskRunRecords::taskName('/usr/bin/php /srv/intelis/bin/health.php'));
    }

    public function testTheReportReadsEachTaskOfTheSchedule(): void
    {
        $schedule = new Schedule();
        $wrapped = static fn (string $name): string => PHP_BINARY . " /srv/bin/scheduled-task.php {$name} -- true";
        $schedule->run($wrapped('fine'))->everyMinute()->description('Fine');
        $schedule->run($wrapped('broken'))->everyMinute()->description('Broken');
        $schedule->run($wrapped('slow'))->everyMinute()->description('Slow');
        $schedule->run($wrapped('fresh'))->daily()->description('Fresh');
        $schedule->run($wrapped('stuck'))->everyMinute()->description('Stuck');
        $schedule->run($wrapped('crashed'))->everyMinute()->description('Crashed');
        $schedule->run(PHP_BINARY . ' /srv/bin/unwrapped.php')->everyMinute();

        $now = self::at('2026-12-18 10:00:30');
        $t = static fn (string $time): int => self::at($time)->getTimestamp();
        $records = new TaskRunRecords($this->dir);
        $records->finished('fine', $t('2026-12-18 09:59:00'), $t('2026-12-18 09:59:02'), 0);
        $records->finished('broken', $t('2026-12-18 09:30:00'), $t('2026-12-18 09:30:01'), 0);
        $records->finished('broken', $t('2026-12-18 09:59:00'), $t('2026-12-18 09:59:01'), 1);
        $records->started('slow', 'x', 4242, $t('2026-12-18 09:58:00'));
        $records->started('crashed', 'x', 999, $t('2026-12-18 09:58:00'));
        $records->finished('stuck', $t('2026-12-18 08:00:00'), $t('2026-12-18 08:00:01'), 0);

        $tasks = TaskRunRecords::tasks($schedule);
        $alive = static fn (int $pid): bool => $pid === 4242;
        $states = array_column($records->report($tasks, $now, $alive), 'state', 'task');

        $this->assertSame(['fine', 'broken', 'slow', 'fresh', 'stuck', 'crashed'], array_column($tasks, 'task'));
        $this->assertSame(
            [
                'fine' => 'ok',
                'broken' => 'failing',
                'slow' => 'running',
                'fresh' => 'waiting',
                'stuck' => 'late',
                // Its run's process is gone, and it has not succeeded since 09:25
                'crashed' => 'late',
            ],
            $states
        );
    }

    public function testRecoveryNeedsASuccessSinceTheTaskWasDue(): void
    {
        $schedule = new Schedule();
        $wrapped = static fn (string $name): string => PHP_BINARY . " /srv/bin/scheduled-task.php {$name} -- true";
        $schedule->run($wrapped('health'))->hourly()->description('Health');
        $schedule->run($wrapped('retry'))->everyMinute()->description('Retry');
        $schedule->run($wrapped('gone'))->everyMinute()->description('Gone');
        $now = self::at('2026-12-18 11:00:10');
        $t = static fn (string $time): int => self::at($time)->getTimestamp();
        $alive = static fn (int $pid): bool => true;
        $records = new TaskRunRecords($this->dir);
        // The health check sees itself running, after an hourly success at 10:00
        $records->finished('health', $t('2026-12-18 10:00:01'), $t('2026-12-18 10:00:05'), 0);
        $records->started('health', 'x', 1, $t('2026-12-18 11:00:01'));
        // A retry starts after hours without a success
        $records->finished('retry', $t('2026-12-18 08:00:00'), $t('2026-12-18 08:00:01'), 0);
        $records->started('retry', 'x', 1, $t('2026-12-18 11:00:00'));

        $rows = array_column($records->report(TaskRunRecords::tasks($schedule), $now, $alive), null, 'task');

        $this->assertSame('running', $rows['health']['state']);
        $this->assertTrue($rows['health']['recovered'], 'its 10:00 run succeeded');
        $this->assertFalse($rows['retry']['recovered'], 'a retry is not a success');
        $this->assertFalse($rows['gone']['recovered'], 'no record is no success');
    }

    public function testATaskAddedLaterIsNotLateForTimesBeforeItWasScheduled(): void
    {
        $schedule = new Schedule();
        $schedule->run(PHP_BINARY . ' /srv/bin/scheduled-task.php interface-import -- true')->everyMinute();
        $now = self::at('2026-12-18 10:00:00');
        $records = new TaskRunRecords($this->dir);
        $records->finished('other', self::at('2026-12-01')->getTimestamp(), self::at('2026-12-01')->getTimestamp(), 0);
        $tasks = TaskRunRecords::tasks($schedule);

        $enabledJustNow = ['interface-import' => self::at('2026-12-18 09:59:00')->getTimestamp()];
        $enabledLongAgo = ['interface-import' => self::at('2026-12-10')->getTimestamp()];

        $this->assertSame('waiting', $records->report($tasks, $now, null, $enabledJustNow)[0]['state']);
        $this->assertSame('late', $records->report($tasks, $now, null, $enabledLongAgo)[0]['state']);

        // First seen just now, but it ran and failed at 09:20: it was there all along
        $failedAt = self::at('2026-12-18 09:20:00')->getTimestamp();
        $records->finished('interface-import', $failedAt, $failedAt + 1, 1);
        $this->assertSame('late', $records->report($tasks, $now, null, $enabledJustNow)[0]['state']);
    }

    public function testTheCommandRunsTheTaskThroughTheWrapperUnderItsName(): void
    {
        $command = TaskRunRecords::command('/srv/intelis/bin', 'sts-sync', 'composer run sync-sts', 'A=1 B=2');

        $this->assertStringStartsWith(
            'A=1 B=2 ' . PHP_BINARY . ' /srv/intelis/bin/scheduled-task.php sts-sync -- ',
            $command
        );
        $this->assertStringEndsWith(' -- composer run sync-sts', $command);
        $this->assertSame('sts-sync', TaskRunRecords::taskName($command));
    }

    public function testThisMachineIsARunningProcessAndANeverUsedIdIsNot(): void
    {
        $this->assertTrue(TaskRunRecords::processExists(getmypid()));
        $this->assertFalse(TaskRunRecords::processExists(2_000_000_000));
    }

    public function testEveryTaskInTheScheduleIsRecordedUnderItsOwnName(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/sys/cron/ScheduledTasks.php');

        $this->assertSame(1, substr_count($source, '$schedule->run('), 'only the $task helper adds to the schedule');
        $this->assertMatchesRegularExpression(
            '/\$task = static fn \([^)]*\): Event => \$schedule->run\(\s*'
                . 'TaskRunRecords::command\(BIN_PATH, \$name, \$command, \$env\)\s*\);/',
            $source,
            'the helper builds each command through the wrapper'
        );
        preg_match_all("/\\\$task\\('([^']+)'/", $source, $m);
        $this->assertGreaterThan(15, count($m[1]));
        $this->assertSame(
            substr_count($source, '$task('),
            count($m[1]),
            'every task is added with a plain quoted name the wrapper accepts'
        );
        $this->assertSame($m[1], array_values(array_unique($m[1])), 'names are unique');
        foreach ($m[1] as $name) {
            $this->assertTrue(TaskRunRecords::isValidName($name), $name);
        }
    }

    /**
     * A script that forks itself into the background exits 0 in the process the
     * scheduler runs, whatever the run does. Scheduled, it must stay in the
     * foreground so its exit code is recorded.
     */
    public function testAScheduledScriptThatForksRunsInTheForeground(): void
    {
        $root = dirname(__DIR__, 3);
        $source = (string) file_get_contents($root . '/sys/cron/ScheduledTasks.php');
        preg_match_all(
            '#\$task\(\'[^\']+\', PHP_BINARY \. ["\'] ["\'] \. '
                . '(BIN_PATH|APPLICATION_PATH) \. ["\']/([^ "\']+\.php)([^"\']*)#',
            $source,
            $m,
            PREG_SET_ORDER
        );
        $this->assertGreaterThan(5, count($m));

        $forking = 0;
        foreach ($m as [, $base, $script, $args]) {
            $file = $root . ($base === 'BIN_PATH' ? '/bin/' : '/app/') . $script;
            $this->assertFileExists($file);
            if (str_contains((string) file_get_contents($file), 'forkToBackground(')) {
                $forking++;
                $this->assertContains('--foreground', preg_split('/\s+/', trim($args)) ?: [], $script);
            }
        }
        $this->assertGreaterThan(0, $forking, 'housekeeping forks');
    }
}
