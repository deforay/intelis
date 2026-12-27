<?php

declare(strict_types=1);

namespace Tests\Integration;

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

    public function testATextColumnBecomesVarcharWithItsCodesIndexAndCollation(): void
    {
        $before = $this->column('form_vl');
        $this->makeText('utf8mb4_unicode_ci');
        $code = str_repeat('é', 64);
        $this->addSample($code);

        $run = $this->runScript();

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(['varchar(64)', 'utf8mb4_unicode_ci', 'YES'], $this->column('form_eid'));
        self::assertSame($before, $this->column('form_vl'), 'a table that was right is not touched');
        self::assertStringNotContainsString('form_vl', $run['output']);
        self::assertSame([$code], $this->codes());
        $index = LegacyAppHarness::db()->rawQuery(
            "SELECT SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'form_eid' AND COLUMN_NAME = 'sample_package_code'"
        );
        self::assertSame([null], array_column($index, 'SUB_PART'), 'one index, on the whole column as in init.sql');
        self::assertSame(1, $this->timesLogged());
    }

    public function testACodeThatDoesNotFitIsKeptAndTheScriptRunsAgain(): void
    {
        $this->makeText('utf8mb4_general_ci');
        $code = str_repeat('A', 65);
        $this->addSample($code);

        $run = $this->runScript();

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('form_eid.sample_package_code stays TEXT', $run['output']);
        self::assertSame('text', $this->column('form_eid')[0]);
        self::assertSame([$code], $this->codes());
        self::assertSame(0, $this->timesLogged(), 'the next upgrade tries again');
    }

    private function makeText(string $collation): void
    {
        LegacyAppHarness::db()->rawQuery(
            "ALTER TABLE form_eid DROP INDEX sample_package_code,
                MODIFY sample_package_code TEXT CHARACTER SET utf8mb4 COLLATE $collation NULL DEFAULT NULL,
                ADD INDEX sample_package_code (sample_package_code(64))"
        );
    }

    private function addSample(string $code): void
    {
        LegacyAppHarness::db()->rawQuery(
            'INSERT INTO form_eid (sample_package_code, sample_collection_date) VALUES (?, NOW())',
            [$code]
        );
    }

    /** @return list<string> */
    private function codes(): array
    {
        return array_column(
            LegacyAppHarness::db()->rawQuery('SELECT sample_package_code FROM form_eid'),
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
