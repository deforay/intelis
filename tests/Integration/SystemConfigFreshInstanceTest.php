<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Before setup is done, s_vlsm_instance has no row. Every page a new instance
 * serves, the login and setup pages included, reads the system configuration,
 * and that must not raise a warning for the missing row.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SystemConfigFreshInstanceTest extends TestCase
{
    private const DATABASE = 'intelis_system_config_fresh_instance_test';

    private bool $startedSession = false;

    private string $useCookies = '';

    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['s_vlsm_instance', 'system_config']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $this->startedSession = session_status() !== PHP_SESSION_ACTIVE;
        $this->useCookies = (string) ini_get('session.use_cookies');
        $this->savedSession = $_SESSION ?? [];
        if ($this->startedSession) {
            ini_set('session.use_cookies', '0');
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        // A session left open would change what later tests read.
        if ($this->startedSession) {
            session_write_close();
            ini_set('session.use_cookies', $this->useCookies);
        }
        $_SESSION = $this->savedSession;
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testNoInstanceRowYetReadsWithoutAWarning(): void
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $type = ContainerRegistry::get(CommonService::class)->getSystemConfig('sc_user_type');
        } finally {
            restore_error_handler();
        }

        $this->assertSame('vluser', $type);
        $this->assertSame([], $warnings);
        $this->assertArrayHasKey('facilityName', $_SESSION['instance']);
        $this->assertNull($_SESSION['instance']['facilityName']);
    }
}
