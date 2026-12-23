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
 * 5.9.35 indexes the External Sample ID of the tests whose lists search it, so a
 * search no longer reads every sample.
 *
 * Runs the file's statements as bin/migrate.php does, on the database the migration
 * suites share, after taking the tables back to how they were before 5.9.35.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ExternalSampleCodeIndexMigrationTest extends TestCase
{
    private const array TABLES = ['form_vl', 'form_eid', 'form_hepatitis'];

    private static ?DatabaseService $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        foreach (self::TABLES as $table) {
            foreach ($this->indexes($table) as $index) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `$index`");
            }
        }
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            $this->runMigration();
        }
    }

    public function testASearchForTheStartOfTheIdCanUseTheOneIndex(): void
    {
        foreach (self::TABLES as $table) {
            self::assertNotContains('external_sample_code', $this->usable($table), "$table, before");
        }
        $this->runMigration();
        $this->runMigration();
        foreach (self::TABLES as $table) {
            self::assertSame(['external_sample_code'], $this->indexes($table), "$table, after running it twice");
            self::assertContains('external_sample_code', $this->usable($table), "$table, after");
        }
    }

    /** @return list<string> */
    private function usable(string $table): array
    {
        $plan = self::$db->rawQueryOne("EXPLAIN SELECT * FROM `$table` WHERE external_sample_code LIKE 'E1%'");
        return explode(',', (string) ($plan['possible_keys'] ?? ''));
    }

    /** @return list<string> */
    private function indexes(string $table): array
    {
        return array_column(self::$db->rawQuery(
            "SELECT INDEX_NAME FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'external_sample_code'",
            [$table]
        ) ?: [], 'INDEX_NAME');
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.35.sql');
        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, 'ADD INDEX')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                self::$db->rawQuery($query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(count(self::TABLES), $ran, 'the migration adds every index');
    }
}
