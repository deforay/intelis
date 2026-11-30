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
 * A cloud-LIS operator with no lab assigned is told so on every page.
 *
 * They see no sample and save nothing. The add forms said only "Could not save
 * this form" when the row they reserve was refused, and every list was empty
 * without a word. The notice the page footer includes now names the cause.
 *
 * Each test runs in its own process, as the pages do.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class NoLabNoticeTest extends TestCase
{
    private const DATABASE = 'intelis_no_lab_notice_test';

    private const NOTICE = 'No testing lab is assigned to you.';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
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
    private static function notice(array $session): string
    {
        LegacyAppHarness::withSession($session + [
            'userId' => 'u1', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
        ob_start();
        try {
            require APPLICATION_PATH . '/includes/_no-lab-notice.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    #[RunInSeparateProcess]
    public function testAnOperatorWithNoLabIsToldWhy(): void
    {
        self::assertStringContainsString(self::NOTICE, self::notice(['roleId' => 2, 'labId' => null]));
    }

    #[RunInSeparateProcess]
    public function testAnOperatorWithALabSeesNoNotice(): void
    {
        self::assertStringNotContainsString(self::NOTICE, self::notice(['roleId' => 2, 'labId' => 5]));
    }

    /** The administrator works with no lab by design. */
    #[RunInSeparateProcess]
    public function testTheAdministratorSeesNoNotice(): void
    {
        self::assertStringNotContainsString(self::NOTICE, self::notice(['roleId' => 1, 'labId' => null]));
    }

    /** A collection-site user has no lab by design. */
    #[RunInSeparateProcess]
    public function testACollectionSiteUserSeesNoNotice(): void
    {
        self::assertStringNotContainsString(
            self::NOTICE,
            self::notice(['roleId' => 2, 'labId' => null, 'accessType' => 'collection-site'])
        );
    }

    /** On a LIS install the lab is the install's own. */
    #[RunInSeparateProcess]
    public function testALisUserSeesNoNotice(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        self::assertStringNotContainsString(
            self::NOTICE,
            self::notice(['roleId' => 2, 'labId' => null, 'instance' => ['type' => 'vluser']])
        );
    }

    public function testEveryPageIncludesTheNotice(): void
    {
        self::assertStringContainsString(
            "require_once APPLICATION_PATH . '/includes/_no-lab-notice.php';",
            (string) file_get_contents(APPLICATION_PATH . '/footer.php')
        );
    }
}
