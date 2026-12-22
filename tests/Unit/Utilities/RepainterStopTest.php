<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\TestCase;

/**
 * Stopping the process that repaints the live line never runs the script's
 * own SIGTERM handler in it.
 *
 * That process is a fork, so it starts with the script's handlers. Quick work
 * can end, and stop it, before it has set its own. The script's handler then
 * ran in the copy: it removed the script's lock file and ended with exit,
 * which also closes the database connection the two share.
 */
final class RepainterStopTest extends TestCase
{
    public function testTheScriptsOwnHandlerNeverRunsInTheRepainter(): void
    {
        if (!MiscUtility::canKeepSpinnerAlive()) {
            self::markTestSkipped('pcntl/posix not available');
        }
        // Its own process: the handler and exit() must not reach the test runner.
        $script = 'require $argv[1];
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function (): never { echo "handler "; exit(143); });
            for ($i = 0; $i < 300; $i++) {
                App\Utilities\MiscUtility::whileRepainting(function (): void {}, fn(): int => $i);
            }
            echo "done";
            // The script itself must still answer SIGTERM once the work is over.
            posix_kill(getmypid(), SIGTERM);
            usleep(200000);
            echo "SIGTERM lost";';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, dirname(__DIR__, 3) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        self::assertSame('donehandler ', $output, (string) $errors);
        self::assertSame(143, $exit);
    }
}
