<?php

declare(strict_types=1);

namespace Tests\Integration;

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
        LegacyAppHarness::shutdown();

        $db = LegacyAppHarness::boot($this->database, self::TABLES);

        // So this checks emptying, not a rebuild.
        self::assertTrue(LegacyAppHarness::lastBootReused(), 'The database was rebuilt, not reused.');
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

    public function testAChangedForeignKeyActionIsNotKept(): void
    {
        LegacyAppHarness::boot($this->database, self::TABLES);
        $built = $this->deleteRule('user_details_ibfk_1');
        LegacyAppHarness::shutdown();
        self::assertNotNull($built);
        self::assertNotSame('CASCADE', $built);

        $this->assertRebuiltAfter(
            'ALTER TABLE user_details DROP FOREIGN KEY user_details_ibfk_1',
            'ALTER TABLE user_details ADD CONSTRAINT user_details_ibfk_1'
                . ' FOREIGN KEY (role_id) REFERENCES roles (role_id) ON DELETE CASCADE'
        );

        self::assertSame($built, $this->deleteRule('user_details_ibfk_1'));
    }

    public function testAHiddenIndexIsNotKept(): void
    {
        $index = $this->anyIndexOf('user_details');
        $this->assertRebuiltAfter("ALTER TABLE user_details ALTER INDEX `$index` INVISIBLE");

        $visible = LegacyAppHarness::db()->rawQueryOne(
            'SELECT IS_VISIBLE AS v FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_details' AND INDEX_NAME = ?",
            [$index]
        );
        self::assertSame('YES', $visible['v'] ?? null);
    }

    public function testAChangedDatabaseCollationIsNotKept(): void
    {
        LegacyAppHarness::boot($this->database, self::TABLES);
        $built = $this->databaseCollation();
        LegacyAppHarness::shutdown();
        $other = $built === 'utf8mb4_bin' ? 'utf8mb4_general_ci' : 'utf8mb4_bin';

        $this->assertRebuiltAfter('ALTER DATABASE `' . $this->database . '` COLLATE ' . $other);

        self::assertSame($built, $this->databaseCollation());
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
    private function assertRebuiltAfter(string ...$changes): void
    {
        LegacyAppHarness::boot($this->database, self::TABLES);
        foreach ($changes as $change) {
            $this->ddl($change);
        }
        LegacyAppHarness::shutdown();

        LegacyAppHarness::boot($this->database, self::TABLES);

        self::assertFalse(LegacyAppHarness::lastBootReused(), 'The database was reused, not rebuilt.');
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

    private function deleteRule(string $constraint): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT DELETE_RULE AS r FROM information_schema.REFERENTIAL_CONSTRAINTS'
                . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
            [$constraint]
        );
        return $row['r'] ?? null;
    }

    private function databaseCollation(): string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT DEFAULT_COLLATION_NAME AS c FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        );
        return (string) ($row['c'] ?? '');
    }

    /** A secondary index the table is built with. */
    private function anyIndexOf(string $table): string
    {
        LegacyAppHarness::boot($this->database, self::TABLES);
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT INDEX_NAME AS i FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME <> 'PRIMARY' ORDER BY 1 LIMIT 1",
            [$table]
        );
        LegacyAppHarness::shutdown();
        self::assertNotEmpty($row['i'] ?? '', "$table has no secondary index to hide");
        return (string) $row['i'];
    }

    /** Where sql/init.sql starts the table's counter, which is not always 1. */
    private static function firstIdOnAFreshBuild(string $table): int
    {
        $initSql = (string) file_get_contents(dirname(__DIR__, 2) . '/sql/init.sql');
        preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \(.*?^\) ENGINE=([^;]*);/ms', $initSql, $create);
        self::assertNotEmpty($create, "sql/init.sql has no CREATE TABLE for $table");
        return preg_match('/AUTO_INCREMENT=(\d+)/', $create[1], $start) === 1 ? (int) $start[1] : 1;
    }
}
