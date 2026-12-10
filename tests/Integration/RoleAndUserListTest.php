<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Utilities\AccessTypeUtility;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The roles list and the users list, as an admin sees them.
 *
 * Both lists put inactive rows below active ones, whatever column is sorted, and
 * on an STS both can show only Cloud LIS (testing lab) or only STS (collection
 * site) rows. The roles list counts each role's active users, and the users list
 * shows a Cloud LIS user's lab and an STS user's facility count.
 *
 * LegacyRequestHandler requires a page with require_once, so each test runs in its
 * own process and drives one endpoint once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RoleAndUserListTest extends TestCase
{
    private const DATABASE = 'intelis_role_user_list_test';

    private const ROLES = '/roles/get-role-details.php';
    private const USERS = '/users/get-user-details.php';

    private const LAB_ID = 21;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map', 'user_details', 'user_facility_map', 'facility_details',
            'system_config', 'global_config',
        ]);

        $db->rawQuery("INSERT INTO facility_details (facility_id, facility_name, facility_type, status)
                       VALUES (" . self::LAB_ID . ", 'Central Lab', 2, 'active'),
                              (11, 'Riverside Clinic', 1, 'active'), (12, 'Hilltop Clinic', 1, 'active')");

        // "Aardvark" sorts first by name, so an inactive role or user listed first
        // would show that the name sort won over the status rule.
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status, access_type) VALUES
            (1, 'Admin', 'AD', 'active', 'testing-lab'),
            (2, 'Aardvark Old Lab Role', 'OLD', 'inactive', 'testing-lab'),
            (3, 'Lab Technicians', 'LAB', 'active', 'testing-lab'),
            (4, 'Field Officer', 'FO', 'active', 'collection-site'),
            (5, 'API', 'API', 'active', 'testing-lab')");

        $db->rawQuery("INSERT INTO user_details
            (user_id, user_name, login_id, email, role_id, status, testing_lab_id) VALUES
            ('u1', 'Bola Tech', 'bola', 'bola@example.org', 3, 'active', " . self::LAB_ID . "),
            ('u2', 'Chen Tech', 'chen', 'chen@example.org', 3, 'active', " . self::LAB_ID . "),
            ('u3', 'Aardvark Gone', 'gone', 'gone@example.org', 3, 'inactive', " . self::LAB_ID . "),
            ('u4', 'Dina Field', 'dina', 'dina@example.org', 4, 'active', NULL)");
        $db->rawQuery("INSERT INTO user_facility_map (user_id, facility_id) VALUES ('u4', 11), ('u4', 12)");
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * Adds a Lab Technician at another lab and one with no lab, both active. A
     * Cloud LIS operator at LAB_ID must not see or count either of them.
     */
    private function seedOtherLabUsers(): void
    {
        LegacyAppHarness::db()->rawQuery("INSERT INTO facility_details
            (facility_id, facility_name, facility_type, status) VALUES (22, 'Eastern Lab', 2, 'active')");
        LegacyAppHarness::db()->rawQuery("INSERT INTO user_details
            (user_id, user_name, login_id, email, role_id, status, testing_lab_id) VALUES
            ('u5', 'Eve Elsewhere', 'eve', 'eve@example.org', 3, 'active', 22),
            ('u6', 'Finn Nolab', 'finn', 'finn@example.org', 3, 'active', NULL)");
    }

    /** Signs in as a Lab Technician on an STS, working as $labId (null: no lab assigned). */
    private function signInAsCloudLisOperator(?int $labId): void
    {
        LegacyAppHarness::withSession([
            'roleId' => 3,
            'roleCode' => 'LAB',
            'accessType' => 'testing-lab',
            'labId' => $labId,
            'instance' => ['type' => 'remoteuser'],
        ]);
    }

    /** Signs in as the superadmin of an STS, or of a LIS. */
    private function signIn(bool $sts): void
    {
        LegacyAppHarness::withSession([
            'roleId' => 1,
            'accessType' => 'collection-site',
            'instance' => ['type' => $sts ? 'remoteuser' : 'vluser'],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return list<list<string>> each row's cells, tags stripped
     */
    private function rows(string $endpoint, array $post = []): array
    {
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'iSortCol_0' => 0, 'sSortDir_0' => 'asc', 'iSortingCols' => 1, 'bSortable_0' => 'true',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        return array_map(
            static fn(array $row): array => array_map(
                static fn($cell): string => trim(strip_tags((string) $cell)),
                $row
            ),
            $json['aaData']
        );
    }

    /** @param list<list<string>> $rows */
    private static function firstCells(array $rows): array
    {
        return array_map(static fn(array $row): string => $row[0], $rows);
    }

    /**
     * The Cloud LIS filter shows once a Testing Lab role other than Admin and
     * API exists, inactive ones included. Admin and API alone ship on every
     * install, so they do not count.
     */
    #[RunInSeparateProcess]
    public function testTheCloudLisFilterNeedsACloudLisRoleBeyondAdminAndApi(): void
    {
        $db = LegacyAppHarness::db();
        self::assertTrue(AccessTypeUtility::hasCloudLisRoles($db));

        $db->rawQuery("UPDATE roles SET access_type = 'collection-site' WHERE role_id = 3");
        self::assertTrue(AccessTypeUtility::hasCloudLisRoles($db), 'an inactive Cloud LIS role still counts');

        $db->rawQuery("UPDATE roles SET access_type = 'collection-site' WHERE role_id = 2");
        self::assertFalse(AccessTypeUtility::hasCloudLisRoles($db), 'Admin, API and STS roles only');

        $markup = AccessTypeUtility::filterChipsMarkup('chips', false);
        self::assertStringNotContainsString('data-group="access"', $markup);
        self::assertStringContainsString('data-group="status"', $markup);
    }

    /**
     * Both list pages pass the check above to the filter, not the plain STS
     * flag: the Access column still follows that flag, the filter does not.
     * Rendering a whole page needs the framework, so this reads their source.
     */
    public function testBothListPagesShowTheFilterOnlyWithCloudLisRoles(): void
    {
        foreach (['roles/roles.php', 'users/users.php'] as $page) {
            $source = (string) file_get_contents(ROOT_PATH . '/app/' . $page);
            self::assertStringContainsString(
                '$showAccessFilter = $showAccess && AccessTypeUtility::hasCloudLisRoles($db);',
                $source,
                $page
            );
            self::assertStringContainsString("filterChipsMarkup('listChips', \$showAccessFilter)", $source, $page);
        }
    }

    #[RunInSeparateProcess]
    public function testRolesListPutsInactiveRolesLastAndHidesTheApiRole(): void
    {
        $this->signIn(true);
        self::assertSame(
            ['AdminAD', 'Field OfficerFO', 'Lab TechniciansLAB', 'Aardvark Old Lab RoleOLD'],
            self::firstCells($this->rows(self::ROLES))
        );
    }

    #[RunInSeparateProcess]
    public function testRolesListOnAnStsShowsOnlyTheChosenAccessType(): void
    {
        $this->signIn(true);
        $rows = $this->rows(self::ROLES, ['accessType' => 'collection-site']);
        self::assertSame(['Field OfficerFO'], self::firstCells($rows));
    }

    #[RunInSeparateProcess]
    public function testRolesListOnAnStsShowsAccessAndCountsOnlyActiveUsers(): void
    {
        $this->signIn(true);
        $rows = $this->rows(self::ROLES, ['accessType' => 'testing-lab']);
        $lab = array_values(array_filter($rows, static fn(array $r): bool => $r[0] === 'Lab TechniciansLAB'))[0];

        // Role, Access, Status, Users, Action. The inactive user is not counted.
        self::assertSame(['Lab TechniciansLAB', 'Cloud LIS', 'Active', '2 users'], array_slice($lab, 0, 4));
    }

    #[RunInSeparateProcess]
    public function testRolesListOnALisHasNoAccessColumnAndIgnoresTheAccessFilter(): void
    {
        $this->signIn(false);
        $rows = $this->rows(self::ROLES, ['accessType' => 'collection-site']);

        self::assertCount(4, $rows);
        // Role, Status, Users, Action.
        self::assertSame(['Field OfficerFO', 'Active', '1 user'], array_slice($rows[1], 0, 3));
    }

    #[RunInSeparateProcess]
    public function testUsersListPutsInactiveUsersLast(): void
    {
        $this->signIn(true);
        self::assertSame(
            ['Bola Techbola', 'Chen Techchen', 'Dina Fielddina', 'Aardvark Gonegone'],
            self::firstCells($this->rows(self::USERS))
        );
    }

    #[RunInSeparateProcess]
    public function testUsersListOnAnStsShowsALabUsersLabAndAnStsUsersFacilities(): void
    {
        $this->signIn(true);
        $rows = $this->rows(self::USERS);

        // User, Email, Access, Role, Lab or facilities, Status, Action.
        self::assertSame(['Cloud LIS', 'Lab Technicians', 'Central Lab', 'Active'], array_slice($rows[0], 2, 4));
        self::assertSame(['STS', 'Field Officer', '2 facilities', 'Active'], array_slice($rows[2], 2, 4));
    }

    #[RunInSeparateProcess]
    public function testUsersListOnAnStsShowsOnlyTheChosenAccessType(): void
    {
        $this->signIn(true);
        $rows = $this->rows(self::USERS, ['accessType' => 'collection-site']);
        self::assertSame(['Dina Fielddina'], self::firstCells($rows));
    }

    #[RunInSeparateProcess]
    public function testUsersListFiltersByRole(): void
    {
        $this->signIn(true);
        self::assertSame(
            ['Bola Techbola', 'Chen Techchen', 'Aardvark Gonegone'],
            self::firstCells($this->rows(self::USERS, ['role' => 3]))
        );
    }

    /** @param list<list<string>> $rows */
    private static function usersCell(array $rows, string $role): string
    {
        foreach ($rows as $row) {
            if ($row[0] === $role) {
                return $row[3];
            }
        }
        self::fail("$role is not listed");
    }

    #[RunInSeparateProcess]
    public function testRolesListCountsEveryLabsUsersForTheSuperadmin(): void
    {
        $this->seedOtherLabUsers();
        $this->signIn(true);
        self::assertSame('4 users', self::usersCell($this->rows(self::ROLES), 'Lab TechniciansLAB'));
    }

    #[RunInSeparateProcess]
    public function testRolesListCountsOnlyTheCloudLisOperatorsOwnLabUsers(): void
    {
        $this->seedOtherLabUsers();
        $this->signInAsCloudLisOperator(self::LAB_ID);
        self::assertSame('2 users', self::usersCell($this->rows(self::ROLES), 'Lab TechniciansLAB'));
    }

    #[RunInSeparateProcess]
    public function testRolesListCountsNoUsersForACloudLisOperatorWithNoLab(): void
    {
        $this->seedOtherLabUsers();
        $this->signInAsCloudLisOperator(null);
        self::assertSame('No users', self::usersCell($this->rows(self::ROLES), 'Lab TechniciansLAB'));
    }

    #[RunInSeparateProcess]
    public function testUsersListShowsACloudLisOperatorOnlyTheirOwnLab(): void
    {
        $this->seedOtherLabUsers();
        $this->signInAsCloudLisOperator(self::LAB_ID);
        self::assertSame(
            ['Bola Techbola', 'Chen Techchen', 'Aardvark Gonegone'],
            self::firstCells($this->rows(self::USERS))
        );
    }

    #[RunInSeparateProcess]
    public function testUsersListShowsNobodyToACloudLisOperatorWithNoLab(): void
    {
        $this->seedOtherLabUsers();
        $this->signInAsCloudLisOperator(null);
        self::assertSame([], $this->rows(self::USERS));
    }

    #[RunInSeparateProcess]
    public function testUsersListEscapesALabNameThatHoldsMarkup(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_name = '<img src=x onerror=alert(1)>'"
            . " WHERE facility_id = " . self::LAB_ID
        );
        $this->signIn(true);
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], self::USERS);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $json = json_decode((string) $handler->handle($request)->getBody(), true);

        self::assertSame('&lt;img src=x onerror=alert(1)&gt;', $json['aaData'][0][4]);
    }
}
