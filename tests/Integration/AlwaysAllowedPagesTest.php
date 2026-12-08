<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Every signed-in user may open the dashboard (UsersService::ALWAYS_ALLOWED_PAGES),
 * whatever the role grants, even a role with no privileges.
 *
 * The Dashboard privilege is named by its full path since 5.9.8. Named just
 * index.php, as before, it opened every index.php page, because pages are also
 * matched by file name.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AlwaysAllowedPagesTest extends TestCase
{
    private const DATABASE = 'intelis_always_allowed_pages_test';

    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map', 'resources', 'system_config', 'global_config',
        ]);
        $this->db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status)
                             VALUES (5, 'Data Entry', 'DE', 'active'), (6, 'Viewer', 'VW', 'active')");
        $this->db->rawQuery("INSERT INTO resources (resource_id, module, display_name)
                             VALUES ('home', 'common', 'Dashboard'), ('vl-requests', 'vl', 'VL Requests')");
        $this->db->rawQuery("INSERT INTO privileges (privilege_id, resource_id, privilege_name, display_name)
                             VALUES (1, 'home', 'index.php', 'Access'),
                                    (2, 'vl-requests', '/vl/requests/vl-requests.php', 'View')");
        $this->db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id) VALUES (5, 2)");
        LegacyAppHarness::withSession(['roleId' => 5, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, string> the role's privilege map, as the session holds it */
    private function privilegesOf(int $roleId): array
    {
        return ContainerRegistry::get(UsersService::class)->getAllPrivileges((string) $roleId)[1];
    }

    private function allows(int $roleId, string $page): bool
    {
        $_SESSION['acl'] = [];
        $_SESSION['roleId'] = $roleId;
        return ContainerRegistry::get(UsersService::class)->isAllowed($page, $this->privilegesOf($roleId));
    }

    private function renameDashboardPrivilege(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.8.sql');
        $pattern = "/UPDATE `privileges` SET `privilege_name` = '\\/dashboard\\/index\\.php'.*?;/s";
        self::assertSame(1, preg_match($pattern, $sql, $m));
        $this->db->rawQuery(rtrim($m[0], ';'));
    }

    #[RunInSeparateProcess]
    public function testEveryRoleOpensTheDashboardWithoutItsPrivilege(): void
    {
        $this->renameDashboardPrivilege();

        self::assertTrue($this->allows(5, '/dashboard/index.php'), 'A role without the Dashboard privilege');
        self::assertTrue($this->allows(6, '/dashboard/index.php'), 'A role with no privileges at all');
        self::assertFalse($this->allows(6, '/vl/requests/vl-requests.php'), 'Other pages still need their privilege');
    }

    #[RunInSeparateProcess]
    public function testTheDashboardPrivilegeNoLongerOpensOtherIndexPages(): void
    {
        $this->db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id) VALUES (5, 1)");
        self::assertTrue($this->allows(5, '/admin/index.php'), 'Before 5.9.8 the bare index.php opened any index page');

        $this->renameDashboardPrivilege();

        self::assertFalse($this->allows(5, '/admin/index.php'));
        $renamed = $this->db->rawQueryOne("SELECT privilege_name FROM privileges WHERE privilege_id = 1");
        self::assertSame('/dashboard/index.php', $renamed['privilege_name']);
    }
}
