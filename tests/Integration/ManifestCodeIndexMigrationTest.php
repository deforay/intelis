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
 * 5.9.33 indexes the manifest codes, so finding a manifest no longer reads
 * every sample.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them, on the database the migration suites share. Each test first
 * takes the tables back to how they were before 5.9.33, and the file puts the
 * indexes back afterwards.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ManifestCodeIndexMigrationTest extends TestCase
{
    /** table and column, with the length of the index on it. */
    private const INDEXES = [
        ['form_vl', 'sample_package_code', null],
        ['form_eid', 'sample_package_code', null],
        ['form_cd4', 'sample_package_code', null],
        ['form_covid19', 'sample_package_code', 64],
        ['form_hepatitis', 'sample_package_code', 64],
        ['form_tb', 'sample_package_code', 64],
        ['form_generic', 'sample_package_code', 64],
        ['form_tb', 'referral_manifest_code', null],
        ['form_generic', 'referral_manifest_code', null],
        ['specimen_manifests', 'manifest_code', null],
    ];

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
        if (self::$db !== null) {
            $this->dropIndexes();
            $this->runMigration();
        }
    }

    public function testEachCodeHasOneIndexAlsoWhenTheFileRunsTwice(): void
    {
        $this->runMigration();
        $this->runMigration();

        foreach (self::INDEXES as [$table, $column, $length]) {
            $found = $this->indexesOn($table, $column);
            self::assertSame([$column], array_column($found, 'INDEX_NAME'), "$table.$column has one index");
            self::assertSame($length, $found[0]['SUB_PART'] === null ? null : (int) $found[0]['SUB_PART'], $table);
        }
    }

    /** Some servers never got the change from TEXT to VARCHAR(64) in 5.2.7. */
    public function testAServerWhereTheCodeIsStillTextGetsTheIndexes(): void
    {
        $tables = ['form_vl', 'form_eid', 'form_cd4'];
        try {
            foreach ($tables as $table) {
                self::$db->rawQuery("ALTER TABLE `$table` MODIFY `sample_package_code` TEXT NULL DEFAULT NULL");
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError());
            }
            $this->runMigration();
            foreach ($tables as $table) {
                $found = $this->indexesOn($table, 'sample_package_code');
                self::assertCount(1, $found, $table);
                self::assertSame(64, (int) $found[0]['SUB_PART'], $table);
            }
        } finally {
            $this->dropIndexes();
            foreach ($tables as $table) {
                self::$db->rawQuery("ALTER TABLE `$table` MODIFY `sample_package_code` VARCHAR(64) NULL DEFAULT NULL");
            }
        }
    }

    /** @return array<string, array{string, string}> */
    private static function lookups(): array
    {
        $either = "sample_package_code = 'M1' OR referral_manifest_code = 'M1'";

        return [
            'VL' => ['form_vl', "sample_package_code = 'M1'"],
            'VL, as the sync asks' => ['form_vl', "sample_package_code LIKE 'M1'"],
            'EID' => ['form_eid', "sample_package_code = 'M1'"],
            'CD4' => ['form_cd4', "sample_package_code = 'M1'"],
            'COVID-19' => ['form_covid19', "sample_package_code = 'M1'"],
            'Hepatitis' => ['form_hepatitis', "sample_package_code = 'M1'"],
            'TB, either code' => ['form_tb', $either],
            'Custom Tests, either code' => ['form_generic', $either],
            'the manifest itself' => ['specimen_manifests', "manifest_code = 'M1'"],
        ];
    }

    /** The shared tables are near empty, so this reads which indexes a lookup may use. It measures nothing. */
    public function testEachLookupCanUseItsIndexes(): void
    {
        foreach (self::lookups() as $name => [$table, $where]) {
            self::assertSame([], $this->usableIndexes($table, $where), "$name, before the migration");
        }
        $this->runMigration();
        foreach (self::lookups() as $name => [$table, $where]) {
            $expected = str_contains($where, ' OR ') ? 2 : 1;
            self::assertCount($expected, $this->usableIndexes($table, $where), "$name, after the migration");
        }
    }

    public function testACodeLongerThanTheIndexIsStillMatchedWhole(): void
    {
        $this->runMigration();
        $long = str_repeat('A', 70);
        self::$db->beginTransaction();
        try {
            foreach ([$long . '1', $long . '2'] as $code) {
                self::$db->rawQuery(
                    'INSERT INTO form_hepatitis (sample_package_code, sample_collection_date) VALUES (?, NOW())',
                    [$code]
                );
            }
            $rows = self::$db->rawQuery(
                'SELECT sample_package_code FROM form_hepatitis WHERE sample_package_code = ?',
                [$long . '2']
            );
            self::assertSame([$long . '2'], array_column($rows, 'sample_package_code'));
        } finally {
            self::$db->rollbackTransaction();
        }
    }

    /** @return list<string> */
    private function usableIndexes(string $table, string $where): array
    {
        $plan = self::$db->rawQueryOne("EXPLAIN SELECT * FROM `$table` WHERE $where");

        return array_values(array_intersect(
            explode(',', (string) ($plan['possible_keys'] ?? '')),
            array_column(self::INDEXES, 1)
        ));
    }

    private function dropIndexes(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            foreach ($this->indexesOn($table, $column) as $index) {
                self::$db->rawQuery("ALTER TABLE `$table` DROP INDEX `{$index['INDEX_NAME']}`");
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function indexesOn(string $table, string $column): array
    {
        return self::$db->rawQuery(
            'SELECT INDEX_NAME, SUB_PART FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.33.sql');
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
        self::assertSame(count(self::INDEXES), $ran, 'the migration adds every index');
    }
}
