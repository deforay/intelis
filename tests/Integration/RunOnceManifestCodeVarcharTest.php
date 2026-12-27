<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * run-once/make-manifest-code-varchar.php makes sample_package_code VARCHAR(64)
 * where it is still TEXT, and never cuts a code.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceManifestCodeVarcharTest extends TestCase
{
    private const DATABASE = 'intelis_manifest_code_varchar';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 's_run_once_scripts_log', 'r_sample_status',
            'form_vl', 'form_eid', 'form_cd4',
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[TestWith(['form_vl', 'form_eid', 'form_cd4'])]
    #[TestWith(['form_eid', 'form_vl', 'form_cd4'])]
    #[TestWith(['form_cd4', 'form_vl', 'form_eid'])]
    public function testATextColumnBecomesVarcharWithItsCodesIndexAndCollation(
        string $table,
        string ...$alreadyRight
    ): void {
        $before = array_map($this->column(...), $alreadyRight);
        $this->makeText($table, 'utf8mb4_unicode_ci');
        $code = str_repeat('é', 64);
        $this->addSample($table, $code);

        $run = $this->runScript();

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(['varchar(64)', 'utf8mb4_unicode_ci', 'YES'], $this->column($table));
        self::assertSame($before, array_map($this->column(...), $alreadyRight));
        foreach ($alreadyRight as $other) {
            self::assertStringNotContainsString($other, $run['output'], 'a table that was right is not touched');
        }
        self::assertSame([$code], $this->codes($table));
        $index = LegacyAppHarness::db()->rawQuery(
            "SELECT SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = ? AND COLUMN_NAME = 'sample_package_code'",
            [$table]
        );
        self::assertSame([null], array_column($index, 'SUB_PART'), 'one index, on the whole column as in init.sql');
        self::assertSame(1, $this->timesLogged());
    }

    public function testACodeThatDoesNotFitIsKeptAndTheScriptRunsAgain(): void
    {
        $this->makeText('form_eid', 'utf8mb4_general_ci');
        $code = str_repeat('A', 65);
        $this->addSample('form_eid', $code);

        $run = $this->runScript();

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('form_eid.sample_package_code stays TEXT', $run['output']);
        self::assertSame('text', $this->column('form_eid')[0]);
        self::assertSame([$code], $this->codes('form_eid'));
        self::assertSame(0, $this->timesLogged(), 'the next upgrade tries again');
    }

    private function makeText(string $table, string $collation): void
    {
        LegacyAppHarness::db()->rawQuery(
            "ALTER TABLE $table DROP INDEX sample_package_code,
                MODIFY sample_package_code TEXT CHARACTER SET utf8mb4 COLLATE $collation NULL DEFAULT NULL,
                ADD INDEX sample_package_code (sample_package_code(64))"
        );
    }

    private function addSample(string $table, string $code): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Registered')");
        $db->rawQuery(
            "INSERT INTO $table (sample_package_code, sample_collection_date, result_status) VALUES (?, NOW(), 6)",
            [$code]
        );
    }

    /** @return list<string> */
    private function codes(string $table): array
    {
        return array_column(
            LegacyAppHarness::db()->rawQuery("SELECT sample_package_code FROM $table"),
            'sample_package_code'
        );
    }

    /** @return array{string, string, string} */
    private function column(string $table): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT COLUMN_TYPE AS type, COLLATION_NAME AS collation, IS_NULLABLE AS nullable
               FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = ? AND COLUMN_NAME = 'sample_package_code'",
            [$table]
        );
        return [$row['type'], $row['collation'], $row['nullable']];
    }

    private function timesLogged(): int
    {
        return count(LegacyAppHarness::db()->rawQuery(
            "SELECT 1 FROM s_run_once_scripts_log WHERE script_name = 'make-manifest-code-varchar.php'"
        ));
    }

    /** @return array{exit: int, output: string} */
    private function runScript(): array
    {
        return LegacyAppHarness::runCliInProcess('run-once/make-manifest-code-varchar.php');
    }
}
