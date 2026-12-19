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
 * 5.9.26 makes sample_batch_id an indexed INT on every test table, keeps each
 * real batch id, and turns every value that names no batch into NULL.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them, on the database the migration suites share. Strict mode is
 * on while they run: there, an empty string left in a VARCHAR column stops the
 * change of type with an error instead of turning into 0. Each table is
 * emptied and its column put back to INT, as init.sql has it, after each test.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleBatchIdIntMigrationTest extends TestCase
{
    private const VARCHAR_TABLES = ['form_vl', 'form_cd4', 'form_generic'];
    private const INT_TABLES = ['form_eid', 'form_covid19', 'form_tb', 'form_hepatitis'];

    private static ?DatabaseService $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        // Before 5.9.26 only VL and CD4 had an index on sample_batch_id.
        foreach (['form_eid', 'form_covid19', 'form_tb', 'form_hepatitis', 'form_generic'] as $table) {
            if (self::$db->rawQueryOne("SHOW INDEX FROM `$table` WHERE Key_name = 'sample_batch_id'")) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `sample_batch_id`");
            }
        }
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->rawQuery("SET SESSION sql_mode = ''");
        foreach ([...self::VARCHAR_TABLES, ...self::INT_TABLES] as $table) {
            self::$db->rawQuery("DELETE FROM `$table`");
            self::$db->rawQuery("ALTER TABLE `$table` MODIFY `sample_batch_id` INT NULL DEFAULT NULL");
        }
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    public function testVarcharColumnsBecomeIntAndKeepEveryBatchId(): void
    {
        $db = self::$db;
        $values = ['12', '007', '1000000000', '2147483647', '', '0', '00', 'abc', '12abc', ' 5', '2147483648', null];
        $expected = [12, 7, 1000000000, 2147483647, null, null, null, null, null, null, null, null];

        // Rows go in as an older release stored them: VARCHAR, no strict mode.
        // Only sample_batch_id matters here, so the rows name no sample status.
        $db->rawQuery("SET SESSION sql_mode = ''");
        $db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
        foreach (self::VARCHAR_TABLES as $table) {
            $db->rawQuery("ALTER TABLE `$table` MODIFY `sample_batch_id` VARCHAR(11) NULL DEFAULT NULL");
            foreach ($values as $value) {
                $db->rawQuery("INSERT INTO `$table` (sample_batch_id) VALUES (?)", [$value]);
            }
        }

        $this->runMigration();
        $this->runMigration();

        foreach (self::VARCHAR_TABLES as $table) {
            self::assertSame('int', $this->columnType($table), "$table.sample_batch_id is an INT");
            self::assertSame($expected, $this->batchIds($table), "$table keeps each batch id and nothing else");
            self::assertSame(
                'ref',
                $db->rawQueryOne("EXPLAIN SELECT * FROM `$table` WHERE sample_batch_id = 12")['type'],
                "$table looks a batch up in its index"
            );
        }
    }

    public function testZeroAndNegativeBatchIdsInIntColumnsBecomeNull(): void
    {
        $db = self::$db;
        $db->rawQuery("SET SESSION sql_mode = ''");
        $db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
        foreach (self::INT_TABLES as $table) {
            foreach (['12', '', '0', '-3', null] as $value) {
                $db->rawQuery("INSERT INTO `$table` (sample_batch_id) VALUES (?)", [$value]);
            }
        }

        $this->runMigration();

        foreach (self::INT_TABLES as $table) {
            self::assertSame('int', $this->columnType($table));
            self::assertSame([12, null, null, null, null], $this->batchIds($table), $table);
            self::assertSame(
                'ref',
                $db->rawQueryOne("EXPLAIN SELECT * FROM `$table` WHERE sample_batch_id = 12")['type'],
                "$table looks a batch up in its index"
            );
        }
    }

    private function columnType(string $table): string
    {
        return (string) self::$db->rawQueryOne(
            "SELECT DATA_TYPE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'sample_batch_id'",
            [$table]
        )['DATA_TYPE'];
    }

    /** @return list<int|null> in the order the rows went in */
    private function batchIds(string $table): array
    {
        $rows = self::$db->rawQuery("SELECT * FROM `$table`");
        $primary = (string) self::$db->rawQueryOne(
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY'",
            [$table]
        )['COLUMN_NAME'];
        usort($rows, static fn(array $a, array $b): int => (int) $a[$primary] <=> (int) $b[$primary]);

        return array_map(
            static fn(array $row): ?int => $row['sample_batch_id'] === null ? null : (int) $row['sample_batch_id'],
            $rows
        );
    }

    private function runMigration(): void
    {
        self::$db->rawQuery("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.26.sql');

        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, 'sample_batch_id')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(15, $ran, 'the migration has its fifteen sample_batch_id statements');
    }
}
