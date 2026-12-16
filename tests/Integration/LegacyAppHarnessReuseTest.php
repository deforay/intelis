<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use mysqli;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * LegacyAppHarness::boot() empties the database the last test left, instead of
 * building it again, when its structure is untouched. These check that a test
 * still starts on exactly what a fresh build gives: no rows from before, ids
 * where a fresh build starts them, and none of the structure an earlier test
 * changed.
 */
final class LegacyAppHarnessReuseTest extends TestCase
{
    /** roles starts its ids where sql/init.sql says. r_generic_test_categories has no start, so 1. */
    private const array TABLES = ['roles', 'user_details', 'r_generic_test_categories'];

    private const string MARK = 'utf8mb4_bin';

    private string $database = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->database = TestRun::database('intelis_harness_reuse_test');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testRowsFromTheLastTestAreGoneAndIdsStartAgain(): void
    {
        $db = LegacyAppHarness::boot($this->database, self::TABLES);
        $db->insert('roles', ['role_name' => 'A', 'role_code' => 'a', 'access_type' => 'testing-lab']);
        $db->insert('roles', ['role_name' => 'B', 'role_code' => 'b', 'access_type' => 'testing-lab']);
        $db->insert('r_generic_test_categories', ['test_category_name' => 'X']);
        $db->insert('r_generic_test_categories', ['test_category_name' => 'Y']);
        $db->insert('user_details', [
            'user_id' => 'u1',
            'user_name' => 'One',
            'role_id' => self::firstIdOnAFreshBuild('roles'),
        ]);
        $this->mark();
        LegacyAppHarness::shutdown();

        $db = LegacyAppHarness::boot($this->database, self::TABLES);

        // Still marked, so this checks emptying, not a rebuild.
        self::assertTrue($this->stillMarked($db), 'The database was rebuilt, not reused.');
        self::assertSame(0, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM roles')['n']);
        self::assertSame(0, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM user_details')['n']);
        self::assertSame(0, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM r_generic_test_categories')['n']);
        $db->insert('roles', ['role_name' => 'C', 'role_code' => 'c', 'access_type' => 'testing-lab']);
        self::assertSame(
            self::firstIdOnAFreshBuild('roles'),
            (int) $db->rawQueryOne("SELECT role_id FROM roles WHERE role_code = 'c'")['role_id']
        );
        $db->insert('r_generic_test_categories', ['test_category_name' => 'Z']);
        self::assertSame(1, self::firstIdOnAFreshBuild('r_generic_test_categories'));
        $category = $db->rawQueryOne('SELECT test_category_id FROM r_generic_test_categories');
        self::assertSame(1, (int) $category['test_category_id']);
    }

    public function testAnAddedColumnIsNotKept(): void
    {
        $this->assertRebuiltAfter('ALTER TABLE roles ADD COLUMN leftover INT NULL');

        self::assertSame([], LegacyAppHarness::db()->rawQuery("SHOW COLUMNS FROM roles LIKE 'leftover'"));
    }

    public function testAnAddedIndexIsNotKept(): void
    {
        $this->assertRebuiltAfter('CREATE INDEX leftover_idx ON roles (role_name)');

        self::assertSame([], LegacyAppHarness::db()->rawQuery("SHOW INDEX FROM roles WHERE Key_name = 'leftover_idx'"));
    }

    public function testAnAddedTriggerIsNotKept(): void
    {
        $this->assertRebuiltAfter(
            'CREATE TRIGGER leftover_trg BEFORE INSERT ON roles FOR EACH ROW SET NEW.role_name = UPPER(NEW.role_name)'
        );

        self::assertSame([], LegacyAppHarness::db()->rawQuery("SHOW TRIGGERS WHERE `Trigger` = 'leftover_trg'"));
    }

    public function testAnAddedTableIsNotKept(): void
    {
        $this->assertRebuiltAfter('CREATE TABLE leftover (id INT PRIMARY KEY)');

        self::assertSame([], LegacyAppHarness::db()->rawQuery("SHOW TABLES LIKE 'leftover'"));
    }

    public function testAChangedColumnIsNotKept(): void
    {
        $this->assertRebuiltAfter('ALTER TABLE roles MODIFY role_name VARCHAR(7) NULL');

        $column = LegacyAppHarness::db()->rawQueryOne("SHOW COLUMNS FROM roles LIKE 'role_name'");
        self::assertNotSame('varchar(7)', strtolower((string) $column['Type']));
    }

    public function testADroppedTableIsBuiltAgain(): void
    {
        $this->assertRebuiltAfter('DROP TABLE user_details');

        self::assertCount(1, LegacyAppHarness::db()->rawQuery("SHOW TABLES LIKE 'user_details'"));
    }

    public function testADifferentTableListIsBuiltFresh(): void
    {
        LegacyAppHarness::boot($this->database, self::TABLES);
        LegacyAppHarness::shutdown();

        $db = LegacyAppHarness::boot($this->database, ['roles']);

        self::assertSame([], $db->rawQuery("SHOW TABLES LIKE 'user_details'"));
    }

    /** Boots, changes the structure, then boots again and checks it was rebuilt. */
    private function assertRebuiltAfter(string $change): void
    {
        $db = LegacyAppHarness::boot($this->database, self::TABLES);
        $this->ddl($change);
        $this->mark();
        LegacyAppHarness::shutdown();

        $db = LegacyAppHarness::boot($this->database, self::TABLES);

        self::assertFalse($this->stillMarked($db), 'The database was reused, not rebuilt.');
    }

    /**
     * Runs a statement MySQL refuses to prepare, such as CREATE TRIGGER, which
     * DatabaseService always prepares.
     */
    private function ddl(string $sql): void
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            $this->database,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $mysqli->query($sql);
        $mysqli->close();
    }

    /** Where sql/init.sql starts the table's counter, which is not always 1. */
    private static function firstIdOnAFreshBuild(string $table): int
    {
        $initSql = (string) file_get_contents(dirname(__DIR__, 2) . '/sql/init.sql');
        preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \(.*?^\) ENGINE=([^;]*);/ms', $initSql, $create);
        self::assertNotEmpty($create, "sql/init.sql has no CREATE TABLE for $table");
        return preg_match('/AUTO_INCREMENT=(\d+)/', $create[1], $start) === 1 ? (int) $start[1] : 1;
    }

    /**
     * Marks the database in a way only a rebuild undoes: a default collation no
     * test database is created with. Emptying the tables leaves it. DROP and
     * CREATE DATABASE reset it.
     */
    private function mark(): void
    {
        $this->ddl('ALTER DATABASE `' . $this->database . '` COLLATE ' . self::MARK);
    }

    private function stillMarked(DatabaseService $db): bool
    {
        $row = $db->rawQueryOne(
            'SELECT DEFAULT_COLLATION_NAME AS c FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$this->database]
        );
        return ($row['c'] ?? '') === self::MARK;
    }
}
