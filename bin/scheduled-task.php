#!/usr/bin/env php
<?php

/**
 * Runs one scheduled task and records the run.
 *
 *   php bin/scheduled-task.php <task-name> -- <command> [arguments...]
 *
 * sys/cron/ScheduledTasks.php runs every task through this script. It runs the
 * command, passes its output through, and exits with the command's exit code.
 * Around the run it writes var/scheduled-tasks/<task-name>.json
 * (App\Utilities\TaskRunRecords): the start, the end, the exit code, the last
 * success, the last failure with the end of its output, and the last 20 runs.
 * bin/health.php reads these records to alert when a task stops succeeding.
 *
 * It loads no application code, so a task is still run and recorded when the
 * application cannot start. If the record cannot be written, the task still
 * runs: the record must never stop the work it records.
 *
 * <task-name> is lower case letters, digits, dots and hyphens.
 */

declare(strict_types=1);

use App\Utilities\TaskRunRecords;

require __DIR__ . '/lib/help.php';
// Only the wrapper's own arguments: a --help or -h after -- is the task's.
$separator = array_search('--', $argv, true);
bin_help_if_requested(__FILE__, $separator === false ? $argv : array_slice($argv, 0, $separator));

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$args = array_slice($argv, 1);
$task = (string) array_shift($args);
if (($args[0] ?? '') === '--') {
    array_shift($args);
}
if (!TaskRunRecords::isValidName($task) || $args === []) {
    fwrite(STDERR, "Usage: bin/scheduled-task.php <task-name> -- <command> [arguments...]\n");
    exit(64);
}

// INTELIS_TASK_RUNS_DIR is for the tests, which record into a folder of their own.
$override = getenv('INTELIS_TASK_RUNS_DIR');
$records = is_string($override) && $override !== ''
    ? new TaskRunRecords($override)
    : TaskRunRecords::inVar(dirname(__DIR__) . '/var');

$started = time();
if (!$records->started($task, implode(' ', $args), getmypid() ?: 0, $started)) {
    fwrite(STDERR, "[scheduled-task] {$task}: cannot write its run record. Running it anyway.\n");
}

$process = @proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "[scheduled-task] {$task}: cannot start {$args[0]}.\n");
    $records->finished($task, $started, time(), 127, '', 'cannot start the command');
    exit(127);
}
fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

// Only the end of each stream is kept, so a task that prints a lot uses no more memory.
$keep = TaskRunRecords::OUTPUT_KEPT;
$tails = [1 => '', 2 => ''];
$exitCode = null;
$open = [1 => $pipes[1], 2 => $pipes[2]];
while ($open !== []) {
    $read = array_values($open);
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 1) === false) {
        break;
    }
    foreach ($open as $n => $pipe) {
        $chunk = fread($pipe, 65536);
        if ($chunk !== false && $chunk !== '') {
            fwrite($n === 1 ? STDOUT : STDERR, $chunk);
            $tails[$n] = substr($tails[$n] . $chunk, -$keep);
        }
        if (feof($pipe)) {
            fclose($pipe);
            unset($open[$n]);
        }
    }
    // proc_get_status() reports the exit code once, on the first call after the
    // command ends; proc_close() then answers -1. So keep the first answer.
    $status = proc_get_status($process);
    if (!$status['running'] && $exitCode === null) {
        $exitCode = $status['signaled'] ? 128 + (int) $status['termsig'] : (int) $status['exitcode'];
    }
}
$closed = proc_close($process);
$exitCode ??= $closed;
if ($exitCode < 0) {
    $exitCode = 1;
}

if (!$records->finished($task, $started, time(), $exitCode, $tails[1], $tails[2])) {
    fwrite(STDERR, "[scheduled-task] {$task}: cannot write its run record.\n");
}
exit($exitCode);
