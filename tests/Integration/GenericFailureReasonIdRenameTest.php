<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\LegacyAppHarness;
use Tests\Support\MigrationRunnerFunctions;
use Tests\Support\TestRun;

/**
 * 5.9.25 renames failure_id to test_failure_reason_id on a
 * r_generic_test_failure_reasons table created with the VL table's columns,
 * and run-once/copy-old-generic-failure-reasons.php fills the names and
 * statuses from the old columns. A table already in shape is left alone.
 *
 * The file's statements run through bin/migrate.php's own functions, as the
 * runner runs them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GenericFailureReasonIdRenameTest extends TestCase
{
    private const DATABASE = 'intelis_generic_failure_reason_id_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        MigrationRunnerFunctions::load();
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 's_run_once_scripts_log',
            'r_generic_test_failure_reasons', 'generic_test_failure_reason_map',
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testADriftedTableKeepsItsIdsAndGetsItsNames(): void
    {
        $this->drift();
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO r_generic_test_failure_reasons
                (failure_id, failure_reason, status, test_failure_reason, test_failure_reason_status)
             VALUES (7, 'Old name', 'active', NULL, NULL),
                    (9, 'Kept old', 'inactive', 'Entered since', 'active'),
                    (12, '  ', NULL, NULL, NULL)"
        );
        $db->rawQuery(
            'INSERT INTO generic_test_failure_reason_map (test_failure_reason_id, test_type_id) VALUES (7, 1)'
        );

        $this->runMigration();
        $this->runMigration();
        $run = LegacyAppHarness::runCliInProcess('run-once/copy-old-generic-failure-reasons.php');
        self::assertSame(0, $run['exit'], $run['output']);

        self::assertFalse($this->hasColumn('failure_id'));
        self::assertSame(
            [
                ['7', 'Old name', 'active'],
                ['9', 'Entered since', 'active'],
                ['12', null, null],
            ],
            array_map(
                static fn(array $r): array => [
                    (string) $r['test_failure_reason_id'], $r['test_failure_reason'], $r['test_failure_reason_status'],
                ],
                $db->rawQuery(
                    'SELECT test_failure_reason_id, test_failure_reason, test_failure_reason_status
                       FROM r_generic_test_failure_reasons ORDER BY test_failure_reason_id'
                )
            )
        );
        self::assertSame(
            'Old name',
            $db->rawQueryOne(
                'SELECT r.test_failure_reason FROM generic_test_failure_reason_map m
                   JOIN r_generic_test_failure_reasons r ON r.test_failure_reason_id = m.test_failure_reason_id'
            )['test_failure_reason'],
            'The mapping still finds its reason.'
        );

        $db->insert('r_generic_test_failure_reasons', [
            'test_failure_reason_code' => 'new', 'test_failure_reason' => 'New',
        ]);
        self::assertSame(13, (int) $db->getInsertId(), 'The id still counts up from the old ones.');
    }

    public function testATableInShapeIsLeftAlone(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('r_generic_test_failure_reasons', [
            'test_failure_reason_id' => 4, 'test_failure_reason_code' => 'x', 'test_failure_reason' => 'Reason',
            'test_failure_reason_status' => 'active',
        ]);
        $before = $db->rawQueryOne('SHOW CREATE TABLE r_generic_test_failure_reasons');

        $this->runMigration();
        $run = LegacyAppHarness::runCliInProcess('run-once/copy-old-generic-failure-reasons.php');
        self::assertSame(0, $run['exit'], $run['output']);

        self::assertSame($before, $db->rawQueryOne('SHOW CREATE TABLE r_generic_test_failure_reasons'));
        self::assertSame(
            ['4', 'Reason', 'active'],
            array_values(array_map('strval', $db->rawQueryOne(
                'SELECT test_failure_reason_id, test_failure_reason, test_failure_reason_status
                   FROM r_generic_test_failure_reasons'
            )))
        );
    }

    /** The shape the lab had: the VL table's columns plus those 5.6.2 added. */
    private function drift(): void
    {
        $db = LegacyAppHarness::db();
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
    }

    private function hasColumn(string $column): bool
    {
        return LegacyAppHarness::db()->rawQuery(
            "SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'r_generic_test_failure_reasons' AND COLUMN_NAME = ?",
            [$column]
        ) !== [];
    }

    private function runMigration(): void
    {
        $db = LegacyAppHarness::db();
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.25.sql');

        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, '`r_generic_test_failure_reasons`')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl($db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows($db, $query);
                self::assertSame(0, $db->getLastErrno(), $db->getLastError() . "\n$query");
            }
        }
        self::assertSame(1, $ran, 'the migration has its rename');
    }
}
