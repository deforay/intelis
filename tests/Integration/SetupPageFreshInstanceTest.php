<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The setup page is the first page a new lab opens. It must render without a
 * PHP warning or notice. The lab picker's options arrive later, from
 * get-testing-lab-options.php, once the STS lists have downloaded.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SetupPageFreshInstanceTest extends TestCase
{
    private const DATABASE = 'intelis_setup_page_fresh_instance_test';
    private const SAVED_PASSWORD = 'Saved&<Password>1';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'system' => ['debug_mode' => false],
                'remoteURL' => '',
                'instance-name' => '',
                'database' => ['password' => self::SAVED_PASSWORD],
            ]);
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details',
            's_available_country_forms',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testTheSetupPageRendersWithoutAWarning(): void
    {
        LegacyAppHarness::withSession([]);
        // The page includes this script, which the test's web root lacks.
        MiscUtility::makeDirectory(WEB_ROOT . '/assets/js');
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $warnings = [];
        $collect = static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = "$message at " . basename($file) . ":$line";
            return true;
        };
        set_error_handler($collect);
        ob_start();
        try {
            $response = $handler->handle(LegacyAppHarness::withPost([], '/setup/index.php'));
        } finally {
            $echoed = (string) ob_get_clean();
            restore_error_handler();
        }
        $page = $echoed . $response->getBody();

        $this->assertStringContainsString('id="testingLab"', $page);
        $this->assertSame([], $warnings);
        // Anyone on the network can open the page until the first administrator exists.
        $this->assertStringContainsString('id="dbPassword"', $page);
        $this->assertStringNotContainsString(self::SAVED_PASSWORD, html_entity_decode($page));
    }
}
