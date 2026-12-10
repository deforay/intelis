<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The page notices: every "this needs your attention" message, in one place
 * under the navbar, shown only to the people it is for.
 *
 * A cloud-LIS operator with no lab assigned sees no sample and saves nothing.
 * The add forms said only "Could not save this form" when the row they reserve
 * was refused, and every list was empty without a word. A forced password
 * change was a browser alert() on every page load. Setup reminders were an
 * orange bar shown to everybody, even people who could not act on them.
 *
 * Each test runs in its own process, as the pages do.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PageNoticesTest extends TestCase
{
    private const DATABASE = 'intelis_page_notices_test';

    private const NO_LAB = 'No testing lab is assigned to you';
    private const PASSWORD = 'Change your password to continue';
    private const NO_USERS = 'No users have been added yet';
    private const DASHBOARD = '/dashboard/index.php?from=login';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'instruments',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $session */
    private static function notices(array $session, string $page = '/vl/requests/vl-requests.php'): string
    {
        $_SERVER['REQUEST_URI'] = $page;
        LegacyAppHarness::withSession($session + [
            'userId' => 'u1', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
        ob_start();
        try {
            require APPLICATION_PATH . '/includes/_page-notices.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /**
     * The notices the page was given, id => whether the tray shows it on every
     * page (true) or only on the dashboard (false). The bell lists them all.
     *
     * @return array<string, bool>
     */
    private static function sent(string $html): array
    {
        self::assertSame(1, preg_match('/var notices = (\[.*?\]);\n/s', $html, $m), 'No notices list in the output.');
        $sent = [];
        foreach ((array) json_decode($m[1], true) as $notice) {
            $sent[(string) $notice['id']] = (bool) $notice['everywhere'];
        }
        return $sent;
    }

    private static function addNonAdminUser(): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'u2', 'user_name' => 'Lab tech', 'login_id' => 'labtech',
            'role_id' => 2, 'status' => 'active',
        ]);
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    #[RunInSeparateProcess]
    public function testAnOperatorWithNoLabIsToldWhy(): void
    {
        self::assertStringContainsString(self::NO_LAB, self::notices(['roleId' => 2, 'labId' => null]));
    }

    #[RunInSeparateProcess]
    public function testAnOperatorWithALabSeesNoNotice(): void
    {
        self::assertStringNotContainsString(self::NO_LAB, self::notices(['roleId' => 2, 'labId' => 5]));
    }

    /** The administrator works with no lab by design. */
    #[RunInSeparateProcess]
    public function testTheAdministratorSeesNoNoLabNotice(): void
    {
        self::assertStringNotContainsString(self::NO_LAB, self::notices(['roleId' => 1, 'labId' => null]));
    }

    /** A collection-site user has no lab by design. */
    #[RunInSeparateProcess]
    public function testACollectionSiteUserSeesNoNoLabNotice(): void
    {
        self::assertStringNotContainsString(
            self::NO_LAB,
            self::notices(['roleId' => 2, 'labId' => null, 'accessType' => 'collection-site'])
        );
    }

    /** On a LIS install the lab is the install's own. */
    #[RunInSeparateProcess]
    public function testALisUserSeesNoNoLabNotice(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        self::assertStringNotContainsString(
            self::NO_LAB,
            self::notices(['roleId' => 2, 'labId' => null, 'instance' => ['type' => 'vluser']])
        );
    }

    #[RunInSeparateProcess]
    public function testAForcedPasswordChangeIsANoticeNotAnAlert(): void
    {
        $html = self::notices(['roleId' => 2, 'labId' => 5, 'forcePasswordReset' => 1]);
        self::assertStringContainsString(self::PASSWORD, $html);
        // No alert() as well: AppAuthMiddlewareEditProfileTest and
        // WebLoginTypedPasswordTest check that, where alertMsg used to be set.
    }

    /** The administrator can add users, so is told to. */
    #[RunInSeparateProcess]
    public function testTheAdministratorIsToldToAddUsers(): void
    {
        self::assertStringContainsString(
            self::NO_USERS,
            self::notices(['roleId' => 1, 'labId' => null], self::DASHBOARD)
        );
    }

    /** Someone who cannot add users is not told to. */
    #[RunInSeparateProcess]
    public function testAUserWhoCannotAddUsersIsNotToldTo(): void
    {
        self::assertStringNotContainsString(
            self::NO_USERS,
            self::notices(['roleId' => 2, 'labId' => 5, 'privileges' => []], self::DASHBOARD)
        );
    }

    #[RunInSeparateProcess]
    public function testNoSetupNoticeOnceThereAreUsers(): void
    {
        self::addNonAdminUser();
        self::assertStringNotContainsString(
            self::NO_USERS,
            self::notices(['roleId' => 1, 'labId' => null], self::DASHBOARD)
        );
    }

    /** Setup notices are for the dashboard tray; the bell carries them everywhere. */
    #[RunInSeparateProcess]
    public function testSetupNoticesAreForTheDashboard(): void
    {
        self::assertSame(['setup-users' => false], self::sent(self::notices(['roleId' => 1, 'labId' => null])));
    }

    /** No lab explains the page in front of you, so the tray shows it on every page. */
    #[RunInSeparateProcess]
    public function testTheNoLabNoticeIsForEveryPage(): void
    {
        self::assertSame(['no-lab' => true], self::sent(self::notices(['roleId' => 2, 'labId' => null])));
    }

    #[RunInSeparateProcess]
    public function testTheTrayKnowsWhenItIsOnTheDashboard(): void
    {
        self::assertStringContainsString(
            'var onDashboard = true;',
            self::notices(['roleId' => 2, 'labId' => 5], self::DASHBOARD)
        );
        self::assertStringContainsString('var onDashboard = false;', self::notices(['roleId' => 2, 'labId' => 5]));
    }

    /**
     * The notices the page was given, by id.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function sentNotices(string $html): array
    {
        self::assertSame(1, preg_match('/var notices = (\\[.*?\\]);\\n/s', $html, $m), 'No notices list.');
        return array_column((array) json_decode($m[1], true), null, 'id');
    }

    /** A LIS install with no instruments, no users, and a database behind the code. */
    private static function everyAdminNoticeIsDue(): void
    {
        require_once APPLICATION_PATH . '/system/version.php';
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $db->insert('system_config', ['display_name' => 'Version', 'name' => 'sc_version', 'value' => '0.0.1']);
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        MemoUtility::clear();
    }

    /**
     * Server health and setup are the administrator's business. A lab user
     * allowed to add users and instruments still gets none of it: the notices
     * are left out of the page, not hidden in it.
     */
    #[RunInSeparateProcess]
    public function testANonAdminGetsNoAdminNoticeWhateverTheirPrivileges(): void
    {
        self::everyAdminNoticeIsDue();
        $html = self::notices([
            'roleId' => 2, 'labId' => 5, 'instance' => ['type' => 'vluser'],
            'privileges' => ['/users/add-user.php', '/instruments/add-instrument.php'],
        ], self::DASHBOARD);
        self::assertSame([], self::sentNotices($html));
        self::assertStringNotContainsString('database', $html);
        self::assertStringNotContainsString('instrument', strtolower($html));
    }

    #[RunInSeparateProcess]
    public function testTheAdministratorGetsTheAdminNotices(): void
    {
        self::everyAdminNoticeIsDue();
        $sent = self::sentNotices(self::notices(
            ['roleId' => 1, 'labId' => null, 'instance' => ['type' => 'vluser']],
            self::DASHBOARD
        ));
        self::assertSame(['schema-version', 'setup-users', 'setup-instruments'], array_keys($sent));
    }

    /** Every dashboard notice can be dismissed; one about the page in front of you cannot. */
    #[RunInSeparateProcess]
    public function testDashboardNoticesCanBeDismissedAndBlockersCannot(): void
    {
        self::everyAdminNoticeIsDue();
        $sent = self::sentNotices(self::notices(
            ['roleId' => 1, 'labId' => null, 'instance' => ['type' => 'vluser'], 'forcePasswordReset' => 1],
            self::DASHBOARD
        ));
        foreach ($sent as $id => $notice) {
            self::assertSame(!$notice['everywhere'], $notice['dismissible'], $id);
        }
        self::assertSame(\VERSION . '|0.0.1', $sent['schema-version']['dismissKey']);
    }

    /** The admin types this text, and it reaches every page. */
    #[RunInSeparateProcess]
    public function testTrainingModeTextIsEscaped(): void
    {
        $upsert = 'INSERT INTO global_config (display_name, name, value) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE value = VALUES(value)';
        LegacyAppHarness::db()->rawQuery($upsert, ['Training mode', 'training_mode', 'yes']);
        LegacyAppHarness::db()->rawQuery(
            $upsert,
            ['Training text', 'training_mode_text', '</script><script>alert(1)</script>']
        );
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        MemoUtility::clear();

        $html = self::notices(['roleId' => 2, 'labId' => 5]);
        self::assertStringContainsString('Training mode', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('\\u003Cscript\\u003Ealert(1)', $html);
    }

    #[RunInSeparateProcess]
    public function testNobodySignedInSeesNothing(): void
    {
        $_SESSION = [];
        ob_start();
        require APPLICATION_PATH . '/includes/_page-notices.php';
        self::assertSame('', trim((string) ob_get_clean()));
    }

    public function testEveryPageIncludesTheNotices(): void
    {
        self::assertStringContainsString(
            "require_once APPLICATION_PATH . '/includes/_page-notices.php';",
            (string) file_get_contents(APPLICATION_PATH . '/footer.php')
        );
    }
}
