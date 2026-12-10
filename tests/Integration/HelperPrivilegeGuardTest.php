<?php

declare(strict_types=1);

namespace Tests\Integration;

use Throwable;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Helpers that change settings, replay lab commands or show server logs refuse
 * a user who lacks the privilege of the page that calls them.
 *
 * The ACL middleware lets any signed-in user through when the request carries
 * the AJAX header or a Referer naming a page the user may open. Both headers
 * are set by the client, so each of these helpers checks the privilege itself.
 *
 * Every test runs in its own process and drives the handler once.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class HelperPrivilegeGuardTest extends TestCase
{
    private const DATABASE = 'intelis_helper_privilege_guard_test';

    protected function setUp(): void
    {
        $host = (string) getenv('INTELIS_TEST_DB_HOST');
        $user = (string) getenv('INTELIS_TEST_DB_USER');
        if ($host === '' || $user === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'roles', 'user_details', 'privileges',
        ]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') !== false && getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string}> helper path per case */
    public static function helpers(): array
    {
        return [
            'global settings save' => ['/global-config/global-config-helper.php'],
            'lab command replay' => ['/admin/monitoring/replay-lis-command.php'],
            'server log reader' => ['/admin/monitoring/get-log-files.php'],
        ];
    }

    #[DataProvider('helpers')]
    #[RunInSeparateProcess]
    public function testAUserWithoutThePagePrivilegeIsRefused(string $path): void
    {
        // A data manager: may open the dashboard, nothing else
        LegacyAppHarness::withSession([
            'userId' => 'u2',
            'roleId' => 2,
            'privileges' => ['/dashboard/index.php' => '/dashboard/index.php'],
        ]);
        $request = LegacyAppHarness::withPost(['commandId' => '1', 'file' => 'x.log'], $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Referer', 'http://localhost/dashboard/index.php');

        $refusal = null;
        try {
            (new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class)))
                ->handle($request);
        } catch (SystemException $e) {
            $refusal = $e;
        } catch (Throwable $e) {
            self::fail('Expected a 403 refusal, got ' . $e::class . ': ' . $e->getMessage());
        }

        self::assertNotNull($refusal, 'the helper ran for a user without the page privilege');
        self::assertSame(403, $refusal->getCode());
    }
}
