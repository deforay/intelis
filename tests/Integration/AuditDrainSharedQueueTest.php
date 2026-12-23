<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\AuditArchiveService;
use App\Services\AuditBundleService;
use App\Utilities\FileLock;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use ZipArchive;

/**
 * Audit rows are filed once and stay whole: with several runs on one queue, with
 * samples that have thousands of changes, and when a file cannot be written.
 *
 * One lab had three runs at once for days, because the lock of a run expired after
 * 15 minutes. Each run rewrote the same files, a row or two at a time.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AuditDrainSharedQueueTest extends TestCase
{
    private string $prefix = '';
    private string $database = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->database = TestRun::database('intelis_audit_shared_queue_test');
        LegacyAppHarness::boot($this->database, ['form_tb', 'tb_tests', 'audit_log']);
        $this->prefix = 'queue-' . bin2hex(random_bytes(5));
        MiscUtility::makeDirectory(VAR_PATH . '/audit-trail/tb');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
        $folder = VAR_PATH . '/audit-trail/tb';
        foreach ([...glob("$folder/{$this->prefix}*") ?: [], ...glob("$folder/.{$this->prefix}*") ?: []] as $path) {
            is_dir($path) ? rmdir($path) : MiscUtility::deleteFile($path);
        }
        MiscUtility::deleteFile("$folder/2020-01.zip");
        MiscUtility::deleteFile("$folder/2020-02.zip");
        MiscUtility::deleteFile("$folder/1999-01.zip");
        MiscUtility::deleteFile("$folder/.bundles-changed");
    }

    /** Fills the queue as busy samples do: change 1 of every sample, then change 2, and so on. */
    private function queue(int $samples, int $changes): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('SET SESSION cte_max_recursion_depth = 20000');
        $last = $samples * $changes - 1;
        $db->rawQuery("INSERT INTO audit_log (form_table, record_id, revision, action, dt_datetime, row_data)
            WITH RECURSIVE n AS (SELECT 0 AS i UNION ALL SELECT i + 1 FROM n WHERE i < $last)
            SELECT 'form_tb', i % $samples, i DIV $samples + 1, 'update',
                   '2026-10-22 00:00:00' + INTERVAL (i DIV $samples) SECOND,
                   JSON_OBJECT('tb_id', i % $samples, 'unique_id', CONCAT('{$this->prefix}-', i % $samples),
                               'result', CONCAT('c', i DIV $samples + 1))
              FROM n ORDER BY i");
    }

    private static function waiting(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryValue('SELECT COUNT(*) FROM audit_log LIMIT 1');
    }

    private function assertHistory(int $sample, int $changes): void
    {
        $archive = new AuditArchiveService(LegacyAppHarness::db());
        $file = $archive->resolveAuditFilePath('tb', "{$this->prefix}-$sample");
        self::assertNotNull($file, "sample $sample has a file");
        $rows = $archive->readAuditDataFromCsvFlexible($file);
        $expected = array_map(static fn(int $change): string => "c$change", range(1, $changes));
        self::assertSame($expected, array_column($rows, 'result'), "sample $sample has each change once, in order");
        self::assertSame(range(1, $changes), array_map(intval(...), array_column($rows, 'revision')));
    }

    /** .zst, .gz or .zip, by the tools this machine has. */
    private function historyFile(int $sample): string
    {
        $file = glob(VAR_PATH . "/audit-trail/tb/{$this->prefix}-$sample.csv.*")[0] ?? null;
        self::assertNotNull($file, "sample $sample has a file");
        return $file;
    }

    /** @return int how many times a file was written */
    private function drain(int $batchSize = 500): int
    {
        $written = 0;
        (new AuditArchiveService(LegacyAppHarness::db()))->runFromAuditLog(
            progress: function (string $line) use (&$written): void {
                $written += preg_match('/filed into (\d+) file/', $line, $match) === 1 ? (int) $match[1] : 0;
            },
            batchSize: $batchSize
        );
        return $written;
    }

    /** 12 samples with 1,000 changes each do not fit in one batch of 5,000 rows. */
    public function testEachSampleIsWrittenOnceWhenTheyDoNotAllFitInABatch(): void
    {
        $this->queue(samples: 12, changes: 1000);

        self::assertSame(12, $this->drain());
        self::assertSame(0, self::waiting());
        $this->assertHistory(0, 1000);
        $this->assertHistory(11, 1000);
    }

    public function testASampleWithMoreChangesThanABatchIsFiledInParts(): void
    {
        $this->queue(samples: 1, changes: 5200);

        self::assertSame(2, $this->drain());
        self::assertSame(0, self::waiting());
        $this->assertHistory(0, 5200);
    }

    /** The run ends, and the samples behind the one it cannot file are filed. */
    public function testASampleThatCannotBeWrittenKeepsItsFileAndItsRows(): void
    {
        $this->queue(samples: 3, changes: 2);
        $this->drain();
        $file = $this->historyFile(1);
        $before = file_get_contents($file);
        // A folder with the name of the unfinished file: nothing can be written there.
        mkdir(dirname($file) . '/.' . basename($file) . '.part');
        LegacyAppHarness::db()->rawQuery('DELETE FROM audit_log');
        $this->queue(samples: 3, changes: 2);

        $this->drain(batchSize: 1);

        self::assertSame($before, file_get_contents($file), 'the history already filed is untouched');
        $left = LegacyAppHarness::db()->rawQuery('SELECT record_id, revision FROM audit_log ORDER BY id');
        self::assertSame(['1:1', '1:2'], array_map(static fn(array $row): string => implode(':', $row), $left));

        // The next run files them, once nothing is in the way. The rows are in time order.
        rmdir(dirname($file) . '/.' . basename($file) . '.part');
        $this->drain();
        self::assertSame(0, self::waiting());
        $rows = (new AuditArchiveService(LegacyAppHarness::db()))->readAuditDataFromCsvFlexible($file);
        self::assertSame(['c1', 'c1', 'c2', 'c2'], array_column($rows, 'result'));
    }

    public function testNoUnfinishedFileIsLeft(): void
    {
        $this->queue(samples: 2, changes: 3);
        $this->drain();

        self::assertSame([], glob(VAR_PATH . "/audit-trail/tb/.{$this->prefix}*") ?: []);
    }

    /** Four runs at once, each with its own connection. No change is lost or filed twice. */
    public function testRunsThatShareAQueueFileEachChangeOnce(): void
    {
        $this->queue(samples: 8, changes: 150);
        $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
            . '$db = Tests\Support\LegacyAppHarness::attach(getenv("SHARED_QUEUE_DB"));'
            . 'for ($i = 0; $i < 3; $i++) {'
            . '(new App\Services\AuditArchiveService($db))->runFromAuditLog(batchSize: 5); }';
        $runs = [];
        for ($i = 0; $i < 4; $i++) {
            $pipes = [];
            $run = proc_open(
                [PHP_BINARY, '-r', $code],
                [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['SHARED_QUEUE_DB' => $this->database] + getenv()
            );
            self::assertIsResource($run);
            $runs[] = [$run, $pipes[2]];
        }
        // New changes keep coming while the runs work.
        $db = LegacyAppHarness::db();
        for ($change = 151; $change <= 200; $change++) {
            for ($sample = 0; $sample < 8; $sample++) {
                $db->insert('audit_log', [
                    'form_table' => 'form_tb', 'record_id' => (string) $sample, 'revision' => $change,
                    'action' => 'update', 'dt_datetime' => '2026-10-23 00:00:00',
                    'row_data' => json_encode([
                        'tb_id' => $sample, 'unique_id' => "{$this->prefix}-$sample", 'result' => "c$change",
                    ]),
                ]);
            }
        }
        foreach ($runs as [$run, $errors]) {
            $message = stream_get_contents($errors);
            self::assertSame(0, proc_close($run), $message);
        }
        $this->drain();

        self::assertSame(0, self::waiting());
        for ($sample = 0; $sample < 8; $sample++) {
            $this->assertHistory($sample, 200);
        }
    }

    /** Bundling packs a quiet file and removes it, unless history was added to it meanwhile. */
    public function testBundlingKeepsAFileThatChangedWhileItWasPacked(): void
    {
        $this->queue(samples: 2, changes: 2);
        $this->drain();
        $file = $this->historyFile(0);
        $quiet = $this->historyFile(1);
        touch($file, (int) strtotime('2020-01-15'));
        touch($quiet, (int) strtotime('2020-01-15'));

        // The removal waits for this lock. Hold it, and file more history before letting go.
        $lock = AuditBundleService::lockHistory('tb', "{$this->prefix}-0");
        $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
            . 'echo json_encode(App\Services\AuditBundleService::run());';
        $pipes = [];
        $run = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes, null, getenv());
        self::assertIsResource($run);
        for ($i = 0; $i < 100 && !is_file(VAR_PATH . '/audit-trail/tb/2020-01.zip'); $i++) {
            usleep(100000);
        }
        self::assertFileExists(VAR_PATH . '/audit-trail/tb/2020-01.zip');
        file_put_contents("$file.new", 'newer history');
        rename("$file.new", $file);
        $lock->release();
        $result = json_decode((string) stream_get_contents($pipes[1]), true);
        self::assertSame(0, proc_close($run));

        // Both were packed. Only the file that did not change is gone.
        self::assertSame([1, 0], [$result['bundled'], $result['errors']]);
        $zip = new ZipArchive();
        self::assertTrue($zip->open(VAR_PATH . '/audit-trail/tb/2020-01.zip'));
        self::assertSame(2, $zip->numFiles);
        $zip->close();
        self::assertFileDoesNotExist($quiet);
        self::assertFileExists($file);
        self::assertSame('newer history', file_get_contents($file));
    }

    public function testALockIsHeldUntilItIsReleased(): void
    {
        $path = VAR_PATH . '/audit-lock-test.lock';
        $first = FileLock::take($path);
        self::assertNotNull($first);
        // However old it is: a lock that ran out by age let a second run start.
        touch($path, time() - 86400);
        self::assertNull(FileLock::take($path));

        $first->release();
        self::assertNotNull(FileLock::take($path));
        MiscUtility::deleteFile($path);
    }

    /** The next run would file those changes a second time. */
    public function testNothingIsFiledWhenTheRowsCannotBeDeleted(): void
    {
        $this->queue(samples: 1, changes: 2);
        $db = LegacyAppHarness::db();
        $db->mysqli()->query("CREATE TRIGGER audit_log_kept BEFORE DELETE ON audit_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'not now'");
        try {
            $this->drain();
            self::assertSame(2, self::waiting());
            self::assertSame([], glob(VAR_PATH . "/audit-trail/tb/{$this->prefix}*") ?: []);
        } finally {
            $db->mysqli()->query('DROP TRIGGER audit_log_kept');
        }
        $this->drain();
        $this->assertHistory(0, 2);
    }

    /** Root writes in folders the web server can change, so a planted link must lead nowhere. */
    public function testALinkIsNeverWrittenThrough(): void
    {
        $outside = VAR_PATH . "/{$this->prefix}-outside.txt";
        file_put_contents($outside, 'keep');
        $lockLink = VAR_PATH . "/{$this->prefix}.lock";
        symlink($outside, $lockLink);
        $file = VAR_PATH . "/audit-trail/tb/{$this->prefix}-7.csv.zst";
        MiscUtility::makeDirectory(dirname($file));
        symlink($outside, dirname($file) . '/.' . basename($file) . '.part');

        AuditBundleService::publish($file, 'history');

        self::assertSame('keep', file_get_contents($outside));
        self::assertFalse(is_link($file));
        self::assertSame('history', file_get_contents($file));
        try {
            FileLock::take($lockLink);
            self::fail('A lock file that is a link was used.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot be opened', $e->getMessage());
        } finally {
            unlink($lockLink);
            unlink($outside);
        }
    }

    public function testALockThatCannotBeUsedStopsTheWork(): void
    {
        $this->expectException(RuntimeException::class);
        FileLock::take(VAR_PATH . '/no-such-folder/audit.lock');
    }

    /** New changes wait in the queue when the old ones cannot be taken out of a bundle. */
    public function testChangesAreNotFiledWithoutTheBundledHistory(): void
    {
        $this->queue(samples: 1, changes: 2);
        $this->drain();
        $file = $this->historyFile(0);
        $history = (string) file_get_contents($file);
        touch($file, (int) strtotime('2020-01-15'));
        AuditBundleService::run();
        self::assertFileDoesNotExist($file);
        // Damage the packed copy. The zip still opens, and a new file can still be written.
        $zip = VAR_PATH . '/audit-trail/tb/2020-01.zip';
        $damaged = substr($history, 0, -1) . chr(ord(substr($history, -1)) ^ 0xFF);
        $packed = (string) file_get_contents($zip);
        self::assertSame(1, substr_count($packed, $history));
        file_put_contents($zip, str_replace($history, $damaged, $packed));
        $this->queue(samples: 1, changes: 3);

        $this->drain();

        self::assertSame(3, self::waiting());
        self::assertFileDoesNotExist($file);

        // The same when the whole bundle cannot be opened.
        file_put_contents($zip, 'not a zip');
        $this->drain();
        self::assertSame(3, self::waiting());
        self::assertFileDoesNotExist($file);
    }

    /** An old copy must not stand in for a newer one. */
    /**
     * A run keeps the bundles open. The bundler can pack the file of a sample that this
     * run looked up before. Without its history, the run starts a new file for it.
     */
    public function testABundleMadeDuringARunIsSeen(): void
    {
        $this->queue(samples: 2, changes: 2);
        $this->drain();
        $pack = function (string $date): void {
            foreach ([0, 1] as $sample) {
                touch($this->historyFile($sample), (int) strtotime($date));
            }
            self::assertSame(2, AuditBundleService::run()['bundled']);
        };

        AuditBundleService::withBundlesOpen(function () use ($pack): void {
            self::assertNull(AuditBundleService::readSample('tb', "{$this->prefix}-0"), 'lists the bundles');
            // Any month, also one from a clock that was wrong
            $pack('1999-01-05');
            self::assertFileExists(VAR_PATH . '/audit-trail/tb/1999-01.zip');
            self::assertNotNull(AuditBundleService::readSample('tb', "{$this->prefix}-0"), 'a new bundle');

            // It is unpacked, gets more changes, and is packed again
            $this->queue(samples: 2, changes: 1);
            $this->drain();
            $pack('1999-01-05');
            $this->queue(samples: 2, changes: 1);
            $this->drain();
        });
        $archive = new AuditArchiveService(LegacyAppHarness::db());
        foreach ([0, 1] as $sample) {
            $rows = $archive->readAuditDataFromCsvFlexible($this->historyFile($sample));
            // The changes of one second are listed in no fixed order
            self::assertSame(['c1' => 3, 'c2' => 1], array_count_values(array_column($rows, 'result')));
        }
    }

    /** "No history" makes the run start a new file, so a folder it cannot read must stop it. */
    #[DataProvider('unreadable')]
    public function testAFolderThatCannotBeReadIsNotTakenForNoHistory(string $name, int $mode): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read everything.');
        }
        $folder = VAR_PATH . '/audit-trail/tb';
        file_put_contents("$folder/.bundles-changed", 'one');
        $path = $folder . $name;
        $before = (int) fileperms($path) & 0777;

        AuditBundleService::withBundlesOpen(function () use ($path, $mode, $before): void {
            chmod($path, $mode);
            try {
                AuditBundleService::readSample('tb', "{$this->prefix}-1");
                self::fail('It must not answer that there is no history.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Could not', $e->getMessage());
            } finally {
                chmod($path, $before);
            }
            self::assertNull(AuditBundleService::readSample('tb', "{$this->prefix}-1"), 'readable again');
        });
    }

    /** @return array<string, array{string, int}> */
    public static function unreadable(): array
    {
        return ['the marker' => ['/.bundles-changed', 0200], 'the folder' => ['', 0300]];
    }

    public function testABundleIsOpenedOnceForManySamples(): void
    {
        $bundle = VAR_PATH . '/audit-trail/tb/2020-01.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($bundle, ZipArchive::CREATE));
        foreach ([1, 2] as $i) {
            $zip->addFromString("{$this->prefix}-$i.csv.gz", "history $i");
        }
        self::assertTrue($zip->close());

        $open = new ReflectionProperty(AuditBundleService::class, 'openBundles');
        AuditBundleService::withBundlesOpen(function () use ($open, $bundle): void {
            $seen = [];
            foreach ([1, 2] as $i) {
                $found = AuditBundleService::readSample('tb', "{$this->prefix}-$i");
                self::assertSame("history $i", $found['contents'] ?? null);
                $seen[] = $open->getValue()[$bundle][0];
            }
            self::assertSame($seen[0], $seen[1]);
        });
        self::assertSame([], $open->getValue(), 'closed when the run ends');
    }

    public function testAnOlderBundleIsNotUsedWhenANewerOneCannotBeOpened(): void
    {
        $this->queue(samples: 1, changes: 2);
        $this->drain();
        touch($this->historyFile(0), (int) strtotime('2020-01-15'));
        AuditBundleService::run();
        self::assertNotNull(AuditBundleService::readSample('tb', "{$this->prefix}-0"));
        $newer = VAR_PATH . '/audit-trail/tb/2020-02.zip';
        file_put_contents($newer, 'not a zip');
        $this->queue(samples: 1, changes: 1);
        try {
            $this->drain();
            self::assertSame(1, self::waiting());
        } finally {
            unlink($newer);
        }
        $this->drain();
        self::assertSame(0, self::waiting());
    }

    /** A disk that fills up in the middle of the last row. A limit on the file size does the same. */
    public function testAFileThatIsCutShortIsRefused(): void
    {
        $file = VAR_PATH . "/{$this->prefix}-short.csv";
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$write = new ReflectionMethod(App\Services\AuditArchiveService::class, "writeRows");'
            . 'try { $write->invoke(null, fopen($argv[1], "w"), [["id"], [str_repeat("x", (int) $argv[2])]]);'
            . ' echo "written"; } catch (RuntimeException) { echo "refused"; }';
        $answers = [];
        foreach ([100, 100000] as $length) {
            $pipes = [];
            $run = proc_open(
                ['sh', '-c', 'trap "" XFSZ; ulimit -f 8; exec "$@"', 'sh', PHP_BINARY, '-r', $code, $file, "$length"],
                [1 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($run);
            $answers[$length] = stream_get_contents($pipes[1]);
            proc_close($run);
        }
        MiscUtility::deleteFile($file);
        self::assertSame([100 => 'written', 100000 => 'refused'], $answers);
    }

    public function testAnUnfinishedFileIsRemovedWhenItCannotBeMovedIntoPlace(): void
    {
        $target = VAR_PATH . "/audit-trail/tb/{$this->prefix}-9.csv.zst";
        MiscUtility::makeDirectory($target);
        try {
            @AuditBundleService::publish($target, 'history');
            self::fail('A file was moved over a folder.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Could not save', $e->getMessage());
        }
        self::assertFileDoesNotExist(dirname($target) . '/.' . basename($target) . '.part');
    }

    /**
     * Rows moved from an old table have negative revisions, and one at the same second
     * as a live change is that change. The live one is at the front, so it is filed first.
     */
    public function testALongQueueIsFiledInTheOrderItWasWritten(): void
    {
        $this->queue(samples: 1, changes: 5200);
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE audit_log SET revision = revision - 10000 WHERE revision > 1');
        $db->rawQuery("UPDATE audit_log SET dt_datetime = '2026-10-22 00:00:01' WHERE revision = 1");

        $this->drain();

        $rows = (new AuditArchiveService($db))->readAuditDataFromCsvFlexible($this->historyFile(0));
        self::assertSame(['c1', 'c3', 'c4'], array_slice(array_column($rows, 'result'), 0, 3));
        self::assertCount(5199, $rows);
    }

    /** Root gives the file to the web server's account, which must then be able to open it. */
    public function testALockFileIsReadByItsOwnerAndGroupOnly(): void
    {
        $path = VAR_PATH . "/{$this->prefix}-mode.lock";
        $umask = umask(0077);
        try {
            FileLock::take($path)?->release();
            self::assertSame(0077, umask());
        } finally {
            umask($umask);
        }
        self::assertSame(0640, fileperms($path) & 0777);
        MiscUtility::deleteFile($path);
    }

    /** @return array<string, array{string}> */
    public static function tasks(): array
    {
        return ['archiving' => ['archive-audit-tables'], 'bundling' => ['bundle-audit-trail']];
    }

    /** The first run is stopped in the middle of its work. A second one must not start working. */
    #[DataProvider('tasks')]
    public function testASecondRunOfATaskExitsWhileTheFirstWorks(string $task): void
    {
        $this->queue(samples: 1, changes: 2);
        if ($task === 'bundle-audit-trail') {
            $this->drain();
            touch($this->historyFile(0), (int) strtotime('2020-01-15'));
        }
        $runLock = VAR_PATH . "/$task.lock";
        MiscUtility::deleteFile($runLock);
        $lock = AuditBundleService::lockHistory('tb', "{$this->prefix}-0");
        $pipes = [];
        $first = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/run-cli.php'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            getenv() + [
                'INTELIS_CLI_TEST_DB' => $this->database,
                'INTELIS_CLI_TEST_SCRIPT' => dirname(__DIR__, 2) . "/app/tasks/$task.php",
            ]
        );
        self::assertIsResource($first);
        for ($i = 0; $i < 100 && !is_file($runLock); $i++) {
            usleep(100000);
        }
        self::assertFileExists($runLock);
        usleep(300000);

        $second = LegacyAppHarness::runCliInProcess("app/tasks/$task.php");
        $firstStillWorks = proc_get_status($first)['running'];
        $lock->release();
        $output = (string) stream_get_contents($pipes[1]);

        self::assertStringContainsString('already running', $second['output']);
        self::assertSame(0, $second['exit']);
        self::assertTrue($firstStillWorks, $output);
        self::assertSame(0, proc_close($first), $output);
        self::assertStringNotContainsString('already running', $output);
    }
}
