<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use InvalidArgumentException;
use mysqli;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestRun;

/**
 * The strict condition builders on DatabaseService (whereEq() to whereRaw(),
 * leftJoin(), innerJoin()), against a real server.
 *
 * The tests check the rows a query returns, the SQL it ran, that builders chain
 * with their values bound in order, and that each refusal leaves no condition
 * behind for the next query. The old where(), orWhere(), join() and joinWhere()
 * are protected, so code outside the database classes cannot call them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run. Without them the suite skips.
 */
final class DatabaseConditionBuildersTest extends TestCase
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

        self::$database = TestRun::database('intelis_condition_builders_test');
        $bootstrap = new mysqli($host, $user, $password, null, $port);
        $bootstrap->query('DROP DATABASE IF EXISTS `' . self::$database . '`');
        $bootstrap->query('CREATE DATABASE `' . self::$database . '`');
        $bootstrap->close();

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
        self::$observer->query('DROP TABLE IF EXISTS samples');
        self::$observer->query('DROP TABLE IF EXISTS facilities');
        self::$observer->query('CREATE TABLE facilities (facility_id INT PRIMARY KEY, name VARCHAR(32))');
        self::$observer->query(
            'CREATE TABLE samples (sample_id INT PRIMARY KEY, facility_id INT NULL,
                status VARCHAR(16) NULL, result VARCHAR(16) NULL, taken_on DATE NULL)'
        );
        self::$observer->query("INSERT INTO facilities VALUES (1, 'one'), (2, 'two')");
        self::$observer->query(
            "INSERT INTO samples VALUES
                (1, 1, 'active', NULL, '2026-10-01'),
                (2, 1, 'active', '50', '2026-10-05'),
                (3, 2, 'cancelled', NULL, '2026-10-09'),
                (4, 3, 'DBNULL', '0', '2026-10-12'),
                (5, NULL, '0', 'TND', NULL)"
        );
    }

    /** @return list<int> */
    private function ids(array $rows): array
    {
        return array_map(static fn(array $row): int => (int) $row['sample_id'], $rows);
    }

    /** @return list<int> */
    private function sampleIds(): array
    {
        return $this->ids(self::$db->orderBy('sample_id', 'ASC')->get('samples', null, 'sample_id'));
    }

    public function testWhereEqMatchesTheValue(): void
    {
        self::$db->whereEq('status', 'active');
        $this->assertSame([1, 2], $this->sampleIds());
        $this->assertStringContainsString("WHERE  status = 'active'", self::$db->getLastQuery());
    }

    public function testWhereEqBindsTheStringsWhereTreatsSpecially(): void
    {
        // where('status', 'DBNULL') writes no comparison at all.
        self::$db->whereEq('status', 'DBNULL');
        $this->assertSame([4], $this->sampleIds());

        self::$db->whereEq('status', '0');
        $this->assertSame([5], $this->sampleIds());

        self::$db->whereEq('facility_id', 2);
        $this->assertSame([3], $this->sampleIds());
    }

    public function testWhereEqRefusesNullAndBooleans(): void
    {
        foreach ([null, true, false, ['active']] as $value) {
            try {
                self::$db->whereEq('status', $value);
                $this->fail('whereEq() accepted ' . get_debug_type($value));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('whereEq()', $e->getMessage());
            }
        }
        $this->assertStringContainsString('whereNull()', $this->refusal(fn() => self::$db->whereEq('status', null)));

        // Nothing was added, so the next query sees every row.
        $this->assertSame([1, 2, 3, 4, 5], $this->sampleIds());
    }

    public function testWhereNotEqLeavesOutNullColumns(): void
    {
        self::$db->whereNotEq('facility_id', 1);
        $this->assertSame([3, 4], $this->sampleIds());
    }

    public function testWhereInAndNotIn(): void
    {
        self::$db->whereIn('sample_id', [1, 3, '5']);
        $this->assertSame([1, 3, 5], $this->sampleIds());
        // getLastQuery() shows every bound value quoted.
        $this->assertStringContainsString("sample_id IN ('1', '3', '5')", self::$db->getLastQuery());

        self::$db->whereNotIn('facility_id', [1]);
        $this->assertSame([3, 4], $this->sampleIds());
    }

    public function testWhereInRefusesAnEmptyListAndNullItems(): void
    {
        $this->assertStringContainsString('is empty', $this->refusal(fn() => self::$db->whereIn('sample_id', [])));
        $this->assertStringContainsString('is empty', $this->refusal(fn() => self::$db->whereNotIn('sample_id', [])));
        $this->assertStringContainsString('null', $this->refusal(fn() => self::$db->whereIn('sample_id', [1, null])));

        $this->assertSame([1, 2, 3, 4, 5], $this->sampleIds());
    }

    public function testWhereNullAndNotNull(): void
    {
        self::$db->whereNull('result');
        $this->assertSame([1, 3], $this->sampleIds());

        self::$db->whereNotNull('result');
        $this->assertSame([2, 4, 5], $this->sampleIds());
    }

    public function testWhereBetweenIncludesBothBounds(): void
    {
        self::$db->whereBetween('taken_on', '2026-10-05', '2026-10-09');
        $this->assertSame([2, 3], $this->sampleIds());

        $this->assertStringContainsString('whereBetween()', $this->refusal(
            fn() => self::$db->whereBetween('taken_on', null, '2026-10-09')
        ));
    }

    public function testWhereRawKeepsAnOrGroupTogether(): void
    {
        // Without the parentheses, "facility_id = 1 AND status = ? OR status = ?"
        // would match sample 3 from facility 2.
        self::$db->whereEq('facility_id', 1)->whereRaw('status = ? OR status = ?', ['active', 'cancelled']);
        $this->assertSame([1, 2], $this->sampleIds());
    }

    public function testWhereRawRefusesAMismatchedPlaceholderCount(): void
    {
        $this->assertStringContainsString(
            '2 placeholder(s) but 1 value(s)',
            $this->refusal(fn() => self::$db->whereRaw('a = ? OR b = ?', [1]))
        );
        $this->assertStringContainsString(
            '0 placeholder(s) but 1 value(s)',
            $this->refusal(fn() => self::$db->whereRaw('a = 1', [1]))
        );
    }

    public function testAColumnMustBeAName(): void
    {
        foreach (['status', '`status`', 'samples.status', 'samples.`status`', '`samples`.`status`'] as $column) {
            self::$db->whereEq($column, 'active');
            $this->assertSame([1, 2], $this->sampleIds(), $column);
        }

        foreach (["status = 'x' OR 1", 'DATE(taken_on)', 'status ', '1status', 'a.b.c', ''] as $column) {
            $this->assertStringContainsString(
                'is not a column name',
                $this->refusal(fn() => self::$db->whereEq($column, 'x')),
                $column
            );
        }
        $this->assertSame([1, 2, 3, 4, 5], $this->sampleIds());
    }

    public function testChainedBuildersBindTheirValuesInOrder(): void
    {
        self::$db->whereEq('facility_id', 1)
            ->whereIn('sample_id', [1, 2, 3])
            ->whereEq('status', 'active')
            ->whereNull('result');
        $this->assertSame([1], $this->sampleIds());
        $this->assertStringContainsString(
            "facility_id = '1' AND sample_id IN ('1', '2', '3') AND status = 'active' AND result IS NULL",
            self::$db->getLastQuery()
        );
    }

    public function testTheOldConditionMethodsCannotBeCalledFromOutside(): void
    {
        foreach (['where', 'orWhere', 'join', 'joinWhere'] as $method) {
            $this->assertFalse(is_callable([self::$db, $method]), $method);
            $this->assertTrue((new \ReflectionMethod(self::$db, $method))->isProtected(), $method);
        }
    }

    public function testTheBuildersNarrowAnUpdateAndADelete(): void
    {
        self::$db->whereEq('status', 'active')->whereNull('result');
        $this->assertTrue(self::$db->update('samples', ['result' => 'set']));

        $results = self::$observer->query('SELECT sample_id, result FROM samples ORDER BY sample_id')
            ->fetch_all(MYSQLI_ASSOC);
        $this->assertSame(['set', '50', null, '0', 'TND'], array_column($results, 'result'));

        self::$db->whereIn('sample_id', [4, 5]);
        $this->assertTrue(self::$db->delete('samples'));
        $this->assertSame([1, 2, 3], $this->sampleIds());
    }

    public function testLeftJoinKeepsRowsWithoutAMatchAndInnerJoinDropsThem(): void
    {
        $rows = self::$db->leftJoin('facilities f', 'f.facility_id = s.facility_id')
            ->orderBy('s.sample_id', 'ASC')
            ->get('samples s', null, 's.sample_id, f.name');
        $this->assertSame([1, 2, 3, 4, 5], $this->ids($rows));
        $this->assertSame(['one', 'one', 'two', null, null], array_column($rows, 'name'));
        $this->assertStringContainsString(
            'LEFT JOIN facilities f on f.facility_id = s.facility_id',
            self::$db->getLastQuery()
        );

        $rows = self::$db->innerJoin('facilities f', 'f.facility_id = s.facility_id')
            ->whereEq('f.name', 'one')
            ->orderBy('s.sample_id', 'ASC')
            ->get('samples s', null, 's.sample_id');
        $this->assertSame([1, 2], $this->ids($rows));
        $this->assertStringContainsString('INNER JOIN facilities f on', self::$db->getLastQuery());
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('The call was not refused.');
    }
}
