<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use App\Utilities\TaskRunRecords;
use PHPUnit\Framework\TestCase;

/**
 * bin/scheduled-task.php runs a task as the scheduler would: it passes the
 * output and the exit code through, and records the run.
 */
final class ScheduledTaskWrapperTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/task-wrapper-' . getmypid() . '-' . bin2hex(random_bytes(4));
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

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runTask(array $args): array
    {
        $env = getenv();
        $env['INTELIS_TASK_RUNS_DIR'] = $this->dir;
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/scheduled-task.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function testASuccessPassesItsOutputThroughAndIsRecorded(): void
    {
        $result = $this->runTask(['ok-task', '--', PHP_BINARY, '-r', 'echo "done\n";']);

        $this->assertSame(0, $result['exit']);
        $this->assertSame("done\n", $result['stdout']);
        $record = (new TaskRunRecords($this->dir))->read('ok-task');
        $this->assertSame(0, $record['last']['exit']);
        $this->assertArrayHasKey('last_success', $record);
        $this->assertArrayNotHasKey('running', $record);
    }

    public function testAFailureKeepsItsExitCodeAndTheEndOfItsErrors(): void
    {
        $code = 'echo str_repeat("o", 9000), "out end\n";'
            . ' fwrite(STDERR, str_repeat("x", 9000) . "disk full\n"); exit(3);';
        $result = $this->runTask(['bad-task', '--', PHP_BINARY, '-r', $code]);

        $this->assertSame(3, $result['exit']);
        $this->assertStringEndsWith("disk full\n", $result['stderr']);
        $failure = (new TaskRunRecords($this->dir))->read('bad-task')['last_failure'];
        $this->assertSame(3, $failure['exit']);
        $this->assertStringEndsWith("disk full\n", $failure['stderr']);
        $this->assertSame(TaskRunRecords::OUTPUT_KEPT, strlen($failure['stderr']));
        $this->assertStringEndsWith("out end\n", $failure['stdout']);
        $this->assertSame(TaskRunRecords::OUTPUT_KEPT, strlen($failure['stdout']));
    }

    public function testACommandThatCannotStartIsRecordedAsFailed(): void
    {
        $result = $this->runTask(['missing', '--', '/no/such/command']);

        $this->assertSame(127, $result['exit']);
        $this->assertSame(127, (new TaskRunRecords($this->dir))->read('missing')['last']['exit']);
    }

    public function testATaskStillRunsWhenItsRecordCannotBeWritten(): void
    {
        $this->dir = '/dev/null/cannot-be-a-folder';

        $result = $this->runTask(['ok-task', '--', PHP_BINARY, '-r', 'echo "ran\n"; exit(0);']);

        $this->assertSame(0, $result['exit']);
        $this->assertSame("ran\n", $result['stdout']);
        $this->assertStringContainsString('cannot write its run record', $result['stderr']);
    }

    public function testAHelpOptionAfterTheSeparatorIsTheTasks(): void
    {
        $code = 'echo implode(",", array_slice($argv, 1));';
        $result = $this->runTask(['echo-task', '--', PHP_BINARY, '-r', $code, '--', '-h', '--help']);

        $this->assertSame(0, $result['exit']);
        $this->assertSame('-h,--help', $result['stdout']);
        $this->assertNotNull((new TaskRunRecords($this->dir))->read('echo-task'));
    }

    public function testABadNameRunsNothing(): void
    {
        $marker = sys_get_temp_dir() . '/task-wrapper-marker-' . getmypid();
        @unlink($marker);

        $result = $this->runTask(['../x', '--', PHP_BINARY, '-r', "touch('{$marker}');"]);

        $this->assertSame(64, $result['exit']);
        $this->assertFileDoesNotExist($marker);
    }
}
