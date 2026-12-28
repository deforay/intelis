<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * 5.9.45 adds the settings for the QR code on printed results to a server that does not have them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ReportQrSettingsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database('intelis_report_qr_migration_test'), [
            'global_config', 'system_config',
        ]);
        LegacyAppHarness::seedDefaults('global_config');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testMissingSettingsAreAddedAsNoAndSavedOnesStay(): void
    {
        $db = LegacyAppHarness::db();
        $expected = array_map(static fn(array $row): array => ['value' => 'no'] + $row, $this->settings());
        self::assertCount(4, $expected);
        $db->rawQuery("DELETE FROM global_config WHERE name LIKE '%\\_report\\_qr\\_code'");
        $this->migrate();
        self::assertEquals($expected, $this->settings());

        // One server had only the COVID-19 setting.
        $db->rawQuery("DELETE FROM global_config WHERE name LIKE '%\\_report\\_qr\\_code' AND name <> ?", [
            'covid19_report_qr_code',
        ]);
        $db->rawQuery("UPDATE global_config SET value = 'yes' WHERE name = 'covid19_report_qr_code'");
        $this->migrate();
        $expected['covid19_report_qr_code']['value'] = 'yes';
        self::assertEquals($expected, $this->settings());
    }

    private function migrate(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.45.sql');
        $statements = array_filter(array_map(trim(...), explode(";\n", (string) preg_replace('/^--.*$/m', '', $sql))));
        foreach ($statements as $statement) {
            LegacyAppHarness::db()->rawQuery($statement);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function settings(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT name, display_name, value, category, status
               FROM global_config WHERE name LIKE '%\_report\_qr\_code' ORDER BY name"
        ), null, 'name');
    }
}
