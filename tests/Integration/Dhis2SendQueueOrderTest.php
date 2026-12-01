<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Interop\Dhis2;
use mysqli;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestRun;

/**
 * Which results a DHIS2 send run picks, against a real server.
 *
 * The senders take 100 queued results per run. Once a refused result stays in
 * the queue, a fixed set of 100 refused results could fill every batch, and no
 * result queued behind them would ever be sent. Fresh results must come
 * first, and refused ('failed') ones must not come back in the same order on
 * every run.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Dhis2SendQueueOrderTest extends TestCase
{
    private const DATABASE = 'dhis2_queue';
    private const FAILED = 150;

    private static ?mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('INTELIS_TEST_DB_HOST');
        $user = getenv('INTELIS_TEST_DB_USER');
        if ($host === false || $host === '' || $user === false || $user === '') {
            return;
        }

        $db = new mysqli(
            $host,
            $user,
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            null,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $name = TestRun::database(self::DATABASE);
        $db->query("DROP DATABASE IF EXISTS `$name`");
        $db->query("CREATE DATABASE `$name`");
        $db->select_db($name);
        $db->query('CREATE TABLE queue (id INT PRIMARY KEY, result_sent_to_source VARCHAR(255) NULL)');

        // Refused results hold the lowest ids, so id order alone would fill every batch with them.
        $rows = [];
        for ($id = 1; $id <= self::FAILED; $id++) {
            $rows[] = "($id, 'failed')";
        }
        // Fresh results in every status a never-sent row can hold, with NULL
        // last by id: NULL must not jump ahead of an older 'pending' result.
        $rows[] = '(' . (self::FAILED + 1) . ", 'pending')";
        $rows[] = '(' . (self::FAILED + 2) . ", '')";
        $rows[] = '(' . (self::FAILED + 3) . ', NULL)';
        $rows[] = '(' . (self::FAILED + 4) . ", 'sent')";
        $db->query('INSERT INTO queue VALUES ' . implode(',', $rows));

        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db instanceof mysqli) {
            self::$db->query('DROP DATABASE IF EXISTS `' . TestRun::database(self::DATABASE) . '`');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (!self::$db instanceof mysqli) {
            $this->markTestSkipped('INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER are not set');
        }
    }

    /** @return list<int> */
    private function nextBatch(): array
    {
        $sql = "SELECT id FROM queue
                WHERE result_sent_to_source IS NULL OR result_sent_to_source NOT LIKE 'sent'
                " . Dhis2::sendQueueOrder('result_sent_to_source', 'id') . "
                LIMIT 100";

        return array_map('intval', array_column(self::$db->query($sql)->fetch_all(MYSQLI_ASSOC), 'id'));
    }

    public function testResultsNotYetTriedComeFirstInIdOrder(): void
    {
        $batch = $this->nextBatch();

        $this->assertCount(100, $batch);
        $this->assertSame([self::FAILED + 1, self::FAILED + 2, self::FAILED + 3], array_slice($batch, 0, 3));
        $this->assertNotContains(self::FAILED + 4, $batch, 'a sent result is never picked again');
    }

    public function testRefusedResultsDoNotFillEveryBatchTheSameWay(): void
    {
        // Each batch holds a random 97 of the 150 refused results. In id order
        // the same 97 would come back every run and ids 98-150 would never be
        // retried. A given result is missed by one random batch with chance
        // 53/150, so by all 40 with about 1e-18; across 150 results the test
        // fails by chance about once in 10^16 runs.
        $seen = [];
        for ($run = 0; $run < 40; $run++) {
            foreach (array_slice($this->nextBatch(), 3) as $id) {
                $seen[$id] = true;
            }
        }

        $this->assertCount(self::FAILED, $seen);
    }
}
