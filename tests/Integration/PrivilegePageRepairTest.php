<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The 5.9.9 migration repairs privileges that name a page that is not there,
 * on a database that went through years of upgrades.
 *
 * - A copy of a privilege that exists under its right name gives its grants
 *   to the right one, without granting anything twice, and goes.
 * - A privilege whose page moved takes the page's name and keeps its grants,
 *   also when the right row is missing, so no role loses a page it had.
 * - A privilege for a page that is gone goes with its grants, and a resource
 *   left with no privileges goes too.
 * - The Hepatitis request privileges come back, and CD4 gets the "Edit Locked
 *   Samples" privilege every other test type has.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PrivilegePageRepairTest extends TestCase
{
    private const DATABASE = 'intelis_privilege_page_repair_test';

    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map', 'resources',
        ]);
        $this->db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status)
                             VALUES (2, 'Lab Technicians', 'LAB', 'active'), (3, 'Data Entry', 'DE', 'active')");
        $this->db->rawQuery("INSERT INTO resources (resource_id, module, display_name)
                             VALUES ('monitoring', 'admin', 'Monitoring'), ('vl-reports', 'vl', 'VL Reports'),
            ('hepatitis-requests', 'hepatitis', 'Hepatitis Requests'),
            ('hepatitis-results', 'hepatitis', 'Hepatitis Results'),
            ('generic-tests-config', 'admin', 'Configure Lab Tests'),
            ('test-type', 'admin', 'Manage Test Type'),
            ('test-request-email-config', 'admin', 'Request Email'),
            ('covid-19-requests', 'covid19', 'COVID-19 Requests'),
            ('cd4-requests', 'cd4', 'CD4 Requests')");
        $this->db->rawQuery("INSERT INTO privileges (privilege_id, resource_id, privilege_name, display_name)
                             VALUES (1, 'monitoring', '/admin/monitoring/systemSettings.php', 'System Settings'),
            (2, 'monitoring', '/admin/monitoring/system-settings.php', 'System Settings'),
            (3, 'test-type', 'testType.php', 'Access'),
            (4, 'generic-tests-config', '/generic-tests/configuration/test-type.php', 'Test Types'),
            (5, 'test-type', 'add-test-type.php', 'Add'),
            (6, 'vl-reports', '/vl/program-management/vlMonthlyThresholdReport.php', 'Threshold'),
            (7, 'vl-reports', '/vl/program-management/storage-reports.php', 'Storage'),
            (8, 'covid-19-requests', '/covid-19/requests/record-final-result.php', 'Final'),
            (9, 'test-request-email-config', 'testRequestEmailConfig.php', 'Access'),
            (10, 'hepatitis-results', '/hepatitis/results/add-samples-from-manifest.php', 'Add')");
        $this->db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id)
                             VALUES (2, 1), (2, 2), (3, 1), (2, 3), (2, 5), (2, 6), (2, 7), (2, 8), (2, 9),
                    (3, 10), (3, 3)");
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testEveryRoleKeepsThePagesItHadUnderTheirRightNames(): void
    {
        $this->migrate();

        self::assertSame([
            '2:/admin/monitoring/system-settings.php',
            '2:/generic-tests/configuration/add-test-type.php',
            '2:/generic-tests/configuration/test-type.php',
            // Its copy had no right row to join, so it took the right name.
            '2:/vl/program-management/sample-storage-reports.php',
            '2:/vl/program-management/vlTestingTargetReport.php',
            '3:/admin/monitoring/system-settings.php',
            '3:/hepatitis/requests/add-samples-from-manifest.php',
        ], $this->grants());
    }

    public function testARoleThatCouldNotEditTestTypesDoesNotGainItFromTheList(): void
    {
        $this->migrate();

        // Role 3 had the old list privilege only. It opened nothing, and the new list also opens editing.
        self::assertNotContains('3:/generic-tests/configuration/test-type.php', $this->grants());
        self::assertContains('2:/generic-tests/configuration/test-type.php', $this->grants());
    }

    public function testCopiesAndRemovedPagesGoAndTheirEmptyResourcesWithThem(): void
    {
        $this->migrate();

        $names = $this->column("SELECT privilege_name FROM privileges");
        foreach (
            [
                '/admin/monitoring/systemSettings.php', 'testType.php', 'add-test-type.php',
                '/covid-19/requests/record-final-result.php', 'testRequestEmailConfig.php',
                '/hepatitis/results/add-samples-from-manifest.php',
                '/vl/program-management/vlMonthlyThresholdReport.php',
            ] as $gone
        ) {
            self::assertNotContains($gone, $names);
        }
        $resources = $this->column("SELECT resource_id FROM resources");
        self::assertNotContains('test-type', $resources);
        self::assertNotContains('test-request-email-config', $resources);
        self::assertContains('generic-tests-config', $resources);
    }

    public function testHepatitisRequestsAndCd4LockedSamplesGetTheirPrivileges(): void
    {
        $this->migrate();

        self::assertSame(
            [
                'DHIS2', 'View', 'Add', 'Edit', 'Add Samples from Manifest',
            ],
            $this->column("SELECT display_name FROM privileges WHERE resource_id = 'hepatitis-requests'
                           ORDER BY display_order IS NOT NULL, display_order")
        );
        self::assertSame(
            ['/cd4/requests/edit-locked-cd4-samples'],
            $this->column("SELECT privilege_name FROM privileges WHERE resource_id = 'cd4-requests'")
        );
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $this->migrate();
        $privileges = $this->db->rawQuery("SELECT * FROM privileges ORDER BY privilege_id");
        $grants = $this->grants();

        $this->migrate();

        self::assertSame($privileges, $this->db->rawQuery("SELECT * FROM privileges ORDER BY privilege_id"));
        self::assertSame($grants, $this->grants());
    }

    /** Runs sys/migrations/5.9.9.sql, all but its version stamp. */
    private function migrate(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.9.sql');
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $statement) {
            if (!str_contains($statement, '`system_config`')) {
                $this->db->rawQuery(rtrim($statement, ';'));
            }
        }
    }

    /** @return list<mixed> the first column of every row */
    private function column(string $sql): array
    {
        return array_map(fn($row) => reset($row), $this->db->rawQuery($sql) ?: []);
    }

    /** @return list<string> "role:privilege_name" for every grant */
    private function grants(): array
    {
        $rows = $this->db->rawQuery("SELECT m.role_id, p.privilege_name FROM roles_privileges_map m
                                     JOIN privileges p ON p.privilege_id = m.privilege_id
                                     ORDER BY m.role_id, p.privilege_name");
        return array_map(fn($r) => $r['role_id'] . ':' . $r['privilege_name'], $rows);
    }
}
