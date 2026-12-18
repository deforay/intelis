<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.25 renames failure_id to test_failure_reason_id on a
 * r_generic_test_failure_reasons table created with the VL table's columns,
 * and leaves a table already in shape alone.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them, on the database the migration suites share. The table is
 * put back as init.sql makes it after each test.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GenericFailureReasonIdMigrationTest extends TestCase
{
    private static ?DatabaseService $db = null;
    private static string $create = '';

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
        if (self::$db !== null) {
            self::$create = (string) self::$db->rawQueryOne(
                'SHOW CREATE TABLE r_generic_test_failure_reasons'
            )['Create Table'];
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        self::$db->rawQuery('DELETE FROM generic_test_failure_reason_map');
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->rawQuery('DROP TABLE IF EXISTS r_generic_test_failure_reasons');
            self::$db->rawQuery(self::$create);
            self::$db->rawQuery('DELETE FROM generic_test_failure_reason_map');
        }
    }

    public function testADriftedTableKeepsItsIds(): void
    {
        $db = self::$db;
        $db->rawQuery('DROP TABLE r_generic_test_failure_reasons');
        $db->rawQuery(
            "CREATE TABLE r_generic_test_failure_reasons (
                failure_id int NOT NULL AUTO_INCREMENT,
                failure_reason varchar(256) DEFAULT NULL,
                status varchar(256) DEFAULT NULL,
                test_failure_reason_code varchar(256) DEFAULT NULL,
                test_failure_reason varchar(256) DEFAULT NULL,
                test_failure_reason_status varchar(256) DEFAULT NULL,
                updated_datetime datetime DEFAULT CURRENT_TIMESTAMP,
                data_sync int DEFAULT NULL,
                PRIMARY KEY (failure_id)
            )"
        );
        $db->rawQuery(
            "INSERT INTO r_generic_test_failure_reasons (failure_id, failure_reason, status, test_failure_reason)
             VALUES (7, 'Old seven', 'inactive', 'Seven'), (12, 'Old twelve', 'active', 'Twelve')"
        );
        $db->rawQuery(
            'INSERT INTO generic_test_failure_reason_map (test_failure_reason_id, test_type_id) VALUES (7, 1)'
        );

        $this->runMigration();
        $this->runMigration();

        self::assertSame([], $this->column('failure_id'));
        self::assertSame(
            ['COLUMN_KEY' => 'PRI', 'EXTRA' => 'auto_increment', 'IS_NULLABLE' => 'NO'],
            $this->column('test_failure_reason_id')
        );
        self::assertSame(
            'Seven',
            $db->rawQueryOne(
                'SELECT r.test_failure_reason FROM generic_test_failure_reason_map m
                   JOIN r_generic_test_failure_reasons r ON r.test_failure_reason_id = m.test_failure_reason_id'
            )['test_failure_reason'],
            'The mapping still finds its reason.'
        );
        // The copy step reads the old names and statuses after the rename.
        self::assertSame(
            [['7', 'Old seven', 'inactive'], ['12', 'Old twelve', 'active']],
            array_map(
                static fn(array $r): array => array_map('strval', array_values($r)),
                $db->rawQuery(
                    'SELECT test_failure_reason_id, failure_reason, status
                       FROM r_generic_test_failure_reasons ORDER BY test_failure_reason_id'
                )
            )
        );
        $db->insert('r_generic_test_failure_reasons', ['test_failure_reason' => 'New']);
        self::assertSame(13, (int) $db->getInsertId(), 'New ids still count up from the old ones.');
    }

    public function testATableInShapeIsLeftAlone(): void
    {
        self::$db->insert('r_generic_test_failure_reasons', [
            'test_failure_reason_id' => 4, 'test_failure_reason_code' => 'x', 'test_failure_reason' => 'Reason',
        ]);
        $before = self::$db->rawQueryOne('SHOW CREATE TABLE r_generic_test_failure_reasons');

        $this->runMigration();

        self::assertSame($before, self::$db->rawQueryOne('SHOW CREATE TABLE r_generic_test_failure_reasons'));
        self::assertSame('Reason', self::$db->rawQueryOne(
            'SELECT test_failure_reason FROM r_generic_test_failure_reasons WHERE test_failure_reason_id = 4'
        )['test_failure_reason']);
    }

    /** @return array<string, string>|array{} */
    private function column(string $name): array
    {
        return self::$db->rawQueryOne(
            "SELECT COLUMN_KEY, EXTRA, IS_NULLABLE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'r_generic_test_failure_reasons'
                AND COLUMN_NAME = ?",
            [$name]
        ) ?: [];
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.25.sql');

        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, '`r_generic_test_failure_reasons`')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(1, $ran, 'the migration has its rename');
    }
}
