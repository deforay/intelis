<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * 5.9.44 adds the settings for automatic approval to a server that never got them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AutoApproveSettingsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database('intelis_auto_approve_migration_test'), [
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

    public function testMissingSettingsComeBackAsNoAndSavedOnesStay(): void
    {
        $db = LegacyAppHarness::db();
        $fresh = $this->settings();
        self::assertCount(4, $fresh);
        $db->rawQuery("DELETE FROM global_config WHERE name LIKE '%\\_auto\\_approve\\_api\\_results'");
        $this->migrate();
        self::assertSame($fresh, $this->settings());

        $db->rawQuery("UPDATE global_config SET value = 'yes' WHERE name = 'eid_auto_approve_api_results'");
        $this->migrate();
        $fresh['eid_auto_approve_api_results']['value'] = 'yes';
        self::assertSame($fresh, $this->settings());
    }

    private function migrate(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.44.sql');
        $statements = array_filter(array_map(trim(...), explode(";\n", (string) preg_replace('/^--.*$/m', '', $sql))));
        foreach ($statements as $statement) {
            LegacyAppHarness::db()->rawQuery($statement);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function settings(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT name, display_name, value, category, remote_sync_needed, status
               FROM global_config WHERE name LIKE '%\_auto\_approve\_api\_results' ORDER BY name"
        ), null, 'name');
    }
}
