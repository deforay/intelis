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
 * 5.7.72 gives every metadata-sync table a date on every row, and keeps it so.
 *
 * A side of the sync asks for rows changed after the newest updated_datetime it
 * holds. Undated rows made that "no date", and the whole table was re-sent on
 * every call (the Rwanda STS sent its five undated CD4 test reasons to every CD4
 * lab, every sync). Once dated, only changed rows travel, so a real change has to
 * be stamped even by the many screens that never set updated_datetime -- except
 * on facility_details, where every sync writes the lab heartbeat and stamping
 * would re-send every facility to every lab.
 *
 * The file is run through bin/migrate.php's own functions: migration_statements()
 * splits it, each statement goes through handle_idempotent_ddl() and, when that
 * does not handle it, run_tolerating_wide_rows(). The runner forgives some error
 * codes. This test forgives none.
 *
 * Which tables must end up dated is written out here from the old schema, not read
 * from the migration, so a table the migration leaves out fails the test.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class MetadataDatesMigrationTest extends TestCase
{
    private const OLD_DATE = '2000-01-01 00:00:00';

    /**
     * The tables the STS metadata sync moves by updated_datetime whose column let a
     * row go undated before 5.7.72, as sql/init.sql had them then.
     */
    private const UNDATED_BEFORE = [
        'r_vl_sample_rejection_reasons', 'r_vl_test_reasons', 'r_vl_sample_type', 'r_vl_art_regimen',
        'r_vl_test_failure_reasons', 'r_vl_results',
        'r_eid_sample_rejection_reasons', 'r_eid_sample_type', 'r_eid_results', 'r_eid_test_reasons',
        'r_covid19_sample_rejection_reasons', 'r_covid19_sample_type', 'r_covid19_comorbidities',
        'r_covid19_results', 'r_covid19_symptoms', 'r_covid19_test_reasons',
        'r_hepatitis_sample_rejection_reasons', 'r_hepatitis_sample_type', 'r_hepatitis_comorbidities',
        'r_hepatitis_results', 'r_hepatitis_test_reasons',
        'r_cd4_sample_rejection_reasons', 'r_cd4_sample_types', 'r_cd4_test_reasons',
        'r_generic_sample_rejection_reasons', 'r_generic_test_reasons', 'r_generic_test_failure_reasons',
        'r_funding_sources', 'r_implementation_partners', 'health_facilities', 'testing_labs',
        'instruments', 'instrument_machines', 'instrument_controls', 'facility_details', 'global_config',
    ];

    /**
     * Every sync writes the lab heartbeat into facility_details, and global_config
     * is sent by its own flag, so a change there must not stamp the row.
     */
    private const NOT_STAMPED_ON_CHANGE = ['facility_details', 'global_config'];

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
        // sql/init.sql is built from the migrations, so it already has the dated
        // columns. Each table goes back to the column it had before 5.7.72, with
        // every row it holds undated.
        foreach (self::UNDATED_BEFORE as $table) {
            self::$db->rawQuery("ALTER TABLE `$table` MODIFY `updated_datetime` DATETIME NULL DEFAULT NULL");
            // A row in every table, or a table the migration leaves undated passes for want of rows.
            // IGNORE fills required columns with their type's empty value.
            if (self::$db->rawQueryOne("SELECT 1 AS found FROM `$table` LIMIT 1") === null) {
                self::$db->rawQuery("INSERT IGNORE INTO `$table` () VALUES ()");
            }
            self::$db->rawQuery("UPDATE `$table` SET `updated_datetime` = NULL");
            self::assertNotNull(
                self::$db->rawQueryOne("SELECT 1 AS found FROM `$table` WHERE updated_datetime IS NULL LIMIT 1"),
                "$table starts with an undated row"
            );
        }
    }

    public function testUndatedRowsAreDatedAndChangesStampThemselves(): void
    {
        $db = self::$db;
        $db->rawQuery("INSERT INTO r_cd4_test_reasons (test_reason_name, test_reason_status, updated_datetime)
                       VALUES ('undated', 'active', NULL), ('dated', 'active', '2024-05-01 10:00:00')");
        $db->rawQuery("INSERT INTO facility_details
                           (vlsm_instance_id, facility_name, facility_type, status, updated_datetime)
                       VALUES ('probe', 'Undated Lab', 2, 'active', NULL)");

        $this->runMigration();

        self::assertSame(self::OLD_DATE, $this->reasonDate('undated'));
        self::assertSame('2024-05-01 10:00:00', $this->reasonDate('dated'), 'a row that had a date keeps it');
        self::assertSame(self::OLD_DATE, $db->rawQueryOne(
            "SELECT updated_datetime d FROM facility_details WHERE facility_name = 'Undated Lab'"
        )['d']);

        // An edit that does not set updated_datetime is stamped...
        $db->rawQuery("UPDATE r_cd4_test_reasons SET test_reason_status = 'inactive'
                       WHERE test_reason_name = 'undated'");
        self::assertGreaterThan(self::OLD_DATE, $this->reasonDate('undated'));

        // ...a sync copying a row keeps the source's date...
        $db->rawQuery("UPDATE r_cd4_test_reasons
                       SET test_reason_status = 'active', updated_datetime = '2021-02-03 04:05:06'
                       WHERE test_reason_name = 'undated'");
        self::assertSame('2021-02-03 04:05:06', $this->reasonDate('undated'));

        // ...and a new row gets a date.
        $db->rawQuery("INSERT INTO r_cd4_test_reasons (test_reason_name) VALUES ('new')");
        self::assertNotNull($this->reasonDate('new'));

        // The heartbeat every sync writes must not re-date a facility.
        $db->rawQuery("UPDATE facility_details
                       SET facility_attributes = JSON_SET(COALESCE(facility_attributes, '{}'), '$.lastHeartBeat', NOW())
                       WHERE facility_name = 'Undated Lab'");
        self::assertSame(self::OLD_DATE, $db->rawQueryOne(
            "SELECT updated_datetime d FROM facility_details WHERE facility_name = 'Undated Lab'"
        )['d']);
    }

    public function testEveryTableIsDatedAndKeepsItselfDatedAndRerunIsHarmless(): void
    {
        $this->runMigration();
        $this->runMigration();

        $undated = [];
        foreach (self::UNDATED_BEFORE as $table) {
            $column = self::$db->rawQueryOne(
                "SELECT COLUMN_DEFAULT d, EXTRA e FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'updated_datetime'",
                [$table]
            );
            self::assertNotNull($column, "$table has updated_datetime");
            self::assertStringContainsStringIgnoringCase(
                'CURRENT_TIMESTAMP',
                (string) $column['d'],
                "$table default"
            );

            $stampsOnChange = stripos((string) $column['e'], 'on update') !== false;
            $expectStamp = !in_array($table, self::NOT_STAMPED_ON_CHANGE, true);
            self::assertSame($expectStamp, $stampsOnChange, "$table ON UPDATE");

            $nulls = (int) self::$db->rawQueryOne(
                "SELECT COUNT(*) n FROM `$table` WHERE updated_datetime IS NULL"
            )['n'];
            if ($nulls > 0) {
                $undated[] = $table;
            }
        }
        self::assertSame([], $undated);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.7.72.sql');

        foreach (migration_statements($sql) as $query) {
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }

    private function reasonDate(string $name): ?string
    {
        return self::$db->rawQueryOne(
            'SELECT updated_datetime d FROM r_cd4_test_reasons WHERE test_reason_name = ?',
            [$name]
        )['d'] ?? null;
    }
}
