<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * A migration statement that runs for minutes blocks PHP, so the bar (and its
 * elapsed time) froze and the run looked hung. spinnerKeepAlive() must keep
 * repainting while the work blocks, hand back the work's result or exception
 * unchanged, and leave no child process behind.
 */
final class MiscUtilitySpinnerKeepAliveTest extends TestCase
{
    /** @var resource */
    private $stream;

    private string $path = '';

    protected function setUp(): void
    {
        if (!MiscUtility::canKeepSpinnerAlive()) {
            self::markTestSkipped('pcntl/posix not available');
        }
        // A real file, not php://temp: the repaints come from a forked child, and only
        // a file descriptor (opened for append) is shared with it.
        $this->path = (string) tempnam(sys_get_temp_dir(), 'bar');
        $this->stream = fopen($this->path, 'a+');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function bar(): ProgressBar
    {
        $bar = new ProgressBar(new StreamOutput($this->stream, decorated: false), 2);
        // Symfony skips a repaint whose text is unchanged; a clock placeholder makes
        // every repaint distinct, and non-decorated output puts each on its own line.
        $bar->setPlaceholderFormatter('tick', fn() => (string) hrtime(true));
        $bar->setFormat('%current%/%max% %tick%');
        $bar->start();
        return $bar;
    }

    private function written(): string
    {
        rewind($this->stream);
        return (string) stream_get_contents($this->stream);
    }

    public function testTheBarIsRepaintedWhileTheWorkBlocks(): void
    {
        $bar = $this->bar();
        $before = substr_count($this->written(), '0/2');

        $result = MiscUtility::spinnerKeepAlive($bar, function (): string {
            usleep(1_400_000); // stands in for a long statement: no PHP runs meanwhile
            return 'done';
        }, 0.2);

        self::assertSame('done', $result);
        // Without the repainter the bar is drawn once at start and once after the work.
        self::assertGreaterThanOrEqual($before + 4, substr_count($this->written(), '0/2'));
        self::assertNoChildLeft();
    }

    public function testAnExceptionFromTheWorkReachesTheCaller(): void
    {
        $bar = $this->bar();
        try {
            MiscUtility::spinnerKeepAlive($bar, function (): void {
                usleep(300_000);
                throw new RuntimeException('Table exists', 1050);
            }, 0.1);
            self::fail('The exception was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame(1050, $e->getCode());
        }
        self::assertNoChildLeft();
    }

    /**
     * The child is a copy of the whole process, open transaction and all, and
     * DatabaseService's destructor commits. A child that left through normal PHP
     * shutdown would commit or close the parent's connection mid-migration.
     */
    public function testTheChildRunsNoDestructorOrShutdownFunction(): void
    {
        $marker = (string) tempnam(sys_get_temp_dir(), 'shutdown');
        $parentPid = getmypid();
        $note = static function () use ($marker, $parentPid): void {
            if (getmypid() !== $parentPid) {
                file_put_contents($marker, 'child ' . getmypid() . "\n", FILE_APPEND);
            }
        };
        register_shutdown_function($note);
        $sentinel = new class ($note) {
            /** @param callable():void $note */
            public function __construct(private $note)
            {
            }

            public function __destruct()
            {
                ($this->note)();
            }
        };

        try {
            $bar = $this->bar();
            $before = substr_count($this->written(), '0/2');
            MiscUtility::spinnerKeepAlive($bar, fn() => usleep(500_000), 0.1);
            // A child must have existed and drawn, or the empty marker proves nothing.
            self::assertGreaterThanOrEqual($before + 3, substr_count($this->written(), '0/2'));
            self::assertNoChildLeft();
            self::assertSame('', (string) file_get_contents($marker));
        } finally {
            unset($sentinel);
            unlink($marker);
        }
    }

    public function testWithoutABarTheWorkJustRuns(): void
    {
        self::assertSame(7, MiscUtility::spinnerKeepAlive(null, fn() => 7));
        self::assertNoChildLeft();
    }

    private static function assertNoChildLeft(): void
    {
        // -1: no children at all. 0 would mean one is still running.
        self::assertSame(-1, pcntl_waitpid(-1, $status, WNOHANG));
    }
}
