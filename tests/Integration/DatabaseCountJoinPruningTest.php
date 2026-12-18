<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use mysqli;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestRun;

/**
 * getDataAndCount() counts a listing without the LEFT JOINs that cannot change
 * the number, against a real server.
 *
 * Every test compares the count with the number of rows the listing query
 * really returns. The data is built so that each join that must stay would
 * change that number if it went: a sample with many results, a text key where
 * '1' and '01' both equal the number 1, a key of two columns joined on one.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run. Without them the suite skips.
 */
final class DatabaseCountJoinPruningTest extends TestCase
{
    private static ?DatabaseService $db = null;
    private static ?mysqli $observer = null;
    private static string $database = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('INTELIS_TEST_DB_HOST');
        $user = getenv('INTELIS_TEST_DB_USER');

        if ($host === false || $host === '' || $user === false || $user === '') {
            return;
        }

        $port = (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306);
        $password = (string) (getenv('INTELIS_TEST_DB_PASS') ?: '');

        self::$database = TestRun::database('intelis_count_prune');
        $setup = new mysqli($host, $user, $password, null, $port);
        $setup->query('DROP DATABASE IF EXISTS `' . self::$database . '`');
        $setup->query('CREATE DATABASE `' . self::$database . '`');
        $setup->select_db(self::$database);
        foreach (
            [
                'CREATE TABLE samples (id INT PRIMARY KEY, facility_id INT, batch_id INT, user_num INT,
                    pair_a INT, big_id BIGINT, status INT)',
                'CREATE TABLE facilities (facility_id INT PRIMARY KEY, fname VARCHAR(16), state_id INT)',
                'CREATE TABLE states (state_id SMALLINT PRIMARY KEY, sname VARCHAR(16))',
                'CREATE TABLE batches (batch_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(16))',
                'CREATE TABLE results (result_id INT PRIMARY KEY, sample_id INT)',
                'CREATE TABLE users (user_id VARCHAR(8) PRIMARY KEY)',
                'CREATE TABLE pairs (a INT, b INT, UNIQUE KEY (a, b))',
                'CREATE TABLE bigs (id BIGINT PRIMARY KEY)',
                "INSERT INTO samples VALUES
                    (1, 1, 1, 1, 1, 1, 7), (2, 1, NULL, 2, 1, 1, 7), (3, 2, 2, NULL, 2, 2, 7),
                    (4, 9, 9, 1, 3, 3, 12), (5, NULL, 1, 1, 1, NULL, 7)",
                "INSERT INTO facilities VALUES (1, 'one', 1), (2, 'two', 2)",
                "INSERT INTO states VALUES (1, 'north'), (2, 'south')",
                "INSERT INTO batches VALUES (1, 'B1'), (2, 'B2')",
                'INSERT INTO results VALUES (1, 1), (2, 1), (3, 1), (4, 3)',
                "INSERT INTO users VALUES ('1'), ('01'), ('1abc'), ('2')",
                'INSERT INTO pairs VALUES (1, 1), (1, 2), (2, 1)',
                'INSERT INTO bigs VALUES (1), (2)',
            ] as $statement
        ) {
            $setup->query($statement);
        }
        $setup->close();

        self::$db = new DatabaseService([
            'host' => $host,
            'username' => $user,
            'password' => $password,
            'db' => self::$database,
            'port' => $port,
        ]);
        self::$observer = new mysqli($host, $user, $password, self::$database, $port);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$observer instanceof mysqli) {
            self::$observer->query('DROP DATABASE IF EXISTS `' . self::$database . '`');
            self::$observer->close();
        }
    }

    protected function setUp(): void
    {
        if (!self::$db instanceof DatabaseService) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        self::$db->ensureConnection();
        // The count drops to READ COMMITTED and back. Starting there leaves the
        // count query as the last one sent, so the tests can read it.
        self::$db->rawQuery('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        unset($_SESSION['queryCounters']);
    }

    /**
     * The listing's count, the rows the query really returns, and the count
     * query that was sent.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function counted(string $sql): array
    {
        [, $count] = self::$db->getDataAndCount($sql . ' LIMIT 0,1');
        $sent = (string) self::$db->getLastQuery();
        $real = self::$observer->query($sql)->num_rows;
        return [$count, $real, $sent];
    }

    private const string LISTING = 'SELECT s.*, f.fname, st.sname, b.code FROM samples s
        LEFT JOIN facilities f ON f.facility_id = s.facility_id
        LEFT JOIN states st ON st.state_id = f.state_id
        LEFT JOIN batches b ON b.batch_id = s.batch_id';

    public function testAListingIsCountedWithoutItsLookupJoins(): void
    {
        [$count, $real, $sent] = $this->counted(self::LISTING . ' WHERE s.status != 12 ORDER BY s.id DESC');

        self::assertSame(4, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('totalCount', $sent);
        self::assertStringNotContainsString('JOIN', $sent);
    }

    public function testAFilterOnAJoinedTableKeepsThatJoin(): void
    {
        [$count, $real, $sent] = $this->counted(self::LISTING . " WHERE st.sname = 'north'");

        self::assertSame(2, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN states', $sent);
        self::assertStringContainsString('JOIN facilities', $sent, 'states is reached through facilities');
        self::assertStringNotContainsString('JOIN batches', $sent);

        [$count, $real] = $this->counted(self::LISTING . " WHERE b.code IS NULL");

        self::assertSame(2, $real, 'no batch, and a batch that does not exist');
        self::assertSame($real, $count);
    }

    public function testAJoinThatMatchesManyRowsIsCountedWithIt(): void
    {
        [$count, $real, $sent] = $this->counted(
            'SELECT s.id FROM samples s LEFT JOIN results r ON r.sample_id = s.id'
        );

        self::assertSame(7, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN results', $sent);
    }

    public function testATextKeyComparedWithANumberIsCountedWithIt(): void
    {
        [$count, $real, $sent] = $this->counted(
            'SELECT s.id FROM samples s LEFT JOIN users u ON u.user_id = s.user_num'
        );

        self::assertSame(11, $real, "'1', '01' and '1abc' all equal 1");
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN users', $sent);
    }

    public function testHalfOfATwoColumnKeyIsCountedWithIt(): void
    {
        [$count, $real, $sent] = $this->counted(
            'SELECT s.id FROM samples s LEFT JOIN pairs p ON p.a = s.pair_a'
        );

        self::assertSame(8, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN pairs', $sent);

        [$count, $real, $sent] = $this->counted(
            'SELECT s.id FROM samples s LEFT JOIN pairs p ON p.a = s.pair_a AND p.b = s.facility_id'
        );

        self::assertSame(5, $real);
        self::assertSame($real, $count);
        self::assertStringNotContainsString('JOIN', $sent, 'both columns of the key');
    }

    public function testANegatedKeyConditionIsCountedWithIt(): void
    {
        [$count, $real, $sent] = $this->counted(
            "SELECT s.id FROM samples s LEFT JOIN batches b ON NOT (b.code = 'B1' AND b.batch_id = s.batch_id)"
        );

        self::assertSame(7, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN batches', $sent);
    }

    public function testABigintKeyIsCountedWithIt(): void
    {
        [$count, $real, $sent] = $this->counted('SELECT s.id FROM samples s LEFT JOIN bigs g ON g.id = s.big_id');

        self::assertSame(5, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN bigs', $sent, 'past 2^53 two values can be one double');
    }

    public function testAColumnNamedWithoutItsTableFallsBackToEveryJoin(): void
    {
        [$count, $real, $sent] = $this->counted(self::LISTING . " WHERE fname = 'one'");

        self::assertSame(2, $real);
        self::assertSame($real, $count);
        self::assertStringContainsString('JOIN facilities', $sent);
    }

    public function testThePagesOfOneListingShareOneCount(): void
    {
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        ini_set('session.save_path', sys_get_temp_dir());
        session_start();
        try {
            $listing = self::LISTING . ' WHERE s.status != 12';
            [, $first] = self::$db->getDataAndCount("$listing ORDER BY s.id LIMIT 0,1");
            self::$observer->query('INSERT INTO samples VALUES (6, 1, 1, 1, 1, 1, 7)');
            [, $next] = self::$db->getDataAndCount("$listing ORDER BY s.id DESC LIMIT 1,1");
            [, $other] = self::$db->getDataAndCount(self::LISTING . ' WHERE s.status = 7 LIMIT 0,1');

            self::assertSame(4, $first);
            self::assertSame($first, $next, 'another page and sort of the same listing');
            self::assertSame(5, $other, 'another filter is counted afresh');
        } finally {
            self::$observer->query('DELETE FROM samples WHERE id = 6');
            unset($_SESSION['queryCounters']);
            session_destroy();
        }
    }
}
