<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * 5.9.42 adds the Tablets page. A role that already sees the sync pages gets it without a change on the Roles page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TabletsMigrationTest extends TestCase
{
    private const PAGE = '/admin/monitoring/tablets.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_tablets_migration_test'), [
            'resources', 'privileges', 'roles', 'roles_privileges_map', 's_app_menu', 'app_devices', 'system_config',
            'global_config',
        ]);
        $db->rawQuery('DROP TABLE app_devices');
        $db->insert('resources', ['resource_id' => 'monitoring', 'module' => 'admin', 'display_name' => 'Monitoring']);
        foreach (['api-sync-history', 'sync-status', 'activity-log'] as $i => $page) {
            $db->insert('privileges', [
                'privilege_id' => $i + 1, 'resource_id' => 'monitoring', 'display_name' => $page,
                'privilege_name' => "/admin/monitoring/$page.php",
            ]);
            $db->insert('roles', [
                'role_id' => $i + 1, 'role_name' => $page, 'role_code' => $page, 'access_type' => 'testing-lab',
            ]);
            $db->insert('roles_privileges_map', ['role_id' => $i + 1, 'privilege_id' => $i + 1]);
        }
        // This role sees both pages, and must get one row.
        $db->insert('roles_privileges_map', ['role_id' => 1, 'privilege_id' => 2]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testRolesWithTheSyncPagesGetTheTabletsOnce(): void
    {
        $db = LegacyAppHarness::db();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.42.sql');
        $statements = array_filter(array_map(trim(...), explode(";\n", (string) preg_replace('/^--.*$/m', '', $sql))));
        self::assertCount(6, $statements);
        foreach ([...$statements, ...$statements] as $statement) {
            $db->rawQuery($statement);
        }

        self::assertSame([1, 2], array_map('intval', array_column($db->rawQuery(
            'SELECT m.role_id FROM roles_privileges_map m JOIN privileges p USING (privilege_id)
              WHERE p.privilege_name = ? ORDER BY m.role_id',
            [self::PAGE]
        ), 'role_id')));
        self::assertCount(1, $db->rawQuery('SELECT id FROM s_app_menu WHERE link = ?', [self::PAGE]));
        self::assertSame([], $db->rawQuery('SELECT * FROM app_devices'));
        self::assertSame(
            [['value' => 'auto', 'remote_sync_needed' => 'no']],
            $db->rawQuery("SELECT value, remote_sync_needed FROM global_config WHERE name = 'show_tablets_page'")
        );
    }

    /** 5.9.43 adds Block Tablets. It needs the Tablets page and the right to change users. */
    public function testOnlyRolesThatChangeUsersCanBlockTablets(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('resources', ['resource_id' => 'users', 'module' => 'admin', 'display_name' => 'Users']);
        $db->insert('privileges', [
            'privilege_id' => 9, 'resource_id' => 'users', 'display_name' => 'Edit',
            'privilege_name' => '/users/edit-user.php',
        ]);
        // Role 1 sees the Tablets page after 5.9.42, role 3 does not.
        foreach ([1, 3] as $role) {
            $db->insert('roles_privileges_map', ['role_id' => $role, 'privilege_id' => 9]);
        }
        foreach (['5.9.42', '5.9.43'] as $version) {
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . "/sys/migrations/$version.sql");
            $sql = (string) preg_replace('/^--.*$/m', '', $sql);
            foreach (array_filter(array_map(trim(...), explode(";\n", $sql))) as $statement) {
                $db->rawQuery($statement);
            }
        }

        self::assertSame([1], array_map('intval', array_column($db->rawQuery(
            "SELECT m.role_id FROM roles_privileges_map m JOIN privileges p USING (privilege_id)
              WHERE p.privilege_name = '/admin/monitoring/block-tablet.php'"
        ), 'role_id')));
        self::assertCount(1, $db->rawQuery("SHOW COLUMNS FROM app_devices LIKE 'blocked_datetime'"));
    }
}
