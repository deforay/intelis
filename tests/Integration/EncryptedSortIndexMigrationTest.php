<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use App\Utilities\DataTableUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.28 indexes the sort on a VL or CD4 patient's ID and first name.
 *
 * A sort on either column treats an encrypted value as empty, so it is no longer
 * a sort on the column itself, and the column's own index cannot hold it. Sorted
 * by Patient ID, a list of every VL sample on a large install took 3.4 seconds
 * instead of reading ten rows of an index. The new indexes are on the sort itself,
 * so DataTableUtility's sort and the index must match exactly for MySQL to use it.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them, on the database the migration suites share. Each test first
 * takes the two tables back to how they were before 5.9.28, and puts the indexes
 * back as init.sql has them afterwards.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EncryptedSortIndexMigrationTest extends TestCase
{
    private const TABLES = ['form_vl' => 'vl_sample_id', 'form_cd4' => 'cd4_id'];

    private const INDEXES = ['art_no_shown' => 'patient_art_no', 'first_name_shown' => 'patient_first_name'];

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
        $this->dropIndexes();
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        $this->dropIndexes();
        foreach (array_keys(self::TABLES) as $table) {
            foreach (self::INDEXES as $index => $column) {
                self::$db->rawQuery(
                    "ALTER TABLE `$table` ADD INDEX `$index` ((IF(`is_encrypted` = 'yes', NULL, `$column`)))"
                );
            }
        }
    }

    public function testTheMigrationAddsEachIndexOnceWhenRunTwice(): void
    {
        $this->runMigration();
        $this->runMigration();

        foreach (array_keys(self::TABLES) as $table) {
            self::assertSame(array_keys(self::INDEXES), $this->shownIndexes($table), "$table has each index once");
        }
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function sorts(): iterable
    {
        foreach (self::TABLES as $table => $key) {
            foreach (self::INDEXES as $index => $column) {
                foreach (['asc', 'desc'] as $direction) {
                    yield "$table, $column, $direction" => [$table, $key, $index, $column, $direction];
                }
            }
        }
    }

    /**
     * The sort a list asks for, as DataTableUtility builds it, can read the index
     * in order and sort nothing.
     */
    #[DataProvider('sorts')]
    public function testTheListSortReadsTheIndex(
        string $table,
        string $key,
        string $index,
        string $column,
        string $direction
    ): void {
        $this->runMigration();
        $request = ['iSortCol_0' => '0', 'sSortDir_0' => $direction, 'iSortingCols' => '1', 'bSortable_0' => 'true'];
        $order = DataTableUtility::buildOrder($request, ["vl.$column"], "vl.$key");

        $plan = self::$db->rawQueryOne(
            // Offered the index for the sort, MySQL takes it only when the sort is
            // the index's own expression. An empty table gives it no other reason.
            "EXPLAIN SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */ vl.$key
               FROM `$table` AS vl FORCE INDEX FOR ORDER BY (`$index`)
               LEFT JOIN facility_details AS f ON f.facility_id = vl.facility_id
              ORDER BY $order LIMIT 0, 10"
        );

        self::assertSame($index, $plan['key'], "the sort does not read $index: $order");
        self::assertStringNotContainsString('filesort', (string) $plan['Extra'], $order);
    }

    private function dropIndexes(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            foreach ($this->shownIndexes($table) as $index) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `$index`");
            }
        }
    }

    /** @return list<string> the table's indexes named as 5.9.28 names them */
    private function shownIndexes(string $table): array
    {
        $rows = self::$db->rawQuery(
            "SELECT INDEX_NAME, COUNT(*) AS parts FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME LIKE '%\\_shown'
              GROUP BY INDEX_NAME ORDER BY INDEX_NAME",
            [$table]
        );

        return array_map(static fn(array $row): string => (string) $row['INDEX_NAME'], $rows);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.28.sql');
        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, '_shown')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                self::$db->rawQuery($query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(4, $ran, 'the migration has its four index statements');
    }
}
