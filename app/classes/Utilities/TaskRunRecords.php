<?php

declare(strict_types=1);

namespace App\Utilities;

use Cron\CronExpression;
use Crunz\Schedule;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The record of each scheduled task's runs, one small JSON file per task in
 * var/scheduled-tasks/. bin/scheduled-task.php writes it around every run;
 * bin/health.php reads it to find a task that has stopped succeeding.
 *
 * The scheduler heartbeat (SchedulerHeartbeat) says whether the scheduler runs.
 * It cannot say that one task, such as the sync with the central server or the
 * database backup, has failed on every run for a week. These records can.
 *
 * Files, not MySQL: a task often fails because MySQL is down, and the record of
 * that failure must still be written. Each file holds the last run, the last
 * success, the last failure with the end of its output, and the last RUNS_KEPT
 * runs, so it stays a few kilobytes however long the task has been running.
 * A record is written to a temporary file and renamed into place, so a reader
 * never sees half of one.
 */
final class TaskRunRecords
{
    public const string DIRECTORY = 'scheduled-tasks';
    public const int RUNS_KEPT = 20;
    /** The end of a failed run's output kept, per stream, in bytes. */
    public const int OUTPUT_KEPT = 4096;

    /**
     * The shortest wait past a scheduled time before a task without a success
     * is late. Longer than the 30 minutes an upgrade may pause the scheduler
     * (cron.sh MAX_PAUSE_MINUTES), so an upgrade alone makes no task late.
     */
    public const int MIN_GRACE_SECONDS = 35 * 60;
    /** The longest wait: a task that runs once a day is late an hour after its time. */
    public const int MAX_GRACE_SECONDS = 3600;

    /** A task name: also its file name. */
    public const string NAME_PATTERN = '/^[a-z0-9][a-z0-9.-]{0,63}$/';

    public function __construct(private readonly string $directory)
    {
    }

    public static function inVar(string $varPath): self
    {
        return new self(rtrim($varPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DIRECTORY);
    }

    public static function isValidName(string $task): bool
    {
        return preg_match(self::NAME_PATTERN, $task) === 1;
    }

    /** @return array<string, mixed>|null the task's record, or null when it has none */
    public function read(string $task): ?array
    {
        if (!self::isValidName($task)) {
            return null;
        }
        $raw = @file_get_contents($this->path($task));
        if ($raw === false) {
            return null;
        }
        $record = json_decode($raw, true);
        return is_array($record) ? $record : null;
    }

    /** Marks the task as running. Returns false when the record cannot be written. */
    public function started(string $task, string $command, int $pid, int $at): bool
    {
        $record = $this->read($task) ?? ['task' => $task, 'since' => $at, 'runs' => []];
        $record['command'] = mb_substr($command, 0, 1000);
        $record['running'] = ['pid' => $pid, 'started' => $at];
        return $this->write($task, $record);
    }

    /** Records the end of the run that started at $startedAt. */
    public function finished(
        string $task,
        int $startedAt,
        int $endedAt,
        int $exitCode,
        string $stdoutTail = '',
        string $stderrTail = ''
    ): bool {
        $record = $this->read($task) ?? ['task' => $task, 'since' => $startedAt, 'runs' => []];
        $run = [
            'started' => $startedAt,
            'ended' => $endedAt,
            'seconds' => max(0, $endedAt - $startedAt),
            'exit' => $exitCode,
        ];
        unset($record['running']);
        $record['last'] = $run;
        if ($exitCode === 0) {
            $record['last_success'] = $run;
        } else {
            $record['last_failure'] = $run + [
                'stdout' => self::tail($stdoutTail),
                'stderr' => self::tail($stderrTail),
            ];
        }
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];
        array_unshift($runs, $run);
        $record['runs'] = array_slice($runs, 0, self::RUNS_KEPT);
        return $this->write($task, $record);
    }

    /**
     * When the task is late: a scheduled time, a grace period ago or more, with
     * no successful run started since. Null when it is not late.
     *
     * A scheduled time before the first recorded run of any task is not
     * checked: the runs before it were not recorded. A task with no record is
     * late once a scheduled time after that first run has passed with no run.
     *
     * A run still going that started after the scheduled time is not late yet,
     * unless a run since that time has already failed (a retry does not hide
     * the failures before it), or its process has gone (a wrapper killed by a
     * reboot never marks its run ended).
     *
     * @param int|null $recordsSince the first recorded run of any task, see since()
     * @param (callable(int): bool)|null $isAlive whether a process id still runs; see isRunning()
     * @return array{due: int, last_success: ?int}|null
     */
    public static function late(
        string $cron,
        ?array $record,
        ?int $recordsSince,
        DateTimeImmutable $now,
        ?callable $isAlive = null
    ): ?array {
        if ($recordsSince === null) {
            return null;
        }
        $due = self::lastDue($cron, $now);
        if ($due === null || $due < $recordsSince) {
            return null;
        }
        $lastSuccess = isset($record['last_success']['started']) ? (int) $record['last_success']['started'] : null;
        if ($lastSuccess !== null && $lastSuccess >= $due) {
            return null;
        }
        $runningSince = isset($record['running']['started']) ? (int) $record['running']['started'] : null;
        $failedSinceDue = isset($record['last']['started'], $record['last']['exit'])
            && (int) $record['last']['started'] >= $due
            && $record['last']['exit'] !== 0;
        if (
            $runningSince !== null
            && $runningSince >= $due
            && !$failedSinceDue
            && self::isRunning($record, $isAlive)
        ) {
            return null;
        }
        return ['due' => $due, 'last_success' => $lastSuccess];
    }

    /**
     * Whether the record's run is still going: it has a start and no end, and
     * its process is still alive.
     *
     * @param (callable(int): bool)|null $isAlive defaults to processExists()
     */
    public static function isRunning(?array $record, ?callable $isAlive = null): bool
    {
        if (!isset($record['running']['started'])) {
            return false;
        }
        $pid = (int) ($record['running']['pid'] ?? 0);
        return $pid > 0 && ($isAlive ?? self::processExists(...))($pid);
    }

    /**
     * Whether a process with this id exists. Where neither posix nor /proc can
     * tell, it is taken to exist: a task then waits for its run to end, as
     * before this check, rather than being called late while it runs.
     */
    public static function processExists(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            // EPERM: it exists and belongs to another user
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }
        if (is_dir('/proc/self')) {
            return is_dir('/proc/' . $pid);
        }
        return true;
    }

    /**
     * The latest scheduled time that should have a successful run by now: the
     * last scheduled time at or before now, less the grace period. The grace
     * period is the time between two runs, kept between MIN_GRACE_SECONDS and
     * MAX_GRACE_SECONDS. Null for an expression the parser refuses.
     */
    public static function lastDue(string $cron, DateTimeImmutable $now): ?int
    {
        try {
            $expression = new CronExpression($cron);
            $next = $expression->getNextRunDate($now);
            $after = $expression->getNextRunDate($next);
            $interval = $after->getTimestamp() - $next->getTimestamp();
            $grace = min(self::MAX_GRACE_SECONDS, max(self::MIN_GRACE_SECONDS, $interval));
            $due = $expression->getPreviousRunDate($now->modify("-{$grace} seconds"), 0, true);
        } catch (Throwable) {
            return null;
        }
        return $due->getTimestamp();
    }

    /**
     * The command that runs $command as the task $name, through
     * bin/scheduled-task.php. $env is set for it, as in "NAME=value NAME2=value".
     */
    public static function command(string $binPath, string $name, string $command, string $env = ''): string
    {
        return ltrim($env . ' ' . PHP_BINARY . ' ' . $binPath . '/scheduled-task.php ' . $name . ' -- ' . $command);
    }

    /** The task name in "… bin/scheduled-task.php <name> -- <command>", or null for a command run directly. */
    public static function taskName(string $command): ?string
    {
        return preg_match('#/scheduled-task\.php\s+([a-z0-9][a-z0-9.-]{0,63})\s#', $command . ' ', $m) === 1 ? $m[1] : null;
    }

    /**
     * The recorded tasks of a schedule: each one run through bin/scheduled-task.php.
     *
     * @return list<array{task: string, cron: string, description: string}>
     */
    public static function tasks(Schedule $schedule): array
    {
        $tasks = [];
        foreach ($schedule->events() as $event) {
            $command = $event->getCommand();
            $name = is_string($command) ? self::taskName($command) : null;
            if ($name !== null) {
                $tasks[] = [
                    'task' => $name,
                    'cron' => (string) $event->getExpression(),
                    'description' => (string) $event->description,
                ];
            }
        }
        return $tasks;
    }

    /**
     * Each task's state, in schedule order:
     *
     * - late: see late(); the only state bin/health.php alerts on
     * - failing: the last run failed, though the task is not late yet
     * - running: a run has started and not ended
     * - waiting: no run recorded yet, and none is due
     * - ok: the last run succeeded
     *
     * Each row also says whether the task has recovered: a recorded success at
     * or after its latest scheduled time (see lastDue()), whatever runs now. A
     * run in progress, a missing record or an older success is no evidence.
     *
     * $firstSeen holds, by task, when the task was first in the schedule. A
     * task enabled later (interfacing, the dashboard sync) is not late for a
     * scheduled time before it was there.
     *
     * @param list<array{task: string, cron: string, description: string}> $tasks
     * @param (callable(int): bool)|null $isAlive see isRunning()
     * @param array<string, int> $firstSeen task name => when first scheduled
     * @return list<array{task: string, description: string, state: string, recovered: bool, record: ?array<string, mixed>, late: ?array{due: int, last_success: ?int}}>
     */
    public function report(
        array $tasks,
        DateTimeImmutable $now,
        ?callable $isAlive = null,
        array $firstSeen = []
    ): array {
        $recordsSince = $this->since();
        $rows = [];
        foreach ($tasks as $t) {
            $record = $this->read($t['task']);
            // A task is judged from when it was first scheduled, or from its own
            // first recorded run if that is earlier: a run proves it was there.
            $since = null;
            if ($recordsSince !== null) {
                $scheduledSince = min(
                    $firstSeen[$t['task']] ?? $recordsSince,
                    isset($record['since']) ? (int) $record['since'] : PHP_INT_MAX
                );
                $since = max($recordsSince, $scheduledSince);
            }
            $late = self::late($t['cron'], $record, $since, $now, $isAlive);
            $due = self::lastDue($t['cron'], $now);
            $recovered = $due !== null
                && isset($record['last_success']['started'])
                && (int) $record['last_success']['started'] >= $due;
            $state = match (true) {
                $late !== null => 'late',
                self::isRunning($record, $isAlive) => 'running',
                isset($record['last']['exit']) && $record['last']['exit'] !== 0 => 'failing',
                isset($record['last']) => 'ok',
                default => 'waiting',
            };
            $rows[] = [
                'task' => $t['task'],
                'description' => $t['description'],
                'state' => $state,
                'recovered' => $recovered,
                'record' => $record,
                'late' => $late,
            ];
        }
        return $rows;
    }

    /** When the first recorded run of any task started, or null when none is recorded. */
    public function since(): ?int
    {
        $first = null;
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $record = $this->read(basename($file, '.json'));
            if (isset($record['since']) && is_int($record['since'])) {
                $first = $first === null ? $record['since'] : min($first, $record['since']);
            }
        }
        return $first;
    }

    public static function format(int $timestamp, ?DateTimeZone $zone = null): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone($zone ?? new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i');
    }

    private function path(string $task): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $task . '.json';
    }

    /** @param array<string, mixed> $record */
    private function write(string $task, array $record): bool
    {
        if (!self::isValidName($task)) {
            return false;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return false;
        }
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return false;
        }
        $temporary = $this->path($task) . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $json) === false) {
            return false;
        }
        if (!@rename($temporary, $this->path($task))) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    private static function tail(string $output): string
    {
        return strlen($output) > self::OUTPUT_KEPT ? substr($output, -self::OUTPUT_KEPT) : $output;
    }
}
