<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A privilege named by its full path opens that page only, not every page
 * with the same file name. Several modules have pages with the same file
 * name: email-results.php is in seven. A role that could email EID results
 * could also email VL results, though no one granted it.
 *
 * A privilege stored without a folder, from an install older than its
 * repair, still opens its page by file name.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PageNameAccessTest extends TestCase
{
    private const DATABASE = 'intelis_page_name_access_test';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map', 'resources', 'system_config', 'global_config',
        ]);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status)
                       VALUES (5, 'EID Lab', 'EID', 'active')");
        $db->rawQuery("INSERT INTO resources (resource_id, module, display_name)
                       VALUES ('eid-results', 'eid', 'EID Results'), ('vl-results', 'vl', 'VL Results'),
                              ('generic-tests-config', 'admin', 'Configure Lab Tests')");
        $db->rawQuery("INSERT INTO privileges
                       (privilege_id, resource_id, privilege_name, shared_privileges, display_name)
                       VALUES (1, 'eid-results', '/eid/results/email-results.php',
                               '[\"/eid/results/email-results-confirm.php\"]', 'Email Test Result'),
                              (2, 'vl-results', '/vl/results/email-results.php',
                               '[\"/vl/results/email-results-confirm.php\"]', 'Email Test Result'),
                              (3, 'generic-tests-config', 'add-test-type.php', NULL, 'Add')");
        $db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id) VALUES (5, 1), (5, 3)");
        LegacyAppHarness::withSession(['roleId' => 5, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    private function allows(string $page): bool
    {
        $_SESSION['acl'] = [];
        $users = ContainerRegistry::get(UsersService::class);
        return $users->isAllowed($page, $users->getAllPrivileges('5')[1]);
    }

    #[RunInSeparateProcess]
    public function testAPrivilegeOpensItsOwnModulesPageOnly(): void
    {
        self::assertTrue($this->allows('/eid/results/email-results.php'));
        self::assertTrue($this->allows('/eid/results/email-results.php?sampleId=12'));
        self::assertFalse($this->allows('/vl/results/email-results.php'), 'Granted for EID, not for VL');
        self::assertFalse($this->allows('/covid-19/results/email-results.php'), 'A page with no privilege yet');
    }

    #[RunInSeparateProcess]
    public function testASharedPageOpensInItsOwnModuleOnly(): void
    {
        self::assertTrue($this->allows('/eid/results/email-results-confirm.php'));
        self::assertFalse($this->allows('/vl/results/email-results-confirm.php'));
    }

    #[RunInSeparateProcess]
    public function testAPrivilegeStoredWithoutItsFolderStillOpensItsPage(): void
    {
        self::assertTrue($this->allows('/generic-tests/configuration/add-test-type.php'));
    }

    /** An answer is kept for the request, not in the session, and the old session copy goes. */
    #[RunInSeparateProcess]
    public function testAnAnswerIsNotKeptInTheSession(): void
    {
        $users = ContainerRegistry::get(UsersService::class);
        $_SESSION['privileges'] = $users->getAllPrivileges('5')[1];
        $_SESSION['acl'] = [hash('sha256', '/vl/results/email-results.php') => true];

        self::assertTrue($users->isAllowed('/eid/results/email-results.php'));
        self::assertFalse($users->isAllowed('/vl/results/email-results.php'), 'not the old session answer');
        self::assertArrayNotHasKey('acl', $_SESSION);
    }

    /** An answer for privileges passed in is not the signed-in user's, and is not reused as theirs. */
    #[RunInSeparateProcess]
    public function testAnAnswerForOtherPrivilegesIsNotReused(): void
    {
        $users = ContainerRegistry::get(UsersService::class);
        $_SESSION['privileges'] = $users->getAllPrivileges('5')[1];
        $vl = ['/vl/results/email-results.php' => '/vl/results/email-results.php'];

        self::assertTrue($users->isAllowed('/vl/results/email-results.php', $vl));
        self::assertFalse($users->isAllowed('/vl/results/email-results.php'));
        self::assertTrue($users->isAllowed('/vl/results/email-results.php', $vl));
    }
}
