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
 * 5.9.27 indexes result_status on the EID, COVID-19, Hepatitis, TB and Custom
 * Tests samples, as VL and CD4 already were.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them, on the database the migration suites share. Each test first
 * takes the five tables back to how they were before 5.9.27, and puts the index
 * back as init.sql has it afterwards.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ResultStatusIndexMigrationTest extends TestCase
{
    private const TABLES = ['form_eid', 'form_covid19', 'form_hepatitis', 'form_tb', 'form_generic'];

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
        foreach (self::TABLES as $table) {
            foreach ($this->resultStatusIndexes($table) as $index) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `$index`");
            }
        }
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        foreach (self::TABLES as $table) {
            foreach ($this->resultStatusIndexes($table) as $index) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `$index`");
            }
            self::$db->rawQuery("ALTER TABLE `$table` ADD INDEX `result_status` (`result_status`)");
        }
    }

    public function testEachTableLooksAStatusUpInTheNewIndex(): void
    {
        $this->runMigration();
        $this->runMigration();

        foreach (self::TABLES as $table) {
            self::assertSame(['result_status'], $this->resultStatusIndexes($table), "$table has one index on it");
            $plan = self::$db->rawQueryOne(
                "EXPLAIN SELECT * FROM `$table` FORCE INDEX (`result_status`) WHERE result_status = 6"
            );
            self::assertSame('ref', $plan['type'], "$table looks a status up in the index");
        }
    }

    public function testAnIndexAddedByHandUnderAnotherNameIsKept(): void
    {
        self::$db->rawQuery('ALTER TABLE `form_eid` ADD INDEX `idx_status_by_hand` (`result_status`)');

        $this->runMigration();

        self::assertSame(['idx_status_by_hand'], $this->resultStatusIndexes('form_eid'), 'no second index on form_eid');
        self::assertSame(['result_status'], $this->resultStatusIndexes('form_tb'));
    }

    /** @return list<string> the indexes whose only column is result_status */
    private function resultStatusIndexes(string $table): array
    {
        $rows = self::$db->rawQuery(
            "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_in_index
               FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
              GROUP BY INDEX_NAME
             HAVING columns_in_index = 'result_status'
              ORDER BY INDEX_NAME",
            [$table]
        );

        return array_map(static fn(array $row): string => (string) $row['INDEX_NAME'], $rows);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.27.sql');
        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, 'result_status')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                self::$db->rawQuery($query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(5, $ran, 'the migration has its five result_status statements');
    }
}
