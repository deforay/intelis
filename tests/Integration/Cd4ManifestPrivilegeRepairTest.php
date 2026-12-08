<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The 5.9.8 migration repairs the CD4 manifest list privilege.
 *
 * 5.2.9 renamed view-manifest.php?t=cd4 to view-manifests.php?t=cd4, but where
 * both rows existed the unique key stopped it, leaving two "View CD4
 * Manifests". The repair moves the old row's grants to the right one, without
 * granting anything twice, and removes the old row. Where only the old row
 * exists, it is renamed.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Cd4ManifestPrivilegeRepairTest extends TestCase
{
    private const DATABASE = 'intelis_cd4_manifest_privilege_repair_test';
    private const OLD = '/specimen-referral-manifest/view-manifest.php?t=cd4';
    private const NEW = '/specimen-referral-manifest/view-manifests.php?t=cd4';

    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map',
        ]);
        $this->db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status)
                             VALUES (2, 'Lab Technicians', 'LAB', 'active'), (3, 'Data Entry', 'DE', 'active')");
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Runs the repair statements of sys/migrations/5.9.8.sql. */
    private function repair(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.8.sql');
        $start = strpos($sql, 'INSERT INTO `roles_privileges_map`');
        $end = strpos($sql, 'UPDATE `system_config`');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        foreach (array_filter(array_map('trim', explode(";\n", substr($sql, $start, $end - $start)))) as $statement) {
            $this->db->rawQuery(rtrim($statement, ';'));
        }
    }

    /** @return list<string> "role:privilege_name" for every grant */
    private function grants(): array
    {
        $rows = $this->db->rawQuery("SELECT m.role_id, p.privilege_name FROM roles_privileges_map m
                                     JOIN privileges p ON p.privilege_id = m.privilege_id
                                     ORDER BY m.role_id, p.privilege_name");
        return array_map(fn($r) => $r['role_id'] . ':' . $r['privilege_name'], $rows);
    }

    public function testTheOldRowGoesAndItsGrantsMoveToTheRightOne(): void
    {
        $this->db->rawQuery(
            "INSERT INTO privileges (privilege_id, resource_id, privilege_name, display_name)
             VALUES (399, 'cd4-requests', ?, 'View CD4 Manifests'), (721, 'cd4-requests', ?, 'View CD4 Manifests')",
            [self::OLD, self::NEW]
        );
        // Role 2 holds only the old row; role 3 holds both.
        $this->db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id)
                             VALUES (2, 399), (3, 399), (3, 721)");

        $this->repair();

        self::assertSame(
            [self::NEW],
            array_column($this->db->rawQuery("SELECT privilege_name FROM privileges"), 'privilege_name')
        );
        self::assertSame(['2:' . self::NEW, '3:' . self::NEW], $this->grants());
    }

    public function testAnOldRowOnItsOwnIsRenamed(): void
    {
        $this->db->rawQuery(
            "INSERT INTO privileges (privilege_id, resource_id, privilege_name, display_name)
             VALUES (399, 'cd4-requests', ?, 'View CD4 Manifests')",
            [self::OLD]
        );
        $this->db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id) VALUES (2, 399)");

        $this->repair();

        self::assertSame(['2:' . self::NEW], $this->grants());
    }
}
