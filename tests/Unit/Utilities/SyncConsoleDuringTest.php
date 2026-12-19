<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use App\Utilities\SyncConsole;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The results sender's long queries (reading the IDs to send, each batch, marking
 * as sent) block PHP, so nothing on screen moved and the run looked hung.
 * during() and each() keep a live line going meanwhile, hand back the work's
 * result or exception unchanged, and leave a clean line behind.
 */
final class SyncConsoleDuringTest extends TestCase
{
    private string $path = '';

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        if (!MiscUtility::canKeepSpinnerAlive()) {
            self::markTestSkipped('pcntl/posix not available');
        }
        // A real file: the line is drawn by a forked child, which shares only the descriptor.
        $this->path = (string) tempnam(sys_get_temp_dir(), 'sync');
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

    private function console(bool $terminal = true): SyncConsole
    {
        $output = new StreamOutput($this->stream, decorated: $terminal);
        return new SyncConsole(new SymfonyStyle(new ArrayInput([]), $output));
    }

    private function written(): string
    {
        rewind($this->stream);
        return (string) stream_get_contents($this->stream);
    }

    public function testALongQueryShowsALiveLineAndLeavesItClear(): void
    {
        $shownMeanwhile = '';
        $result = $this->console()->during('Reading the database', function () use (&$shownMeanwhile): string {
            usleep(1_700_000); // a blocking query: no PHP runs meanwhile
            // Read while the work is still running: the line must move during it, not after.
            $shownMeanwhile = $this->written();
            return 'rows';
        });

        self::assertSame('rows', $result);
        self::assertStringContainsString('Reading the database... 1s', $shownMeanwhile);
        $shown = $this->written();
        // The parent never drew the line, yet clears it: spaces, then back to the start.
        self::assertMatchesRegularExpression('/\r +\r$/', $shown, 'the line is cleared for what follows');
        self::assertSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'no child left');
    }

    public function testAQuickQueryShowsNothing(): void
    {
        self::assertSame(3, $this->console()->during('Reading the database', fn() => 3));
        self::assertSame('', $this->written());
    }

    public function testAnErrorReachesTheCaller(): void
    {
        try {
            $this->console()->during('Marking as sent', function (): void {
                throw new RuntimeException('Deadlock', 1213);
            });
            self::fail('The exception was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame(1213, $e->getCode());
        }
        self::assertSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'no child left');
    }

    public function testEachYieldsEveryItemAndShowsTheSlowStep(): void
    {
        $shownMeanwhile = '';
        $batches = (function () use (&$shownMeanwhile) {
            yield 0 => 'first';
            usleep(1_400_000); // reading the next batch
            $shownMeanwhile = $this->written();
            yield 1 => 'second';
        })();

        $seen = [];
        foreach ($this->console()->each($batches, 'Preparing the next batch') as $key => $batch) {
            $seen[$key] = $batch;
        }

        self::assertSame(['first', 'second'], $seen);
        self::assertStringContainsString('Preparing the next batch... 1s', $shownMeanwhile);
    }

    public function testEachTakesAnArray(): void
    {
        $seen = iterator_to_array($this->console()->each(['a' => 1, 'b' => 2], 'Preparing the next batch'));
        self::assertSame(['a' => 1, 'b' => 2], $seen);
    }

    public function testWithoutAConsoleTheWorkJustRuns(): void
    {
        self::assertSame('x', SyncConsole::none()->during('Reading the database', fn() => 'x'));
        self::assertSame([1, 2], iterator_to_array(SyncConsole::none()->each([1, 2], 'Preparing the next batch')));
    }
}
