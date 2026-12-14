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
 * /support/save-screenshot.php saves the screenshot a user attaches to a
 * support message. The file goes in that message's own folder under
 * uploads/support. The posted support id names the folder, so it must stay a
 * number.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class SupportScreenshotTest extends TestCase
{
    private const DATABASE = 'intelis_support_screenshot_test';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5E'
        . 'rkJggg==';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'support-uploads-' . getmypid() . '/uploads');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'support',
        ]);
        $db->insert('support', ['support_id' => 1, 'feedback' => 'First']);
        $db->insert('support', ['support_id' => 2, 'feedback' => 'Second']);
        LegacyAppHarness::withSession(['userId' => 'u1', 'roleId' => 2, 'userName' => 'Tester']);
    }

    protected function tearDown(): void
    {
        if (defined('UPLOAD_PATH')) {
            MiscUtility::removeDirectory(dirname(UPLOAD_PATH));
        }
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function post(string $supportId): string
    {
        $request = LegacyAppHarness::withPost([
            'supportId' => base64_encode($supportId),
            'image' => 'data:image/png;base64,' . self::PNG,
        ], '/support/save-screenshot.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        ob_start();
        try {
            $body = (string) $handler->handle($request)->getBody();
        } finally {
            $body = ($body ?? '') . ob_get_clean();
        }
        return $body;
    }

    private static function screenshot(int $supportId): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT screenshot_file_name FROM support WHERE support_id = ?',
            [$supportId]
        );
        return $row['screenshot_file_name'] ?? null;
    }

    #[RunInSeparateProcess]
    public function testTheScreenshotIsSavedInTheMessagesOwnFolder(): void
    {
        self::post('2');

        $fileName = (string) self::screenshot(2);
        self::assertMatchesRegularExpression('/^screenshot-\w+\.png$/', $fileName);
        $path = UPLOAD_PATH . '/support/2/' . $fileName;
        self::assertFileExists($path);
        self::assertSame(base64_decode(self::PNG), file_get_contents($path));
        self::assertNull(self::screenshot(1));
    }

    #[RunInSeparateProcess]
    public function testASupportIdThatIsNotANumberMakesNoFolder(): void
    {
        self::post('../../escaped');

        self::assertDirectoryDoesNotExist(dirname(UPLOAD_PATH) . '/escaped');
        self::assertNull(self::screenshot(1));
        self::assertNull(self::screenshot(2));
    }
}
