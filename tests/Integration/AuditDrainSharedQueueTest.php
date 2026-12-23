<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\AuditArchiveService;
use App\Services\AuditBundleService;
use App\Utilities\FileLock;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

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
        $file = VAR_PATH . "/audit-trail/tb/{$this->prefix}-1.csv.zst";
        self::assertFileExists($file);
        $before = file_get_contents($file);
        // A folder with the name of the unfinished file: nothing can be written there.
        mkdir(VAR_PATH . "/audit-trail/tb/.{$this->prefix}-1.part.zst");
        LegacyAppHarness::db()->rawQuery('DELETE FROM audit_log');
        $this->queue(samples: 3, changes: 2);

        $this->drain(batchSize: 1);

        self::assertSame($before, file_get_contents($file), 'the history already filed is untouched');
        $left = LegacyAppHarness::db()->rawQuery('SELECT DISTINCT record_id FROM audit_log');
        self::assertSame(['1'], array_map(strval(...), array_column($left, 'record_id')));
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
        $this->queue(samples: 1, changes: 2);
        $this->drain();
        $file = VAR_PATH . "/audit-trail/tb/{$this->prefix}-0.csv.zst";
        touch($file, (int) strtotime('2020-01-15'));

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
        $lock?->release();
        stream_get_contents($pipes[1]);
        proc_close($run);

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

    public function testTheAuditTasksHoldTheirLockForTheWholeRun(): void
    {
        foreach (['archive-audit-tables', 'bundle-audit-trail'] as $task) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . "/app/tasks/$task.php");
            self::assertStringContainsString("\$runLock = FileLock::take(VAR_PATH", $source);
            self::assertStringNotContainsString('isLockFileExpired', $source, "$task has no lock that runs out");
        }
    }
}
